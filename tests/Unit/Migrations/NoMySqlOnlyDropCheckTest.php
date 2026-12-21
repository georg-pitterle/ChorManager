<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Keine Migration wirft eine Prüfung mit `DROP CHECK` weg.
 *
 * `ALTER TABLE ... DROP CHECK` kennt nur MySQL. MariaDB antwortet darauf mit
 * `1064 Syntax error`, und zwar mitten im Lauf: Die Anweisungen davor sind dann
 * schon durch, `phinxlog` steht aber noch auf dem alten Stand - genau der
 * halbfertige Zustand, vor dem `/phinx-migration` warnt.
 *
 * Die tragfähige Form ist `DROP CONSTRAINT <name>`: MariaDB versteht sie seit
 * 10.2, MySQL seit 8.0.19, die Live-Instanz läuft auf 9.7
 * (`dist/docker-compose.prod.yml`). Die vier anderen Migrationen, die eine
 * Prüfung entfernen, schreiben es längst so (20261004090400, 20261103122000,
 * 20261207121000).
 *
 * Gefunden im rotierenden Review-Lauf 111 am `down()` von 20261216030000: Der
 * Rückbau brach dort ab, nachdem er die Kollation schon zurückgestellt hatte.
 * Das Gegenstück zu `NoMariaDbOnlyIfExistsTest` - die eine Form bricht auf
 * MySQL, diese auf MariaDB.
 */
final class NoMySqlOnlyDropCheckTest extends TestCase
{
    private const MIGRATION_DIR = __DIR__ . '/../../../db/migrations';

    private const MYSQL_ONLY_DROP_CHECK = '/\bDROP\s+CHECK\b/i';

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
    public function testMigrationDropsChecksWithDropConstraint(string $file): void
    {
        $code = $this->codeWithoutComments((string) file_get_contents($file));

        $this->assertDoesNotMatchRegularExpression(
            self::MYSQL_ONLY_DROP_CHECK,
            $code,
            basename($file) . ' nutzt DROP CHECK - unter MariaDB ein Syntaxfehler. DROP CONSTRAINT verstehen beide.'
        );
    }

    public function testThePatternCatchesOnlyTheMySqlForm(): void
    {
        foreach (
            [
                'ALTER TABLE `t` DROP CHECK `c`',
                'alter table t drop check c',
            ] as $statement
        ) {
            $this->assertMatchesRegularExpression(self::MYSQL_ONLY_DROP_CHECK, $statement, $statement);
        }

        foreach (
            [
                'ALTER TABLE `t` DROP CONSTRAINT `c`',
                'ALTER TABLE t ADD CONSTRAINT c CHECK (json_valid(`payload`))',
            ] as $statement
        ) {
            $this->assertDoesNotMatchRegularExpression(self::MYSQL_ONLY_DROP_CHECK, $statement, $statement);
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
