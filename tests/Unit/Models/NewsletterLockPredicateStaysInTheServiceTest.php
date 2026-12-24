<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Newsletter;
use PHPUnit\Framework\TestCase;

/**
 * `Newsletter::isLocked()` liest zwei Spalten und weiß nichts von der halben
 * Stunde, nach der eine Sperre verfällt (`NewsletterLockingService::LOCK_TIMEOUT_MINUTES`).
 * Wer wissen will, ob gerade wirklich jemand an einem Entwurf sitzt, fragt den
 * Dienst - das sagt dessen `hasActiveLock()` ausdrücklich, und der
 * NewsletterController hält sich daran (wacht: NewsletterFeatureTest).
 *
 * Die Vorlage `newsletters/edit.twig` hielt sich nicht daran. Sie führte einen
 * Warnhinweis "Newsletter wird bearbeitet!", dessen Bedingung
 * `newsletter.isLocked() and newsletter.locked_by != session.user_id` lautete -
 * die Regel des Dienstes noch einmal, nur ohne das Verfallsdatum. Ein Vermerk,
 * den jemand vor Stunden liegen gelassen hat, hätte dort als laufende
 * Bearbeitung dagestanden, obwohl `acquireLock()` ihn längst überschreibt.
 *
 * Zu sehen bekommen hat ihn allerdings nie jemand: `edit.twig` wird nur
 * gerendert, wenn `acquireLock()` der aufrufenden Person die Sperre bestätigt
 * hat - `locked_by` ist dort immer die eigene Kennung. Trägt sie jemand
 * anderes, antwortet der Controller mit 423 und `newsletters/locked.twig`. Der
 * Hinweis war also toter Code mit der falschen Regel darin; den lebenden Weg
 * geht `public/js/newsletters-edit.js` über `/check-lock`, und dieser Endpunkt
 * fragt `hasActiveLock()`.
 *
 * Diese Prüfung hält beides fest: Das Modell behält seine schlichte Auskunft,
 * und außerhalb des Dienstes fragt sie niemand mehr.
 */
final class NewsletterLockPredicateStaysInTheServiceTest extends TestCase
{
    public function testDasModellBehaeltSeineSchlichteAuskunft(): void
    {
        $newsletter = new Newsletter();

        self::assertFalse($newsletter->isLocked(), 'Ohne Vermerk ist nichts gesperrt.');

        $newsletter->locked_by = 7;
        self::assertFalse($newsletter->isLocked(), 'Ein halber Vermerk zählt nicht.');

        $newsletter->locked_at = '2026-03-01 10:00:00';
        self::assertTrue($newsletter->isLocked(), 'Beide Spalten gesetzt heißt: Vermerk liegt.');
    }

    public function testKeineVorlageFragtDasModellNachDerSperre(): void
    {
        $templates = glob(dirname(__DIR__, 3) . '/templates/newsletters/*.twig') ?: [];
        self::assertNotSame([], $templates, 'Es wurden keine Newsletter-Vorlagen gefunden.');

        $offenders = [];
        foreach ($templates as $template) {
            if (str_contains((string) file_get_contents($template), 'isLocked()')) {
                $offenders[] = basename($template);
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Diese Vorlagen fragen die Sperre am Modell statt am Dienst: ' . implode(', ', $offenders)
        );
    }

    public function testNurDerSperrdienstFragtDasModellNachDerSperre(): void
    {
        $sources = array_merge(
            glob(dirname(__DIR__, 3) . '/src/Controllers/*.php') ?: [],
            glob(dirname(__DIR__, 3) . '/src/Services/*.php') ?: [],
            glob(dirname(__DIR__, 3) . '/src/Queries/*.php') ?: []
        );
        self::assertNotSame([], $sources);

        $offenders = [];
        foreach ($sources as $source) {
            $name = basename($source);
            if ($name === 'NewsletterLockingService.php') {
                continue;
            }

            if (str_contains((string) file_get_contents($source), '$newsletter->isLocked()')) {
                $offenders[] = $name;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Diese Dateien fragen die Sperre am Modell statt am Dienst: ' . implode(', ', $offenders)
        );
    }
}
