<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ein Newsletter überlebt die Löschung seines Verfassers.
 *
 * `newsletters.created_by`, `newsletter_templates.created_by` und
 * `newsletter_archive.user_id` verwiesen ohne `ON DELETE` auf `users`, also mit
 * RESTRICT - die Datenbank hätte das Löschen eines Mitglieds abgewiesen, sobald
 * es je einen Newsletter, eine Vorlage oder einen Empfang hinterlassen hat.
 * 20261123140000 hat dieselbe Lage für `tasks` aufgelöst und die beiden
 * `created_by` dabei ausdrücklich als die verbliebenen RESTRICT-Fälle benannt;
 * das Archiv kam im Review-Lauf 97 dazu, entschieden in der Nacharbeit.
 *
 * Dass es keine Absicht war, zeigt dieselbe Tabelle: `newsletters.locked_by`
 * trägt längst ON DELETE SET NULL.
 *
 * Heute fällt nichts davon auf, weil Mitglieder nur archiviert werden - es gibt
 * keinen Aufrufer für `UserPersistence::delete()`. Die Methode steht aber bereit
 * und ist im Kommentar ausdrücklich für eine später ergänzte DSGVO-Löschung
 * vorgesehen. In dem Augenblick wäre die Löschung an der Datenbank gescheitert,
 * und zwar erst am Ende eines Vorgangs, der vorher schon anderes entfernt hat.
 *
 * Zwei verschiedene Regeln, weil die Zeilen Verschiedenes sind:
 *
 * - `created_by` wird nullbar mit SET NULL. Der Newsletter gehört dem Chor, nicht
 *   seinem Verfasser; nach der Löschung steht dort NULL und damit "unbekannt",
 *   was genau der Lage entspricht. Die Anzeige trägt das schon: Die Übersicht und
 *   die Detailseite gehen über `person_name`, das für NULL die leere Zeichenkette
 *   liefert, und `NewsletterController` prüft an der Empfängerliste ohnehin
 *   ausdrücklich auf NULL.
 * - `newsletter_archive.user_id` bekommt CASCADE. Die Zeile ist die Bestätigung,
 *   dass dieses Mitglied diesen Newsletter bekommen hat, und trägt dazu seine
 *   E-Mail-Adresse. Ohne das Mitglied hat sie keinen Gegenstand - und eine
 *   DSGVO-Löschung muss gerade diese Adresse mitnehmen. Gelesen wird das Archiv
 *   nur je Mitglied (Dashboard, Empfängerliste eines Newsletters), nicht als
 *   Reichweitenzahl, die dadurch schrumpfen würde.
 *
 * Verworfen wurde der Weg des Finanzjournals: dort hält ein Namensschnappschuss
 * (20260901121000) den Verfasser über die Löschung hinaus lesbar. Das Journal
 * braucht das wegen § 131 BAO; an einem Newsletter hängt keine vergleichbare
 * Nachweispflicht, und zwei zusätzliche Spalten je Tabelle wären Aufwand für
 * eine Auskunft, die niemand einfordert.
 */
final class KeepNewslettersWhenTheirCreatorIsDeleted extends AbstractMigration
{
    private const NEWSLETTER_CONSTRAINT = 'newsletters_creator_fk';

    private const TEMPLATE_CONSTRAINT = 'newsletter_templates_creator_fk';

    private const ARCHIVE_CONSTRAINT = 'newsletter_archive_recipient_fk';

    /**
     * Was der Rückbau nicht unterbringt: ein Newsletter ohne Verfasser. Genau
     * der entsteht erst durch diese Migration, und die Spalte wieder auf NOT
     * NULL zu stellen hieße, ihm einen beliebigen Verfasser zu geben oder ihn zu
     * verlieren. Die Abfrage steht als Konstante, damit
     * `DestructiveMigrationGuardTest` genau die prüft, die auch läuft.
     */
    public const AUTHORLESS_NEWSLETTERS_SQL =
        'SELECT COUNT(*) AS rows_left FROM newsletters WHERE created_by IS NULL';

