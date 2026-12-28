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
 * schliesst die Lücke und läuft wie `check_lf_repo.php` in `composer test` mit.
 *
 * Die Wortstämme kommen aus derselben Datei wie beim Hook, damit nicht zwei Listen
 * auseinanderlaufen. Eine Zeile mit dem Marker `naming:ascii` bleibt aussen vor -
 * für Werte, die technisch ASCII bleiben müssen (E-Mail-Adressen, Passwörter,
 * Vergleiche gegen transliterierten Text).
 */

$logger = CliBootstrap::logger();

$root = dirname(__DIR__);
$patternFile = $root . '/.claude/hooks/check-german-umlauts.patterns';

// Die Musterdatei selbst besteht aus den gesuchten Wortstämmen; sie zu prüfen hiesse,
// sie bei sich selbst zu ertappen. Dasselbe gilt für dieses Skript und für die Liste
// der erlaubten Ausnahmen weiter unten.
$exemptPaths = [
    '.claude/hooks/check-german-umlauts.patterns',
    'bin/check_german_umlauts_repo.php',
    // Plan und Spezifikation der Joomla-Übernahme zitieren ein Einfuhr-Skript, dessen
    // Kennungen und Statuswerte damals in ASCII geschrieben wurden (`PRUEFEN`,
    // `uebernehmen`, `$zaehler`). Sie stehen dort in PHP-Blöcken; sie umzuschreiben
    // hiesse, den Code falsch zu zitieren, und ein Marker je Zeile zerschnitte die
    // Beispiele. Neue Dateien unter docs/ werden weiterhin geprüft.
    'docs/superpowers/plans/2026-07-26-joomla-migration.md',
    'docs/superpowers/specs/2026-07-26-joomla-migration-design.md',
];

$allowedExtensions = [
    'php', 'js', 'mjs', 'cjs', 'twig', 'css', 'md', 'json', 'yml', 'yaml',
    'sh', 'sql', 'txt', 'html', 'xml', 'neon', 'dist', 'bat', 'cmd', 'ps1',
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

    $extension = strtolower((string) pathinfo($normalizedPath, PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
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
            'hint' => 'Muss ein Wert technisch ASCII bleiben, traegt dieselbe Zeile '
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
