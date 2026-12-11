<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;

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
 */
final class RoleAssignmentPolicy
{
    private int $actorLevel;

    /** @var array<string, mixed> */
    private array $session;

    /**
     * @param array<string, mixed> $session
     */
    public function __construct(array $session)
    {
        $this->session = $session;
        $this->actorLevel = (int) ($session['role_level'] ?? 0);
    }

    public function canAssign(Role $role): bool
    {
        if ((int) ($role->hierarchy_level ?? 0) > $this->actorLevel) {
            return false;
        }

        // Die Gruppe der angeschlossenen Anwendung ist nicht in
        // Role::PERMISSIONS und fiel deshalb durch die Prüfung unten.
        if ($this->carriesExternalGroup($role) && empty($this->session['can_manage_roles'])) {
            return false;
        }

        foreach (Role::PERMISSIONS as $permission) {
            if ((bool) ($role->{$permission} ?? false) && empty($this->session[$permission])) {
                return false;
            }
        }

        return true;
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
     * UserEditPolicy::passesBaseGuards(). Beide Aufrufstellen laden die Zeile
     * vollständig (UserController::capRoleIdsToActorLevel() über `Role::all()`,
     * ::lockedRoleIds() über die Beziehung), hier greift der Fall also nicht.
     */
    private function carriesExternalGroup(Role $role): bool
    {
        $attributes = $role->getAttributes();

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
