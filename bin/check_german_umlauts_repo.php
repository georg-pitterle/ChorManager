<?php

declare(strict_types=1);

use App\Util\CliBootstrap;

require __DIR__ . '/bootstrap_cli.php';

/**
 * Prüft den gesamten Bestand auf transliterierte Umlaute (instructions/naming.md).
 *
 * Der Hook `.claude/hooks/check-german-umlauts.sh` prüft nur, was gerade geschrieben
 * wird. Alles, was vor ihm da war oder an ihm vorbei kam, hat er nie gesehen - beim
 * Review-Lauf 118 standen so 283 Treffer in 116 Dateien im Bestand. Dieses Skript
 * schließt die Lücke und läuft wie `check_lf_repo.php` in `composer test` mit.
 *
 * Die Wortstämme kommen aus derselben Datei wie beim Hook, damit nicht zwei Listen
 * auseinanderlaufen. Sie wird von Hand gepflegt und verträgt keinen Kommentar - jede
 * nichtleere Zeile ist ein Suchbegriff.
 *
 * Gesucht wird wörtlich (`preg_quote`), ohne Rücksicht auf Wortgrenzen und ohne
 * Rücksicht auf Groß- und Kleinschreibung. Der Hook sucht mit `grep -niF` nach
 * derselben Datei - ebenfalls wörtlich. Dass beide Seiten dieselbe Lesart haben, ist
 * Absicht: Stünde dort ein regulärer Ausdruck und hier ein Suchbegriff, ließe ein
 * Sonderzeichen in der Liste die beiden Netze still auseinanderlaufen.
 *
 * Was deshalb nicht in die Liste gehört, steht hier - ein Stamm muss auch gegen
 * englische Bezeichner und gegen richtig geschriebenes Deutsch halten:
 *
 *  - "stoer" (Lauf 119): trifft jedes `...EscalatesToError` mitten im Namen.
 *  - "reiss" (Lauf 120): trifft `...FailureIsStill...` und `...ThereIsSomething...`,
 *    also jede Methode, deren Name "...e is s..." enthält.
 *  - "aussen" (Lauf 120): "Aussendung" und "aussenden" sind richtig geschrieben, und
 *    im Newsletter-Teil stehen sie zu Recht. Dafür führt die Liste die beiden
 *    Wendungen, die wirklich vorkommen: "aussen vor" und "von aussen". naming:ascii - zitierte Stämme.
 *
 * Lieber ein Stamm weniger als ein Netz, das man abschaltet, weil es falschen Alarm
 * schlägt. Eine Zeile mit dem Marker `naming:ascii` bleibt außen vor - für Werte, die
 * technisch ASCII bleiben müssen (E-Mail-Adressen, Passwörter, Vergleiche gegen
 * transliterierten Text).
 *
 * Geprüft wird jede versionierte Datei, die `git ls-files` nennt; Binäres fällt am
 * Null-Byte heraus - dieselbe Bauart wie `check_lf_repo.php`. Eine Liste erlaubter
 * Dateiendungen stand hier bis Review-Lauf 119 davor und ließ jede Datei ohne Endung
 * ungeprüft: `.ddev/commands/web/ensure-playwright` und `.githooks/pre-commit` sind
 * Shell-Skripte mit deutschen Kommentaren, und im ersten standen Wortstämme aus der
 * Liste, während die Prüfung "sauber" meldete. Was Text ist, entscheidet deshalb der
 * Inhalt und nicht der Name.
 *
 * Nur Versioniertes heißt: Eine neue Datei fällt dem Netz erst auf, wenn sie
 * eingecheckt ist; beim ersten Lauf nach dieser Regel ging genau so eine frische
 * Migration durch. Vor dem Schreiben deckt der Hook sie ab, nach dem Einchecken dieses
 * Skript - dazwischen liegt die Lücke.
 */

$logger = CliBootstrap::logger();

$root = dirname(__DIR__);
$patternFile = $root . '/.claude/hooks/check-german-umlauts.patterns';

