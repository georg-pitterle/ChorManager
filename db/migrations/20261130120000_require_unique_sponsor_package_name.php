<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Der Name eines Sponsoring-Pakets wird eindeutig.
 *
 * `sponsor_packages.name` trug keinen eindeutigen Index, und das Formular
 * prüfte nichts: Zwei Pakete "Gold" waren anlegbar. Im Auswahlfeld einer
 * Sponsoring-Vereinbarung steht vom Paket nur sein Name - die beiden sind dort
 * nicht zu unterscheiden, und welchen Mindestbetrag und welche Gegenleistungen
 * die Vereinbarung erbt, hängt dann davon ab, welches man zufällig erwischt.
 *
 * Damit trägt die letzte Stammdatentabelle mit Namen die Zusicherung:
 * `voice_groups`, `sub_voices`, `repertoire_categories`, `finance_accounts`,
 * `finance_groups`, `sponsor_categories` und seit 20261123120000 bzw.
 * 20261123130000 auch `roles` und `event_types` tragen sie längst.
 *
 * `projects.name` bleibt bewusst frei und ist damit die einzige Ausnahme: Ein
 * Chor kann ein "Adventkonzert" jedes Jahr als eigenes Projekt führen, und dort
 * unterscheiden Zeitraum und Beschreibung, nicht der Name. Gefunden im
 * Review-Lauf 90, beides so entschieden in der Nacharbeit dazu.
 *
 * Die Kollation `utf8mb4_unicode_ci` unterscheidet Groß- und Kleinschreibung
 * nicht: "Gold" und "gold" gelten damit als derselbe Name. Das ist gewollt und
 * entspricht der Begründung in 20261023120000.
 */
final class RequireUniqueSponsorPackageName extends AbstractMigration
{
    /**
     * Die Namen, die mehrfach vorkommen. Zusammengeführt wird nicht: An einem
     * Paket hängen Vereinbarungen, Gegenleistungen und Leistungen des Sponsors,
     * und welches der beiden gelten soll, sagt der Datenbestand nicht. Dasselbe
     * Vorgehen wie in 20261123130000, 20261123120000 und 20261004090400.
     */
    private const DUPLICATE_NAMES_SQL =
        'SELECT name, COUNT(*) AS copies FROM sponsor_packages GROUP BY name HAVING copies > 1 ORDER BY name';

    private const INDEX_NAME = 'uq_sponsor_packages_name';

    public function up(): void
    {
        $duplicates = $this->fetchAll(self::DUPLICATE_NAMES_SQL);

        if ($duplicates !== []) {
            throw new RuntimeException(sprintf(
                'Eindeutiger Index auf sponsor_packages.name nicht angelegt: %s kommen mehrfach vor. '
                . 'Die betroffenen Pakete zuerst von Hand umbenennen oder zusammenführen - '
                . 'welches davon gelten soll, sagt der Datenbestand nicht.',
                implode(', ', array_map(
                    static fn (array $row): string => sprintf('"%s" (%dx)', $row['name'], (int) $row['copies']),
                    $duplicates
                ))
            ));
        }

        $this->table('sponsor_packages')
            ->addIndex(['name'], ['unique' => true, 'name' => self::INDEX_NAME])
            ->update();
    }

    public function down(): void
    {
        $this->table('sponsor_packages')
            ->removeIndexByName(self::INDEX_NAME)
            ->update();
    }
}
