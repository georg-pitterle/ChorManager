<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Util\SessionRights;

/**
 * Welche Rollen die Sitzung vergeben darf.
 *
 * Zwei Bedingungen: Die Rolle liegt nicht über der eigenen Stufe, und jedes
 * Recht der Rolle hält der Handelnde selbst. Die zweite kam später dazu - die
 * Stufe allein ließ eine gleichrangige Rolle mit fremden Rechten durch, und
 * zwei Vorstände mit verschiedenen Zuständigkeiten konnten einander so Rechte
 * zuschanzen, die keiner von beiden hätte vergeben dürfen.
 *
 * Abgeleitete Rechte (Role::IMPLIED_PERMISSIONS) zählen wie eigene: Die Sitzung
 * trägt sie bereits (SessionAuthService::setAuthenticatedUser()).
 *
 * Seit Antwort 1A aus Review-Lauf 101 kommt eine dritte Bedingung dazu, und zwar
 * für eine Rolle, die eine Gruppe in der angeschlossenen Anwendung vergibt: Sie
 * braucht can_manage_roles. Siehe carriesExternalGroup().
 *
 * Was die Rolle trägt, wird durchgehend aus den geladenen Spalten gelesen, und
 * eine fehlende Spalte zählt als gesetzt - abgewiesen wird, was nicht belegt ist.
 * Das gilt für alle drei Prüfungen, die Stufe eingeschlossen: siehe
 * outranksActor(), carriesExternalGroup() und carriesPermission().
 */
final class RoleAssignmentPolicy
{
    private int $actorLevel;

    private SessionRights $rights;

    /**
     * @param array<string, mixed> $session
     */
    public function __construct(array $session)
    {
        $this->rights = SessionRights::of($session);
        $this->actorLevel = $this->rights->level();
    }

