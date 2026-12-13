<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Schlüssel-Wert-Speicher der Anwendung: Name, Farbe, Logo, Namensformat,
 * Log-Stufe, die Einstellungen der Mail-Warteschlange und die Erinnerungen.
 *
 * Nicht zu verwechseln mit `Setting` (`settings`), das nur die drei
 * Finanz-Schlüssel führt. Die Trennung sieht wie eine Doppelung aus, ist aber
 * Absicht - die Begründung steht bei `Setting`, damit sie an der Tabelle
 * steht, deren Zeilen gesperrt werden.
 */
class AppSetting extends Model
{
    /**
     * Die Schlüssel dieser Tabelle. Sie standen bis zur Nacharbeit zu Lauf 100
     * nur als Prosa im Klassenkommentar darüber und als Zeichenketten in
     * einundzwanzig Dateien - vom AppSettingController über die beiden
     * Erinnerungen und die Warteschlange bis in den Seed. Nach
     * `instructions/naming.md` ist ein im Code adressierter Konfig-Key ein
     * Bezeichner; benannt wird er deshalb hier, an der Tabelle, zu der er
     * gehört.
     *
     * Das ist nicht bloß Ordnung: Der leere gegen den fehlenden Eintrag lief
     * schon einmal auseinander (siehe `text()` weiter unten), und zwei
     * Schlüssel, die sich um einen Buchstaben unterscheiden, fallen an keiner
     * Stelle auf - weder `putText()` noch `text()` können einen unbekannten
     * Schlüssel von einem leeren unterscheiden. Ein Vertipper auf der
     * Schreibseite legt einfach eine zweite Zeile an, und die Leseseite nimmt
     * weiter ihren Ersatzwert.
     *
     * Die Vorlagen bleiben außen vor: Sie lesen die Twig-Global `app_settings`
     * als Zuordnung (`app_settings.app_name`), und Twig kommt an eine
     * PHP-Konstante nicht heran. Gemeint ist diese Liste also für PHP.
     */
    public const KEY_APP_NAME = 'app_name';
    public const KEY_APP_LOGO = 'app_logo';
    public const KEY_PRIMARY_COLOR = 'primary_color';
    public const KEY_NAME_DISPLAY_FORMAT = 'name_display_format';
    public const KEY_LOG_LEVEL = 'log_level';
    public const KEY_LOG_DB_WRITES = 'log_db_writes';
    /** Sitzungsgrenze der ganzen Installation - nicht die eines Kontos (`users.sessions_valid_after`). */
    public const KEY_SESSION_VALID_AFTER = 'session_valid_after';
    public const KEY_MAILQUEUE_BATCH_SIZE = 'mailqueue_batch_size';
    public const KEY_MAILQUEUE_TRIGGER_MODE = 'mailqueue_trigger_mode';
    public const KEY_MAILQUEUE_OPPORTUNISTIC_RATE_LIMIT = 'mailqueue_opportunistic_rate_limit';
    public const KEY_REGISTRATION_REMINDER_DAYS_BEFORE = 'registration_reminder_days_before';
    public const KEY_NOTIFICATION_TASK_DUE_DAYS_BEFORE = 'notification_task_due_days_before';
    public const KEY_NOTIFICATION_SPONSORING_FOLLOW_UP_DAYS_BEFORE = 'notification_sponsoring_follow_up_days_before';
    /**
     * Die Merkzettel der nebenbei erledigten Arbeiten: Wann hat der letzte Lauf
     * stattgefunden? `OpportunisticRunGate::tryClaim()` schreibt sie, und erst
     * sie verhindern, dass jeder Seitenaufruf die Warteschlange und die beiden
     * Erinnerungen erneut anstösst.
     *
     * Sie standen in der jeweiligen Middleware - zweimal als Rückgabewert einer
     * `markerKey()`-Methode, einmal als eigene Konstante. Das war nicht falsch,
     * aber es verteilte die Schlüssel einer Tabelle auf drei Dateien, und
     * keiner davon war an `app_settings` zu erkennen.
     */
    public const KEY_MAILQUEUE_LAST_OPPORTUNISTIC_RUN_AT = 'mailqueue_last_opportunistic_run_at';
    public const KEY_NOTIFICATION_REMINDER_LAST_CHECK_AT = 'notification_reminder_last_check_at';
    public const KEY_REGISTRATION_REMINDER_LAST_CHECK_AT = 'registration_reminder_last_check_at';

    public const KEY_SPONSORING_VIDEO_ADMIN = 'sponsoring_video_admin';
    public const KEY_SPONSORING_VIDEO_MEMBER = 'sponsoring_video_member';
    public const KEY_SPONSORING_VIDEO_MEMBER_PORTRAIT = 'sponsoring_video_member_portrait';

