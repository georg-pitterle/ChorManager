<?php

declare(strict_types=1);

namespace App\Policies;

/**
 * Wer an einem Beleg die Förderung eintragen darf.
 *
 * Wer die Finanzen verwaltet, darf es immer; wer sie nur lesen darf, braucht
 * dazu das Recht, Förderungen zu verwalten.
 */
class GrantPolicy
{
    private bool $canManageFinances;
    private bool $canReadFinances;
    private bool $canManageGrants;

    /**
     * Die Sitzung kommt von außen - siehe
     * tests/Unit/Policies/PoliciesReceiveTheSessionTest.
     *
     * @param array<string, mixed> $session
     */
    public function __construct(array $session)
    {
        $this->canManageFinances = (bool) ($session['can_manage_finances'] ?? false);
        $this->canReadFinances = (bool) ($session['can_read_finances'] ?? false);
        $this->canManageGrants = (bool) ($session['can_manage_grants'] ?? false);
    }

    public function canAssignItem(): bool
    {
        return $this->canManageFinances || ($this->canReadFinances && $this->canManageGrants);
    }
}
