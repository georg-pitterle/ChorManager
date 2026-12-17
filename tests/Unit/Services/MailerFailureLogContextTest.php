<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Mailer;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Ein gescheiterter Versand muss im Protokoll sagen, welche Mail es war.
 *
 * Die Empfängeradresse wird auf dem Weg nach Loki maskiert. Ohne Kennung des
 * Warteschlangen-Eintrags ließ sich bei mehreren Fehlschlägen hintereinander
 * nicht sagen, ob dieselbe Mail wiederholt scheiterte oder mehrere verschiedene,
 * und ohne Größe nicht, ob der Server die Nachricht wegen ihres Umfangs abwies.
 */
final class MailerFailureLogContextTest extends TestCase
{
    private const ENV_KEYS = [
        'SMTP_HOST', 'SMTP_PORT', 'SMTP_AUTH', 'SMTP_ENCRYPTION', 'SMTP_TIMEOUT', 'DISABLE_MAIL_SEND', 'APP_ENV',
    ];

    /** @var array<string, string|null> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = $_ENV[$key] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function testFailedSendCarriesTheCallersContextAndTheMessageSize(): void
    {
        $this->useSmtpOnClosedPort();
        $handler = new TestHandler();
        $mailer = new Mailer(new Logger('test', [$handler]));

        $result = $mailer->sendHtmlMailDetailed(
            'mitglied@example.test',
            'Probe',
            '<p>Probe</p>',
            [],
            ['mail_queue_id' => 4711, 'mail_type' => 'newsletter', 'event' => 'überschrieben']
        );

        $this->assertFalse($result['success']);

        $records = array_values(array_filter(
            $handler->getRecords(),
            static fn ($record): bool => $record->level === Level::Error
        ));
        $this->assertCount(1, $records);
        $context = $records[0]->context;

        $this->assertSame('mail.send.failed', $context['event'], 'Der Aufrufer darf das Ereignis nicht umbenennen.');
        $this->assertSame(4711, $context['mail_queue_id']);
        $this->assertSame('newsletter', $context['mail_type']);
        $this->assertGreaterThan(0, $context['message_bytes']);
    }

    private function useSmtpOnClosedPort(): void
    {
        // Port belegen und sofort freigeben: Die Verbindung wird abgewiesen, der
        // Versand scheitert ohne Wartezeit.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertNotFalse($server, $errorMessage);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        $_ENV['SMTP_HOST'] = '127.0.0.1';
        $_ENV['SMTP_PORT'] = (string) $port;
        $_ENV['SMTP_AUTH'] = '0';
        $_ENV['SMTP_ENCRYPTION'] = 'none';
        $_ENV['SMTP_TIMEOUT'] = '1';
        $_ENV['DISABLE_MAIL_SEND'] = 'false';
        $_ENV['APP_ENV'] = 'test';
    }
}
