<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DumpRunnerInterface;
use App\Services\MysqldumpRunner;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;

/**
 * DB_SOCKET schaltet jede Verbindung der Anwendung auf den Unix-Socket: Eloquent,
 * Phinx und das Backup. Blieb eine davon auf TCP, meldete sie sich in Produktion
 * anders an als der Rest - und fiele erst beim ersten Backup oder Deploy auf.
 */
final class DatabaseSocketSettingsTest extends TestCase
{
    private const SOCKET = '/var/run/mysqld/mysqld.sock';

    /** @var array{env: ?string, server: ?string, process: string|false} */
    private array $previous;

    /**
     * EnvHelper liest nacheinander $_ENV, $_SERVER und getenv(). Ist der Socket in der
     * Umgebung wirklich gesetzt - in der Cloud-Sitzung wie in Produktion -, prüfte ein
     * Test, der nur $_ENV leert, den Wert aus der nächsten Quelle.
     */
    protected function setUp(): void
    {
        $this->previous = [
            'env' => $_ENV['DB_SOCKET'] ?? null,
            'server' => $_SERVER['DB_SOCKET'] ?? null,
            'process' => getenv('DB_SOCKET'),
        ];
        unset($_ENV['DB_SOCKET'], $_SERVER['DB_SOCKET']);
        putenv('DB_SOCKET');
    }

    protected function tearDown(): void
    {
        unset($_ENV['DB_SOCKET'], $_SERVER['DB_SOCKET']);
        if ($this->previous['env'] !== null) {
            $_ENV['DB_SOCKET'] = $this->previous['env'];
        }
        if ($this->previous['server'] !== null) {
            $_SERVER['DB_SOCKET'] = $this->previous['server'];
        }
        putenv($this->previous['process'] === false ? 'DB_SOCKET' : 'DB_SOCKET=' . $this->previous['process']);
    }

    /**
     * @return array<string, mixed>
     */
    private function dbSettings(): array
    {
        $builder = new ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);

        return $builder->build()->get('settings')['db'];
    }

    public function testEloquentUsesTheSocketWhenConfigured(): void
    {
        $_ENV['DB_SOCKET'] = self::SOCKET;

        $this->assertSame(self::SOCKET, $this->dbSettings()['unix_socket']);
    }

    public function testEloquentStaysOnTcpWithoutSocket(): void
    {
        $_ENV['DB_SOCKET'] = '';

        $this->assertSame('', $this->dbSettings()['unix_socket']);
    }

    public function testPhinxUsesTheSocketWhenConfigured(): void
    {
        putenv('DB_SOCKET=' . self::SOCKET);

        $config = require dirname(__DIR__, 2) . '/phinx.php';

        $this->assertSame(self::SOCKET, $config['environments']['development']['unix_socket']);
    }

    public function testBackupRunnerUsesTheSocketWhenConfigured(): void
    {
        $_ENV['DB_SOCKET'] = self::SOCKET;

        $builder = new ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);
        (require dirname(__DIR__, 2) . '/src/Dependencies.php')($builder);
        $runner = $builder->build()->get(DumpRunnerInterface::class);

        $this->assertInstanceOf(MysqldumpRunner::class, $runner);
        $this->assertContains('--socket=' . self::SOCKET, $runner->clientConnectionArguments());
    }
}
