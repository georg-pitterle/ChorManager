<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ein Wert für die Sicherheitsmeldungen an ein Konto.
 *
 * Anlass ist der Hinweis an die bisherige Adresse, wenn ein Mitglied seine
 * E-Mail-Adresse ändert (Antwort 1B aus Review-Lauf 112). Eine solche Mail
 * gehört in keine der bestehenden Arten: `notification` steht für die Anlässe
 * der Glocke, und die sind je Mitglied abschaltbar und an ihr Modul gebunden -
 * eine Sicherheitsmeldung darf beides nicht sein. `password_reset` wiederum
 * zählt zu MailQueue::SECRET_BODY_MAIL_TYPES, dessen Text nach der Zustellung
 * gelöscht wird, weil er einen Einmal-Link trägt; hier steht kein Geheimnis im
 * Text, und der Verlauf soll nachlesbar bleiben.
 *
 * Bewusst eine Art für alle Sicherheitsmeldungen und nicht eine je Anlass: Der
 * Anlass steht in `payload_json` unter `security_event`, genau wie bei
 * `notification` der `notification_type` (siehe 20260830142000).
 *
 * `'null' => false` steht in beiden Richtungen ausdrücklich dabei:
 * `changeColumn()` schreibt die Spalte komplett neu, und was nicht mitgegeben
 * wird, fällt weg. 20261019130000 hat `mail_type` auf `NOT NULL` gesetzt; ohne
 * die Angabe hier wäre die Spalte wieder nullbar gewesen - gemeldet von
 * `Tests\Feature\RequiredColumnsAreNotNullableFeatureTest`. Dieselbe Falle
 * steht als Warnung schon im Kopf von 20261019130000.
 */
final class AddSecurityNoticeToMailTypeEnum extends AbstractMigration
{
    private const WITH_SECURITY_NOTICE = [
        'newsletter',
        'invitation',
        'password_reset',
        'registration_reminder',
        'notification',
        'security_notice',
    ];

    private const WITHOUT_SECURITY_NOTICE = [
        'newsletter',
        'invitation',
        'password_reset',
        'registration_reminder',
        'notification',
    ];

    public function up(): void
    {
        $this->table('mail_queue')
            ->changeColumn('mail_type', 'enum', ['values' => self::WITH_SECURITY_NOTICE, 'null' => false])
            ->update();
    }

    public function down(): void
    {
        // Wie die Vorgänger 20260719180000 und 20260830142000 auf 'invitation'
        // zurück: eine gerichtete Systemmail an eine einzelne Person, die nicht
        // in die Abmeldelogik des Newsletters geraten darf. Kein Inhalt geht
        // dabei verloren, nur die Unterscheidung der Art - der Anlass bleibt in
        // `payload_json` unter `security_event` stehen.
        $this->execute(
            "UPDATE mail_queue
            SET mail_type = 'invitation'
            WHERE mail_type = 'security_notice'"
        );

        $this->table('mail_queue')
            ->changeColumn('mail_type', 'enum', ['values' => self::WITHOUT_SECURITY_NOTICE, 'null' => false])
            ->update();
    }
}
