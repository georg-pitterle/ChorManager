<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\UserMailAccount;
use App\Services\MailBadgeService;
use App\Services\UserMailAccountProvider;
use App\Util\AfterResponse;
use App\Util\MailBadgeRefresh;
use App\Util\OpportunisticWork;
use App\Util\SessionConfig;
use Carbon\Carbon;
use Closure;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Log\LoggerInterface;

/**
 * Der Zähler der Postfach-Glocke, nebenbei im Anfrageweg abgeglichen.
 *
 * Die Betriebsart `mailqueue_trigger_mode` wird hier bewusst **nicht** gefragt.
 * Die drei anderen nebenbei erledigten Arbeiten - Mailwarteschlange,
 * Anmelde-Erinnerung, Benachrichtigungs-Erinnerung - tun das über
 * `OpportunisticRunGate::tryClaim()` und stellen sich bei reinem Cron-Betrieb
 * ein. Sie können das, weil für jede von ihnen ein Kommando in `bin/` steht, das
 * die Arbeit dann übernimmt (`mail-queue-worker.sh`,
 * `notification-reminder-worker.sh`, `registration-reminder-worker.sh`). Für
 * diesen Abgleich gibt es keines: Mit der Abfrage blieben die Zähler an der
 * Glocke im Cron-Betrieb dauerhaft auf ihrem letzten Stand stehen, und von außen
 * sähe man nur eine Glocke, die nichts mehr meldet.
 *
 * Teuer ist die Ausnahme nicht mehr: Der IMAP-Abgleich läuft seit dem Umbau erst
 * hinter der Antwort (siehe `process()`), die Person wartet also nicht auf ihn.
 * Ein unerreichbares Postfach fängt die gewachsene Wartezeit ab
 * (LONG_BACK_OFF_SECONDS), und von mehreren gleichzeitigen Anfragen arbeitet nur
 * eine (siehe `claim()`).
 *
 * So entschieden in der Nacharbeit zu Review-Lauf 96.
 * MailBadgeRefreshMiddlewareTest::testTheBadgeRefreshRunsEvenInPureCronMode hält
 * die Absicht fest - ohne ihn sähe die fehlende Abfrage wie ein Versehen aus und
 * würde beim nächsten Durchgang "zur Vereinheitlichung" nachgezogen.
 */
class MailBadgeRefreshMiddleware implements MiddlewareInterface
{
    private const STALENESS_MINUTES = 5;

    private readonly UserMailAccountProvider $accounts;

    /**
     * Untergrenze für erzwungene Abgleiche.
     *
     * Ein erzwungener Abgleich überspringt die reguläre Wartezeit, aber nicht jede
     * Bremse: Die Fokus-Abfrage des Frontends feuert bei jedem Wechsel zurück in den
     * Tab, und ohne Untergrenze entstünde beim schnellen Hin- und Herschalten für
     * jeden einzelnen Wechsel eine eigene IMAP-Verbindung. Deutlich kürzer als die
     * reguläre Wartezeit, weil hier ein konkreter Anlass vorliegt - jemand hat gerade
     * sein Postfach angesehen.
     */
    private const FORCED_STALENESS_SECONDS = 15;

    /**
     * Die gewachsene Wartezeit nach aufeinanderfolgenden erfolglosen Abgleichen.
     *
     * Der Anlass: Ein Postfach mit falschem Passwort oder totem Server lieferte
     * dauerhaft nichts, und weil `refreshWithBackOff()` den Zeitstempel trotzdem
     * setzt, kam der nächste Versuch verlässlich in fünf Minuten - für immer.
     * Jeder davon belegt bis zur Verbindungszeitüberschreitung einen der fünf
     * PHP-FPM-Prozesse, und zwar solange das Mitglied in der Anwendung unterwegs
     * ist.
     *
     * Die Stufen sind so gewählt, dass eine einzelne Störung beim Anbieter
     * unsichtbar bleibt: Ein erster Fehlschlag ändert nichts, erst der zweite
     * zieht auf eine halbe Stunde, der fünfte auf zwei Stunden. Ein kaputtes
     * Postfach ist damit nach gut einer Stunde auf der langen Wartezeit, ein
     * kurzer Ausfall kostet höchstens einen übersprungenen Abgleich.
     *
     * So entschieden in der Nacharbeit zu Review-Lauf 75.
     */
    private const LONG_BACK_OFF_AFTER_FAILURES = 5;
    private const LONG_BACK_OFF_SECONDS = 2 * 3600;
    private const SHORT_BACK_OFF_AFTER_FAILURES = 2;
    private const SHORT_BACK_OFF_SECONDS = 30 * 60;

