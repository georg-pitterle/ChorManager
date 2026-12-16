<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Models\Program;

/**
 * Was ein Programm ins Programmheft gibt.
 *
 * Nur Punkte mit Häkchen, in ihrer Reihenfolge; je Punkt Titel, bei Liedern
 * Komponist und Arrangeur, und die Ausführenden. Dauer, Uhrzeit und Notiz sind
 * Planungswissen und bleiben draußen - der Grafiker arbeitet nur mit Titeln
 * und Namen.
 */
final class ProgramBookletFormatter
{
    /**
     * @return list<array{title: string, credits: ?string, performers: ?string}>
     */
    public static function entries(Program $program): array
    {
        $entries = [];
        foreach ($program->items as $item) {
            if (!$item->show_in_booklet) {
                continue;
            }

            $performers = trim((string) $item->performers);
            $entries[] = [
                'title' => $item->displayTitle(),
                'credits' => $item->isSong() ? self::credits($item->displayComposer(), $item->displayArranger()) : null,
                'performers' => $performers === '' ? null : $performers,
            ];
        }

        return $entries;
    }

    /** Das Programmheft als schlichter Text zum Kopieren. */
    public static function text(Program $program): string
    {
        $blocks = [];
        foreach (self::entries($program) as $entry) {
            $block = $entry['credits'] === null ? $entry['title'] : $entry['title'] . ' – ' . $entry['credits'];
            if ($entry['performers'] !== null) {
                $block .= "\n  " . $entry['performers'];
            }
            $blocks[] = $block;
        }

        return $blocks === [] ? '' : implode("\n\n", $blocks) . "\n";
    }

    /** "Komponist", "arr. Arrangeur" oder beides - die Zeile unter einem Liedtitel. */
    public static function credits(?string $composer, ?string $arranger): ?string
    {
        $parts = [];
        if ($composer !== null && trim($composer) !== '') {
            $parts[] = trim($composer);
        }
        if ($arranger !== null && trim($arranger) !== '') {
            $parts[] = 'arr. ' . trim($arranger);
        }

        return $parts === [] ? null : implode(', ', $parts);
    }
}
