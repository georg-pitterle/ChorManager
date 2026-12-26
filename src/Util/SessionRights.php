<?php

declare(strict_types=1);

namespace App\Util;

use App\Models\Role;
use InvalidArgumentException;

/**
 * Rechte, Hierarchie-Stufe und Stimmgruppen der angemeldeten Person.
 *
 * Geschrieben werden diese Sitzungsschlüssel nur von SessionAuthService, gelesen nur hier.
 * Ein direktes `$_SESSION['can_…'] ?? false` machte aus jedem Tippfehler still "kein
 * Recht"; hier meldet ihn schon PHPStan, und zur Laufzeit bricht er ab.
 *
 * Ob jemand einen bestimmten Datensatz sehen oder ändern darf, entscheiden die Klassen in
 * `App\Policies` - sie lesen ihre Rechte ebenfalls von hier.
 */
final class SessionRights
{
    /**
     * @param array<string, mixed> $session
     */
    private function __construct(private readonly array $session)
    {
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function of(array $session): self
    {
        return new self($session);
    }

    /**
     * Der Stand der laufenden Anfrage. Bei jedem Gebrauch neu holen, nicht im Konstruktor
     * festhalten: Dort steht die Anmeldung womöglich noch aus.
     */
    public static function current(): self
    {
        return new self($_SESSION ?? []);
    }

    /**
     * Auf Wahrheitswert geprüft, nicht strikt auf true: Eine 1 zählt wie true, ein
     * fehlender Schlüssel wie ein abgeschaltetes Recht.
     *
     * @param value-of<Role::PERMISSIONS> $permission
     */
    public function has(string $permission): bool
    {
        if (!in_array($permission, Role::PERMISSIONS, true)) {
            throw new InvalidArgumentException('Unbekanntes Recht: ' . $permission);
        }

        return !empty($this->session[$permission]);
    }

    /**
     * Ein einziges der genannten Rechte genügt.
     *
     * @param list<value-of<Role::PERMISSIONS>> $permissions
     */
    public function hasAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->has($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Die höchste Hierarchie-Stufe. Sie vergibt kein Recht, sondern entscheidet, wessen
     * Zuordnungen die Person ändern darf.
     */
    public function level(): int
    {
        return (int) ($this->session['role_level'] ?? 0);
    }

    /**
     * @return list<int>
     */
    public function voiceGroupIds(): array
    {
        return array_values(array_map(
            static fn (mixed $id): int => (int) $id,
            (array) ($this->session['voice_group_ids'] ?? [])
        ));
    }
}