    /**
     * Name und Ereignis-Stamm der nebenbei erledigten Arbeit (OpportunisticWork).
     * Der `event`-Schlüssel ist laut instructions/logging.md der stabile
     * Bezeichner einer Logzeile und bleibt deshalb der, der hier immer stand.
     */
    private const WORK_LABEL = 'Mail badge opportunistic refresh';
    private const EVENT_PREFIX = 'mail_badge.middleware';

    /**
     * The badge service is resolved through a factory (rather than injected
     * directly) so that constructing it - which loads MAIL_CREDENTIAL_KEY and
     * fails closed on a missing/invalid key - happens lazily inside the guarded
     * refresh path. A mail-subsystem misconfiguration must degrade the badge
     * only, never 500 every page on this global middleware.
     *
     * Die Postfach-Zeile kommt vom gemeinsamen Anbieter: Der MailBadgeViewService
     * braucht dieselbe Zeile beim Rendern, und beide lasen sie getrennt - zwei
     * identische Abfragen je angemeldetem Seitenaufruf (Review-Lauf 110). Ohne
     * Argument - in den Tests, die die Middleware selbst bauen - liest diese
     * Instanz für sich allein; geteilt wird sie aus dem Container, dieselbe
     * Lösung wie beim AppSettingsProvider in der AuthMiddleware.
     *
     * Geteilt wird dabei das Modell, nicht eine Kopie davon. Genau daran hängt
     * der Badge-Endpunkt: Er gleicht vor dem Handler ab, und
     * `MailBadgeService::refresh()` schreibt den neuen Zählerstand auf eben diese
     * Instanz - die Anzeige sieht ihn deshalb ohne jedes Verwerfen.
     *
     * @param Closure(): MailBadgeService $badgeServiceFactory
     */
    public function __construct(
        private readonly Closure $badgeServiceFactory,
        private readonly LoggerInterface $logger,
        private readonly AfterResponse $afterResponse,
        ?UserMailAccountProvider $accounts = null
    ) {
        $this->accounts = $accounts ?? new UserMailAccountProvider();
    }

    /**
     * Zwei Teile, und die Trennung ist der ganze Punkt.
     *
     * Was die Sitzung liest und schreibt - die Benutzerkennung, der
     * Einmalvermerk aus dem Webmail -, läuft vor der Antwort. Danach gibt
     * `AfterResponse` die Sitzung frei und schließt sie; ein
     * `unset($_SESSION[...])` von dort erreicht die Platte nicht mehr. Dazu
     * gehört die Abfrage des Kontos: Sie ist eine Zeile aus der eigenen
     * Datenbank und lief auch vorher hier.
     *
     * Der IMAP-Abgleich läuft erst, wenn die Antwort beim Browser ist. Vorher
     * stand er vor dem Controller, und alle fünf Minuten wartete genau die
     * Person, deren Aufruf ihn auslöste, zusätzlich auf DNS, TLS, LOGIN und
     * STATUS - bei einem nicht erreichbaren Server bis zur
     * Verbindungszeitüberschreitung von fünf Sekunden. Für die Seite, die
     * gerade gebaut wird, braucht den Zählerstand niemand: Die
     * Navigationsleiste zeigt ihn aus den zwischengespeicherten Spalten, und
     * die Oberfläche fragt ihn beim Zurückwechseln in den Tab selbst nach.
     * Dieselbe Entscheidung wie bei Mailwarteschlange und Erinnerungen.
     *
     * Die eine Ausnahme ist der Badge-Endpunkt selbst: Seine Antwort trägt den
     * Zählerstand, also muss der Abgleich davor stehen - und deshalb auch ohne
     * Laufsperre, siehe `claim()`.
     */
    public function process(Request $request, RequestHandler $handler): Response
    {
        $account = $this->dueAccount($request);

        if ($account !== null && $this->isBadgeEndpoint($request)) {
            $this->refresh($account);

            return $handler->handle($request);
        }

        $response = $handler->handle($request);

        if ($account !== null) {
            $this->afterResponse->defer(fn () => $this->refreshIfClaimed($account));
        }

        return $response;
    }

