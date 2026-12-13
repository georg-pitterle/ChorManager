<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppSetting;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Eine Texteinstellung zu einem Schlüssel lesen - an einer Stelle.
 *
 * Dieselbe Abfrage stand neunmal in neun Dateien: AuthMiddleware,
 * MailQueueProcessingMiddleware, OpportunisticRunGate, MailQueueTriggerMode,
 * NotificationService, NotificationReminderService, RegistrationReminderService,
 * CalendarFeedService und ProcessMailQueueCommand. `AppSetting` hatte mit
 * `putText()` längst ein Gegenstück zum Schreiben, aber keines zum Lesen.
 *
 * Neun Abschriften derselben Regel sind neun Stellen, an denen sie auseinander
 * laufen kann, und genau das war schon passiert: `MailQueueTriggerMode` hält im
 * Kommentar fest, dass die beiden Erinnerungen einen leeren Eintrag als
 * unbekannte Betriebsart lasen und ihre Arbeit dauerhaft und lautlos
 * einstellten, während die Warteschlange ihn wie einen fehlenden behandelte.
 * Deshalb gehört die Unterscheidung an eine Stelle und unter eine Prüfung.
 *
 * Der leere Eintrag ist der Kern: Über die Oberfläche kann ein Wert nicht leer
 * werden - `AppSettingController` normalisiert ihn -, über einen direkten
 * Datenbankzugriff schon. Er zählt deshalb wie ein fehlender und liefert den
 * Ersatzwert, nicht die leere Zeichenkette.
 */
final class AppSettingTextReaderFeatureTest extends TestCase
{
    private const KEY = 'app_setting_text_reader_probe';

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAStoredValueComesBackUnchanged(): void
    {
        AppSetting::putText(self::KEY, 'hybrid');

        $this->assertSame('hybrid', AppSetting::text(self::KEY));
        $this->assertSame('hybrid', AppSetting::text(self::KEY, 'ersatz'));
    }

    public function testAMissingKeyYieldsTheFallback(): void
    {
        $this->assertNull(AppSetting::text(self::KEY));
        $this->assertSame('ersatz', AppSetting::text(self::KEY, 'ersatz'));
    }

    /**
     * Der Anlass für diese Methode: Ein leerer Eintrag ist kein Wert.
     *
     * Ohne diese Regel liest der Aufrufer die leere Zeichenkette und baut daraus
     * eine unbekannte Betriebsart, eine Wartezeit von null oder einen leeren
     * Anwendungsnamen - je nach Stelle etwas anderes, und nirgends eine
     * Fehlermeldung.
     */
    public function testAnEmptyValueCountsAsMissing(): void
    {
        AppSetting::putText(self::KEY, '');

        $this->assertNull(AppSetting::text(self::KEY));
        $this->assertSame('ersatz', AppSetting::text(self::KEY, 'ersatz'));
    }

    /**
     * Gelesen wird der Wert dieses einen Schlüssels, nicht der erste der Tabelle.
     *
     * Fiele die `where`-Bedingung weg, lieferte `value()` weiter einen Wert - den
     * irgendeiner anderen Zeile. Von außen sähe das aus wie eine Einstellung, die
     * gesetzt ist, und keine Prüfung mit nur einem Schlüssel fiele darauf.
     */
    public function testOnlyTheRequestedKeyIsRead(): void
    {
        AppSetting::putText('app_setting_text_reader_other', 'fremder Wert');
        AppSetting::putText(self::KEY, 'eigener Wert');

        $this->assertSame('eigener Wert', AppSetting::text(self::KEY));
        $this->assertSame('fremder Wert', AppSetting::text('app_setting_text_reader_other'));
    }

    /**
     * Die Zahl bleibt Text.
     *
     * Mehrere Aufrufstellen rechnen mit dem Ergebnis weiter (`(int)` für
     * Stapelgröße, Wartetage, Sitzungsgrenze). Gäbe diese Methode den Rohwert aus
     * der Datenbank zurück statt eine Zeichenkette, hinge der Typ am Treiber.
     */
    public function testTheValueIsAlwaysAString(): void
    {
        AppSetting::putText(self::KEY, '50');

        $this->assertSame('50', AppSetting::text(self::KEY));
    }

    /**
     * Mehrere Schlüssel in einer Abfrage - mit derselben Regel für den leeren
     * Eintrag.
     *
     * Die Wartezeit-Prüfung der nebenbei erledigten Arbeiten braucht Betriebsart
     * und Merker zusammen und holte sie einzeln; nach jeder Antwort standen
     * dadurch sieben SELECTs statt drei. Gebündelt gelesen muss der leere
     * Eintrag aber weiter wie ein fehlender zählen, sonst läuft genau die
     * Unterscheidung auseinander, für die es `text()` überhaupt gibt: Ein leerer
     * Wert käme als leere Zeichenkette zurück, und der Aufrufer nähme sie für
     * eine gesetzte Betriebsart.
     */
    public function testSeveralKeysComeBackTogether(): void
    {
        AppSetting::putText(self::KEY, 'hybrid');
        AppSetting::putText('app_setting_text_reader_other', '42');

        $values = AppSetting::texts([self::KEY, 'app_setting_text_reader_other']);

        $this->assertSame('hybrid', $values[self::KEY] ?? null);
        $this->assertSame('42', $values['app_setting_text_reader_other'] ?? null);
    }

    public function testAMissingOrEmptyKeyIsAbsentFromTheBundledResult(): void
    {
        AppSetting::putText(self::KEY, '');

        $values = AppSetting::texts([self::KEY, 'app_setting_text_reader_absent']);

        $this->assertArrayNotHasKey(self::KEY, $values);
        $this->assertArrayNotHasKey('app_setting_text_reader_absent', $values);
        $this->assertSame('ersatz', $values[self::KEY] ?? 'ersatz');
    }

    /**
     * Ohne Schlüssel keine Abfrage. Ein `whereIn` mit leerer Liste liefert zwar
     * nichts, kostet aber eine Rundreise - und die Aufrufer bauen ihre Liste
     * zusammen, können also leer ankommen.
     */
    public function testAnEmptyKeyListAsksTheDatabaseNothing(): void
    {
        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $values = AppSetting::texts([]);
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertSame([], $values);
        $this->assertSame([], $queries);
    }
}
