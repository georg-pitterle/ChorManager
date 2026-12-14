<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProfileController;
use App\Models\User;
use App\Models\UserNotificationSetting;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use App\Util\NotificationChannel;
use App\Util\NotificationType;
use App\Util\PasswordHasher;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Der Profil-Reiter "Benachrichtigungen".
 *
 * Zwei Dinge müssen stimmen: Ein Browser sendet leere Kästchen gar nicht mit -
 * ein fehlender Schlüssel heißt also "abgewählt", nicht "unverändert". Und
 * ausgewertet werden darf nur, was das Formular auch anbieten durfte.
 */
final class ProfileNotificationSettingsFeatureTest extends TestCase
{
    use TestHttpHelpers;
    use BuildsControllers;

    private User $user;

    private bool $hadCredentialKey = false;

    private ?string $originalCredentialKey = null;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $this->user = User::create([
            'first_name' => 'Nora',
            'last_name' => 'Nachricht',
            'email' => 'profil.notify.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);

        // Den vorhandenen Schlüssel merken statt ihn hinterher wegzuwerfen: Klassen, die
        // danach im selben Prozess laufen und den echten Schlüssel brauchen - etwa
        // WebmailControllerFeatureTest - fanden sonst keinen mehr vor. Im sequenziellen
        // Lauf blieb das verborgen, im parallelen fiel es je nach Aufteilung auf.
        $this->hadCredentialKey = array_key_exists('MAIL_CREDENTIAL_KEY', $_ENV);
        $this->originalCredentialKey = $_ENV['MAIL_CREDENTIAL_KEY'] ?? null;

        $key = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $_ENV['MAIL_CREDENTIAL_KEY'] = $key;
        $_SERVER['MAIL_CREDENTIAL_KEY'] = $key;
        putenv('MAIL_CREDENTIAL_KEY=' . $key);

        $_SESSION = ['user_id' => (int) $this->user->id];
    }

    protected function tearDown(): void
    {
        UserNotificationSetting::where('user_id', $this->user->id)->delete();
        $this->user->delete();
        if ($this->hadCredentialKey && $this->originalCredentialKey !== null) {
            $_ENV['MAIL_CREDENTIAL_KEY'] = $this->originalCredentialKey;
            $_SERVER['MAIL_CREDENTIAL_KEY'] = $this->originalCredentialKey;
            putenv('MAIL_CREDENTIAL_KEY=' . $this->originalCredentialKey);
        } else {
            unset($_ENV['MAIL_CREDENTIAL_KEY'], $_SERVER['MAIL_CREDENTIAL_KEY']);
            putenv('MAIL_CREDENTIAL_KEY');
        }

        $_SESSION = [];

        parent::tearDown();
    }

    public function testAnUncheckedBoxTurnsTheTypeOff(): void
    {
        $type = NotificationType::PROJECT_MEMBER_ADDED;

        // Alles ausser diesem Anlass bleibt angehakt.
        $this->submit($this->allCheckedExcept($type, NotificationChannel::MAIL));

        $this->assertFalse($this->service()->wantsNotification((int) $this->user->id, $type));
        $this->assertSame('Deine Benachrichtigungen wurden gespeichert.', $_SESSION['success'] ?? null);
    }

    public function testCheckingItAgainRemovesTheStoredDeviation(): void
    {
        $type = NotificationType::PROJECT_MEMBER_ADDED;

        $this->submit($this->allCheckedExcept($type, NotificationChannel::MAIL));
        $this->assertSame(1, UserNotificationSetting::where('user_id', $this->user->id)->count());

        $this->submit($this->allCheckedExcept(null));

        $this->assertTrue($this->service()->wantsNotification((int) $this->user->id, $type));
        $this->assertSame(
            0,
            UserNotificationSetting::where('user_id', $this->user->id)->count(),
            'Deckt sich die Entscheidung mit der Vorgabe, gehört keine Zeile in die Tabelle.'
        );
    }

    /**
     * Ein Anlass, dessen Modul aus ist, steht nicht im Formular - und darf
     * deshalb auch über einen zusammengebauten Aufruf nicht verstellt werden.
     */
    public function testATypeOfADisabledModuleCannotBeChangedThroughTheForm(): void
    {
        $controller = $this->controller(['tasks' => false, 'sponsoring' => false]);

        $response = $controller->updateNotificationSettings(
            $this->makeRequest('POST', '/profile/notifications', [
                'notifications' => [],
            ]),
            $this->makeResponse()
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            0,
            UserNotificationSetting::where('user_id', $this->user->id)
                ->where('notification_type', NotificationType::TASK_ASSIGNED)
                ->count(),
            'Ein Anlass ohne Modul darf über dieses Formular nicht abgeschaltet werden.'
        );
    }

    public function testTheFormOnlyOffersTypesOfActiveModules(): void
    {
        $withoutTasks = $this->service(['tasks' => false, 'sponsoring' => true]);

        $this->assertNotContains(NotificationType::TASK_ASSIGNED, $withoutTasks->availableTypes());
        $this->assertContains(NotificationType::EVENT_CREATED, $withoutTasks->availableTypes());
        $this->assertContains(NotificationType::SPONSORING_FOLLOW_UP_DUE, $withoutTasks->availableTypes());
    }

    /**
     * Die Glocke lässt sich abschalten, ohne dass die Mail mitgeht - zwei
     * Schalter, zwei Entscheidungen.
     */
    public function testTheBellCanBeTurnedOffWhileTheMailStays(): void
    {
        $type = NotificationType::TASK_COMMENT;

        $this->submit($this->allCheckedExcept($type, NotificationChannel::IN_APP));

        $service = $this->service();
        $userId = (int) $this->user->id;
        $this->assertTrue($service->wantsNotification($userId, $type, NotificationChannel::MAIL));
        $this->assertFalse($service->wantsNotification($userId, $type, NotificationChannel::IN_APP));
        $this->assertSame(1, UserNotificationSetting::where('user_id', $this->user->id)->count());
    }

    /**
     * Ein zusammengebauter Aufruf im alten Format (ein Wert statt der beiden
     * Kanäle) darf nicht zu einem Fehler führen; der Anlass gilt dann als
     * abgewählt.
     */
    public function testAScalarValueForATypeTurnsBothChannelsOff(): void
    {
        $notifications = $this->allCheckedExcept(NotificationType::TASK_COMMENT);
        $notifications[NotificationType::TASK_COMMENT] = '1';

        $this->submit($notifications);

        $this->assertSame('Deine Benachrichtigungen wurden gespeichert.', $_SESSION['success'] ?? null);
        $this->assertFalse($this->service()->wantsNotification(
            (int) $this->user->id,
            NotificationType::TASK_COMMENT,
            NotificationChannel::IN_APP
        ));
    }

    /**
     * Ist Push auf der Installation nicht eingerichtet, fehlt die Spalte im
     * Formular. Ein fehlender Kanal hieße sonst "abgewählt" - und eine früher
     * getroffene Push-Entscheidung ginge beim Speichern still verloren.
     */
    public function testSavingWithoutPushKeepsStoredPushDecision(): void
    {
        UserNotificationSetting::create([
            'user_id' => $this->user->id,
            'notification_type' => NotificationType::TASK_ASSIGNED,
            'channel' => NotificationChannel::PUSH,
            'enabled' => true,
        ]);

        $withoutPush = [];
        foreach ($this->service()->availableTypes() as $type) {
            $withoutPush[$type] = [NotificationChannel::MAIL => '1', NotificationChannel::IN_APP => '1'];
        }
        $this->submit($withoutPush);

        $row = UserNotificationSetting::where('user_id', $this->user->id)
            ->where('notification_type', NotificationType::TASK_ASSIGNED)
            ->where('channel', NotificationChannel::PUSH)
            ->first();
        $this->assertNotNull($row, 'Die Push-Entscheidung darf beim Speichern ohne Push-Spalte nicht verschwinden.');
        $this->assertTrue((bool) $row->enabled);
    }

    /**
     * Alle Anlässe und Kanäle angehakt außer dem genannten. Ohne Kanal fällt
     * der Anlass ganz weg.
     *
     * @return array<string, array<string, string>|string>
     */
    private function allCheckedExcept(?string $excludedType, ?string $excludedChannel = null): array
    {
        $checked = [];
        foreach ($this->service()->availableTypes() as $type) {
            foreach (NotificationChannel::all() as $channel) {
                if ($type === $excludedType && ($excludedChannel === null || $excludedChannel === $channel)) {
                    continue;
                }
                $checked[$type][$channel] = '1';
            }
        }

        return $checked;
    }

    /**
     * @param array<string, array<string, string>|string> $notifications
     */
    private function submit(array $notifications): void
    {
        unset($_SESSION['error'], $_SESSION['success']);

        $this->controller()->updateNotificationSettings(
            $this->makeRequest('POST', '/profile/notifications', ['notifications' => $notifications]),
            $this->makeResponse()
        );
    }

    /**
     * @param array<string, bool> $modules
     */
    private function service(array $modules = ['tasks' => true, 'sponsoring' => true]): NotificationService
    {
        return new NotificationService(
            new MailQueueService(),
            Twig::create(dirname(__DIR__, 2) . '/templates'),
            new NullLogger(),
            $modules
        );
    }

    /**
     * @param array<string, bool> $modules
     */
    private function controller(array $modules = ['tasks' => true, 'sponsoring' => true]): ProfileController
    {
        // Der Verschlüsselungsdienst ist `final` und lässt sich nicht doubeln; der Baustein
        // setzt deshalb den echten Dienst ein. Dieser Test verschlüsselt ohnehin nichts.
        return $this->profileController([
            'view' => $this->createStub(Twig::class),
            'notificationService' => $this->service($modules),
        ]);
    }
}
