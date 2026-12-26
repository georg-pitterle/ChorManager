<?php

declare(strict_types=1);

// Set up environment
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'test';
$_SERVER['HTTP_HOST'] = 'localhost';

// Load autoloader
require dirname(__DIR__) . '/vendor/autoload.php';

// Eine Massenzuweisung, die eine Spalte nennt, die nicht in `$fillable` steht, soll im
// Testlauf auffliegen statt lautlos zu verschwinden.
//
// Eloquent wirft dabei von sich aus keinen Fehler: `create()`, `update()` und `fill()`
// lassen einen unbekannten Schlüssel einfach weg. Der Aufruf sieht danach aus, als hätte
// er den Wert gesetzt, und ein Test, der genau diesen Wert als Vorbedingung braucht,
// prüft anschließend etwas anderes als seinen Namen. So konnte
// `MailDeliveryLifecycleFeatureTest::testSendEntryRefreshesUpdatedAtWhenClaimingSendingState`
// nie rot werden: Sein `updated_at` fiel weg, und weil `MailQueue` Zeitstempel selbst
// führt, stand dort danach die aktuelle Zeit statt der gewollten 45 Minuten Vergangenheit.
//
// Nur im Testlauf. Im Betrieb bleibt das nachsichtige Verhalten, damit ein zusätzliches
// Feld in einem Formular keine Seite mit einer Ausnahme beendet - dort ist das Verwerfen
// gerade der Schutz, den `$fillable` leisten soll.
Illuminate\Database\Eloquent\Model::preventSilentlyDiscardingAttributes(true);

// Zwei weitere stille Fehler sollen im Testlauf auffliegen.
//
// Ein Attribut, das die Spaltenauswahl einer Abfrage nicht mitgeladen hat, liest Eloquent
// als `null`. In einer Rechteprüfung ist das von "Recht nicht gesetzt" nicht zu
// unterscheiden - so stand RoleAssignmentPolicy zweimal in der falschen Richtung offen
// (Review-Läufe 108 und 115).
//
// Eine Beziehung, die je Zeile einer Liste nachgeladen wird, liefert das richtige Ergebnis
// und fällt deshalb in keinem Test auf - sie kostet nur eine Abfrage je Zeile.
//
// Beides nur im Testlauf, aus demselben Grund wie oben: Im Betrieb soll eine vergessene
// Spalte oder ein fehlendes `with()` keine Seite mit einer Ausnahme beenden.
Illuminate\Database\Eloquent\Model::preventAccessingMissingAttributes(true);
Illuminate\Database\Eloquent\Model::preventLazyLoading(true);

// Dieselbe Zeitzone wie im Web-Einstieg (public/index.php) und in den CLI-Skripten
// (bin/bootstrap_cli.php). Ohne das lief PHPUnit in der Zeitzone aus der php.ini (UTC),
// während Seed und Oberfläche ihre Zeitstempel in der App-Zeitzone schreiben: ein im
// Test angelegter Datensatz galt damit als älter als bereits vorhandene Daten und fiel
// aus Ergebnislisten heraus, die nach Zeit sortieren und seitenweise ausliefern.
$dotenvPath = dirname(__DIR__);
if (file_exists($dotenvPath . '/.env')) {
    Dotenv\Dotenv::createImmutable($dotenvPath)->safeLoad();

    // Die drei Quellen einer Umgebungsvariablen auf denselben Stand bringen.
    //
    // paratest reicht die Umgebung als echte Prozessumgebung an seine Worker
    // weiter. Steht in variables_order kein "E" - die Vorgabe "GPCS" hat keins -,
    // landet sie dort in $_SERVER und getenv(), aber nicht in $_ENV. Dotenv trägt
    // sie auch nicht nach: createImmutable() überschreibt nichts, was es schon
    // gesetzt sieht. Im Worker fehlte damit ausgerechnet $_ENV.
    //
    // Rund ein Dutzend Testklassen merken sich den Ausgangszustand über
    // `array_key_exists($key, $_ENV)`, setzen für ihren Test einen eigenen Wert
    // und legen im tearDown() zurück, was sie vorgefunden haben. Im Worker war
    // das "nicht vorhanden" - also entfernten sie den Wert aus allen drei
    // Quellen, auch wenn er über $_SERVER sehr wohl dastand. Jeder spätere Test
    // im selben Prozess, der ihn brauchte, fiel dann um; bei MAIL_CREDENTIAL_KEY
    // mit "is not configured correctly".
    //
    // Sequenziell blieb das unsichtbar, weil dort $_ENV gefüllt ist. Parallel
    // hing es daran, welche Datei in welchem Prozess landet - derselbe Befehl war
    // mal grün und mal rot, mit wechselnden Klassen.
    foreach (array_keys(Dotenv\Dotenv::createArrayBacked($dotenvPath)->safeLoad()) as $envKey) {
        if (array_key_exists($envKey, $_ENV)) {
            continue;
        }

        $effective = $_SERVER[$envKey] ?? null;
        if ($effective === null) {
            $fromProcess = getenv($envKey);
            $effective = $fromProcess === false ? null : $fromProcess;
        }

        if ($effective !== null) {
            $_ENV[$envKey] = $effective;
        }
    }
}

