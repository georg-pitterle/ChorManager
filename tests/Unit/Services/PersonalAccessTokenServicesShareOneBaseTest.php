<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CalendarSubscriptionService;
use App\Services\PersonalAccessTokenService;
use App\Services\WebdavAccessService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Kalender-Abo und Noten-Ordner geben je ein dauerhaftes Token aus, das statt des
 * Kontopassworts in einem Gerät stehen bleibt - und beide Dienste trugen dieselbe
 * Regel ein zweites Mal: 32 Zufallsbytes in Hex, `TOKEN_PATTERN`, SHA-256 ohne
 * Salt, eine Zeile je Person.
 *
 * Das ist der Zugangspfad ohne Anmeldung. Die Kommentare verwiesen sogar
 * aufeinander ("wie beim Kalenderabo"), ohne dass eine Änderung an der einen
 * Stelle die andere erreicht hätte. Gefunden in Review-Lauf 120, zusammengelegt
 * nach Antwort 2a.
 *
 * Nicht gemeint sind die Token mit anderer Bauart: FileShareService (je Link,
 * base64url, 32 Zeichen), OfficeTokenService (je Datei und Person, mit Ablauf) und
 * der Validator von RememberLoginService (Paar aus Auswahl und Nachweis, mit
 * Ablauf). Der Validator hat sogar dieselben 64 Hex-Zeichen - gleicher Code ist
 * aber keine doppelte Regel, solange sich beide unabhängig ändern dürfen. Geprüft
 * wird deshalb, wo die Methoden erklärt sind, und nicht, wo die Zeichenform steht.
 */
final class PersonalAccessTokenServicesShareOneBaseTest extends TestCase
{
    /** @return array<string, array{0: class-string}> */
    public static function serviceProvider(): array
    {
        return [
            'Kalender-Abo' => [CalendarSubscriptionService::class],
            'Noten-Ordner' => [WebdavAccessService::class],
        ];
    }

    /** @param class-string $service */
    #[DataProvider('serviceProvider')]
    public function testEveryPersonalTokenServiceUsesTheSharedBase(string $service): void
    {
        $this->assertTrue(
            is_subclass_of($service, PersonalAccessTokenService::class),
            $service . ' muss den gemeinsamen Unterbau nutzen, statt die Token-Regel abzuschreiben.'
        );
    }

    /**
     * Was der Unterbau beantwortet, beantwortet kein Dienst noch einmal selbst.
     *
     * @param class-string $service
     */
    #[DataProvider('serviceProvider')]
    public function testNoServiceBringsItsOwnTokenHandling(string $service): void
    {
        $own = new ReflectionClass($service);

        foreach (['hashToken', 'rotateTokenForUser', 'hasTokenForUser'] as $method) {
            $this->assertSame(
                PersonalAccessTokenService::class,
                $own->getMethod($method)->getDeclaringClass()->getName(),
                sprintf('%s::%s() gehört in den gemeinsamen Unterbau, nicht hierher.', $service, $method)
            );
        }

        $this->assertFalse(
            $own->hasConstant('TOKEN_PATTERN') && $own->getReflectionConstant('TOKEN_PATTERN')?->getDeclaringClass()
                ->getName() === $service,
            $service . ' darf TOKEN_PATTERN nicht noch einmal setzen.'
        );
    }
}
