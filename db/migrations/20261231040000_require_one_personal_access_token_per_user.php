<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Je Person genau ein Kalender-Abo und ein Noten-Ordner-Token.
 *
 * Beide Dienste stellen dasselbe aus: einen dauerhaften Zufallswert, der statt des
 * Kontopassworts in einem Gerät stehen bleibt (`PersonalAccessTokenService`). Dass es
 * davon je Person genau eine Zeile gibt, ist keine Ordnungsfrage, sondern die Zusage,
 * auf der das Erneuern beruht: Ein erneuertes Token sperrt jedes Gerät aus, auf dem
 * noch das alte steht - das ist der Weg, ein verlorenes Tablet loszuwerden.
 *
 * Gehalten hat diese Zusage bis hierher allein der Code. Die Spalte `user_id` trug nur
 * einen gewöhnlichen Index, der allein den Fremdschlüssel gedeckt hat. Zwei
 * gleichzeitige Erneuerungen - zwei Klicks, zwei Tabs - konnten damit zwei Zeilen
 * hinterlassen, und dann gelten zwei Token parallel: Das Erneuern hätte das verlorene
 * Gerät nicht mehr sicher ausgesperrt, und niemandem wäre etwas aufgefallen.
 *
 * Aufgefallen im rotierenden Review-Lauf 120, entschieden in der Nacharbeit zu
 * Lauf 121 (Antwort 3a).
 *
 * Der eindeutige Index deckt den Fremdschlüssel mit ab - MySQL verlangt dafür einen
 * Index, in dem die Spalte an erster Stelle steht. Der gewöhnliche daneben
 * beantwortet danach keine Abfrage mehr, die der eindeutige nicht auch beantwortet,
 * und kostet nur noch Pflege bei jedem Schreibvorgang; er fällt deshalb weg, wie in
 * 20260901120000 und 20260914120000.
 */
final class RequireOnePersonalAccessTokenPerUser extends AbstractMigration
{
    /** "tabelle" => [neuer eindeutiger Index, bisheriger gewöhnlicher Index] */
    private const INDEXES = [
        'calendar_subscription_tokens' => [
            'calendar_subscription_tokens_user_unique',
            'user_id',
        ],
        'webdav_access_tokens' => [
            'webdav_access_tokens_user_unique',
            'user_id',
        ],
    ];

    public function up(): void
    {
        // Die Prüfung steht vor der Schemaänderung. Liefe sie danach, hätte MySQL den
        // Index-Aufbau schon mit einem wortkargen "Duplicate entry" abgelehnt, und der
        // Betreiber wüsste nicht, wie viele Konten er anfassen muss. Gelöscht wird
        // hier bewusst nichts: Welche der doppelten Zeilen die gültige ist, weiß nur,
        // wer die Geräte kennt.
        foreach (array_keys(self::INDEXES) as $table) {
            $this->guardAgainstDuplicates($table);
        }

        foreach (self::INDEXES as $table => [$uniqueIndex, $redundantIndex]) {
            // Erst der eindeutige, dann der gewöhnliche weg: Dazwischen darf der
            // Fremdschlüssel auf `user_id` nie ohne deckenden Index dastehen, sonst
            // lehnt MySQL das Entfernen ab. Dieselbe Reihenfolge wie in 20260914120000.
            $this->table($table)
                ->addIndex(['user_id'], ['unique' => true, 'name' => $uniqueIndex])
                ->update();

            $this->table($table)
                ->removeIndexByName($redundantIndex)
                ->update();
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => [$uniqueIndex, $redundantIndex]) {
            $this->table($table)
                ->addIndex(['user_id'], ['name' => $redundantIndex])
                ->update();

            $this->table($table)
                ->removeIndexByName($uniqueIndex)
                ->update();
        }
    }

    /**
     * Bricht ab, solange ein Konto mehr als eine Zeile trägt.
     */
    private function guardAgainstDuplicates(string $table): void
    {
        $duplicates = (int) ($this->fetchRow(
            'SELECT COUNT(*) AS duplicates FROM ('
                . 'SELECT user_id FROM `' . $table . '` GROUP BY user_id HAVING COUNT(*) > 1'
                . ') AS doubled'
        )['duplicates'] ?? 0);

        if ($duplicates > 0) {
            throw new RuntimeException(sprintf(
                'In %s tragen %d Konto/Konten mehr als ein Token. Dort zuerst von Hand '
                    . 'auf eine Zeile bringen (die jüngste behalten), sonst kann der '
                    . 'eindeutige Index nicht gesetzt werden.',
                $table,
                $duplicates
            ));
        }
    }
}
