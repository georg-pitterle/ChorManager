<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailQueue;
use App\Models\Project;
use App\Models\User;
use App\Services\NameFormatterService;
use App\Util\PasswordHasher;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;
use Slim\Views\Twig;
use Tests\Support\TestMailboxAllowlist;
use Tests\Unit\Bootstrap;

class ProfileFeatureTest extends TestCase
{
    use BuildsControllers;
    use TwigViewStubs;

    public function testProfileStructureExists(): void
    {
        $routesContent = file_get_contents(dirname(__DIR__) . '/../src/Routes.php');
        $this->assertIsString($routesContent);
        $this->assertStringContainsString("'/profile'", $routesContent);
        $this->assertStringContainsString("'/profile/password'", $routesContent);

        $this->assertTrue(file_exists(dirname(__DIR__) . '/../templates/profile/index.twig'));
    }

    public function testIndexPassesParticipatingProjectsToView(): void
    {
        Bootstrap::setupTestDatabase();

        $user = User::create([
            'first_name' => 'Project',
            'last_name' => 'Member',
            'email' => 'project.member.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $joined = Project::create([
            'name' => 'Weihnachtskonzert 2026',
            'description' => 'Adventskonzert',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-24',
        ]);
        $other = Project::create([
            'name' => 'Sommerkonzert 2026',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
        ]);
        $user->projects()->attach($joined->id);

        $captured = null;
        $twig = $this->createMock(Twig::class);
        $twig->expects($this->once())->method('render')->willReturnCallback(
            function ($response, string $template, array $data) use (&$captured) {
                $captured = $data;

                return $response;
            }
        );

        $controller = $this->profileController([
            'view' => $twig,
            'logger' => new Logger('test'),
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
        ]);

        $_SESSION = ['user_id' => $user->id];

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/profile');
        $controller->index($request, new SlimResponse());

        $this->assertIsArray($captured);
        $this->assertArrayHasKey('projects', $captured);

        $names = array_map(static fn ($project): string => (string) $project->name, iterator_to_array($captured['projects']));
        $this->assertContains('Weihnachtskonzert 2026', $names);
        $this->assertNotContains('Sommerkonzert 2026', $names);

        $user->projects()->detach();
        $joined->delete();
        $other->delete();
        $user->delete();
        $_SESSION = [];
    }

    public function testUpdatePasswordLogsPasswordChangedEventWithoutLeakingPasswords(): void
    {
        Bootstrap::setupTestDatabase();

        $handler = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        $user = User::create([
            'first_name' => 'Password',
            'last_name' => 'Changer',
            'email' => 'password.changer.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $controller = $this->profileController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
        ]);

        $_SESSION = ['user_id' => $user->id];

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/profile/password')
            ->withParsedBody([
                'old_password' => 'Old-Password-1',
                'new_password' => 'New-Password-2',
                'new_password_confirm' => 'New-Password-2',
            ]);

        $controller->updatePassword($request, new SlimResponse());

        $records = $handler->getRecords();
        $match = array_values(array_filter(
            $records,
            static fn ($record): bool => ($record->context['event'] ?? null) === 'auth.password.changed'
        ));

        $this->assertNotEmpty($match);
        $this->assertSame((int) $user->id, $match[0]->context['user_id']);

        foreach ($records as $record) {
            $this->assertStringNotContainsString('Old-Password-1', (string) json_encode($record->context));
            $this->assertStringNotContainsString('New-Password-2', (string) json_encode($record->context));
        }

        $user->delete();
        $_SESSION = [];
    }

