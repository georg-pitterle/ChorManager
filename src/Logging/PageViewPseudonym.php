<?php

declare(strict_types=1);

namespace App\Logging;

use DateTimeInterface;

/**
 * Bildet aus Benutzer-ID und Monat eine Kennung für das Seitenaufruf-Protokoll.
 *
 * Die Kennung bleibt innerhalb eines Kalendermonats gleich und wechselt danach: Aktive
 * Personen pro Tag, Woche und Monat lassen sich zählen, eine einzelne Person über
 * Monatsgrenzen hinweg nicht verfolgen. Das Geheimnis (`PAGE_VIEW_SECRET`) verhindert,
 * dass sich die Kennung durch Durchprobieren aller Benutzer-IDs umkehren lässt.
 */
final class PageViewPseudonym
{
    public function __construct(private readonly string $secret)
    {
    }

    /**
     * Liefert null, wenn kein Geheimnis gesetzt ist - dann wird nur gezählt, nicht unterschieden.
     */
    public function forUser(int $userId, DateTimeInterface $at): ?string
    {
        if ($this->secret === '') {
            return null;
        }

        return substr(hash_hmac('sha256', $at->format('Y-m') . '|' . $userId, $this->secret), 0, 16);
    }
}
