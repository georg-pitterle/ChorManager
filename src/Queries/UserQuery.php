<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\User;
use App\Services\NameFormatterService;
use Illuminate\Database\Eloquent\Collection;

class UserQuery
{
    /**
     * Relationen, die der Sitzungsaufbau tatsächlich liest: die Rollen für den
     * Rechte-Schnappschuss, die Stimmgruppen für `voice_group_ids`
     * (siehe SessionAuthService::setAuthenticatedUser()).
     *
     * @var list<string>
     */
    private const SESSION_RELATIONS = ['roles', 'voiceGroups'];

    /**
     * Spalten und Relationen der drei OIDC-Zugänge. `external_uid` steht
     * zusätzlich zu den Listenspalten drin: OidcClaimsBuilder baut daraus `sub`.
     *
     * @var list<string>
     */
    private const OIDC_COLUMNS = [...User::LIST_COLUMNS, 'external_uid'];

    /** @var list<string> */
    private const OIDC_RELATIONS = ['roles'];

    private NameFormatterService $nameFormatter;

    public function __construct(NameFormatterService $nameFormatter)
    {
        $this->nameFormatter = $nameFormatter;
    }

    /**
     * Login-Lookup. Das Ergebnis geht ausschließlich in den Sitzungsaufbau, geladen
     * werden deshalb nur die Relationen, die dieser auswertet. Die Spaltenauswahl
     * bleibt vollständig: password_verify() braucht den Hash.
     */
    public function findByEmail(string $email): ?User
    {
        return User::with(self::SESSION_RELATIONS)
            ->where('email', $email)
            ->where('is_active', 1)
            ->first();
    }

    /**
     * Dient allein der Unterscheidung im Prüfprotokoll einer fehlgeschlagenen
     * Anmeldung: Gibt es zu dieser Adresse ein deaktiviertes Konto? Zum Anmelden
     * wird die Abfrage nie benutzt - findByEmail() darüber bleibt der einzige
     * Lookup, an dem eine Anmeldung hängt, und dessen Filter `is_active = 1`
     * bleibt unberührt.
     */
    public function existsInactiveByEmail(string $email): bool
    {
        return User::where('email', $email)
            ->where('is_active', 0)
            ->exists();
    }

    /**
     * Lookup für die Anmeldung per Remember-Me und für die Rechte-Auffrischung, die
     * AuthMiddleware bei *jedem* geschützten Request ausführt.
     *
     * Bewusst nicht findIncludingArchived(): dessen Detail-Eager-Loads (Teilstimmen
     * samt Stimmgruppe) kosten hier drei zusätzliche Abfragen pro Seitenaufruf, die
     * niemand liest.
     * Die Spaltenauswahl hält zusätzlich den Passwort-Hash aus einer Abfrage
     * heraus, die auf jedem Seitenaufruf läuft.
     *
     * Deaktivierte Konten bleiben draußen. Die beiden Aufrufstellen - die
     * AuthMiddleware und die Remember-Me-Wiederherstellung - prüfen das bis
     * heute selbst, eine Lücke war es also nie, aber eine dritte könnte die
     * Prüfung vergessen, und ein archiviertes Konto hätte wieder eine gültige
     * Sitzung. Am Verhalten ändert der Filter nichts: beide behandeln "nicht
     * gefunden" und "deaktiviert" gleich. Dieselbe Grenze wie in
     * findByEmail().
     */
    public function findForSession(int $id): ?User
    {
        // `sessions_valid_after` zusätzlich zu den Listenspalten: Die AuthMiddleware
        // prüft daran die Sitzungsgrenze des Kontos. In LIST_COLUMNS gehört sie
        // nicht - die Listen brauchen sie nicht.
        return User::select(User::LIST_COLUMNS)
            ->addSelect('sessions_valid_after')
            ->with(self::SESSION_RELATIONS)
            ->where('is_active', 1)
            ->find($id);
    }

