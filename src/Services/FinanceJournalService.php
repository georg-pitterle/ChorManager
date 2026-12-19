<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\FinanceRevision;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;

/**
 * Nachvollziehbarkeit des Kassabuchs: Änderungsjournal und Jahressperre.
 *
 * § 131 BAO verlangt, dass eine Korrektur den ursprünglichen Inhalt nicht
 * unkenntlich macht. Deshalb wird jede Anlage, Änderung und jedes Storno mit
 * seinen Vorher-Werten protokolliert; abgeschlossene Zeiträume lassen sich
 * sperren, danach ist nur noch eine Gegenbuchung möglich.
 */
class FinanceJournalService
{
    /**
     * Der Schlüssel des Buchungsabschlusses. Genommen von `Setting::KEY_CLOSED_UNTIL`
     * statt hier eigenständig benannt: Der Schlüssel gehört der Tabelle `settings`,
     * nicht diesem Dienst. Die Konstante bleibt unter ihrem Namen stehen, weil
     * Controller und Tests sie so ansprechen.
     */
    public const CLOSED_UNTIL_KEY = Setting::KEY_CLOSED_UNTIL;

    /** Felder, deren Änderung protokolliert wird. */
    private const TRACKED_FIELDS = [
        'invoice_date',
        'payment_date',
        'description',
        'groups',
        'type',
        'amount',
        'payment_method',
        'finance_account_id',
        'grant_item',
    ];

    /**
     * Journalwert einer Buchung ohne eigenen Posten für Förderungen: Der Posten
     * ergibt sich dann aus ihren Gruppen.
     */
    public const GRANT_ITEM_FROM_GROUPS = 'aus der Gruppe';

    /**
     * Anzeigenamen der protokollierten Felder. Im Journal steht sonst der reine
     * Spaltenname der Datenbank, und der ist für den Kassier nicht lesbar.
     */
    public const FIELD_LABELS = [
        'invoice_date' => 'Rechnungsdatum',
        'payment_date' => 'Zahldatum',
        'description' => 'Beschreibung',
        'groups' => 'Gruppen',
        // Alteinträge aus der Zeit mit einer Gruppe je Buchung.
        'group_name' => 'Gruppe',
        'finance_group_id' => 'Gruppenzuordnung',
        'type' => 'Art',
        'amount' => 'Betrag',
        'payment_method' => 'Zahlungsart',
        'finance_account_id' => 'Konto',
        'grant_item' => 'Posten für Förderungen',
        'reversal_of' => 'Storno zu',
        'attachment' => 'Anhang',
        'closed_until' => 'Buchungsabschluss',
    ];

    /** @var array<int, string>|null */
    private ?array $accountNames = null;

    /** @var array<int, string>|null */
    private ?array $groupNames = null;

    /**
     * Die Namen der handelnden Personen, je Kennung einmal nachgeschlagen -
     * wie $accountNames und $groupNames darüber.
     *
     * @var array<int, array{first_name: ?string, last_name: ?string}>
     */
    private array $actorNames = [];