    /**
     * Das Konto, das jetzt abzugleichen ist - oder null.
     *
     * @return UserMailAccount|null
     */
    private function dueAccount(Request $request): ?UserMailAccount
    {
        $due = null;

        OpportunisticWork::run($this->logger, self::WORK_LABEL, self::EVENT_PREFIX, function () use (
            $request,
            &$due
        ): void {
            SessionConfig::ensureStartedForKnownSession();

            $forced = $this->isForced($request);

            if (!isset($_SESSION['user_id'])) {
                $this->clearForceSignal();
                return;
            }

            $account = $this->accounts->forCurrentUser();
            if ($account === null || !$account->imap_enabled || !$account->mail_badge_enabled) {
                // Es gibt nichts abzugleichen. Der Vermerk muss trotzdem weg, sonst
                // liegt er den Rest der Sitzung nutzlos herum.
                $this->clearForceSignal();
                return;
            }

            if (!$this->isDue($account, $forced)) {
                // Der Vermerk bleibt hier bewusst stehen: Gebremst hat nur die
                // Untergrenze. Räumte man ihn schon jetzt ab, könnte ihn eine beliebige
                // Zwischenanfrage - ein Symbol, der Service Worker - wirkungslos
                // aufbrauchen, und der Zähler bliebe bis zum Ablauf der regulären
                // Wartezeit auf dem Stand von vor dem Lesen stehen.
                return;
            }

            $this->clearForceSignal();

            $due = $account;
        });

        return $due;
    }

    /**
     * Der Abgleich selbst. Die Fehlerbehandlung - eine kurze Datenbank-Störung
     * als `warning`, alles andere als `error` - liegt in `OpportunisticWork`,
     * gemeinsam mit Mailwarteschlange und Erinnerungen. Hier muss sie stehen,
     * weil dieser Teil nach der Antwort läuft: Dort gibt es keine Fehlerseite
     * mehr, und eine Ausnahme ließe die übrigen Aufgaben derselben Anfrage aus.
     */
    private function refresh(UserMailAccount $account): void
    {
        OpportunisticWork::run(
            $this->logger,
            self::WORK_LABEL,
            self::EVENT_PREFIX,
            fn () => $this->refreshWithBackOff($account)
        );
    }

    /**
     * Derselbe Abgleich, aber nur für die Anfrage, die den Merker bekommt.
     *
     * Gilt allein für den nachgelagerten Weg. Der Badge-Endpunkt geht weiter
     * über `refresh()`: Seine Antwort trägt den Zählerstand, eine Sperre würde
     * ihn genau darum bringen.
     */
    private function refreshIfClaimed(UserMailAccount $account): void
    {
        OpportunisticWork::run(
            $this->logger,
            self::WORK_LABEL,
            self::EVENT_PREFIX,
            function () use ($account): void {
                if (!self::claim($account)) {
                    return;
                }

                $this->refreshWithBackOff($account);
            }
        );
    }