    /**
     * Lookup der drei OIDC-Zugänge (/oidc/authorize, /oidc/token, /oidc/userinfo).
     *
     * Gelesen wird dort nur, was OidcClaimsBuilder in die Ansprüche schreibt -
     * `external_uid`, Vor- und Nachname, die Adresse und `roles.external_group` -
     * dazu `is_active` für die Sperre.
     *
     * Bewusst nicht findIncludingArchived(): dessen Detail-Eager-Loads
     * (Stimmgruppen, Teilstimmen) kosten drei zusätzliche Abfragen, die im
     * OIDC-Zugang niemand ausliest, und die volle Spaltenauswahl zöge den
     * Passwort-Hash mit. Die enge Auswahl hier hält denselben Abstand wie
     * findForSession().
     *
     * Deaktivierte Konten bleiben draußen - dieselbe Grenze wie in findForSession()
     * und findByEmail(). Die drei Aufrufstellen prüfen `is_active` bis heute selbst
     * und behandeln "nicht gefunden" und "gesperrt" gleich; am Verhalten ändert der
     * Filter nichts, aber eine vierte Aufrufstelle kann ihn nicht mehr vergessen.
     */
    public function findForOidc(int $id): ?User
    {
        return User::select(self::OIDC_COLUMNS)
            ->with(self::OIDC_RELATIONS)
            ->where('is_active', 1)
            ->find($id);
    }

    /**
     * Vollständiger Lookup der Detailmasken (Profil, Mitgliederpflege), die
     * Teilstimmen samt ihrer Stimmgruppe anzeigen.
     *
     * Der Name benennt, was diesen Lookup von jedem anderen hier unterscheidet:
     * Er ist der einzige ohne Filter auf `is_active`. Das muss er sein - die
     * Mitgliederpflege bearbeitet auch archivierte Mitglieder. Unter dem früheren
     * Namen findById() stand die Grenze allein in diesem Kommentar, und genau
     * daran hing der OIDC-Zugang, bis findForOidc() dazukam. Jetzt steht sie an
     * jeder Aufrufstelle.
     *
     * Das Postfach lädt er nicht mehr mit: `mailAccount` liest allein
     * ProfileController::index(); die sechs Aufrufstellen in UserController
     * bezahlten die Abfrage umsonst. Die Profilmaske lädt die Relation jetzt
     * dort, wo sie sie auch anzeigt.
     *
     * "Vollständig" heißt seit der Antwort auf Lauf 74 nicht mehr "jede Spalte":
     * Der Passwort-Hash bleibt auch hier in der Datenbank (User::DETAIL_COLUMNS).
     * Er war nie nötig - die acht Aufrufstellen zeigen und bearbeiten das Konto,
     * und der Passwortwechsel holt sich seine Zeile selbst
     * (ProfileController::updatePassword()). Jede andere Spalte bleibt drin, denn
     * die Masken lesen sie: Kalender-Anschluss, externe Kennung, Einladung,
     * letzte Anmeldung, letztes Projekt.
     */
    public function findIncludingArchived(int $id): ?User
    {
        return User::select(User::DETAIL_COLUMNS)
            ->with(['roles', 'voiceGroups.subVoices', 'subVoices.voiceGroup'])
            ->find($id);
    }

    /**
     * Die aktiven Mitglieder - die Mitgliederliste in ihrem Regelfall.
     *
     * Hieß bis hierher getAllUsers() und versprach damit mehr, als sie hält: Das
     * Archiv hat mit getArchivedUsers() seine eigene Abfrage, beide sind
     * Hälften desselben Bestands. Wer "alle" las und die archivierten
     * Mitglieder miterwartete, bekam sie nie - ohne Fehler, ohne Hinweis.
     *
     * @return Collection<int, User>
     */
    public function getActiveUsers(): Collection
    {
        return $this->orderedListQuery(1);
    }

    /**
     * Die andere Hälfte: die archivierten (deaktivierten) Mitglieder.
     *
     * @return Collection<int, User>
     */
    public function getArchivedUsers(): Collection
    {
        return $this->orderedListQuery(0);
    }

    /**
     * Aktive Mitglieder, die mindestens einer der übergebenen Stimmgruppen angehören.
     *
     * Für das stimmgruppen-beschränkte Recht in der Mitgliederliste. Die
     * Einschränkung läuft in der Abfrage und nicht als filter() über alle aktiven
     * Mitglieder - dieselbe Richtung wie bei ProjectQuery::getProjectsByIds().
     *
     * Eine leere Stimmgruppenliste heißt "keine Mitglieder" und kommt ohne Abfrage
     * aus; das ist die sichere Richtung und entspricht dem bisherigen Verhalten
     * der Liste.
     *
     * @param array<int> $voiceGroupIds
     * @return Collection<int, User>
     */
    public function getUsersForVoiceGroups(array $voiceGroupIds): Collection
    {
        $ids = array_values(array_map('intval', $voiceGroupIds));
        if ($ids === []) {
            return new Collection();
        }

        return $this->orderedListQuery(1, $ids);
    }

