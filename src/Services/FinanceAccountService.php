<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Finance;
use App\Models\FinanceAccount;
use Carbon\Carbon;

/**
 * Bestandsrechnung je Zahlungskreis (Barkassa, Bankkonten).
 *
 * Konvention: Der Anfangsbestand gilt zu Beginn des Stichtags (`opening_date`).
 * Bewegungen ab diesem Tag - einschließlich des Stichtags selbst - werden auf den
 * Anfangsbestand aufgerechnet. Buchungen ohne Zahldatum sind offene Posten und
 * verändern keinen Bestand.
 */
class FinanceAccountService
{
    /** @return \Illuminate\Support\Collection<int, FinanceAccount> */
    public function activeAccounts()
    {
        return FinanceAccount::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /** @return \Illuminate\Support\Collection<int, FinanceAccount> */
    public function allAccounts()
    {
        return FinanceAccount::orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * Buchungszahl je Konto-Kennung, in einer Abfrage.
     *
     * Die Kontoübersicht fragte das je Konto einzeln
     * (`Finance::where(...)->count()` in der Schleife). Konten, die noch keine
     * Buchung haben, fehlen im Ergebnis - der Aufrufer liest mit `?? 0`.
     *
     * @return array<int, int>
     */
    public function bookingCounts(): array
    {
        $counts = [];

        $rows = Finance::query()
            ->selectRaw('finance_account_id, COUNT(*) AS bookings')
            ->groupBy('finance_account_id')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->finance_account_id] = (int) $row->bookings;
        }

        return $counts;
    }

    /**
     * Kontostand je Konto zum Ende des Tages, in einer Abfrage für alle Konten.
     *
     * Dieselbe Rechnung wie balanceAt(), nur über die Verknüpfung mit
     * `finance_accounts`: Der Stichtag jedes Kontos steht dort, also kann die
     * Datenbank die Bewegungen je Konto selbst ab dem jeweiligen Stichtag
     * zählen. Ohne Stichtag (`opening_date IS NULL`) zählen alle Bewegungen -
     * wie in movementSum(), wo der leere Stichtag ebenfalls keine Untergrenze
     * setzt.
     *
     * @param iterable<FinanceAccount> $accounts
     * @return array<int, float>
     */
    public function balancesFor(iterable $accounts, Carbon $date): array
    {
        $balances = [];
        foreach ($accounts as $account) {
            $balances[(int) $account->id] = (float) $account->opening_balance;
        }

        if ($balances === []) {
            return [];
        }

        $rows = Finance::query()
            ->join('finance_accounts', 'finance_accounts.id', '=', 'finances.finance_account_id')
            ->whereIn('finances.finance_account_id', array_keys($balances))
            ->whereNotNull('finances.payment_date')
            ->where('finances.payment_date', '<=', $date->format('Y-m-d'))
            ->where(static function ($query): void {
                $query->whereNull('finance_accounts.opening_date')
                    ->orWhereColumn('finances.payment_date', '>=', 'finance_accounts.opening_date');
            })
            ->groupBy('finances.finance_account_id', 'finances.type')
            ->selectRaw('finances.finance_account_id AS account_id, finances.type AS type, SUM(finances.amount) AS total')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $signed = (float) $row->total * ((string) $row->type === Finance::TYPE_INCOME ? 1 : -1);
            $balances[(int) $row->account_id] += $signed;
        }

