<?php

declare(strict_types=1);

namespace App\Services;

final class MysqldumpRunner implements DumpRunnerInterface
{
    /**
     * @param string $socket Pfad zum Unix-Socket von MySQL; leer heißt TCP über Host und Port.
     *                       In Produktion ist er gesetzt: caching_sha2_password verlangt über
     *                       TCP bei der vollen Anmeldung TLS, und der MariaDB-Client im
     *                       App-Image lehnt das selbstsignierte Zertifikat von MySQL ab. Über
     *                       den Socket gilt die Verbindung als sicher, ganz ohne Zertifikat.
     */
    public function __construct(
        private readonly string $host,
        private readonly string $port,
        private readonly string $database,
        private readonly string $username,
        private readonly string $password,
        private readonly string $socket = ''
    ) {
    }

    /**
     * Verbindungsangaben für mysqldump und mysql. Das Passwort steht nie darin - es geht
     * über MYSQL_PWD, damit es nicht in der Prozessliste auftaucht.
     *
     * @return list<string>
     */
    public function clientConnectionArguments(): array
    {
        $endpoint = $this->socket !== ''
            ? ['--socket=' . $this->socket]
            : ['--host=' . $this->host, '--port=' . $this->port];

        return [...$endpoint, '--user=' . $this->username];
    }

    public function pdoDsn(): string
    {
        $endpoint = $this->socket !== ''
            ? 'unix_socket=' . $this->socket
            : sprintf('host=%s;port=%s', $this->host, $this->port);

        return sprintf('mysql:%s;dbname=%s;charset=utf8mb4', $endpoint, $this->database);
    }

    public function dump(string $destinationPath, bool $gzip): void
    {
        $stderrTmpPath = tempnam(sys_get_temp_dir(), 'mysqldump_err_');
        if ($stderrTmpPath === false) {
            throw new \RuntimeException('Failed to create temporary file for mysqldump stderr capture.');
        }

        $process = proc_open(
            [
                'mysqldump',
                ...$this->clientConnectionArguments(),
                '--single-transaction',
                '--routines',
                '--triggers',
                $this->database,
            ],
            [
                1 => ['pipe', 'w'],
                2 => ['file', $stderrTmpPath, 'w'],
            ],
            $pipes,
            null,
            ['MYSQL_PWD' => $this->password]
        );

        if (!is_resource($process)) {
            unlink($stderrTmpPath);
            throw new \RuntimeException('Failed to start mysqldump process.');
        }

        $out = $gzip ? gzopen($destinationPath, 'wb9') : fopen($destinationPath, 'wb');
        if ($out === false) {
            fclose($pipes[1]);
            proc_close($process);
            unlink($stderrTmpPath);
            throw new \RuntimeException('Failed to open backup destination file: ' . $destinationPath);
        }

        // Ein abgebrochener Schreibvorgang - typischerweise ein voller Datenträger -
        // darf nicht als fertiges Backup durchgehen. Die Prüfsumme entsteht erst
        // danach und wiese die abgeschnittene Datei als unversehrt aus; beim
        // Einspielen käme nur ein Teil der Datenbank zurück, ohne dass irgendwo
        // ein Fehler stünde. Deshalb wird jeder Schreibvorgang geprüft.
        $transferError = null;
        while (!feof($pipes[1])) {
            // Unterdrückt wie beim Schreiben unten: Der Rückgabewert wird selbst geprüft.
            $chunk = @fread($pipes[1], 8192);
            // Ein Lesefehler ist kein Dateiende. Wird er wie "noch nichts da" behandelt,
            // endet der Lauf mit einem abgeschnittenen Dump - und die Prüfsumme, die
            // erst danach entsteht, weist ihn als unversehrt aus.
            if ($chunk === false) {
                $transferError = 'Failed to read the dump from mysqldump: ' . self::lastErrorMessage();
                break;
            }
            if ($chunk === '') {
                continue;
            }

            // Unterdrückt, weil der Rückgabewert selbst geprüft wird: Die
            // Begründung von PHP wandert unten in die Ausnahme, statt als lose
            // Meldung im Fehlerprotokoll zu landen.
            $written = $gzip ? @gzwrite($out, $chunk) : @fwrite($out, $chunk);
            if ($written === false || $written < strlen($chunk)) {
                $transferError = 'Failed to write the full dump to ' . $destinationPath
                    . ': ' . self::lastErrorMessage();
                break;
            }
        }

        fclose($pipes[1]);
        $gzip ? gzclose($out) : fclose($out);

        $exitCode = proc_close($process);
        $errorOutput = (string) file_get_contents($stderrTmpPath);
        unlink($stderrTmpPath);

        if ($exitCode !== 0 || $transferError !== null) {
            // Nur eine reguläre Datei wegräumen: Zeigt das Ziel auf ein Gerät,
            // gehört es nicht dieser Klasse und darf nicht gelöscht werden.
            if (is_file($destinationPath)) {
                unlink($destinationPath);
            }

            if ($transferError !== null) {
                throw new \RuntimeException($transferError);
            }

            throw new \RuntimeException('mysqldump failed with exit code ' . $exitCode . ': ' . $errorOutput);
        }
    }

