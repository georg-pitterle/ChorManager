<?php

declare(strict_types=1);

namespace App\Policies;

use App\Util\SessionRights;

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
        $rights = SessionRights::of($session);
        $this->canManageFinances = $rights->has('can_manage_finances');
        $this->canReadFinances = $rights->has('can_read_finances');
        $this->canManageGrants = $rights->has('can_manage_grants');
    }

    public function canAssignItem(): bool
    {
        return $this->canManageFinances || ($this->canReadFinances && $this->canManageGrants);
    }
}
