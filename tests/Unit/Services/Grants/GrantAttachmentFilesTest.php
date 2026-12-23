<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Grants;

use App\Services\Grants\GrantAttachmentFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ein Name im ZIP der Förder-Downloads muss sich unter Windows entpacken lassen.
 *
 * Pfadtrenner und Steuerzeichen waren schon abgefangen, die Gerätenamen nicht:
 * `CON`, `PRN`, `AUX`, `NUL`, `COM1`-`COM9` und `LPT1`-`LPT9` kann Windows bis
 * heute nicht als Datei anlegen - auch nicht mit Endung und unabhängig von der
 * Schreibweise. Ein Beleg, der als `NUL.pdf` hochgeladen wurde, blockierte damit
 * das Entpacken des ganzen Archivs (Antwort 1 aus Review-Lauf 113).
 */
final class GrantAttachmentFilesTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function reservedNames(): array
    {
        return [
            'ohne Endung' => ['CON', 'CON_'],
            'mit Endung' => ['NUL.pdf', 'NUL_.pdf'],
            'klein geschrieben' => ['con.jpg', 'con_.jpg'],
            'gemischte Schreibweise' => ['Aux.PDF', 'Aux_.PDF'],
            'serielle Schnittstelle' => ['COM1.jpg', 'COM1_.jpg'],
            'Druckerschnittstelle' => ['lpt9.txt', 'lpt9_.txt'],
            'zwei Endungen' => ['prn.tar.gz', 'prn_.tar.gz'],
        ];
    }

    #[DataProvider('reservedNames')]
    public function testReservedWindowsNamesGetAnUnderscore(string $name, string $expected): void
    {
        self::assertSame($expected, GrantAttachmentFiles::safeName($name, 'Datei'));
    }

    /** @return array<string, array{0: string}> */
    public static function harmlessNames(): array
    {
        return [
            'Gerätename als Wortanfang' => ['CONTRACT.pdf'],
            'Gerätename als Wortteil' => ['Aufnahme-CON.pdf'],
            'Nummer jenseits des Bereichs' => ['COM10.pdf'],
            'Null mit zwei L' => ['NULL.pdf'],
            'Schnittstelle ohne Nummer' => ['COM.pdf'],
            'gewöhnlicher Beleg' => ['Rechnung Jänner.pdf'],
        ];
    }

    /**
     * Die Absicherung greift nur bei genau diesen Namen: Ein Beleg wird nicht
     * umbenannt, nur weil sein Name mit `CON` beginnt.
     */
    #[DataProvider('harmlessNames')]
    public function testOrdinaryNamesStayUntouched(string $name): void
    {
        self::assertSame($name, GrantAttachmentFiles::safeName($name, 'Datei'));
    }
}