    /**
     * Die Laufsperre des nachgelagerten Abgleichs: Von mehreren gleichzeitigen
     * Anfragen gewinnt genau eine.
     *
     * Hier stand keine, und das war die Lücke. Die drei anderen nebenbei
     * erledigten Arbeiten holen sich über `OpportunisticRunGate::tryClaim` einen
     * Merker, bevor sie anfangen; dieser Abgleich sah allein auf
     * `mail_last_checked_at` - einen Zeitstempel, den erst der Abgleich selbst
     * schreibt. Zwei Anfragen derselben Person, die sich überlappen (die Seite
     * und ein `fetch` daneben), waren damit beide fällig und bauten beide eine
     * IMAP-Verbindung auf. Jede belegt bis zur Verbindungszeitüberschreitung
     * einen der fünf PHP-FPM-Prozesse.
     *
     * `OpportunisticRunGate` taugt dafür nicht: Sein Merker steht in
     * `app_settings` und gilt installationsweit. Hier muss die Sperre je Postfach
     * greifen, sonst bremst das Postfach der einen Person den Abgleich aller
     * anderen aus.
     *
     * Gesperrt wird deshalb über die Zeile selbst, und zwar mit genau der
     * Bedingung, unter der sie gelesen wurde: Nur wenn `mail_last_checked_at`
     * noch unverändert dasteht, schreibt dieser Aufruf den neuen Zeitpunkt und
     * bekommt die Arbeit. Die zweite Anfrage findet den Zeitstempel dann schon
     * gedreht, ihre Bedingung trifft auf keine Zeile mehr, und sie lässt es.
     * Das ist ein einziger `UPDATE` und damit atomar - eine gelesene Prüfung mit
     * anschließendem Schreiben hätte dasselbe Wettrennen nur verkleinert.
     *
     * Der Merker ist derselbe Zeitstempel, den der Abgleich danach ohnehin setzt
     * (`MailBadgeService::refresh()` bei Erfolg, `refreshWithBackOff()` bei
     * Fehlschlag). Er wird hier also nur vorgezogen - genauso, wie
     * `OpportunisticRunGate` seinen Merker bewusst vor die Arbeit setzt: Bricht
     * der Lauf ab, wartet die nächste Anfrage die volle Wartezeit, statt es
     * sofort wieder zu versuchen.
     */
    private static function claim(UserMailAccount $account): bool
    {
        $lastChecked = $account->mail_last_checked_at;
        $claimedAt = Carbon::now();

        $claimed = UserMailAccount::query()
            ->whereKey($account->getKey())
            ->when(
                $lastChecked === null,
                static fn ($query) => $query->whereNull('mail_last_checked_at'),
                static fn ($query) => $query->where('mail_last_checked_at', $lastChecked)
            )
            ->update(['mail_last_checked_at' => $claimedAt]);

        if ($claimed !== 1) {
            return false;
        }

        // Das Modell zieht nach, damit es nicht mit einem Zeitstempel weiterläuft,
        // der in der Datenbank schon überholt ist. `syncOriginalAttribute` hält den
        // Wert dabei sauber: Er ist gespeichert, also nicht geändert.
        $account->mail_last_checked_at = $claimedAt;
        $account->syncOriginalAttribute('mail_last_checked_at');

        return true;
    }

    /**
     * Ist die Wartezeit seit dem letzten Abgleich abgelaufen?
     *
     * Ein Konto, das noch nie abgeglichen wurde, ist immer fällig.
     */
    private function isDue(UserMailAccount $account, bool $forced): bool
    {
        if ($account->mail_last_checked_at === null) {
            return true;
        }

        $lastChecked = Carbon::parse($account->mail_last_checked_at);

        $waitSeconds = $forced
            ? self::FORCED_STALENESS_SECONDS
            : self::STALENESS_MINUTES * 60;

        // Die gewachsene Wartezeit wirkt als Untergrenze, nicht als Ersatz. Zwei
        // Dinge folgen daraus, und beide sind Absicht:
        //
        // - Solange nichts fehlschlägt, bleibt alles wie bisher - die Untergrenze
        //   ist dann null.
        // - Sie gilt auch für den erzwungenen Abgleich. Dessen eigene Untergrenze
        //   von 15 Sekunden ist für den Regelfall gedacht, aber genau das Mitglied
        //   mit dem kaputten Postfach ist dasjenige, das sein Postfach ansieht;
        //   ohne diese Zeile hätte die Bremse dort nie gegriffen. Wer die Angaben
        //   korrigiert, wartet nicht: Das Speichern der Mailbox-Einstellungen
        //   setzt den Zähler zurück (ProfileController).
        $waitSeconds = max($waitSeconds, self::backOffFloorSeconds((int) $account->mail_consecutive_failures));

        return !$lastChecked->copy()->addSeconds($waitSeconds)->isFuture();
    }

