<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Schlüssel-Wert-Speicher des Finanzbereichs: `fiscal_year_start`,
 * `finance_next_running_number` und `finance_closed_until`.
 *
 * Bewusst getrennt von `AppSetting` (`app_settings`), obwohl das wie dieselbe
 * Tabelle mit einer BLOB-Spalte mehr aussieht und ein Zusammenlegen naheliegt.
 * Der Grund ist die Sperre: `FinanceBookingService::reserveRunningNumbers()`
 * holt die Zeile `finance_next_running_number` mit `lockForUpdate()`, um den
 * Nummernkreis zu reservieren. In `app_settings` liegt das Logo, und die
 * Twig-Global `app_settings` liest die Tabelle bei jedem gerenderten
 * Seitenaufruf (`AppSetting::textSettings()`). Lägen beide in einer Tabelle,
 * liefe jede Buchung gegen den Seitenaufbau - für einen Gewinn, der sich auf
 * eine Tabelle weniger beschränkt.
 *
 * Wer hier eine Einstellung ergänzt, die mit den Finanzen nichts zu tun hat,
 * nimmt `AppSetting::putText()`.
 */
class Setting extends Model
{
    /**
     * Die Schlüssel dieser Tabelle. Sie standen bis zur Nacharbeit zu Lauf 100
     * nur als Prosa im Klassenkommentar darüber, adressiert wurden sie als
     * Zeichenketten - `fiscal_year_start` in FinanceController und
     * BudgetService, `finance_next_running_number` dreimal im
     * FinanceBookingService, und `finance_closed_until` hatte eine Konstante,
     * aber im Dienst (`FinanceJournalService::CLOSED_UNTIL_KEY`) statt an der
     * Tabelle, zu der der Schlüssel gehört.
     *
     * Nach `instructions/naming.md` ist ein im Code adressierter Konfig-Key ein
     * Bezeichner; benannt wird er deshalb hier, wie `MailQueue::STATUS_*` und
     * `Attachment::DELIVERY_MODE_*` auch an ihrem Modell stehen und nicht in
     * dem Dienst, der sie zuerst brauchte.
     *
     * Nicht zu verwechseln mit der Spalte `budget_categories.fiscal_year_start`.
     * Sie schreibt sich gleich und meint etwas anderes - dort das Geschäftsjahr
     * einer Budgetzeile, hier der Schlüssel, unter dem sein Beginn eingestellt
     * ist. Deshalb bleiben die `where('fiscal_year_start', ...)` auf
     * `budget_categories` unverändert; gemeint ist diese Konstante nur, wo
     * `Setting` oder `settings.setting_key` im Spiel ist.
     */
    public const KEY_FISCAL_YEAR_START = 'fiscal_year_start';
    public const KEY_NEXT_RUNNING_NUMBER = 'finance_next_running_number';
    public const KEY_CLOSED_UNTIL = 'finance_closed_until';

    /**
     * Alle drei, für den Wächter. `SettingKeysAreNamedFeatureTest` hält damit
     * zusammen, was die Tabelle führt und was benannt ist.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::KEY_FISCAL_YEAR_START,
        self::KEY_NEXT_RUNNING_NUMBER,
        self::KEY_CLOSED_UNTIL,
    ];

    protected $table = 'settings';
    protected $primaryKey = 'setting_key';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = [
        'setting_key',
        'setting_value'
    ];
}
