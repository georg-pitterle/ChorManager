<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Keine Migration verwendet `IF [NOT] EXISTS` an Spalten, Indizes oder Prüfungen.
 *
 * MariaDB kennt `DROP CONSTRAINT IF EXISTS`, `ADD COLUMN IF NOT EXISTS` und
 * Verwandte, MySQL nicht - dort ist das ein Syntaxfehler. ddev und die
 * Live-Instanz laufen auf MySQL (`.ddev/config.yaml`,
 * `dist/docker-compose.prod.yml`). Eine solche Migration hält `phinx migrate`
 * an, und damit die nächste Auslieferung.
 *
 * Gefunden an 20261216030000_align_push_queue_payload_collation: Sie lief auf
 * keiner Datenbank mehr durch, weil nach ihrem Einchecken bis zum Programmplaner
 * niemand frisch migriert hatte. `CREATE TABLE IF NOT EXISTS` und
 * `DROP TABLE IF EXISTS` versteht MySQL und bleiben erlaubt. Ob eine Prüfung
 * existiert, fragt eine Migration über `information_schema` ab.
 */
final class NoMariaDbOnlyIfExistsTest extends TestCase
{
    private const MIGRATION_DIR = __DIR__ . '/../../../db/migrations';

    private const MARIADB_ONLY = '/\b(?:COLUMN|INDEX|KEY|CONSTRAINT|CHECK|PARTITION)\s+IF\s+(?:NOT\s+)?EXISTS\b/i';

    /**
     * @return array<string, array{0: string}>
     */
    public static function migrationFileProvider(): array
    {
        $files = glob(self::MIGRATION_DIR . '/*.php');
        self::assertNotFalse($files, 'Das Migrationsverzeichnis ist nicht lesbar.');
        self::assertNotEmpty($files, 'Es wurde keine Migration gefunden.');

        $cases = [];
        foreach ($files as $file) {
            $cases[basename($file)] = [$file];
        }

        return $cases;
    }

    #[DataProvider('migrationFileProvider')]
    public function testMigrationUsesNoMariaDbOnlyIfExists(string $file): void
    {
        $code = $this->codeWithoutComments((string) file_get_contents($file));

        $this->assertDoesNotMatchRegularExpression(
            self::MARIADB_ONLY,
            $code,
            basename($file) . ' nutzt IF [NOT] EXISTS an Spalte, Index oder Prüfung - unter MySQL ein Syntaxfehler.'
        );
    }

    public function testThePatternCatchesTheMariaDbForms(): void
    {
        foreach (
            [
                'ALTER TABLE `t` DROP CONSTRAINT IF EXISTS `c`',
                'ALTER TABLE t DROP CHECK IF EXISTS c',
                'ALTER TABLE t ADD COLUMN IF NOT EXISTS x INT',
                'ALTER TABLE t DROP INDEX IF EXISTS i',
            ] as $statement
        ) {
            $this->assertMatchesRegularExpression(self::MARIADB_ONLY, $statement, $statement);
        }

        foreach (['CREATE TABLE IF NOT EXISTS t (id INT)', 'DROP TABLE IF EXISTS t'] as $statement) {
            $this->assertDoesNotMatchRegularExpression(self::MARIADB_ONLY, $statement, $statement);
        }
    }

    private function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