    /**
     * Die Untergrenze der Wartezeit bei dieser Zahl aufeinanderfolgender
     * erfolgloser Abgleiche - null, solange keine Stufe erreicht ist.
     */
    private static function backOffFloorSeconds(int $failures): int
    {
        if ($failures >= self::LONG_BACK_OFF_AFTER_FAILURES) {
            return self::LONG_BACK_OFF_SECONDS;
        }

        if ($failures >= self::SHORT_BACK_OFF_AFTER_FAILURES) {
            return self::SHORT_BACK_OFF_SECONDS;
        }

        return 0;
    }

    /**
     * Verlangt dieser Request einen Abgleich ohne Rücksicht auf die reguläre Wartezeit?
     *
     * Zwei Anlässe zählen: der Einmalvermerk aus der Session, den der Start des
     * Webmails setzt, und der Aufruf des Badge-Endpunkts selbst - den fragt das
     * Frontend beim Zurückwechseln in den Tab ab, und zwar genau deshalb, weil der
     * angezeigte Zähler dann überholt sein könnte.
     *
     * Liest nur; abgeräumt wird der Vermerk erst, wenn ein Abgleich tatsächlich
     * stattfindet oder feststeht, dass es nichts abzugleichen gibt.
     */
    private function isForced(Request $request): bool
    {
        if (!empty($_SESSION[MailBadgeRefresh::FORCE_SESSION_KEY])) {
            return true;
        }

        return $this->isBadgeEndpoint($request);
    }

    private function isBadgeEndpoint(Request $request): bool
    {
        return $request->getUri()->getPath() === MailBadgeRefresh::PATH;
    }

    private function clearForceSignal(): void
    {
        unset($_SESSION[MailBadgeRefresh::FORCE_SESSION_KEY]);
    }

    /**
     * Startet die Wartezeit auch dann, wenn der Abgleich scheitert.
     *
     * `MailBadgeService::refresh()` lässt die zwischengespeicherten Spalten bei einem
     * Fehlschlag bewusst unberührt - `mail_last_checked_at` eingeschlossen. Damit blieb
     * der Zeitstempel eines Kontos mit unerreichbarem oder falsch konfiguriertem
     * IMAP-Server für immer veraltet: Die Prüfung oben griff nie, und jeder einzelne
     * Seitenaufruf dieses Mitglieds baute erneut eine Verbindung auf, bis zur
     * Verbindungszeitüberschreitung. Der Vermerk hier ist reiner Wartezeit-Marker und
     * wird nirgends angezeigt; der zuletzt bekannte Zählerstand bleibt erhalten.
     */
    private function refreshWithBackOff(UserMailAccount $account): void
    {
        $refreshed = false;

        try {
            $refreshed = ($this->badgeServiceFactory)()->refresh($account);
        } finally {
            $failures = (int) $account->mail_consecutive_failures;

            if ($refreshed) {
                // Ein geglückter Abgleich räumt den Zählerstand ab, sonst blieb ein
                // Postfach nach einer einmaligen Störung beim Anbieter dauerhaft auf
                // der langen Wartezeit stehen. Gespeichert wird nur, wenn es etwas
                // abzuräumen gibt - der Regelfall ist ein Zähler, der schon auf null
                // steht, und für den soll keine zweite Anweisung an die Datenbank
                // gehen.
                if ($failures !== 0) {
                    $account->mail_consecutive_failures = 0;
                    $account->save();
                }
            } else {
                // Gezählt wird nur bis zur letzten Stufe. Darüber hinaus ändert der
                // Wert die Wartezeit nicht mehr, und die Spalte liefe irgendwann
                // über - ein Postfach, das es seit Monaten nicht mehr gibt, zählt
                // sonst endlos weiter.
                $account->mail_consecutive_failures = min($failures + 1, self::LONG_BACK_OFF_AFTER_FAILURES);
                $account->mail_last_checked_at = Carbon::now();
                $account->save();
            }
        }
    }
}
