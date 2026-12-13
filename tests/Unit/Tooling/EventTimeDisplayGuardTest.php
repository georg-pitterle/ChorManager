<?php

declare(strict_types=1);

namespace Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Termin-Uhrzeiten gibt jedes Template über `event.time_label` bzw. `event.when_label` aus.
 *
 * Ein Template, das `starts_at|date("H:i")` selbst zusammensetzt, zeigt bei
 * einem ganztägigen Termin "00:00–23:59" und bei einem mehrtägigen das
 * falsche Ende. Ausgenommen sind das Bearbeiten-Formular, das die Zeit als
 * Feldwert braucht, und Sortierattribute.
 */
final class EventTimeDisplayGuardTest extends TestCase
{
    private const ALLOWED_FILES = ['events/edit.twig'];

    public function testNoTemplateFormatsEventTimesItself(): void
    {
        $root = dirname(__DIR__, 3) . '/templates';
        $offenders = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'twig') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (in_array($relative, self::ALLOWED_FILES, true)) {
                continue;
            }

            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (str_contains($line, 'data-sort-')) {
                    continue;
                }
                if (preg_match('/(starts_at|ends_at)\|date\("[^"]*H:i/', $line) === 1) {
                    $offenders[] = $relative . ':' . ($number + 1) . ': ' . trim($line);
                }
            }
        }

        $this->assertSame([], $offenders, "Termin-Uhrzeiten bitte über event.time_label/event.when_label ausgeben:\n"
            . implode("\n", $offenders));
    }
}