    /**
     * Letzter abgeschlossener Tag, oder null wenn nichts gesperrt ist.
     */
    public function closedUntil(): ?Carbon
    {
        $setting = Setting::find(self::CLOSED_UNTIL_KEY);
        $value = $setting?->setting_value;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Exception) {
            return null;
        }
    }

    public function setClosedUntil(?string $date): void
    {
        if ($date === null || trim($date) === '') {
            Setting::where('setting_key', self::CLOSED_UNTIL_KEY)->delete();
            return;
        }

        Setting::updateOrCreate(
            ['setting_key' => self::CLOSED_UNTIL_KEY],
            ['setting_value' => Carbon::parse($date)->format('Y-m-d')]
        );
    }

    /**
     * Ist der Zeitraum, in den diese Zahlung fällt, bereits abgeschlossen?
     * Offene Posten ohne Zahldatum sind nie gesperrt.
     */
    public function isLocked(?string $paymentDate): bool
    {
        $closedUntil = $this->closedUntil();
        if ($closedUntil === null) {
            return false;
        }

        $normalized = self::normalizeDate($paymentDate);
        if ($normalized === null) {
            return false;
        }

        return $normalized <= $closedUntil->format('Y-m-d');
    }

    /**
     * Zahldatum als Y-m-d-String. Der Vergleich mit dem Stichtag läuft auf
     * Zeichenketten-Ebene, und dort steht "2026-5-1" hinter "2026-06-30", weil
     * die "5" größer als die "0" ist. Ohne Normalisierung ließe die Sperre
     * eine Buchung mitten im abgeschlossenen Zeitraum durch. Ein unlesbarer
     * Wert ist kein Zeitraum und sperrt deshalb nichts.
     */
    private static function normalizeDate(?string $date): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($date))->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Erster Tag, auf den noch gebucht werden darf.
     *
     * In aller Regel ist das heute. Steht der Abschluss-Stichtag aber in der
     * Zukunft, ist heute selbst gesperrt - eine Gegenbuchung "auf heute" landete
     * dann mitten im abgeschlossenen Zeitraum, den sie gerade nicht anfassen darf.
     */
    public function firstOpenBookingDay(): string
    {
        $today = Carbon::now()->startOfDay();
        $closedUntil = $this->closedUntil();

        if ($closedUntil === null || $closedUntil->lessThan($today)) {
            return $today->format('Y-m-d');
        }

        return $closedUntil->copy()->addDay()->format('Y-m-d');
    }

    public function isFinanceLocked(Finance $finance): bool
    {
        $paymentDate = $finance->payment_date instanceof Carbon
            ? $finance->payment_date->format('Y-m-d')
            : (string) $finance->payment_date;

        return $this->isLocked($paymentDate === '' ? null : $paymentDate);
    }

    public function recordCreate(Finance $finance, ?int $userId): void
    {
        $this->write($finance->id, $userId, FinanceRevision::ACTION_CREATE, []);
    }

    /**
     * Protokolliert eine Änderung. Nur tatsächlich geänderte Felder landen im
     * Journal; ohne Unterschied wird kein Eintrag geschrieben.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function recordUpdate(Finance $finance, array $before, array $after, ?int $userId): void
    {
        $changes = self::diff($before, $after);
        if ($changes === []) {
            return;
        }

        $this->write($finance->id, $userId, FinanceRevision::ACTION_UPDATE, $changes);
    }

    /**
     * Protokolliert das Löschen eines Belegs. Der Beleg hängt an der Buchung,
     * deshalb wandert der Eintrag als Änderung in deren Journal.
     */
    public function recordAttachmentDelete(Finance $finance, string $filename, ?int $userId): void
    {
        $this->write($finance->id, $userId, FinanceRevision::ACTION_UPDATE, [
            'attachment' => ['from' => $filename, 'to' => null],
        ]);
    }

    public function recordReverse(Finance $reversal, Finance $original, ?int $userId): void
    {
        $this->write($reversal->id, $userId, FinanceRevision::ACTION_REVERSE, [
            'reversal_of' => ['from' => null, 'to' => $original->running_number],
        ]);
    }

    /**
     * Protokolliert eine Verschiebung des Buchungsabschlusses. Der Eintrag hängt
     * an keiner Buchung: er betrifft einen ganzen Zeitraum. Ein Rücksetzen des
     * Stichtags öffnet einen bereits geprüften Zeitraum wieder - ohne Eintrag im
     * Prüfjournal bliebe offen, wer das wann getan hat.
     *
     * @return bool true, wenn ein Eintrag geschrieben wurde
     */
    public function recordLockChange(?string $from, ?string $to, ?int $userId): bool
    {
        $normalizedFrom = self::normalizeDate($from);
        $normalizedTo = self::normalizeDate($to);

        if ($normalizedFrom === $normalizedTo) {
            return false;
        }

        $this->write(null, $userId, FinanceRevision::ACTION_LOCK, [
            'closed_until' => ['from' => $normalizedFrom, 'to' => $normalizedTo],
        ]);

        return true;
    }

    /**
     * Bereitet einen Änderungssatz für die Anzeige auf: deutsche Feldnamen und
     * lesbare Werte statt Spaltennamen, Fremdschlüsseln und Enum-Codes.
     *
     * @param array<string, array{from: mixed, to: mixed}> $changes
     * @return list<array{label: string, from: string|null, to: string|null}>
     */
    public function describeChanges(array $changes): array
    {
        $described = [];
        foreach ($changes as $field => $change) {
            $described[] = [
                'label' => self::FIELD_LABELS[$field] ?? $field,
                'from' => $this->formatValue($field, $change['from'] ?? null),
                'to' => $this->formatValue($field, $change['to'] ?? null),
            ];
        }

        return $described;
    }

    /**
     * Null steht für "kein Wert" und wird in der Anzeige zu "leer".
     */
    private function formatValue(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        return match ($field) {
            'type' => $value === Finance::TYPE_INCOME ? 'Eingang' : 'Ausgang',
            'payment_method' => $value === Finance::PAYMENT_METHOD_CASH ? 'Bar' : 'Überweisung',
            'finance_account_id' => $this->accountName((int) $value),
            'finance_group_id' => $this->groupName((int) $value),
            'invoice_date', 'payment_date' => $this->formatDate($value),
            'amount' => number_format((float) $value, 2, ',', '.') . ' €',
            'reversal_of' => 'Nr. ' . $value,
            'closed_until' => $this->formatDate($value),
            default => $value,
        };
    }

    private function formatDate(string $value): string
    {
        try {
            return Carbon::parse($value)->format('d.m.Y');
        } catch (\Exception) {
            return $value;
        }
    }

    /**
     * Gelöschte Konten und Gruppen bleiben im Journal referenziert; dann bleibt
     * nur die ID, damit der Eintrag nicht stillschweigend leer wird.
     */
    private function accountName(int $id): string
    {
        $this->accountNames ??= FinanceAccount::pluck('name', 'id')
            ->map(static fn($name): string => (string) $name)
            ->all();

        return $this->accountNames[$id] ?? ('Konto #' . $id);
    }

    private function groupName(int $id): string
    {
        $this->groupNames ??= FinanceGroup::pluck('name', 'id')
            ->map(static fn($name): string => (string) $name)
            ->all();

        return $this->groupNames[$id] ?? ('Gruppe #' . $id);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (self::TRACKED_FIELDS as $field) {
            if (!array_key_exists($field, $after)) {
                continue;
            }

            $from = self::stringify($field, $before[$field] ?? null);
            $to = self::stringify($field, $after[$field]);
            if ($from === $to) {
                continue;
            }

            $changes[$field] = ['from' => $from, 'to' => $to];
        }

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(Finance $finance): array
    {
        $snapshot = [];
        foreach (self::TRACKED_FIELDS as $field) {
            $snapshot[$field] = match ($field) {
                'groups' => self::groupsValue($finance->groupNames()),
                'grant_item' => self::grantItemValue($finance),
                default => self::stringify($field, $finance->getAttribute($field)),
            };
        }

        return $snapshot;
    }

    /**
     * Posten für Förderungen als Journalwert: der Name, nicht die ID - ein
     * umbenannter oder gelöschter Posten soll den Eintrag nicht unlesbar machen.
     * Ohne eigenen Posten "aus der Gruppe".
     */
    public static function grantItemValue(Finance $finance): string
    {
        if ($finance->grant_item_id === null) {
            return self::GRANT_ITEM_FROM_GROUPS;
        }

        return (string) ($finance->grantItem?->name ?? ('Posten #' . $finance->grant_item_id));
    }

    /**
     * Gruppen als ein Journalwert: alphabetische Namen, mit "; " getrennt.
     * Ohne Gruppe `null`, damit die Anzeige "leer" schreibt.
     *
     * @param list<string> $names
     */
    public static function groupsValue(array $names): ?string
    {
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names === [] ? null : implode('; ', $names);
    }

    private static function stringify(string $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $stringValue = (string) $value;

        // Beträge normalisieren, damit "10" und "10.00" nicht als Änderung gelten.
        // Nur der Betrag: eine Beschreibung wie "1.100" ist ebenfalls rein
        // numerisch und stünde sonst als "1.1" im Journal - ein Text, den so
        // niemand eingegeben hat.
        if ($field === 'amount' && is_numeric($stringValue) && str_contains($stringValue, '.')) {
            return rtrim(rtrim($stringValue, '0'), '.');
        }

        return $stringValue;
    }

    /**
     * Vor- und Nachname der handelnden Person, je Kennung einmal abgefragt.
     *
     * Ein Kontoauszug-Import und eine Stapeländerung schreiben eine Journalzeile
     * je Buchung, alle von derselben Person: Bei zweihundert Zeilen waren das
     * zweihundert gleiche Abfragen innerhalb einer Transaktion. Eine fehlende
     * Zeile wird mitgemerkt - sie entsteht, wenn das Mitglied in derselben
     * Anfrage gelöscht wurde, und ein zweiter Versuch fände es auch nicht.
     *
     * @return array{first_name: ?string, last_name: ?string}
     */
    private function actorName(int $userId): array
    {
        if (!array_key_exists($userId, $this->actorNames)) {
            $actor = User::find($userId);
            $this->actorNames[$userId] = [
                'first_name' => $actor?->first_name,
                'last_name' => $actor?->last_name,
            ];
        }

        return $this->actorNames[$userId];
    }

    /**
     * @param array<string, array{from: mixed, to: mixed}> $changes
     */
    private function write(?int $financeId, ?int $userId, string $action, array $changes): void
    {
        // Der Name wird beim Schreiben festgehalten, nicht beim Anzeigen
        // nachgeschlagen: Nach dem Löschen des Mitglieds gäbe es sonst nichts
        // mehr nachzuschlagen, und der Eintrag verlöre seine handelnde Person.
        $actor = $userId === null ? null : $this->actorName($userId);

        FinanceRevision::create([
            'finance_id' => $financeId,
            'user_id' => $userId,
            'user_first_name' => $actor['first_name'] ?? null,
            'user_last_name' => $actor['last_name'] ?? null,
            'action' => $action,
            'change_set' => $changes === [] ? null : $changes,
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);
    }
}
