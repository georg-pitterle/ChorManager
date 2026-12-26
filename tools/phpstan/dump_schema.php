<?php

/**
 * Schreibt das Datenbankschema für PHPStan nach var/phpstan/schema/schema.sql.
 *
 * Larastan liest daraus Spalten und Typen der Modelle. Der Abzug kommt aus der
 * Testdatenbank, die hier vorher auf den Stand der Migrationen gebracht wird - nicht
 * aus einer eingecheckten Datei, die nach der nächsten Migration veraltet wäre.
 *
 * Ändert sich das Schema, fällt der Ergebnis-Cache von PHPStan weg: Er kennt den
 * Abzug nicht und lieferte sonst die Befunde zum alten Schema.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__, 2);

// Legt die Testdatenbank an, migriert sie und setzt DB_DATABASE auf ihren Namen.
// Das Skript lässt außerdem $connection offen, die Verbindung ohne gewählte Datenbank.
require $projectRoot . '/bin/prepare_test_database.php';

/** @var PDO $connection */
/** @var string $database */
$connection->exec(sprintf('USE `%s`', $database));

$statements = [];
$tables = $connection->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $definition = $connection->query(sprintf('SHOW CREATE TABLE `%s`', $table))->fetch(PDO::FETCH_NUM);
    // Der Zählerstand gehört zum Inhalt, nicht zum Schema, und wechselt mit jedem Testlauf.
    $statements[] = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $definition[1]) . ';';
}

if ($statements === []) {
    fwrite(STDERR, sprintf('Die Datenbank "%s" hat keine Tabellen.%s', $database, PHP_EOL));

    exit(1);
}

$schema = implode("\n\n", $statements) . "\n";
$schemaPath = $projectRoot . '/var/phpstan/schema/schema.sql';
if (is_file($schemaPath) && file_get_contents($schemaPath) === $schema) {
    exit(0);
}

if (!is_dir(dirname($schemaPath)) && !mkdir(dirname($schemaPath), 0755, true)) {
    fwrite(STDERR, 'Verzeichnis lässt sich nicht anlegen: ' . dirname($schemaPath) . PHP_EOL);

    exit(1);
}

$cachePath = $projectRoot . '/var/phpstan/cache';
if (is_dir($cachePath)) {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($cachePath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
}

// Zuletzt: Bricht das Leeren oben ab, gilt der alte Abzug weiter und der nächste
// Lauf räumt erneut.
if (file_put_contents($schemaPath, $schema) === false) {
    fwrite(STDERR, 'Schema lässt sich nicht schreiben: ' . $schemaPath . PHP_EOL);

    exit(1);
}

fwrite(STDOUT, sprintf('Schema mit %d Tabellen geschrieben.%s', count($tables), PHP_EOL));
