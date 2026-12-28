<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Finance;
use App\Models\FinanceAccount;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * "Gehört diese Buchung zu einem Storno-Paar?" ist eine Frage des Modells.
 *
 * Sie stand an vier Stellen in drei Schreibweisen: zweimal im
 * FinanceBookingService - einmal über das Ergebnis von `withExists()`
 * (`reversed_by_exists`), einmal über eine eigene Abfrage
 * (`reversedBy()->exists()`) - und zweimal in `finances/index.twig` als
 * `item.is_reversal or item.is_reversed`. Dieselbe Regel viermal formuliert ist
 * in einer davon vergessen; `isPartOfReversalPair()` sagt sie einmal.
 *
 * Der zweite Befund steckte in `is_reversed` selbst: Der Zugriff kannte nur die
 * geladene Beziehung und fiel sonst auf eine eigene Abfrage zurück. Wer die
 * Spalte über `withExists('reversedBy')` schon mitgeladen hatte - und genau das
 * tut der FinanceBookingService für seine gesperrten Zeilen -, bekam sie
 * trotzdem je Zeile erneut abgefragt. Deshalb liest der Zugriff jetzt zuerst
 * `reversed_by_exists`.
 */
final class FinanceReversalPairTest extends TestCase
{
    private int $accountId = 0;

    /** @var list<int> */
    private array $financeIds = [];

    private int $numberBase = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();

        $account = FinanceAccount::create([
            'name' => 'Kassa Storno-Test ' . bin2hex(random_bytes(3)),
            'type' => FinanceAccount::TYPE_CASH,
            'opening_balance' => '0.00',
            'opening_date' => '2026-01-01',
            'is_active' => 1,
            'sort_order' => 0,
        ]);
        $this->accountId = (int) $account->id;

        $this->numberBase = 900000 + random_int(1, 80000);
    }

    protected function tearDown(): void
    {
        if ($this->financeIds !== []) {
            // Das Storno zuerst: Es zeigt per Fremdschlüssel auf die Buchung.
            Finance::query()->whereIn('id', $this->financeIds)->whereNotNull('reversal_of_id')->delete();
            Finance::query()->whereIn('id', $this->financeIds)->delete();
        }

        if ($this->accountId > 0) {
            FinanceAccount::query()->whereKey($this->accountId)->delete();
        }

        parent::tearDown();
    }

    private function makeBooking(?int $reversalOfId = null): Finance
    {
        $finance = Finance::create([
            'running_number' => ++$this->numberBase,
            'invoice_date' => '2026-03-01',
            'payment_date' => '2026-03-02',
            'description' => $reversalOfId === null ? 'Notenkauf' : 'Storno Notenkauf',
            'type' => Finance::TYPE_EXPENSE,
            'amount' => '12.50',
            'payment_method' => Finance::PAYMENT_METHOD_CASH,
            'finance_account_id' => $this->accountId,
            'reversal_of_id' => $reversalOfId,
        ]);

        $this->financeIds[] = (int) $finance->id;

        return $finance;
    }

    public function testEineUnberuehrteBuchungGehoertZuKeinemStornoPaar(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        $booking = $this->makeBooking();

        self::assertFalse($booking->is_reversal);
        self::assertFalse($booking->is_reversed);
        self::assertFalse($booking->isPartOfReversalPair());
    }

    public function testDieStornierteBuchungUndIhrStornoGehoerenBeideZumPaar(): void // naming:ascii - Methodenname bleibt ASCII.
    {
        $booking = $this->makeBooking();
        $reversal = $this->makeBooking((int) $booking->id);

        $stored = Finance::query()->findOrFail($booking->id);
        self::assertTrue($stored->is_reversed, 'Die stornierte Buchung trägt ein Storno.');
        self::assertTrue($stored->isPartOfReversalPair());

        self::assertTrue($reversal->is_reversal, 'Das Storno zeigt auf seine Buchung.');
        self::assertTrue($reversal->isPartOfReversalPair());
    }

    /**
     * `withExists('reversedBy')` legt die Antwort als `reversed_by_exists` ans
     * Modell. Der Zugriff nimmt sie, statt noch einmal zu fragen.
     */
    public function testWithExistsErspartDemZugriffDieZweiteAbfrage(): void
    {
        $booking = $this->makeBooking();
        $this->makeBooking((int) $booking->id);

        $loaded = Finance::query()->withExists('reversedBy')->whereKey($booking->id)->firstOrFail();

        self::assertSame(
            0,
            $this->countQueriesOf(static function () use ($loaded): void {
                self::assertTrue($loaded->is_reversed);
                self::assertTrue($loaded->isPartOfReversalPair());
            }),
            'Die schon geladene Antwort wird nicht noch einmal abgefragt.'
        );
    }

    /**
     * Wie viele Abfragen der Aufruf ausgelöst hat.
     *
     * Über `enableQueryLog()` und nicht über `listen()`: Ein Lauscher braucht
     * einen Event-Dispatcher an der Verbindung, und ohne ihn hängt sich
     * `listen()` wortlos ins Leere - der Zähler bliebe dann bei null, egal was
     * passiert. Genau so war diese Prüfung zuerst geschrieben, und die
     * Schärfeprobe hat sie entlarvt: Mit entfernter `withExists`-Stufe blieb sie
     * grün.
     */
    private function countQueriesOf(callable $probe): int
    {
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $probe();

            return count($connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    }

    /**
     * Ohne vorgeladene Antwort bleibt der Zugriff richtig - er fragt dann eben
     * selbst. Das ist der Weg, den die Vorlagen über `item.is_reversed` gehen,
     * wenn die Beziehung einmal nicht mitgeladen wurde.
     */
    public function testOhneVorladenBleibtDieAntwortRichtig(): void
    {
        $booking = $this->makeBooking();
        $this->makeBooking((int) $booking->id);

        $loaded = Finance::query()->whereKey($booking->id)->firstOrFail();

        self::assertFalse($loaded->relationLoaded('reversedBy'));
        self::assertTrue($loaded->is_reversed);
        self::assertTrue($loaded->isPartOfReversalPair());
    }

    /**
     * Die Regel steht nur noch am Modell. Wer sie an einer Aufrufstelle neu
     * formuliert, lässt sie beim nächsten Mal dort stehen.
     */
    public function testDieRegelStehtNichtMehrAnDenAufrufstellen(): void
    {
        $root = dirname(__DIR__, 3);

        $service = (string) file_get_contents($root . '/src/Services/FinanceBookingService.php');
        self::assertStringNotContainsString(
            "reversal_of_id !== null || \$finance->reversed_by_exists",
            $service,
            'Der Dienst fragt über isPartOfReversalPair().'
        );
        self::assertStringNotContainsString(
            "reversal_of_id !== null || \$finance->reversedBy()->exists()",
            $service,
            'Der Dienst fragt über isPartOfReversalPair().'
        );

        $template = (string) file_get_contents($root . '/templates/finances/index.twig');
        self::assertStringNotContainsString(
            'item.is_reversal or item.is_reversed',
            $template,
            'Die Vorlage fragt über item.isPartOfReversalPair().'
        );
        self::assertStringNotContainsString(
            'not item.is_reversal and not item.is_reversed',
            $template,
            'Die Vorlage fragt über item.isPartOfReversalPair().'
        );
    }
}
