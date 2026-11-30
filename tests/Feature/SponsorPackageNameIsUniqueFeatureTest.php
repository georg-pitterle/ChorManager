<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SponsorPackageController;
use App\Models\SponsorPackage;
use App\Policies\SponsoringPolicy;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Tests\Unit\Bootstrap;

/**
 * Zwei Sponsoring-Pakete tragen nie denselben Namen.
 *
 * `sponsor_packages.name` war ohne eindeutigen Index, und das Formular prüfte
 * nichts: Zwei Pakete "Gold" waren anlegbar. Im Auswahlfeld einer
 * Sponsoring-Vereinbarung steht vom Paket nur der Name - die beiden sind dort
 * nicht zu unterscheiden, und welcher Mindestbetrag und welche Gegenleistungen
 * die Vereinbarung erbt, hängt dann davon ab, welches man zufällig erwischt.
 *
 * Damit trägt die letzte Stammdatentabelle mit Namen die Zusicherung.
 * `projects.name` bleibt bewusst frei: Ein Chor kann ein "Adventkonzert" jedes
 * Jahr als eigenes Projekt führen, dort unterscheiden Zeitraum und
 * Beschreibung. Gefunden im Review-Lauf 90 (db/migrations), so entschieden in
 * der Nacharbeit dazu.
 *
 * Die Kollation `utf8mb4_unicode_ci` unterscheidet Groß- und Kleinschreibung
 * nicht: "Gold" und "gold" gelten als derselbe Name.
 */
final class SponsorPackageNameIsUniqueFeatureTest extends TestCase
{
    use TestHttpHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $_SESSION['can_manage_sponsoring'] = true;
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $_SESSION = [];
        parent::tearDown();
    }

    private function controller(): SponsorPackageController
    {
        return new SponsorPackageController($this->createStub(Twig::class), new SponsoringPolicy($_SESSION));
    }

    private function postPackage(string $name): void
    {
        $this->controller()->create(
            $this->makeRequest('POST', '/sponsoring/packages', [
                'name' => $name,
                'min_amount' => '250',
                'color' => 'info',
            ]),
            $this->makeResponse()
        );
    }

    public function testCreateRefusesANameAnotherPackageAlreadyCarries(): void
    {
        $name = 'Gold ' . bin2hex(random_bytes(4));

        $this->postPackage($name);
        $this->postPackage($name);

        $this->assertSame(1, SponsorPackage::where('name', $name)->count());
        $this->assertSame(
            'Ein Paket mit diesem Namen existiert bereits.',
            $_SESSION['error'] ?? null
        );
    }

    public function testCreateTreatsADifferentCapitalisationAsTheSameName(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $this->postPackage('Silber ' . $suffix);
        $this->postPackage('silber ' . $suffix);

        $this->assertSame(1, SponsorPackage::where('name', 'like', '%' . $suffix)->count());
    }

    public function testUpdateRefusesTheNameOfAnotherPackage(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $taken = 'Hauptsponsor ' . $suffix;
        $own = 'Bronze ' . $suffix;

        $this->postPackage($taken);
        $this->postPackage($own);

        $package = SponsorPackage::where('name', $own)->firstOrFail();

        $this->controller()->update(
            $this->makeRequest('POST', '/sponsoring/packages/' . $package->id, [
                'name' => $taken,
                'min_amount' => '250',
                'color' => 'info',
            ]),
            $this->makeResponse(),
            ['id' => (string) $package->id]
        );

        $this->assertSame($own, SponsorPackage::findOrFail($package->id)->name);
        $this->assertSame(
            'Ein anderes Paket mit diesem Namen existiert bereits.',
            $_SESSION['error'] ?? null
        );
    }

    /**
     * Ein Paket unter seinem eigenen Namen zu speichern bleibt möglich - sonst
     * ließe sich am Paket nichts anderes mehr ändern.
     */
    public function testUpdateKeepsItsOwnNameWithoutComplaining(): void
    {
        $name = 'Partner ' . bin2hex(random_bytes(4));

        $this->postPackage($name);
        $package = SponsorPackage::where('name', $name)->firstOrFail();

        $this->controller()->update(
            $this->makeRequest('POST', '/sponsoring/packages/' . $package->id, [
                'name' => $name,
                'min_amount' => '500',
                'color' => 'info',
            ]),
            $this->makeResponse(),
            ['id' => (string) $package->id]
        );

        $this->assertSame('Paket gespeichert.', $_SESSION['success'] ?? null);
        $this->assertSame('500.00', SponsorPackage::findOrFail($package->id)->min_amount);
    }
}