        return $balances;
    }

    /**
     * Balance of one account at the end of the given day.
     */
    public function balanceAt(FinanceAccount $account, Carbon $date): float
    {
        $opening = (float) $account->opening_balance;
        $from = self::openingDate($account);
        $to = $date->format('Y-m-d');

        if ($to < $from) {
            return $opening;
        }

        return $opening + $this->movementSum($account->id, $from, $to);
    }

    /**
     * Kassabericht for a fiscal year: opening balance, movements and closing
     * balance per account plus the totals across all accounts.
     *
     * Zusätzlich wird je Konto ausgewiesen, wie viele Buchungen vor dem Stichtag
     * liegen. Diese Buchungen stecken laut Konvention im Anfangsbestand und
     * zählen deshalb nicht in der Bewegungsrechnung mit - stehen aber in der
     * Buchungsliste. Ohne diesen Ausweis wäre der Unterschied zwischen Bericht
     * und Liste von außen nicht erklärbar.
     *
     * Fünf Abfragen, gleich wie viele Zahlungskreise es gibt (Antwort 2B aus
     * Review-Lauf 99). Vorher stellte der Bericht sechs bis sieben je Konto -
     * zwei für den Anfangsbestand, zwei für Einnahmen und Ausgaben, zwei für den
     * Endbestand und eine bis zwei für die Buchungen vor dem Stichtag. Bei sechs
     * Konten waren das 37 Rundreisen für eine Seite; `balancesFor()` daneben
     * zeigte seit dem Kontoüberblick, dass die Datenbank den Stichtag je Konto
     * selbst berücksichtigen kann.
     *
     * Der Endbestand bleibt eine eigene Abfrage, obwohl er sich als
     * Anfangsbestand + Einnahmen - Ausgaben ausrechnen ließe. Genau das ist die
     * Konvention, über die `periodSums()` wacht, und sie soll geprüft bleiben
     * statt vorausgesetzt zu werden: Gerechnet statt gelesen, ginge die Zeile
     * des Berichts immer auf - auch wenn eine der beiden Summen falsch wäre.
     * Die Abfrage kostet nichts, weil sie nicht je Konto läuft, und
     * testStatementCarriesTheClosingBalanceIntoTheNextYear prüft die Gleichheit.
     *
     * @return array{accounts: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function statement(Carbon $fiscalStart, Carbon $fiscalEnd): array
    {
        $rows = [];
        $totals = [
            'opening' => 0.0,
            'income' => 0.0,
            'expense' => 0.0,
            'closing' => 0.0,
            'before_opening_count' => 0,
        ];

        $periodEnd = $fiscalEnd->format('Y-m-d');

        $accounts = $this->allAccounts();
        // Der Anfangsbestand ist der Stand am Ende des Vortags - copy(), weil
        // Carbons subDay() die übergebene Instanz sonst verschiebt.
        $openings = $this->balancesFor($accounts, $fiscalStart->copy()->subDay());
        $closings = $this->balancesFor($accounts, $fiscalEnd);
        $movements = $this->periodSums($accounts, $fiscalStart, $fiscalEnd);
        $beforeOpening = $this->bookingsBeforeOpeningFor($accounts, $fiscalStart, $fiscalEnd);

        foreach ($accounts as $account) {
            $id = (int) $account->id;

            // Ein Konto, dessen Stichtag erst nach dem Berichtsende liegt, gab es
            // in diesem Geschäftsjahr noch nicht. Sein Anfangsbestand ist eine
            // Aussage über einen späteren Tag; im längst abgeschlossenen
            // Vorjahr würde er Geld ausweisen, das damals nicht existierte.
            $accountOpening = self::openingDate($account);
            $notYetOpen = $accountOpening !== '' && $accountOpening > $periodEnd;

            $opening = $notYetOpen ? 0.0 : ($openings[$id] ?? 0.0);
            $income = $movements[$id][Finance::TYPE_INCOME] ?? 0.0;
            $expense = $movements[$id][Finance::TYPE_EXPENSE] ?? 0.0;
            $closing = $notYetOpen ? 0.0 : ($closings[$id] ?? 0.0);
            $before = $beforeOpening[$id] ?? ['count' => 0, 'first' => null];

            $rows[] = [
                'account' => $account,
                'opening' => $opening,
                'income' => $income,
                'expense' => $expense,
                'closing' => $closing,
                'before_opening_count' => $before['count'],
                'before_opening_first' => $before['first'],
            ];

            $totals['opening'] += $opening;
            $totals['income'] += $income;
            $totals['expense'] += $expense;
            $totals['closing'] += $closing;
            $totals['before_opening_count'] += $before['count'];
        }

        return ['accounts' => $rows, 'totals' => $totals];
    }

    /**
     * Bewegungssummen der Periode je Konto und Art, in einer Abfrage.
     *
     * Der Anfangsbestand deckt bereits alles vor dem Stichtag ab, deshalb zählt
     * frühestens der Stichtag selbst - sonst ginge Anfangsbestand + Einnahmen -
     * Ausgaben nicht auf den Endbestand auf. Die Untergrenze ist damit der
     * spätere der beiden Tage, Periodenbeginn oder Stichtag des Kontos; in SQL
     * steht sie als zweite Bedingung neben dem Zeitraum, wie in
     * `balancesFor()`. Ohne Stichtag (`opening_date IS NULL`) gilt allein der
     * Zeitraum.
     *
     * Eine Art ohne Buchung fehlt im Ergebnis; der Aufrufer liest mit `?? 0.0`.
     *
     * @param iterable<FinanceAccount> $accounts
     * @return array<int, array<string, float>>
     */
    private function periodSums(iterable $accounts, Carbon $from, Carbon $to): array
    {
        $ids = self::idsOf($accounts);
        if ($ids === []) {
            return [];
        }

        $rows = Finance::query()
            ->join('finance_accounts', 'finance_accounts.id', '=', 'finances.finance_account_id')
            ->whereIn('finances.finance_account_id', $ids)
            ->whereNotNull('finances.payment_date')
            ->whereBetween('finances.payment_date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->where(static function ($query): void {
                $query->whereNull('finance_accounts.opening_date')
                    ->orWhereColumn('finances.payment_date', '>=', 'finance_accounts.opening_date');
            })
            ->groupBy('finances.finance_account_id', 'finances.type')
            ->selectRaw('finances.finance_account_id AS account_id, finances.type AS type, SUM(finances.amount) AS total')
            ->toBase()
            ->get();

        $sums = [];
        foreach ($rows as $row) {
            $sums[(int) $row->account_id][(string) $row->type] = (float) $row->total;
        }

        return $sums;
    }

    /**
     * Buchungen, die vor dem Stichtag ihres Kontos liegen und deshalb in keiner
     * Bewegungssumme auftauchen - je Konto, in einer Abfrage.
     *
     * Gezählt wird nur innerhalb des Berichtszeitraums: Erklärt werden soll die
     * Differenz zwischen Bericht und Buchungsliste, und die Liste zeigt genau
     * diesen Zeitraum. Eine Buchung aus einem längst abgeschlossenen Vorjahr
     * taucht dort gar nicht auf und wäre als Hinweis nicht nachvollziehbar.
     *
     * Ein Konto ohne Stichtag kommt nicht vor: Vor "kein Stichtag" liegt nichts.
     * Ein Konto ohne solche Buchung fehlt ebenfalls; der Aufrufer liest mit
     * einem Ersatzwert.
     *
     * @param iterable<FinanceAccount> $accounts
     * @return array<int, array{count: int, first: string|null}>
     */
    private function bookingsBeforeOpeningFor(iterable $accounts, Carbon $fiscalStart, Carbon $fiscalEnd): array
    {
        $ids = self::idsOf($accounts);
        if ($ids === []) {
            return [];
        }

        $rows = Finance::query()
            ->join('finance_accounts', 'finance_accounts.id', '=', 'finances.finance_account_id')
            ->whereIn('finances.finance_account_id', $ids)
            ->whereNotNull('finances.payment_date')
            ->whereNotNull('finance_accounts.opening_date')
            ->whereColumn('finances.payment_date', '<', 'finance_accounts.opening_date')
            ->whereBetween('finances.payment_date', [
                $fiscalStart->format('Y-m-d'),
                $fiscalEnd->format('Y-m-d'),
            ])
            ->groupBy('finances.finance_account_id')
            ->selectRaw(
                'finances.finance_account_id AS account_id, COUNT(*) AS bookings,'
                . ' MIN(finances.payment_date) AS first_payment'
            )
            ->toBase()
            ->get();

        $before = [];
        foreach ($rows as $row) {
            $first = $row->first_payment;
            $before[(int) $row->account_id] = [
                'count' => (int) $row->bookings,
                'first' => $first === null ? null : Carbon::parse((string) $first)->format('Y-m-d'),
            ];
        }

        return $before;
    }

    /**
     * @param iterable<FinanceAccount> $accounts
     * @return list<int>
     */
    private static function idsOf(iterable $accounts): array
    {
        $ids = [];
        foreach ($accounts as $account) {
            $ids[] = (int) $account->id;
        }

        return $ids;
    }

    /**
     * Resolves the account a bank statement belongs to via its IBAN.
     */
    public function findByIban(?string $iban): ?FinanceAccount
    {
        $normalized = FinanceAccount::normalizeIban($iban);
        if ($normalized === null) {
            return null;
        }

        foreach ($this->allAccounts() as $account) {
            if (FinanceAccount::normalizeIban($account->iban) === $normalized) {
                return $account;
            }
        }

        return null;
    }

    /**
     * Fallback for bookings that only carry the legacy payment method.
     */
    public function defaultAccountForPaymentMethod(string $paymentMethod): ?FinanceAccount
    {
        // Links die Zahlungsart der Buchung, rechts die Art des Kontos - zwei
        // Spalten, die `cash` gleich schreiben und Verschiedenes meinen. Mit den
        // Konstanten steht jetzt an jeder Seite, welche von beiden gemeint ist.
        $type = $paymentMethod === Finance::PAYMENT_METHOD_CASH
            ? FinanceAccount::TYPE_CASH
            : FinanceAccount::TYPE_BANK;

        return FinanceAccount::where('type', $type)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    private function movementSum(int $accountId, string $from, string $to): float
    {
        $income = (float) Finance::where('finance_account_id', $accountId)
            ->where('type', Finance::TYPE_INCOME)
            ->whereBetween('payment_date', [$from, $to])
            ->sum('amount');
        $expense = (float) Finance::where('finance_account_id', $accountId)
            ->where('type', Finance::TYPE_EXPENSE)
            ->whereBetween('payment_date', [$from, $to])
            ->sum('amount');

        return $income - $expense;
    }

    /**
     * Stichtag des Anfangsbestands als Y-m-d-String.
     */
    public static function openingDate(FinanceAccount $account): string
    {
        return $account->opening_date instanceof Carbon
            ? $account->opening_date->format('Y-m-d')
            : (string) $account->opening_date;
    }
}
