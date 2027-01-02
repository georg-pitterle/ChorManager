<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Baut aus einem Suchbegriff das Muster für `LIKE` - die eine Stelle, an der die
 * Platzhalter maskiert werden.
 *
 * Im Suchfeld sind "%" und "_" gesuchte Zeichen und keine Muster. Unmaskiert traf
 * die Suche nach "100%" auch "1000", und ein "_" stand für ein beliebiges Zeichen;
 * die Trefferliste war damit breiter als die Eingabe.
 *
 * Die Zeile stand dreimal wortgleich im Code - in `SongQuery::forIndex()`, in
 * `Services\Files\FileSearchService::search()` und in `MailQueueAdminService` -,
 * und jede der drei trug einen Kommentar, der auf die beiden anderen verwies. Drei
 * Abschriften derselben Regel bleiben grün, solange sie übereinstimmen; der Fehler
 * entsteht erst bei der nächsten Änderung, die eine davon vergisst, und wäre dann
 * eine Suche, die an einer Seite mehr findet als an der anderen.
 *
 * Maskiert wird mit `\`, dem Standard-Fluchtzeichen von MySQL in `LIKE`. Der
 * Rückstrich selbst gehört deshalb mit in die Liste: Ohne ihn bliebe ein
 * eingegebenes `\` als Fluchtzeichen stehen und verschluckte das Zeichen dahinter.
 */
final class LikePattern
{
    /**
     * Der Begriff irgendwo im Wert: `%begriff%`, Platzhalter maskiert.
     *
     * Ein leerer Begriff ergibt `%%` und trifft damit jede Zeile. Ob das gewollt
     * ist, entscheidet der Aufrufer - `SongQuery::forIndex()` und
     * `FileSearchService::search()` fragen vorher, ob überhaupt gesucht wird.
     */
    public static function contains(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }
}
