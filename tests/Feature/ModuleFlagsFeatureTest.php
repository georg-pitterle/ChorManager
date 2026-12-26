<?php

declare(strict_types=1);

namespace Tests\Feature;

use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Ein Modul läuft nur, wenn seine Umgebungsvariable `FEATURE_…` auf "true" steht.
 *
 * Bisher suchte je Modul ein eigener Test die Zeile in `Settings.php` als Text.
 */
final class ModuleFlagsFeatureTest extends TestCase
{
    /** Module, die ein anderes voraussetzen. */
    private const REQUIRES = [
        'budget' => ['FEATURE_FINANCE' => 'true'],
        'grants' => ['FEATURE_FINANCE' => 'true'],
        'office' => ['FEATURE_FILES' => 'true', 'OFFICE_SERVER_URL' => 'https://office.example.test'],
    ];

    /** @var array<string, array{0: ?string, 1: ?string, 2: string|false}> */
    private array $previous = [];

    protected function tearDown(): void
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
        $this->previous = [];
        parent::tearDown();
    }

    private function setEnvironment(string $key, ?string $value): void
    {
        $this->previous[$key] ??= [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($value === null ? $key : $key . '=' . $value);
        if ($value !== null) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    /**
     * @param array<string, string> $environment
     * @return array<string, bool>
     */
    private function modules(array $environment): array
    {
        foreach (array_keys($this->previous) as $key) {
            $this->setEnvironment($key, null);
        }
        foreach ($environment as $key => $value) {
            $this->setEnvironment($key, $value);
        }

        $builder = new ContainerBuilder();
        (require dirname(__DIR__, 2) . '/src/Settings.php')($builder);

        return $builder->build()->get('settings')['modules'];
    }

    public function testEveryModuleIsOffUntilItsOwnFlagIsSet(): void
    {
        $names = array_keys($this->modules([]));
        $flags = array_map(static fn (string $name): string => 'FEATURE_' . strtoupper($name), $names);
        foreach ([...$flags, 'OFFICE_SERVER_URL'] as $key) {
            $this->setEnvironment($key, null);
        }

        $this->assertSame(array_fill_keys($names, false), $this->modules([]));

        foreach ($names as $name) {
            $needed = self::REQUIRES[$name] ?? [];
            $on = $this->modules(['FEATURE_' . strtoupper($name) => 'true'] + $needed);
            $this->assertTrue($on[$name], $name);
            $this->assertFalse($this->modules($needed)[$name], $name . ' ohne eigenen Schalter');
        }
    }
}
