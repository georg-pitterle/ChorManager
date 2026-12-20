<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\UserMailAccount;

/**
 * Die Postfach-Zeile der angemeldeten Person, einmal je Anfrage gelesen.
 *
 * Zwei Stellen brauchen sie bei jedem angemeldeten Seitenaufruf und lasen sie
 * getrennt: Die `MailBadgeRefreshMiddleware` entscheidet daran, ob jetzt
 * abgeglichen wird, der `MailBadgeViewService` zeigt die Zahl daraus an.
 * Gemessen waren das zwei identische
 * `select * from user_mail_accounts where user_id = ? limit 1` je Seite -
 * dieselbe Zeile, derselbe eindeutige Schlüssel, zweimal. Dieselbe Doppelung
 * hatte `app_settings` vor der Nacharbeit zu Review-Lauf 96; die Antwort ist
 * dieselbe und steht nebenan im `AppSettingsProvider`.
 *
 * **Eine Instanz, nicht eine Kopie.** Der Anbieter gibt genau das Modell
 * heraus, das er gelesen hat, und das ist hier keine Nebensache, sondern der
 * Grund, warum die Glocke weiterhin stimmt: Der Badge-Endpunkt gleicht bewusst
 * vor dem Handler ab, und `MailBadgeService::refresh()` schreibt den neuen
 * Zählerstand auf genau diese Instanz. Wer sie teilt, sieht den neuen Stand von
 * selbst. Eine eigene Kopie je Leser hieße: Die Anzeige zeigt still den Stand
 * von vor dem Abgleich - plausibel aussehend und deshalb unauffällig.
 *
 * **Gehalten wird der Stand an der Instanz, nicht statisch.** Der Container
 * baut diese Klasse je Anfrage genau einmal; kein Zustand überlebt damit in den
 * nächsten Test im selben PHPUnit-Prozess (siehe `/test-runs`).
 *
 * **Gemerkt wird auch das Fehlen.** Die meisten Mitglieder haben gar kein
 * Postfach hinterlegt - ohne gemerktes `null` zahlten gerade sie die zweite
 * Abfrage weiter.
 *
 * **Gemerkt wird je Benutzerkennung.** Diese Middleware hängt global und läuft
 * damit vor der AuthMiddleware: Eine per Remember-Me wiederhergestellte
 * Anmeldung kommt erst danach. Ein Merker, der die Kennung ignorierte, sperrte
 * sie für den Rest der Anfrage aus - genau der Fehler, gegen den der
 * `MailBadgeViewService` seinen Merker schon immer an der Kennung festmacht.
 *
 * So entschieden in der Nacharbeit zu Review-Lauf 110.
 */
class UserMailAccountProvider
{
    private bool $loaded = false;

    private ?int $loadedForUserId = null;

    private ?UserMailAccount $account = null;

    /**
     * Das Postfach der angemeldeten Person - oder null, wenn keine angemeldet ist
     * oder keines hinterlegt wurde.
     *
     * Fehler werden nicht abgefangen: Was ein Ausfall der Datenbank bedeutet,
     * weiß nur die aufrufende Stelle. Der `MailBadgeViewService` stuft ihn zur
     * leeren Glocke herunter, die Middleware behandelt ihn über
     * `OpportunisticWork` als nebenbei erledigte Arbeit.
     */
    public function forCurrentUser(): ?UserMailAccount
    {
        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

        if ($this->loaded && $this->loadedForUserId === $userId) {
            return $this->account;
        }

        $account = $userId === null
            ? null
            : UserMailAccount::where('user_id', $userId)->first();

        $this->account = $account;
        $this->loaded = true;
        $this->loadedForUserId = $userId;

        return $account;
    }

    /**
     * Verwirft den Stand, sodass der nächste Zugriff wieder liest.
     *
     * Gebraucht von Schreibwegen, die die Zeile in derselben Anfrage ändern und
     * danach wieder lesen - dieselbe Rolle wie `AppSettingsProvider::forget()`.
     */
    public function forget(): void
    {
        $this->loaded = false;
        $this->loadedForUserId = null;
        $this->account = null;
    }
}