    public function testUpdateMailboxLogsMailCredentialsChangedWithoutLeakingPassword(): void
    {
        Bootstrap::setupTestDatabase();

        $handler = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        $user = User::create([
            'first_name' => 'Mailbox',
            'last_name' => 'Owner',
            'email' => 'mailbox.owner.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $controller = $this->profileController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
        ]);

        $_SESSION = ['user_id' => $user->id];

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/profile/mailbox')
            ->withParsedBody([
                'imap_host' => 'imap.example.org',
                'imap_port' => '993',
                'imap_encryption' => 'ssl',
                'imap_username' => 'mailbox-user@example.org',
                'imap_password' => 'Super-Secret-Mailbox-1',
            ]);

        $controller->updateMailbox($request, new SlimResponse());

        $records = $handler->getRecords();
        $match = array_values(array_filter(
            $records,
            static fn ($record): bool => ($record->context['event'] ?? null) === 'mail.credentials.changed'
        ));

        $this->assertNotEmpty($match);

        foreach ($records as $record) {
            $this->assertStringNotContainsString('Super-Secret-Mailbox-1', (string) json_encode($record->context));
        }

        \App\Models\UserMailAccount::where('user_id', $user->id)->delete();
        $user->delete();
        $_SESSION = [];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidEmailProvider(): array
    {
        return [
            'too long for column' => [str_repeat('a', 250) . '@example.test'],
            'malformed format' => ['not-an-email'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidEmailProvider')]
    public function testUpdateProfileRejectsInvalidEmailWithoutDatabaseError(string $invalidEmail): void
    {
        Bootstrap::setupTestDatabase();

        $handler = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($handler);

        $originalEmail = 'profile.owner.' . bin2hex(random_bytes(4)) . '@example.test';
        $user = User::create([
            'first_name' => 'Profile',
            'last_name' => 'Owner',
            'email' => $originalEmail,
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $controller = $this->profileController([
            'view' => $this->createStub(Twig::class),
            'logger' => $logger,
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
        ]);

        $_SESSION = ['user_id' => $user->id];

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/profile')
            ->withParsedBody([
                'first_name' => 'Valid',
                'last_name' => 'User',
                'email' => $invalidEmail,
            ]);

        $controller->updateProfile($request, new SlimResponse());

        // Validation short-circuits before the DB write: no QueryException logged.
        foreach ($handler->getRecords() as $record) {
            $this->assertNotSame('profile.update.failed', $record->context['event'] ?? null);
        }

        // A validation error is surfaced and the stored email stays untouched.
        $this->assertArrayHasKey('error', $_SESSION);
        $this->assertSame($originalEmail, User::find($user->id)->email);

        $user->delete();
        $_SESSION = [];
    }

    /**
     * Der Anzeigename der Sitzung folgt dem eingestellten Namensformat - auch
     * nachdem das Profil gespeichert wurde.
     *
     * Zuvor schrieb updateProfile() den blanken Vornamen in die Sitzung. Die
     * Begrüßung auf dem Dashboard zeigte danach "Willkommen, Georg" statt des
     * formatierten Namens, und ein geänderter Nachname kam dort bis zur
     * nächsten Anmeldung gar nicht an.
     */
    public function testUpdateProfileKeepsTheConfiguredNameFormatInTheSession(): void
    {
        Bootstrap::setupTestDatabase();

        $user = User::create([
            'first_name' => 'Alt',
            'last_name' => 'Nachname',
            'email' => 'name.format.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $formatter = new NameFormatterService(NameFormatterService::FORMAT_LAST_FIRST);
        $controller = $this->profileController([
            'view' => $this->createStub(Twig::class),
            'logger' => new Logger('test'),
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
            'nameFormatter' => $formatter,
        ]);

        $_SESSION = ['user_id' => $user->id, 'user_name' => $formatter->formatPerson($user)];

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/profile')
            ->withParsedBody([
                'first_name' => 'Neu',
                'last_name' => 'Nachnamensneu',
                'email' => (string) $user->email,
            ]);

        $controller->updateProfile($request, new SlimResponse());

        $this->assertArrayHasKey('success', $_SESSION);
        $this->assertSame('Nachnamensneu, Neu', $_SESSION['user_name']);

        $user->delete();
        $_SESSION = [];
    }

    /**
     * Wird die eigene Adresse geändert, erfährt die ALTE Adresse davon.
     *
     * Ohne diese Mail war die Übernahme eines Kontos von außen nicht zu
     * bemerken: Wer kurz an ein offenes Gerät kommt, trägt eine eigene Adresse
     * ein und setzt sich anschließend über "Passwort vergessen" ein Passwort -
     * das Mitglied merkte davon nichts. Die Mail geht bewusst an die alte
     * Adresse; die neue kennt der Vorgang ohnehin (Antwort 1B aus
     * Review-Lauf 112).
     */
    public function testChangingTheOwnEmailNotifiesTheFormerAddress(): void
    {
        Bootstrap::setupTestDatabase();

        $oldEmail = 'former.address.' . bin2hex(random_bytes(4)) . '@example.test';
        $newEmail = 'new.address.' . bin2hex(random_bytes(4)) . '@example.test';

        $user = User::create([
            'first_name' => 'Adress',
            'last_name' => 'Wechsler',
            'email' => $oldEmail,
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $controller = $this->profileController([
            'view' => $this->createAppTwig('/profile'),
            'logger' => new Logger('test'),
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
        ]);

        $_SESSION = ['user_id' => $user->id];

        $controller->updateProfile(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/profile')
                ->withParsedBody([
                    'first_name' => 'Adress',
                    'last_name' => 'Wechsler',
                    'email' => $newEmail,
                ]),
            new SlimResponse()
        );

        $this->assertSame($newEmail, User::find($user->id)->email);

        $notice = MailQueue::query()
            ->where('mail_type', MailQueue::MAIL_TYPE_SECURITY_NOTICE)
            ->where('recipient_email', $oldEmail)
            ->first();

        $this->assertNotNull($notice, 'Die alte Adresse bekommt eine Hinweismail.');
        $this->assertSame(MailQueue::STATUS_QUEUED, $notice->status);
        $this->assertSame((int) $user->id, (int) ($notice->payload_json['user_id'] ?? 0));
        // Die neue Adresse steht im Text, damit erkennbar ist, wohin das Konto
        // gewandert ist - und wonach der Administrator suchen muss.
        $this->assertStringContainsString($newEmail, (string) $notice->body_html);

        // Keine zweite Mail an die neue Adresse: Die kennt den Vorgang, und ein
        // Angreifer soll keine Bestätigung seiner Übernahme bekommen.
        $this->assertSame(0, MailQueue::query()
            ->where('mail_type', MailQueue::MAIL_TYPE_SECURITY_NOTICE)
            ->where('recipient_email', $newEmail)
            ->count());

        MailQueue::query()->where('recipient_email', $oldEmail)->delete();
        $user->delete();
        $_SESSION = [];
    }

    /**
     * Bleibt die Adresse gleich, geht keine Mail hinaus - sonst bekäme jedes
     * Speichern von Vorname oder Nachname eine Sicherheitsmeldung hinterher.
     */
    public function testSavingTheProfileWithoutChangingTheEmailSendsNoNotice(): void
    {
        Bootstrap::setupTestDatabase();

        $email = 'unchanged.address.' . bin2hex(random_bytes(4)) . '@example.test';
        $user = User::create([
            'first_name' => 'Gleiche',
            'last_name' => 'Adresse',
            'email' => $email,
            'password' => PasswordHasher::hash('Old-Password-1'),
            'is_active' => 1,
        ]);

        $controller = $this->profileController([
            'view' => $this->createAppTwig('/profile'),
            'logger' => new Logger('test'),
            'notificationService' => null,
            'mailboxAllowlist' => TestMailboxAllowlist::standard(),
        ]);

        $_SESSION = ['user_id' => $user->id];

        $controller->updateProfile(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/profile')
                ->withParsedBody([
                    'first_name' => 'Anderer',
                    'last_name' => 'Nachname',
                    // Dieselbe Adresse, nur anders geschrieben: Gespeichert wird
                    // sie kleingeschrieben, ein Wechsel ist das nicht.
                    'email' => strtoupper($email),
                ]),
            new SlimResponse()
        );

        $this->assertSame($email, User::find($user->id)->email);
        $this->assertSame(0, MailQueue::query()
            ->where('mail_type', MailQueue::MAIL_TYPE_SECURITY_NOTICE)
            ->where('recipient_email', $email)
            ->count());

        $user->delete();
        $_SESSION = [];
    }
}