    /**
     * Alle festen Schlüssel, für den Wächter. `SettingKeysAreNamedFeatureTest`
     * hält damit zusammen, was im Code adressiert wird und was benannt ist.
     *
     * Nicht aufgezählt sind die Schalter je Benachrichtigungs-Anlass: Sie
     * heißen `notification_<anlass>_enabled` und entstehen aus
     * `App\Util\NotificationType::settingKey()`. Eine Aufzählung daneben wäre
     * genau die Doppelung, die diese Liste abschafft - die Anlässe stehen in
     * `NotificationType`, und ihre Schlüssel folgen daraus. Der Wächter nimmt
     * sie deshalb über denselben Erzeuger dazu.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::KEY_APP_NAME,
        self::KEY_APP_LOGO,
        self::KEY_PRIMARY_COLOR,
        self::KEY_NAME_DISPLAY_FORMAT,
        self::KEY_LOG_LEVEL,
        self::KEY_LOG_DB_WRITES,
        self::KEY_SESSION_VALID_AFTER,
        self::KEY_MAILQUEUE_BATCH_SIZE,
        self::KEY_MAILQUEUE_TRIGGER_MODE,
        self::KEY_MAILQUEUE_OPPORTUNISTIC_RATE_LIMIT,
        self::KEY_REGISTRATION_REMINDER_DAYS_BEFORE,
        self::KEY_NOTIFICATION_TASK_DUE_DAYS_BEFORE,
        self::KEY_NOTIFICATION_SPONSORING_FOLLOW_UP_DAYS_BEFORE,
        self::KEY_MAILQUEUE_LAST_OPPORTUNISTIC_RUN_AT,
        self::KEY_NOTIFICATION_REMINDER_LAST_CHECK_AT,
        self::KEY_REGISTRATION_REMINDER_LAST_CHECK_AT,
        self::KEY_SPONSORING_VIDEO_ADMIN,
        self::KEY_SPONSORING_VIDEO_MEMBER,
        self::KEY_SPONSORING_VIDEO_MEMBER_PORTRAIT,
    ];

    protected $table = 'app_settings';
    protected $primaryKey = 'setting_key';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'setting_key',
        'setting_value',
        'binary_content',
        'mime_type'
    ];

    /**
     * Das Logo liegt als BLOB in der Spalte. Gleiche Begründung wie bei
     * `Attachment::$hidden`: In einer Logzeile oder einer Fehlerausgabe, die ein
     * Modell mitschreibt, sprengt der Inhalt jede Zeile im Container-Log.
     *
     * Auf `$setting->binary_content` wirkt sich das nicht aus - AppSettingController
     * und MailBranding lesen die Eigenschaft direkt.
     *
     * @var list<string>
     */
    protected $hidden = [
        'binary_content',
    ];

    /**
     * Alle Einstellungen als `setting_key => setting_value`, ohne das Logo.
     *
     * Das Gegenstück zu `putText()` auf der Leseseite, und aus demselben Grund
     * am Modell: Die beiden Aufrufer - die Twig-Global `app_settings` in
     * `Dependencies.php` und `AppSettingController::index()` für das Formular -
     * brauchen genau diese zwei Spalten und riefen beide
     * `AppSetting::all()->pluck(...)`.
     *
     * Der Unterschied liegt im `all()`: Es führt die Abfrage als `select *`
     * aus und gibt eine Collection zurück, die Spaltenwahl von `pluck()`
     * findet also erst im Speicher statt - das Logo ist da längst geladen. Der
     * Upload lässt 2 MB zu (`UploadValidator::validateImageSize()`), und die
     * Twig-Global entsteht bei jedem gerenderten Seitenaufruf. Damit gingen
     * 2 MB je Seitenaufruf durch den Speicher, nur um zwei Textspalten in ein
     * Array zu legen - gleiche Familie wie `Attachment::METADATA_COLUMNS` und
     * `Newsletter::LIST_COLUMNS`.
     *
     * `pluck()` steht hier auf dem Query Builder und wählt die zwei Spalten
     * schon in SQL. Dass das so bleibt, hält
     * AppSettingBlobLoadFeatureTest fest - der Unterschied zwischen
     * `all()->pluck()` und `query()->pluck()` ist zu klein, um ihn einer
     * Aufrufstelle anzuvertrauen.
     *
     * Beim Logo kommt der Dateiname mit; er steht im `setting_value` und wird
     * auf der Einstellungsseite angezeigt. Den Inhalt holt, wer ihn ausliefert.
     *
     * @return array<string, string>
     */
    public static function textSettings(): array
    {
        return self::query()
            ->pluck('setting_value', 'setting_key')
            ->map(static fn ($value): string => (string) $value)
            ->all();
    }