    /** Dasselbe für die Vorlagen. */
    public const AUTHORLESS_TEMPLATES_SQL =
        'SELECT COUNT(*) AS rows_left FROM newsletter_templates WHERE created_by IS NULL';

    public function up(): void
    {
        // Erst der Fremdschlüssel, dann die Spalte: MySQL lässt die Nullbarkeit
        // einer gebundenen Spalte nicht ändern, solange die Regel darauf steht.
        $this->table('newsletters')->dropForeignKey('created_by')->update();
        $this->table('newsletters')
            ->changeColumn('created_by', 'integer', ['null' => true, 'signed' => true])
            ->update();
        // users.id stammt aus der SQL-Zeit und ist int(11) signed - deshalb hier
        // kein 'signed' => false, siehe /phinx-migration.
        $this->table('newsletters')
            ->addForeignKey('created_by', 'users', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => self::NEWSLETTER_CONSTRAINT,
            ])
            ->update();

        $this->table('newsletter_templates')->dropForeignKey('created_by')->update();
        $this->table('newsletter_templates')
            ->changeColumn('created_by', 'integer', ['null' => true, 'signed' => true])
            ->update();
        $this->table('newsletter_templates')
            ->addForeignKey('created_by', 'users', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => self::TEMPLATE_CONSTRAINT,
            ])
            ->update();

        // Das Archiv behält seine Pflichtspalte: Eine Empfangsbestätigung ohne
        // Empfänger gibt es nicht, sie geht mit ihm.
        $this->table('newsletter_archive')->dropForeignKey('user_id')->update();
        $this->table('newsletter_archive')
            ->addForeignKey('user_id', 'users', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => self::ARCHIVE_CONSTRAINT,
            ])
            ->update();
    }

    public function down(): void
    {
        // Vollständigkeitsprüfung vor der Verengung: Ein Newsletter oder eine
        // Vorlage ohne Verfasser passt in die alte Spalte nicht mehr hinein.
        $newsletters = (int) ($this->fetchRow(self::AUTHORLESS_NEWSLETTERS_SQL)['rows_left'] ?? 0);
        $templates = (int) ($this->fetchRow(self::AUTHORLESS_TEMPLATES_SQL)['rows_left'] ?? 0);

        if ($newsletters > 0 || $templates > 0) {
            throw new RuntimeException(sprintf(
                'Rückbau abgebrochen: %d Newsletter und %d Vorlage(n) ohne Verfasser. Das passt '
                . 'nicht in die wieder verpflichtenden Spalten - erst von Hand einen Verfasser '
                . 'eintragen oder die Zeilen bewusst selbst entfernen.',
                $newsletters,
                $templates
            ));
        }

        $this->table('newsletter_archive')->dropForeignKey('user_id')->update();
        $this->table('newsletter_archive')
            ->addForeignKey('user_id', 'users', 'id', [
                'update' => 'NO_ACTION',
                'constraint' => self::ARCHIVE_CONSTRAINT,
            ])
            ->update();

        $this->table('newsletter_templates')->dropForeignKey('created_by')->update();
        $this->table('newsletter_templates')
            ->changeColumn('created_by', 'integer', ['null' => false, 'signed' => true])
            ->update();
        $this->table('newsletter_templates')
            ->addForeignKey('created_by', 'users', 'id', [
                'update' => 'NO_ACTION',
                'constraint' => self::TEMPLATE_CONSTRAINT,
            ])
            ->update();

        $this->table('newsletters')->dropForeignKey('created_by')->update();
        $this->table('newsletters')
            ->changeColumn('created_by', 'integer', ['null' => false, 'signed' => true])
            ->update();
        $this->table('newsletters')
            ->addForeignKey('created_by', 'users', 'id', [
                'update' => 'NO_ACTION',
                'constraint' => self::NEWSLETTER_CONSTRAINT,
            ])
            ->update();
    }
}