    public function canAssign(Role $role): bool
    {
        // Einmal gelesen und an die Rechte-Prüfungen weitergereicht: Was die Zeile
        // trägt, beantwortet nur getAttributes(). Ein Zugriff über $role->spalte
        // kann eine nicht geladene Spalte nicht von einer leeren unterscheiden -
        // beide kommen als null zurück -, und genau das entschied hier über ein
        // Recht, siehe carriesPermission(). Die Stufe geht denselben Weg, nur
        // hinter einem Namen: Role::loadedHierarchyLevel().
        $attributes = $role->getAttributes();

        if ($this->outranksActor($role)) {
            return false;
        }

        // Die Gruppe der angeschlossenen Anwendung ist nicht in
        // Role::PERMISSIONS und fiel deshalb durch die Prüfung unten.
        if ($this->carriesExternalGroup($attributes) && !$this->rights->has('can_manage_roles')) {
            return false;
        }

        foreach (Role::PERMISSIONS as $permission) {
            if ($this->carriesPermission($attributes, $permission) && !$this->rights->has($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Liegt diese Rolle über der eigenen Stufe?
     *
     * Die Stufe war die letzte Angabe, die noch über `$role->hierarchy_level ??
     * 0` gelesen wurde - also "im Zweifel unterste Stufe" und damit genau
     * andersherum als carriesPermission() und carriesExternalGroup(), obwohl der
     * Klassenkommentar die sichere Richtung für die ganze Prüfung beschreibt.
     * Eine Rolle, deren Stufe eine engere Spaltenauswahl nicht mitgeladen hätte,
     * kam so als Stufe 0 durch diese Schranke, während dieselbe Abfrage bei den
     * Rechte-Spalten abweist. Eine nicht geladene Stufe gilt deshalb als über der
     * eigenen.
     *
     * Gelesen wird die Stufe seit Antwort 1a auf Lauf 122 von
     * `Role::loadedHierarchyLevel()` - derselben Stelle, an der auch
     * UserEditPolicy sie holt. Hier steht nur noch, was das null bedeutet: bei
     * einer fremden Rolle die Abweisung. Eine geladene, aber leere Stufe bleibt
     * Stufe 0, die Spalte steht auf `NOT NULL DEFAULT 0`.
     */
    private function outranksActor(Role $role): bool
    {
        $level = $role->loadedHierarchyLevel();

        return $level === null || $level > $this->actorLevel;
    }

    /**
     * Trägt diese Rolle das Recht?
     *
     * Eine Spalte, die gar nicht geladen ist, gilt als gesetzt - dieselbe sichere
     * Richtung wie bei carriesExternalGroup() und UserEditPolicy::passesBaseGuards().
     *
     * Zuvor stand hier `$role->{$permission} ?? false`, also "im Zweifel ohne
     * Recht". Eine Rolle, deren `can_*`-Spalten eine engere Spaltenauswahl nicht
     * mitgeladen hätte, las sich damit als Rolle ganz ohne Rechte: Die Schleife
     * fand nichts zu prüfen und gab die Rolle frei. Ausgerechnet die Lücke, gegen
     * die diese Prüfung gebaut wurde - gleiche Stufe, fremdes Recht -, hätte eine
     * solche Abfrage also lautlos wieder geöffnet, während die Spalte
     * `external_group` zwei Zeilen darüber umgekehrt abweist. Dass heute beide
     * Aufrufstellen die Zeile vollständig laden (UserController::
     * capRoleIdsToActorLevel() über `Role::all()`, ::lockedRoleIds() über die
     * Beziehung), ändert daran nichts: Die Richtung soll nicht davon abhängen,
     * welche Spalten eine künftige Abfrage auswählt.
     *
     * @param array<string, mixed> $attributes
     */
    private function carriesPermission(array $attributes, string $permission): bool
    {
        if (!array_key_exists($permission, $attributes)) {
            return true;
        }

        return (bool) $attributes[$permission];
    }

    /**
     * Vergibt diese Rolle eine Gruppe in der angeschlossenen Anwendung?
     *
     * `roles.external_group` speist die `groups` des OIDC-Tokens
     * (OidcClaimsBuilder) und ist damit ein Recht - nur eines, das außerhalb von
     * ChorManager wirkt und deshalb in Role::PERMISSIONS fehlt. Eine Rolle ohne
     * ein einziges ChorManager-Recht und mit Stufe 0 war darum für jeden
     * vergebbar, der Profile schreiben darf - auch für eine Stimmvertretung in
     * ihrer Stimmgruppe -, und reichte so eine Gruppe in der angeschlossenen
     * Anwendung durch. Gesetzt wird die Spalte zwar nur über
     * bin/oidc_admin.php auf dem Server; vergeben wurde die Rolle danach aber in
     * der Oberfläche.
     *
     * Leer heißt "ohne" - dieselbe Grenze wie in OidcClaimsBuilder und
     * OidcAdminService, die beide `trim()` und dann `''` als "keine Gruppe"
     * lesen.
     *
     * Eine Rolle, deren Spalte gar nicht geladen ist, gilt als mit Gruppe. Ein
     * nicht geladenes Attribut kommt als `null` zurück und wäre von "keine
     * Gruppe" nicht zu unterscheiden; eine Abfrage mit engerer Spaltenauswahl
     * hätte die Prüfung damit still übergangen. Die Abweisung ist die sichere
     * Richtung und fällt sofort auf - dieselbe Überlegung wie in
     * carriesPermission() und UserEditPolicy::passesBaseGuards(). Beide
     * Aufrufstellen laden die Zeile vollständig (UserController::
     * capRoleIdsToActorLevel() über `Role::all()`, ::lockedRoleIds() über die
     * Beziehung), hier greift der Fall also nicht.
     *
     * @param array<string, mixed> $attributes
     */
    private function carriesExternalGroup(array $attributes): bool
    {
        if (!array_key_exists('external_group', $attributes)) {
            return true;
        }

        return trim((string) ($attributes['external_group'] ?? '')) !== '';
    }

    /**
     * @param iterable<Role> $roles
     * @return list<int>
     */
    public function assignableIds(iterable $roles): array
    {
        $ids = [];
        foreach ($roles as $role) {
            if ($this->canAssign($role)) {
                $ids[] = (int) $role->id;
            }
        }

        return $ids;
    }
}