$exemptPaths = [
    // Diese Datei besteht aus den gesuchten Wortstämmen; sie zu prüfen hieße, sie bei
    // sich selbst zu ertappen. Dieses Skript steht bewusst nicht daneben: Es liest die
    // Stämme aus der Datei, trägt also keine eigenen - und hält sich an dieselbe Regel
    // wie alles andere.
    '.claude/hooks/check-german-umlauts.patterns',
    // Plan und Spezifikation der Joomla-Übernahme zitieren ein Einfuhr-Skript, dessen
    // Kennungen und Statuswerte damals in ASCII geschrieben wurden (`PRUEFEN`, naming:ascii
    // `uebernehmen`, `$zaehler`). Sie stehen dort in PHP-Blöcken; sie umzuschreiben naming:ascii
    // hieße, den Code falsch zu zitieren, und ein Marker je Zeile zerschnitte die
    // Beispiele. Neue Dateien unter docs/ werden weiterhin geprüft.
    'docs/superpowers/plans/2026-07-26-joomla-migration.md',
    'docs/superpowers/specs/2026-07-26-joomla-migration-design.md',
];

if (!is_readable($patternFile)) {
    $logger->error('Pattern file for the umlaut rule is missing.', [
        'event' => 'umlaut_repo_check.patterns_missing',
        'path' => '.claude/hooks/check-german-umlauts.patterns',
    ]);
    exit(2);
}

$stems = array_values(array_filter(array_map(
    static fn (string $line): string => trim($line),
    (array) file($patternFile)
), static fn (string $line): bool => $line !== ''));

if ($stems === []) {
    $logger->error('Pattern file for the umlaut rule is empty.', [
        'event' => 'umlaut_repo_check.patterns_empty',
        'path' => '.claude/hooks/check-german-umlauts.patterns',
    ]);
    exit(2);
}

$needle = '/(' . implode('|', array_map(
    static fn (string $stem): string => preg_quote($stem, '/'),
    $stems
)) . ')/i';

$output = [];
$exitCode = 0;
exec('git -C ' . escapeshellarg($root) . ' ls-files', $output, $exitCode);

if ($exitCode !== 0) {
    $logger->error('Could not list tracked files via git.', [
        'event' => 'umlaut_repo_check.git_list_failed',
        'root' => str_replace('\\', '/', $root),
        'exit_code' => $exitCode,
    ]);
    exit(2);
}

$violations = [];
$violationCount = 0;

foreach ($output as $relativePath) {
    $normalizedPath = str_replace('\\', '/', trim((string) $relativePath));
    if ($normalizedPath === '' || in_array($normalizedPath, $exemptPaths, true)) {
        continue;
    }

    $absolutePath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalizedPath);
    if (!is_file($absolutePath)) {
        continue;
    }

    $content = file_get_contents($absolutePath);
    if ($content === false || str_contains($content, "\0")) {
        continue;
    }

    foreach (explode("\n", $content) as $index => $line) {
        if (str_contains($line, 'naming:ascii')) {
            continue;
        }

        if (preg_match($needle, $line, $matches) !== 1) {
            continue;
        }

        $violationCount++;
        if (count($violations) < 50) {
            $violations[] = $normalizedPath . ':' . ($index + 1) . ' (' . strtolower($matches[1]) . ')';
        }
    }
}

if ($violationCount > 0) {
    $logger->error(
        'Transliterated umlauts found in tracked files; German text uses ä ö ü ß.',
        [
            'event' => 'umlaut_repo_check.transliteration_detected',
            'count' => $violationCount,
            'first_findings' => $violations,
            'hint' => 'Muss ein Wert technisch ASCII bleiben, trägt dieselbe Zeile '
                . 'den Marker naming:ascii.', // naming:ascii
        ]
    );
    exit(1);
}

$logger->info('German text uses real umlauts in all tracked files.', [
    'event' => 'umlaut_repo_check.completed',
    'stems' => count($stems),
]);
exit(0);