    public function restore(string $sourcePath, bool $gzip): void
    {
        $stderrTmpPath = tempnam(sys_get_temp_dir(), 'mysqlrestore_err_');
        if ($stderrTmpPath === false) {
            throw new \RuntimeException('Failed to create temporary file for mysql restore stderr capture.');
        }

        $process = proc_open(
            [
                'mysql',
                ...$this->clientConnectionArguments(),
                $this->database,
            ],
            [
                0 => ['pipe', 'r'],
                2 => ['file', $stderrTmpPath, 'w'],
            ],
            $pipes,
            null,
            ['MYSQL_PWD' => $this->password]
        );

        if (!is_resource($process)) {
            unlink($stderrTmpPath);
            throw new \RuntimeException('Failed to start mysql restore process.');
        }

        $in = $gzip ? @gzopen($sourcePath, 'rb') : @fopen($sourcePath, 'rb');
        if ($in === false) {
            fclose($pipes[0]);
            proc_close($process);
            unlink($stderrTmpPath);
            throw new \RuntimeException('Failed to open backup source file: ' . $sourcePath);
        }

        // Erst jetzt, mit geöffneter Quelle: Eine fehlende Datei darf die Datenbank nicht
        // vorher leeren.
        try {
            $this->dropAllTables();
        } catch (\Throwable $exception) {
            $gzip ? gzclose($in) : fclose($in);
            fclose($pipes[0]);
            proc_close($process);
            unlink($stderrTmpPath);
            throw $exception;
        }

        // Wie beim Dump: Bleibt ein Teil der Anweisungen im Rohr stecken, spielt der
        // Lauf nur einen Ausschnitt ein. `mysql` kann dabei durchaus mit 0 enden.
        $transferError = null;
        while (!($gzip ? gzeof($in) : feof($in))) {
            // Unterdrückt, weil der Rückgabewert selbst geprüft wird; die Begründung von
            // PHP wandert in die Ausnahme statt als lose Meldung ins Fehlerprotokoll.
            $chunk = $gzip ? @gzread($in, 8192) : @fread($in, 8192);
            // Ein Lesefehler muss die Schleife beenden: Bei einem beschädigten Archiv
            // gibt gzread() dauerhaft false zurück, während gzeof() weiter false meldet.
            // Übergangen drehte sich der Lauf hier endlos - mit voller CPU-Last und
            // nachdem alle Tabellen schon gelöscht waren.
            if ($chunk === false) {
                $transferError = 'Failed to read the backup file, the restore is incomplete: '
                    . self::lastErrorMessage();
                break;
            }
            if ($chunk === '') {
                continue;
            }

            $written = @fwrite($pipes[0], $chunk);
            if ($written === false || $written < strlen($chunk)) {
                $transferError = 'Failed to stream the full backup into mysql, the restore is incomplete: '
                    . self::lastErrorMessage();
                break;
            }
        }

        $gzip ? gzclose($in) : fclose($in);
        fclose($pipes[0]);

        $exitCode = proc_close($process);
        $errorOutput = (string) file_get_contents($stderrTmpPath);
        unlink($stderrTmpPath);

        if ($transferError !== null) {
            throw new \RuntimeException($transferError);
        }

        if ($exitCode !== 0) {
            throw new \RuntimeException('mysql restore failed with exit code ' . $exitCode . ': ' . $errorOutput);
        }
    }

    /**
     * Leert die Datenbank vor dem Einspielen von Tabellen und Sichten.
     *
     * Der Dump ersetzt nur, was in ihm steht. Tabellen, die erst nach dem Backup
     * entstanden sind (neue Migrationen), blieben sonst liegen, und Phinx scheiterte
     * beim nächsten Start an "Table already exists", weil sein Protokoll im Backup
     * älter ist als das Schema.
     */
    private function dropAllTables(): void
    {
        $pdo = new \PDO(
            $this->pdoDsn(),
            $this->username,
            $this->password,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $tables = $pdo->query('SHOW FULL TABLES') ?: throw new \RuntimeException('Tabellenliste nicht lesbar.');
            $objects = $tables->fetchAll(\PDO::FETCH_NUM);
            foreach ($objects as [$name, $type]) {
                $keyword = $type === 'VIEW' ? 'VIEW' : 'TABLE';
                $pdo->exec(sprintf('DROP %s IF EXISTS `%s`', $keyword, str_replace('`', '``', (string) $name)));
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /**
     * Begründung des zuletzt unterdrückten Schreibfehlers, etwa
     * "No space left on device". Ohne sie stünde in der Ausnahme nur, dass
     * geschrieben werden sollte - nicht, woran es lag.
     */
    private static function lastErrorMessage(): string
    {
        $message = trim((string) (error_get_last()['message'] ?? ''));

        return $message === '' ? 'destination out of space or not writable' : $message;
    }
}
