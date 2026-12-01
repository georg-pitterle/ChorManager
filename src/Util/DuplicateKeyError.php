<?php

declare(strict_types=1);

namespace App\Util;

use Throwable;

/**
 * Hat die Datenbank einen eindeutigen Index abgewiesen?
 *
 * Die Frage stellt jeder Schreibweg, der einen vom Benutzer gewählten Namen
 * speichert: Terminart, Rolle, Sponsorpaket - und der Anspruch auf einen
 * Erinnerungsversand, wo derselbe Zustand der Normalfall des zweiten Laufs ist.
 * Ein vergebener Name ist dort eine Eingabe und kein Fehler des Betriebs, und
 * die Maske soll sagen, was zu tun ist, statt "konnte nicht angelegt werden".
 *
 * Warum hier und nicht je Controller: Die Prüfung stand in vier Fassungen im
 * Code, in zwei verschiedenen Schreibweisen (`=== '23000'` und `== 23000`), und
 * dreimal als eigene Konstante `DUPLICATE_KEY`. Der Zustandscode ist eine
 * Eigenschaft der Datenbank, nicht des Sponsorings oder der Terminarten.
 *
 * `23000` ist die Klasse "integrity constraint violation" - beim Anlegen über
 * ein Formular mit genau einem eindeutigen Index ist das der vergebene Name.
 * Verletzt eine Tabelle mehrere Zusicherungen, trägt die Antwort an die
 * anfragende Person diese Unterscheidung nicht; dann gehört die Prüfung an die
 * Stelle, die weiß, welche gemeint ist.
 */
final class DuplicateKeyError
{
    /** SQLSTATE der verletzten Zusicherung, wie MySQL es für einen doppelten Schlüssel meldet. */
    private const SQLSTATE = '23000';

    /**
     * Der Code wird als Zeichenkette verglichen: PDO trägt SQLSTATE als
     * Zeichenkette, Illuminates QueryException gibt ihn weiter, und ein
     * Vergleich gegen die Zahl `23000` hätte jeden nicht-numerischen Code still
     * zu 0 gemacht.
     */
    public static function matches(Throwable $exception): bool
    {
        return (string) $exception->getCode() === self::SQLSTATE;
    }
}
