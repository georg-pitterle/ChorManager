<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\PasswordResetController;
use App\Controllers\UserController;
use App\Models\MailQueue;
use App\Util\InvitationHandoffLink;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

/**
 * Links in Mails zeigen auf die eingestellte Adresse der Anwendung.
 *
 * Der Host-Kopf einer Anfrage ist frei wählbar. Käme der Link zum Zurücksetzen daraus, ließe
 * sich einem Mitglied eine Mail mit gültigem Token und fremder Adresse schicken.
 */
final class MailLinkTargetsFeatureTest extends TestCase
{
    use RendersRealPages;

    /** @var array<string, array{0: ?string, 1: ?string, 2: string|false}> */
    private array $previous = [];

    private function setEnvironment(string $key, string $value): void
    {
        $this->previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    #[After]
    protected function restoreEnvironment(): void
    {
        foreach ($this->previous as $key => [$env, $server, $process]) {
            unset($_ENV[$key], $_SERVER[$key]);
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
            putenv($process === false ? $key : $key . '=' . $process);
        }
    }

    private function mailTo(string $email): string
    {
        return html_entity_decode((string) MailQueue::where('recipient_email', $email)->latest('id')->firstOrFail()->body_html);
    }

    public function testTheResetLinkIgnoresTheHostOfTheRequest(): void
    {
        $this->setEnvironment('APP_URL', 'https://chor.example.test');
        $user = $this->person('Vergesslich');
        $request = $this->makeRequest('POST', '/forgot-password', ['email' => $user->email], [], [
            'Host' => 'angreifer.example.test',
            'X-Forwarded-Host' => 'angreifer.example.test',
        ]);

        $this->controllerFor(PasswordResetController::class, [])->sendResetLink($request, $this->makeResponse());

        $body = $this->mailTo($user->email);
        $this->assertStringContainsString('https://chor.example.test/reset-password?token=', $body);
        $this->assertStringNotContainsString('angreifer', $body);
    }

    public function testTheInvitationCarriesTheConfiguredHandoffLink(): void
    {
        $this->setEnvironment(InvitationHandoffLink::ENV_URL, 'https://wiki.example.test/start');
        $this->setEnvironment(InvitationHandoffLink::ENV_LABEL, 'Willkommensmappe');
        $actor = $this->person('Verwalterin');
        $invited = $this->person('Neue');

        $response = $this->controllerFor(UserController::class, [
            'user_id' => (int) $actor->id,
            'can_manage_users' => true,
            'role_level' => 100,
        ])->invite($this->makeRequest('POST', '/'), $this->makeResponse(), ['id' => (string) $invited->id]);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->mailTo($invited->email);
        $this->assertStringContainsString('href="https://wiki.example.test/start"', $body);
        $this->assertStringContainsString('Willkommensmappe', $body);
    }
}