    /**
     * Schreibt eine Einstellung, die nur Text ist.
     *
     * Jeder dieser Schreibvorgänge füllt dieselben drei Spalten: den Wert, einen
     * leeren BLOB und `text/plain`. Als `updateOrCreate` mit beiden Arrays stand
     * das zwölfmal im AppSettingController, einmal in OpportunisticRunGate und
     * einmal im SessionInvalidationService - jedes Mal fünf Zeilen, von denen
     * zwei immer gleich lauten. Das Logo geht weiter eigene Wege: Es ist der
     * einzige Eintrag mit Inhalt im BLOB und eigenem Medientyp.
     */
    public static function putText(string $key, string $value): self
    {
        return self::updateOrCreate(
            ['setting_key' => $key],
            [
                'setting_value' => $value,
                'binary_content' => '',
                'mime_type' => 'text/plain',
            ]
        );
    }

    /**
     * Liest eine Einstellung, die nur Text ist - das Gegenstück zu `putText()`.
     *
     * Dieselbe Abfrage stand neunmal in neun Dateien: AuthMiddleware,
     * MailQueueProcessingMiddleware, OpportunisticRunGate, MailQueueTriggerMode,
     * NotificationService, NotificationReminderService,
     * RegistrationReminderService, CalendarFeedService und
     * ProcessMailQueueCommand. Zum Schreiben gab es `putText()` längst, zum Lesen
     * nichts - also schrieb jede Stelle die drei Zeilen selbst aus.
     *
     * Ein leerer Eintrag zählt wie ein fehlender und liefert den Ersatzwert. Das
     * ist der Grund, warum diese Methode überhaupt nötig ist und nicht bloß
     * bequem: Genau diese Unterscheidung lief schon einmal auseinander. Die
     * Warteschlange behandelte den leeren Eintrag wie einen fehlenden, die beiden
     * Erinnerungen lasen ihn als unbekannte Betriebsart und stellten ihre Arbeit
     * dauerhaft und lautlos ein (siehe `MailQueueTriggerMode`). Über die
     * Oberfläche kann der Wert nicht leer werden - `AppSettingController`
     * normalisiert ihn -, über einen direkten Datenbankzugriff schon.
     *
     * Gelesen wird über `value()` und damit eine Spalte einer Zeile; das Logo im
     * BLOB bleibt unberührt, genau wie bei `textSettings()`.
     *
     * Was `find()` statt dieser Methode nutzt, bleibt wie es ist: Dort geht es um
     * den ganzen Datensatz (`app_logo` samt `binary_content`), nicht um einen
     * Textwert. Und wer mehrere Schlüssel auf einmal braucht, bleibt bei einem
     * `whereIn` - eine Abfrage statt mehrerer (MailBranding, LogLevelResolver).
     *
     * @param string|null $default Ergebnis bei fehlendem oder leerem Eintrag.
     */
    public static function text(string $key, ?string $default = null): ?string
    {
        $value = self::query()
            ->where('setting_key', $key)
            ->value('setting_value');

        if (!is_scalar($value) || (string) $value === '') {
            return $default;
        }

        return (string) $value;
    }

    /**
     * Mehrere Texteinstellungen in einer Abfrage - das Gegenstück zu `text()`
     * für Aufrufer, die mehrere Schlüssel auf einmal brauchen.
     *
     * Die Wartezeit-Prüfung der nebenbei erledigten Arbeiten
     * (`OpportunisticRunGate`) braucht Betriebsart und Merker zusammen, die
     * Mailwarteschlange zusätzlich ihre Obergrenze und Stapelgröße. Gelesen
     * wurde das je Schlüssel einzeln, und weil drei Middlewares global hängen,
     * standen nach jeder Antwort sieben SELECTs auf dieser Tabelle - drei davon
     * auf dieselbe Zeile `mailqueue_trigger_mode`. Für mehrere Schlüssel gilt
     * hier dieselbe Regel wie überall sonst (siehe `MailBranding`): ein
     * `whereIn`, eine Rundreise.
     *
     * Der leere Eintrag zählt wie ein fehlender - genau wie bei `text()`. Er
     * taucht im Ergebnis deshalb gar nicht erst auf, und der Aufrufer setzt
     * seinen eigenen Ersatzwert mit `?? $default` je Schlüssel. Einen
     * gemeinsamen Vorgabewert gibt es bewusst nicht: Die Schlüssel, die
     * zusammen gelesen werden, haben verschiedene.
     *
     * @param list<string> $keys
     * @return array<string, string> Nur die Schlüssel mit einem nicht leeren Wert.
     */
    public static function texts(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $rows = self::query()
            ->whereIn('setting_key', $keys)
            ->pluck('setting_value', 'setting_key')
            ->all();

        $values = [];
        foreach ($rows as $key => $value) {
            if (!is_scalar($value) || (string) $value === '') {
                continue;
            }

            $values[(string) $key] = (string) $value;
        }

        return $values;
    }
}
