<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Newsletter;
use PHPUnit\Framework\TestCase;

/**
 * `Newsletter::hasLockMarker()` liest zwei Spalten und weiß nichts von der halben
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
 * Der Name war die eigentliche Ursache: `isLocked()` versprach eine Antwort,
 * die die Methode gar nicht geben kann, und lud die nächste Aufrufstelle zum
 * selben Fehlgriff ein. Seit der Antwort auf Lauf 114 heißt sie
 * `hasLockMarker()` - "trägt einen Sperrvermerk" ist genau das, was sie prüft.
 *
 * Diese Prüfung hält beides fest: Das Modell behält seine schlichte Auskunft,
 * und außerhalb des Dienstes fragt sie niemand mehr. Der alte Name bleibt
 * mitbewacht, damit eine zurückkopierte Vorlage oder ein wiederbelebter
 * Controller nicht unbemerkt an ihm hängt.
 */
final class NewsletterLockPredicateStaysInTheServiceTest extends TestCase
{
    /**
     * Der heutige Name und der, unter dem die Methode den Fehlgriff auslöste.
     * Beide werden gesucht - der alte, weil eine zurückkopierte Stelle sonst
     * nur an einem Fatal Error auffiele statt an dieser Prüfung.
     *
     * @var list<string>
     */
    private const MODEL_LOCK_CALLS = ['hasLockMarker()', 'isLocked()'];

    public function testDasModellBehaeltSeineSchlichteAuskunft(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        $newsletter = new Newsletter();

        self::assertFalse($newsletter->hasLockMarker(), 'Ohne Vermerk ist nichts gesperrt.');

        $newsletter->locked_by = 7;
        self::assertFalse($newsletter->hasLockMarker(), 'Ein halber Vermerk zählt nicht.');

        $newsletter->locked_at = '2026-03-01 10:00:00';
        self::assertTrue($newsletter->hasLockMarker(), 'Beide Spalten gesetzt heißt: Vermerk liegt.');
    }

    public function testKeineVorlageFragtDasModellNachDerSperre(): void
    {
        $templates = glob(dirname(__DIR__, 3) . '/templates/newsletters/*.twig') ?: [];
        self::assertNotSame([], $templates, 'Es wurden keine Newsletter-Vorlagen gefunden.');

        $offenders = [];
        foreach ($templates as $template) {
            $source = (string) file_get_contents($template);
            foreach (self::MODEL_LOCK_CALLS as $call) {
                if (str_contains($source, $call)) {
                    $offenders[] = basename($template);
                    break;
                }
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

            $content = (string) file_get_contents($source);
            foreach (self::MODEL_LOCK_CALLS as $call) {
                if (str_contains($content, '$newsletter->' . $call)) {
                    $offenders[] = $name;
                    break;
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Diese Dateien fragen die Sperre am Modell statt am Dienst: ' . implode(', ', $offenders)
        );
    }
}
