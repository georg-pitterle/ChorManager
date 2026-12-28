<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ein Glocken-Eintrag hängt an seinem Kommentar - jetzt auch in der Datenbank.
 *
 * `user_notifications.comment_id` zeigt seit 20261005090000 auf `comments.id`,
 * hatte aber keinen Fremdschlüssel. Dass ein gelöschter Kommentar seine
 * Einträge mitnimmt, hing damit allein an der Anwendung
 * (`InAppNotificationStore::deleteForComment()` für die einzelne Bemerkung,
 * `EntityCleanupService` für das ganze Objekt). Heute gibt es genau einen
 * Löschweg, erreichbar war also nichts - aber der Eintrag trägt die erste Zeile
 * des Kommentars als `body`, und ein zweiter Löschweg liesse diesen Text in der
 * Glocke aller Beteiligten lesbar stehen, obwohl die Zeile in `comments` längst
 * weg ist. Gefunden im rotierenden Review-Lauf 118.
 *
 * ## Warum die Begründung von damals nicht trägt
 *
 * 20261005090000 schrieb sich den fehlenden Fremdschlüssel als Absicht auf:
 * "weil `comments` polymorph an Termin und Aufgabe hängt und schon heute ohne
 * Kaskade gelöscht wird". Das erste stimmt, trifft aber die falsche Seite: Die
 * Polymorphie sitzt in `comments.entity_type`/`entity_id`, nicht im
 * Primärschlüssel - auf `comments.id` zu verweisen ist eindeutig. Das zweite
 * beschreibt genau das, was die Kaskade abnimmt. Der Kopf der alten Migration
 * ist deshalb richtiggestellt, damit nicht zwei Stellen Verschiedenes behaupten.
 *
 * ## Warum CASCADE und nicht SET NULL
 *
 * Ohne seinen Kommentar hat der Eintrag nichts mehr, worauf sein Link zeigt -
 * ein Verweis ins Leere in der Glocke. Genau das tut `deleteForComment()`
 * heute schon; die Kaskade schreibt es nur fest.
 *
 * ## Verwaiste Einträge
 *
 * Vor dem Fremdschlüssel bekommen Einträge, deren Kommentar es nicht mehr gibt,
 * `comment_id = NULL`. Bewusst nicht gelöscht: Titel, Link und Lesestatus
 * stehen in keiner anderen Tabelle, und der Eintrag bleibt ohne seinen Verweis
 * benutzbar. `0` als Kennung fällt unter dieselbe Regel, deshalb `NOT EXISTS`
 * statt eines Vergleichs mit einer Liste.
 *
 * Wächter: `SchemaConstraintFeatureTest` prüft den Fremdschlüssel und lässt die
 * Datenbank einen Kommentar samt Eintrag wirklich löschen.
 */
final class LinkNotificationsToTheirComment extends AbstractMigration
{
    private const FOREIGN_KEY = 'fk_user_notifications_comment';

    private const ORPHANS_SQL = <<<'SQL'
        UPDATE user_notifications n
        SET n.comment_id = NULL
        WHERE n.comment_id IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM comments c WHERE c.id = n.comment_id)
        SQL;

    public function up(): void
    {
        // Vor dem Fremdschlüssel, sonst weist MySQL ihn mit errno 1452 ab.
        // Kein destruktiver Schritt: Die Zeilen bleiben, nur ihr Verweis auf
        // einen nicht mehr vorhandenen Kommentar fällt weg.
        $this->execute(self::ORPHANS_SQL);

        // comments.id stammt aus der SQL-Zeit und ist signed - die vorhandene
        // Spalte comment_id ist es ebenfalls, beide passen also zusammen.
        // idx_user_notifications_comment deckt den Fremdschlüssel bereits.
        $this->table('user_notifications')
            ->addForeignKey('comment_id', 'comments', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => self::FOREIGN_KEY,
            ])
            ->update();
    }

    public function down(): void
    {
        // Keine Zählung nötig: Es geht keine Zeile verloren, nur die Zusicherung.
        // Die auf NULL gesetzten Verweise kommen nicht zurück - wohin sie zeigten,
        // sagt der Datenbestand nicht mehr, und der Kommentar dazu ist ohnehin weg.
        $this->table('user_notifications')
            ->dropForeignKey('comment_id', self::FOREIGN_KEY)
            ->update();
    }
}