// Die Office-Anbindung der Entwicklungsumgebung bleibt im Testlauf aus.
//
// Steht in der .env `FEATURE_OFFICE=true`, fragte jeder Test, der eine Ordnerseite über
// den echten Container rendert, die Discovery des laufenden Collabora-Servers ab - über
// das Netz, mit drei Sekunden Timeout, und schrieb das Ergebnis in den Cache der
// Entwicklung (var/cache/office-discovery.json). Sichtbar war das als ein Test, der
// einmal je Stunde vier Sekunden brauchte und sonst vierzig Millisekunden; bei
// abgeschaltetem Collabora wäre es der Timeout gewesen, einmal je Minute.
//
// Tests, die Office prüfen, schalten es selbst ein und bringen ihre eigene Discovery mit.
putenv('FEATURE_OFFICE=false');
$_ENV['FEATURE_OFFICE'] = $_SERVER['FEATURE_OFFICE'] = 'false';

// Anhänge und Dateiablage schreiben auf die Platte. Ohne eigenes Verzeichnis
// landeten Dateien aus Tests in var/files der Entwicklung - und parallele
// Prozesse teilten sich eins. Je Prozess ein eigenes Verzeichnis unter /tmp.
$testFilesPath = sys_get_temp_dir() . '/chormanager-test-files-' . getmypid();
putenv('FILES_STORAGE_PATH=' . $testFilesPath);
$_ENV['FILES_STORAGE_PATH'] = $_SERVER['FILES_STORAGE_PATH'] = $testFilesPath;
// Am Ende des Prozesses wieder weg, sonst sammelt /tmp je Lauf ein Verzeichnis.
register_shutdown_function(static function () use ($testFilesPath): void {
    if (!is_dir($testFilesPath)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($testFilesPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($testFilesPath);
});
date_default_timezone_set(App\Util\Timezone::resolveAppTimezone());

// Die Datenbank des Laufs kommt nicht aus der .env, sondern wird aus ihr abgeleitet:
// "db" wird zu "db_test", bei parallelen Prozessen zu "db_test_2" und so weiter. Vorher
// lief die Suite auf demselben Bestand, den die Entwicklung im Browser benutzt - und
// zwei gleichzeitige Läufe liefen auf demselben. Sichtbar wurde das als sporadisch roter
// DatabaseLeakGuardTest: sein Zählstand am Ende passte nicht mehr zum Ausgangsstand,
// weil ein fremder Lauf dazwischen Zeilen angelegt und wieder entfernt hatte.
$allowForeignDatabase = $_ENV['ALLOW_NON_TEST_DATABASE'] ?? $_SERVER['ALLOW_NON_TEST_DATABASE'] ?? null;
$allowForeignDatabase = $allowForeignDatabase === null ? null : (string) $allowForeignDatabase;
$configuredDatabase = (string) ($_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? '');
$rawWorkerToken = $_ENV['TEST_TOKEN'] ?? $_SERVER['TEST_TOKEN'] ?? null;
$workerToken = $rawWorkerToken === null ? null : (string) $rawWorkerToken;

if (Tests\Support\TestDatabaseGuard::isOverridden($allowForeignDatabase)) {
    // Wer bewusst übersteuert, bekommt genau die Datenbank, die er angegeben hat.
    $testDatabase = $configuredDatabase;
} else {
    $testDatabase = Tests\Support\TestDatabaseName::forRun($configuredDatabase, $workerToken);

    // Der abgeleitete Name muss in der Umgebung stehen, bevor irgendetwas eine Verbindung
    // aufbaut: fünfzehn Testklassen bauen ihre eigene auf und lesen dieselben Werte.
    putenv('DB_DATABASE=' . $testDatabase);
    $_ENV['DB_DATABASE'] = $testDatabase;
    $_SERVER['DB_DATABASE'] = $testDatabase;
}

// Die Notbremse bleibt: zeigt der Wert trotzdem auf einen echten Bestand, schreibt und
// leert die Suite dort. Sie steht hier und nicht in Tests\Unit\Bootstrap, weil die
// selbstverbindenden Testklassen an einer Prüfung dort vorbeilaufen.
Tests\Support\TestDatabaseGuard::assertTestDatabase($testDatabase, $allowForeignDatabase);

// Die abgeleitete Datenbank gibt es beim ersten Lauf noch nicht, und nach einer neuen
// Migration ist sie veraltet. Beides holt das Vorbereitungsskript nach; es ist
// wiederholbar und kostet auf einem aktuellen Stand rund eine Sekunde.
if ((string) ($_ENV['SKIP_TEST_DATABASE_PREPARE'] ?? $_SERVER['SKIP_TEST_DATABASE_PREPARE'] ?? '') !== '1') {
    $prepareOutput = [];
    $prepareExitCode = 1;
    exec(
        escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(__DIR__ . '/../bin/prepare_test_database.php')
            . ' ' . escapeshellarg($testDatabase)
            . ' 2>&1',
        $prepareOutput,
        $prepareExitCode
    );

    if ($prepareExitCode !== 0) {
        fwrite(STDERR, implode(PHP_EOL, $prepareOutput) . PHP_EOL);

        throw new RuntimeException(sprintf(
            'Die Testdatenbank "%s" konnte nicht vorbereitet werden.',
            $testDatabase
        ));
    }
}

// Ein zweiter Lauf auf derselben Datenbank soll abbrechen statt danebenzuschreiben.
Tests\Support\TestRunLock::holdForProcess(
    new PDO(
        sprintf(
            'mysql:host=%s;port=%s;charset=utf8mb4',
            (string) ($_ENV['DB_HOST'] ?? $_SERVER['DB_HOST'] ?? 'db'),
            (string) ($_ENV['DB_PORT'] ?? $_SERVER['DB_PORT'] ?? '3306')
        ),
        (string) ($_ENV['DB_USERNAME'] ?? $_SERVER['DB_USERNAME'] ?? 'db'),
        (string) ($_ENV['DB_PASSWORD'] ?? $_SERVER['DB_PASSWORD'] ?? 'db'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    ),
    $testDatabase
);

// Load shared test helpers that are not autoloaded via Composer.
require_once __DIR__ . '/Feature/TestHttpHelpers.php';
require_once __DIR__ . '/Feature/TwigViewStubs.php';

// Zählstand vor dem ersten Test. tests/Guard/DatabaseLeakGuardTest vergleicht damit am
// Ende des Laufs und meldet jeden Test, der Zeilen zurücklässt. Fehlt die Datenbank,
// bleibt der Ausgangsstand leer und der Wächter überspringt sich selbst - ein
// Verbindungsfehler soll nicht schon hier den ganzen Lauf abbrechen.
try {
    Tests\Unit\Bootstrap::setupTestDatabase();
    Tests\Support\DatabaseRowCountSnapshot::captureBaseline();
} catch (Throwable $baselineError) {
    // Grund festhalten statt verschlucken: fehlt die Datenbank, ist das Überspringen
    // richtig - scheitert dagegen die Abfrage auf information_schema an fehlenden
    // Rechten, soll das im Skip-Text stehen und nicht unbemerkt bleiben.
    Tests\Support\DatabaseRowCountSnapshot::recordBaselineFailure($baselineError);
}

// Im parallelen Lauf verteilt paratest die Testklassen auf mehrere Prozesse. Die
// Reihenfolge der Test-Suites aus phpunit.xml gilt dann nur noch innerhalb eines
// Prozesses: tests/Guard/DatabaseLeakGuardTest landet in irgendeinem Worker und prüft
// dort auch nur dessen Datenbank zu dessen Zeitpunkt. Damit trotzdem jede
// hinterlassene Zeile auffällt, sieht jeder Worker am Ende seines Prozesses selbst nach.
if ($workerToken !== null) {
    register_shutdown_function(static function () use ($testDatabase): void {
        if (Tests\Support\DatabaseRowCountSnapshot::baseline() === null) {
            return;
        }

        try {
            $differences = Tests\Support\DatabaseRowCountSnapshot::differencesSinceBaseline();
        } catch (Throwable $comparisonError) {
            // Am Prozessende kann die Verbindung schon zu sein. Das ist kein Befund,
            // sondern eine fehlende Auskunft - und darf den Lauf nicht rot färben.
            fwrite(STDERR, sprintf(
                '%sZählstand von "%s" nicht vergleichbar: %s%s',
                PHP_EOL,
                $testDatabase,
                $comparisonError->getMessage(),
                PHP_EOL
            ));

            return;
        }

        if ($differences === []) {
            return;
        }

        fwrite(STDERR, sprintf(
            '%s%s: %s%s',
            PHP_EOL,
            $testDatabase,
            Tests\Support\DatabaseRowCountSnapshot::describeDifferences($differences),
            PHP_EOL
        ));

        // Ein exit() in der Abschlussfunktion überschreibt den Rückgabewert, den PHPUnit
        // gesetzt hat - sonst meldete der Worker den Lauf als erfolgreich.
        exit(1);
    });
}
