<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\AppSetting;
use App\Services\MailDeliveryService;
use App\Util\AfterResponse;
use App\Util\MachineRequestPaths;
use App\Util\OpportunisticRunGate;
use App\Util\OpportunisticWork;
use Closure;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Log\LoggerInterface;

class MailQueueProcessingMiddleware implements MiddlewareInterface
{
    private const MARKER_KEY = AppSetting::KEY_MAILQUEUE_LAST_OPPORTUNISTIC_RUN_AT;

    /**
     * Der Versanddienst kommt über eine Fabrik, nicht als fertige Instanz.
     *
     * Sein Bau zieht `Mailer` mit, und der legt im Konstruktor einen PHPMailer
     * an und ruft `setFrom()` - mit eingeschaltetem Ausnahmemodus. Eine
     * unbrauchbare `SMTP_FROM_EMAIL` warf damit beim Bau dieser global
     * hängenden Middleware, also noch vor jedem Controller: Nicht nur der
     * Mailversand lag flach, jede einzelne Seite endete mit 500. Ein Fehlschlag
     * im Mail-Teilsystem darf den Versand kosten, nie die ganze Anwendung.
     *
     * Dazu entsteht der PHPMailer jetzt nur noch in dem Durchlauf, der die
     * Warteschlange wirklich abarbeitet. Vorher baute ihn jede Anfrage, obwohl
     * die Wartezeit die Arbeit in den allermeisten davon gar nicht zulässt.
     *
     * Dieselbe Fabrik-Konstruktion aus demselben Grund tragen die drei anderen
     * nebenbei erledigten Arbeiten - Mail-Badge, Anmelde-Erinnerung,
     * Benachrichtigungs-Erinnerung. Diese Middleware war die letzte ohne.
     *
     * @param Closure(): MailDeliveryService $deliveryServiceFactory
     */
    public function __construct(
        private readonly Closure $deliveryServiceFactory,
        private readonly LoggerInterface $logger,
        private readonly AfterResponse $afterResponse
    ) {
    }

    /**
     * Versendet wird erst, wenn die Antwort beim Browser und die Sitzung
     * freigegeben ist. Vorher lief der Versand vor dem Controller, mitten in der
     * Anfrage: Ein Mailserver, der nicht antwortete, hielt so Seite und
     * Sitzung fest, bis alle PHP-FPM-Prozesse auf die Sitzungssperre warteten
     * und die Anwendung stand.
     */
    public function process(Request $request, RequestHandler $handler): Response
    {
        // Hinter einem Maschinen-Pfad sitzt keine Person, die auf die nächste
        // Seite wartet - siehe MachineRequestPaths. Ein einziges Auflisten des
        // Noten-Ordners fragt viele Pfade nacheinander ab, und jeder davon
        // bezahlte bisher die Wartezeit-Prüfung mit einer Abfrage. Liegen
        // bleibt nichts: Die nächste echte Seite holt die Arbeit nach, im
        // reinen Cron-Betrieb ohnehin das Kommando in `bin/`.
        if (MachineRequestPaths::matches($request->getUri()->getPath())) {
            return $handler->handle($request);
        }

        $response = $handler->handle($request);

        $this->afterResponse->defer(fn () => $this->processQueueIfDue());

        return $response;
    }

    /**
     * Die Fehlerbehandlung - eine kurze Datenbank-Störung als `warning`, alles
     * andere als `error` - liegt in `OpportunisticWork`, gemeinsam mit den
     * Erinnerungen und dem Mail-Badge. Meldungen und `event`-Schlüssel sind
     * dieselben wie vorher.
     */
    private function processQueueIfDue(): void
    {
        OpportunisticWork::run(
            $this->logger,
            'Opportunistic mail queue processing',
            'mail_queue.opportunistic',
            function (): void {
                // Anders als bei den beiden Erinnerungen ist die Wartezeit hier nicht fest,
                // sondern folgt der eingestellten Obergrenze an Läufen pro Minute. Die
                // Obergrenze und die Stapelgröße kommen deshalb aus derselben Abfrage wie
                // Betriebsart und Merker - vorher waren es drei einzelne.
                //
                // Die Obergrenze wird vor der Prüfung gebraucht, die Stapelgröße erst
                // danach; gelesen werden beide auf einmal. Die Stapelgröße umsonst zu
                // lesen, wenn die Wartezeit bremst, kostet nichts - sie liegt in
                // derselben Zeilenmenge.
                $settings = [];
                $claimed = OpportunisticRunGate::tryClaim(
                    self::MARKER_KEY,
                    static function (array $values): int {
                        $rateLimit = max(1, (int) ($values[AppSetting::KEY_MAILQUEUE_OPPORTUNISTIC_RATE_LIMIT] ?? '10'));

                        return max(1, (int) ceil(60 / $rateLimit));
                    },
                    [AppSetting::KEY_MAILQUEUE_OPPORTUNISTIC_RATE_LIMIT, AppSetting::KEY_MAILQUEUE_BATCH_SIZE],
                    $settings
                );

                if (!$claimed) {
                    return;
                }

                $batchSize = max(1, (int) ($settings[AppSetting::KEY_MAILQUEUE_BATCH_SIZE] ?? '50'));

                ($this->deliveryServiceFactory)()->processDueEntries($batchSize);
            }
        );
    }
}