    /**
     * Die Mitglieder zu einer bereits ermittelten Id-Liste, in der konfigurierten
     * Namensreihenfolge - das Gegenstück zu ProjectQuery::getProjectsByIds().
     *
     * Die Empfängervorschau des Newsletters stand bis hierher als private Methode
     * in ihrem Controller und lud mit `User::query()->whereIn(...)` die ganze
     * Zeile samt Passwort-Hash in eine Auswahlliste von
     * `newsletters/edit.twig` - genau der Weg, den UserColumnExposureFeatureTest
     * für jede Listenabfrage versperrt, und genau daran vorbei. Dieselbe Lücke
     * wie bei der Personenauswahl des Sponsorings vor Lauf 67; hier greift der
     * Wächter jetzt von selbst.
     *
     * Bewusst nicht orderedListQuery(): Dessen Eager-Loads (Rollen, Stimmgruppen,
     * Projekte) kosten drei zusätzliche Abfragen, und die Auswahlliste liest
     * davon nichts - sie zeigt `id` und den formatierten Namen.
     *
     * Eine leere Id-Liste heißt "keine Mitglieder" und kommt ohne Abfrage aus.
     *
     * Deaktivierte Konten bleiben draußen - dieselbe Grenze wie in
     * findForSession(), findForOidc() und findByEmail(). Bis zur Antwort auf Lauf
     * 102 war dies die einzige Listenabfrage ohne diesen Filter. Am Verhalten
     * ändert er nichts: Die beiden Aufrufstellen lösen ihre Kennungen vorher
     * selbst auf aktive Mitglieder ein - die Empfängervorschau über
     * NewsletterRecipientService, EventAudienceNotifier über
     * AudienceFilterService::membersQueryForSets() -, eine Lücke war es also
     * nie. Aber eine dritte Aufrufstelle kann den Filter nicht mehr vergessen,
     * und das wäre hier ein archiviertes Mitglied in einem Mailversand.
     *
     * Wer die archivierten mitbraucht, bekommt eine eigene Methode mit
     * sprechendem Namen - so wie findIncludingArchived() neben findForSession()
     * steht. Ein Schalter am Aufruf wäre an dieser Stelle leicht zu überlesen.
     *
     * @param array<int> $userIds
     * @return Collection<int, User>
     */
    public function getUsersByIds(array $userIds): Collection
    {
        if ($userIds === []) {
            return new Collection();
        }

        $query = User::select(User::LIST_COLUMNS)
            ->where('is_active', 1)
            ->whereIn('id', $userIds);

        $this->nameFormatter->applyNameOrder($query);

        return $query->get();
    }

    /**
     * Mitgliederliste in der konfigurierten Namensreihenfolge. Geladen werden nur
     * die Listenspalten (User::LIST_COLUMNS) - das Ergebnis geht unverändert an
     * die View-Schicht, der Passwort-Hash bleibt deshalb in der Datenbank.
     *
     * Geladen wird nur, was die Liste auch liest: Rollen (Rechteprüfung je Zeile),
     * Stimmgruppen samt Pivot und Projekte. Den Namen einer Teilstimme löst die
     * Liste über die separat geladene Gesamtliste `sub_voices` auf und braucht
     * dafür nur `pivot.sub_voice_id` - `voiceGroups.subVoices` und
     * `subVoices.voiceGroup` kosteten deshalb drei Abfragen je Seitenaufruf (sieben
     * statt vier), ohne dass sie jemand ausliest; die erste holte zudem sämtliche
     * Teilstimmen sämtlicher Stimmgruppen. Die Detailmasken laden weiterhin
     * vollständig, siehe findIncludingArchived().
     *
     * @param array<int>|null $voiceGroupIds null = keine Einschränkung auf Stimmgruppen
     * @return Collection<int, User>
     */
    private function orderedListQuery(int $isActive, ?array $voiceGroupIds = null): Collection
    {
        // Einladung und letzte Anmeldung nur hier und nicht in LIST_COLUMNS: Den
        // Filter "Einladung" und den Hinweis "Einladung offen" gibt es allein in
        // der Mitgliederliste.
        $query = User::select([...User::LIST_COLUMNS, 'invitation_sent_at', 'last_login_at'])
            ->with(['roles', 'voiceGroups', 'projects'])
            ->where('is_active', $isActive);

        if ($voiceGroupIds !== null) {
            $query->whereHas('voiceGroups', function ($relation) use ($voiceGroupIds) {
                $relation->whereIn('voice_group_id', $voiceGroupIds);
            });
        }

        $this->nameFormatter->applyNameOrder($query);

        return $query->get();
    }
}
