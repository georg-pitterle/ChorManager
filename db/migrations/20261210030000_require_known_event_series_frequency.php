<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * `event_series.frequency` wird ein ENUM.
 *
 * Die Spalte war ein `varchar(20)` mit vier gültigen Werten, während jede
 * vergleichbare Vokabularspalte im Projekt ein ENUM ist. Genannt wurden die
 * Werte an vier Stellen - `EventSeriesInput::FREQUENCIES`,
 * `EventRecurrenceService::FREQUENCY_*`, vier `<option>`-Werte in
 * `events/index.twig` und ein Vergleich auf `weekly` in `public/js/events.js` -,
 * aber an keiner, die die Spalte bewacht: Am Modell `EventSeries` stand keine
 * Liste, deshalb ging `ModelSchemaConsistencyTest` über die Spalte hinweg.
 *
 * Gleicher Befund und gleiche Begründung wie bei `attendance.status` in
 * 20261022120000 und `song_resources.resource_type` in 20261029120000. Der
 * Unterschied ist, was ein Tippfehler hier angerichtet hätte: Nicht eine Zeile,
 * die keine Leseseite findet, sondern eine falsche Serie.
 * `EventRecurrenceService::occurrences()` legt über seinen `default`-Zweig jeden
 * unbekannten Takt als Wochentakt aus - aus "monthy" wären wöchentliche Termine
 * geworden, lautlos und bis zur Obergrenze von 500.
 *
 * Aufgefallen im rotierenden Review-Lauf 100, entschieden in der Nacharbeit
 * dazu.
 */
final class RequireKnownEventSeriesFrequency extends AbstractMigration
{
    /** Die vier zulässigen Takte, wie `EventSeries::FREQUENCIES` sie nennt. */
    private const FREQUENCIES = "'daily','weekly','monthly','yearly'";

    /**
     * Zählt die Serien, die einen anderen Takt tragen.
     *
     * Steht als Konstante bereit, damit DestructiveMigrationGuardTest genau die
     * Anweisung prüfen kann, die hier auch ausgeführt wird - gleiches Muster wie
     * RequireKnownSongResourceType::UNKNOWN_TYPES_SQL.
     */
    public const UNKNOWN_FREQUENCIES_SQL = <<<'SQL'
        SELECT COUNT(*) AS unknown_frequencies
        FROM event_series
        WHERE frequency NOT IN ('daily', 'weekly', 'monthly', 'yearly')
        SQL;

    public function up(): void
    {
        // Prüfung vor dem verengenden Schritt: Einen Takt, den das ENUM nicht
        // kennt, weist das ALTER nicht ab, sondern macht ihn je nach Modus zur
        // leeren Zeichenkette. Die Serie hinge danach an keinem Takt mehr, und
        // ihre Folgetermine wären nicht mehr fortzuschreiben. Der Lauf bricht
        // deshalb ab und nennt die Zahl, statt die Zeilen zu verbiegen.
        $unknown = (int) ($this->fetchRow(self::UNKNOWN_FREQUENCIES_SQL)['unknown_frequencies'] ?? 0);

        if ($unknown > 0) {
            throw new RuntimeException(sprintf(
                'Umstellung abgebrochen: %d Terminserie(n) tragen einen Takt außerhalb von '
                    . 'daily, weekly, monthly, yearly. Das ENUM würde sie zur leeren Zeichenkette '
                    . 'machen. Diese Zeilen zuerst bewusst selbst richten.',
                $unknown
            ));
        }

        $this->execute(
            'ALTER TABLE event_series MODIFY frequency ENUM(' . self::FREQUENCIES . ') NOT NULL'
        );
    }

    public function down(): void
    {
        // Keine Prüfung nötig: Der Rückbau weitet die Spalte und nimmt jeden
        // Wert mit, der im ENUM stand.
        $this->execute('ALTER TABLE event_series MODIFY frequency VARCHAR(20) NOT NULL');
    }
}
