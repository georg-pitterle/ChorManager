<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Formats person names according to the globally configured display order.
 */
class NameFormatterService
{
    public const FORMAT_FIRST_LAST = 'first_last';
    public const FORMAT_LAST_FIRST = 'last_first';
    public const DEFAULT_FORMAT = self::FORMAT_FIRST_LAST;

    private string $format;

    public function __construct(?string $format = null)
    {
        $this->format = self::normalizeFormat($format);
    }

    public static function normalizeFormat(?string $format): string
    {
        $candidate = strtolower(trim((string) $format));
        $allowed = [self::FORMAT_FIRST_LAST, self::FORMAT_LAST_FIRST];

        return in_array($candidate, $allowed, true) ? $candidate : self::DEFAULT_FORMAT;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function format(?string $firstName, ?string $lastName): string
    {
        $first = trim((string) $firstName);
        $last = trim((string) $lastName);

        if ($first === '') {
            return $last;
        }

        if ($last === '') {
            return $first;
        }

        return $this->format === self::FORMAT_LAST_FIRST
            ? $last . ', ' . $first
            : $first . ' ' . $last;
    }

    /**
     * Accepts Eloquent models, plain objects and arrays with first_name/last_name keys.
     */
    public function formatPerson(mixed $person): string
    {
        if (is_array($person)) {
            return $this->format($person['first_name'] ?? null, $person['last_name'] ?? null);
        }

        if (is_object($person)) {
            return $this->format($person->first_name ?? null, $person->last_name ?? null);
        }

        return '';
    }

    /**
     * Column order for ORDER BY chains and collection sorts.
     *
     * Die Kennung bricht den Gleichstand und steht deshalb als letzter Schlüssel
     * dabei: Zwei Mitglieder mit gleichem Vor- und Nachnamen - in einem Chor keine
     * Seltenheit - überließen die Reihenfolge sonst dem Treiber, und dieselbe
     * Liste stand zwischen zwei Aufrufen verschieden herum. Dieselbe Entscheidung
     * wie bei SongQuery::forIndex(), ProgramQuery::forOverview() und
     * VoiceGroupListQuery::listsForVoiceGroups(); die Namensreihenfolge war die
     * letzte im Projekt ohne Gleichstandsbrecher.
     *
     * Hier und nicht in applyNameOrder(): Die beiden Sammlungs-Sortierungen
     * (AttendanceController, RegistrationController) gehen allein über diese
     * Liste. Ergänzte die Abfrage-Methode die Kennung für sich, sortierte
     * dieselbe Personenliste je nach Seite anders - also genau zwei Antworten auf
     * eine Frage, und die zweite außerhalb jeder Prüfung.
     *
     * Die Spalte ist unqualifiziert wie die beiden Namensspalten. Das trägt auch
     * über Relationen (TaskController sortiert `$project->users()`): Die
     * Pivot-Tabellen `project_users`, `user_voice_groups` und `user_roles` führen
     * keine Spalte `id`, der Name bleibt damit eindeutig.
     *
     * @return array<int, string>
     */
    public function orderColumns(): array
    {
        $names = $this->format === self::FORMAT_LAST_FIRST
            ? ['last_name', 'first_name']
            : ['first_name', 'last_name'];

        return [...$names, 'id'];
    }

    /**
     * Hängt die konfigurierte Namensreihenfolge an eine Abfrage.
     *
     * Die Schleife dahinter stand neunmal wortgleich im Code - zweimal in
     * src/Queries, siebenmal in src/Controllers. Eine davon zu ändern und die
     * übrigen stehen zu lassen war jederzeit möglich, und genau das soll die
     * eine Stelle hier künftig verhindern.
     *
     * Angenommen wird alles, was orderBy() versteht: Eloquent-Builder,
     * Query-Builder und Relationen - TaskController sortiert $project->users().
     * Zurück kommt dasselbe Objekt, damit sich der Aufruf in eine Kette fügt.
     *
     * @template TQuery of Builder|Relation
     * @param TQuery $query
     * @return TQuery dasselbe Objekt
     */
    public function applyNameOrder(Builder|Relation $query): Builder|Relation
    {
        foreach ($this->orderColumns() as $column) {
            $query->orderBy($column);
        }

        return $query;
    }
}
