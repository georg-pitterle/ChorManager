<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\DevSeedAttachmentFixtures;
use App\Services\Pdf\TcLibPdfAssembler;
use App\Util\AttachmentPreview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Seed-Anhänge trugen bisher PDF-MIME und enthielten reinen Text. Im
 * Vorschau-Modal blieb der Rahmen damit leer - genau der Fall, den man beim
 * Entwickeln sehen will. Diese Fixtures liefern Inhalte, die zu ihrem Typ
 * passen, und je einen darstellbaren und einen nicht darstellbaren Vertreter.
 */
final class DevSeedAttachmentFixturesTest extends TestCase
{
    public function testPdfCarriesTheMagicNumberAndTheCaption(): void
    {
        $fixture = DevSeedAttachmentFixtures::pdf('Testbeleg');

        $this->assertSame('application/pdf', $fixture['mime_type']);
        $this->assertSame('pdf', $fixture['extension']);
        $this->assertStringStartsWith('%PDF-1.', $fixture['content']);
        $this->assertStringContainsString('%%EOF', $fixture['content']);
        $this->assertStringContainsString('Testbeleg', $fixture['content']);
    }

    /**
     * Klammern und Rückstriche beenden in PDF eine Textzeichenkette. Ein
     * Betreff mit Klammer würde die Datei sonst unlesbar machen.
     */
    /**
     * Ohne Querverweistabelle lehnte der Importer des Förderportal-Pakets jedes Seed-PDF als
     * beschädigt ab; Betrachter bauen die Tabelle selbst, der Importer nicht.
     */
    public function testPdfCanBeImportedIntoThePortalPackage(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'seed-pdf-test');
        file_put_contents($path, DevSeedAttachmentFixtures::pdf('Rechnung: Förderzusage (Kopie)')['content']);
        try {
            $this->assertSame(1, (new TcLibPdfAssembler())->countPdfPages($path));
        } finally {
            unlink($path);
        }
    }

    public function testReceiptPhotoIsALargeJpegThatStaysTheSame(): void
    {
        $photo = DevSeedAttachmentFixtures::receiptPhoto();

        $this->assertSame('image/jpeg', $photo['mime_type']);
        $this->assertSame('jpg', $photo['extension']);
        $this->assertGreaterThan(2 * 1024 * 1024, strlen($photo['content']));
        $this->assertSame([4000, 3000], array_slice((array) getimagesizefromstring($photo['content']), 0, 2));
        $this->assertSame(sha1($photo['content']), sha1(DevSeedAttachmentFixtures::receiptPhoto()['content']));
    }

    /**
     * Ohne MIDI-Datei im Seed bleibt der MIDI-Player auf der Probenmaterial-Seite
     * in Dev unsichtbar. Die Datei muss so gebaut sein, dass ein Parser sie
     * Chunk für Chunk lesen kann: Kopf, je Spur die genaue Länge, Spurende.
     */
    public function testMidiIsAFourVoiceFileAParserCanWalk(): void
    {
        $midi = DevSeedAttachmentFixtures::midi();

        $this->assertSame('audio/midi', $midi['mime_type']);
        $this->assertSame('mid', $midi['extension']);

        $content = $midi['content'];
        $this->assertSame('MThd', substr($content, 0, 4));
        $header = (array) unpack('Nlength/nformat/ntracks/ndivision', substr($content, 4, 10));
        $this->assertSame(6, $header['length']);
        $this->assertSame(1, $header['format']);
        $this->assertSame(480, $header['division']);

        $offset = 14;
        $tracks = [];
        while ($offset < strlen($content)) {
            $this->assertSame('MTrk', substr($content, $offset, 4), 'Chunk bei Byte ' . $offset);
            $length = (int) unpack('N', substr($content, $offset + 4, 4))[1];
            $tracks[] = substr($content, $offset + 8, $length);
            $offset += 8 + $length;
        }

        $this->assertSame(strlen($content), $offset, 'Die Längenangaben decken die Datei genau ab.');
        $this->assertCount($header['tracks'], $tracks);
        $this->assertCount(5, $tracks, 'Tempospur und vier Stimmen');

        foreach ($tracks as $index => $track) {
            $this->assertStringEndsWith("\xFF\x2F\x00", $track, 'Spurende in Spur ' . $index);
        }
        $this->assertStringContainsString("\xFF\x51\x03", $tracks[0], 'Tempo in der ersten Spur');
        for ($voice = 1; $voice <= 4; $voice++) {
            $channel = $voice - 1;
            $this->assertStringContainsString(chr(0x90 | $channel), $tracks[$voice], 'Noten in Stimme ' . $voice);
        }
    }

    public function testPdfEscapesParenthesesInTheCaption(): void
    {
        $fixture = DevSeedAttachmentFixtures::pdf('Beleg (Kopie)');

        $this->assertStringContainsString('Beleg \\(Kopie\\)', $fixture['content']);
    }

    /**
     * Die Standardschrift Helvetica liest Bytes als WinAnsi. Ein UTF-8-„ö“ (zwei
     * Bytes) erschien in der Vorschau als „Ã¶“ – „Förderzusage“ wurde zu
     * „FÃ¶rderzusage“.
     */
    public function testPdfWritesUmlautsInTheFontsEncoding(): void
    {
        $content = DevSeedAttachmentFixtures::pdf('Förderzusage Südtirol')['content'];

        $this->assertStringContainsString('/Encoding /WinAnsiEncoding', $content);
        $this->assertStringContainsString("(F\xF6rderzusage S\xFCdtirol)", $content);
        $this->assertStringNotContainsString('Förderzusage', $content);
    }

    public function testPngCarriesTheSignature(): void
    {
        $fixture = DevSeedAttachmentFixtures::png('Notenblatt');

        $this->assertSame('image/png', $fixture['mime_type']);
        $this->assertSame('png', $fixture['extension']);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($fixture['content'], 0, 8));
    }

    /**
     * Vorher war das Seed-Bild ein 1x1-Pixel: technisch ein PNG, in der Vorschau
     * aber nichts zu sehen. Die Bilder liegen jetzt als Dateien unter
     * assets/seed/ und werden nicht bei jedem Seed-Lauf neu erzeugt.
     */
    public function testPngIsAnImageOneCanActuallySee(): void
    {
        $fixture = DevSeedAttachmentFixtures::png('Notenblatt');

        $size = getimagesizefromstring($fixture['content']);

        $this->assertIsArray($size);
        $this->assertGreaterThanOrEqual(320, $size[0], 'Breite');
        $this->assertGreaterThanOrEqual(200, $size[1], 'Höhe');
        $this->assertSame('image/png', $size['mime']);
    }

    /**
     * Ein einfarbiges Rechteck wäre technisch ein Bild und in der Vorschau
     * trotzdem nichtssagend. Geprüft wird deshalb, dass wirklich etwas
     * gezeichnet ist: über ein Raster gezählte Farben.
     */
    public function testPngShowsMoreThanOneColour(): void
    {
        foreach (DevSeedAttachmentFixtures::seedImageNames() as $name) {
            $image = imagecreatefromstring(
                (string) file_get_contents(DevSeedAttachmentFixtures::seedImagePath($name))
            );

            $this->assertNotFalse($image, $name);

            $colours = [];
            for ($x = 0; $x < imagesx($image); $x += 16) {
                for ($y = 0; $y < imagesy($image); $y += 16) {
                    $colours[imagecolorat($image, $x, $y)] = true;
                }
            }
        
            $this->assertGreaterThanOrEqual(
                4,
                count($colours),
                $name . ': das Bild wirkt einfarbig, da ist nichts zu sehen'
            );
        }
    }

    /**
     * Die Zuordnung ist fest: derselbe Name liefert immer dasselbe Bild, damit
     * ein zweiter Seed-Lauf keine Unterschiede erzeugt. Verschiedene Namen
     * sollen sich aber unterscheiden, sonst sieht in Dev alles gleich aus.
     */
    public function testPngIsStableForTheSameNameAndVariesBetweenNames(): void
    {
        $first = DevSeedAttachmentFixtures::png('Notenblatt');

        $this->assertSame($first['content'], DevSeedAttachmentFixtures::png('Notenblatt')['content']);

        // Beschriftungen aus dem echten Seed, nicht die Motivnamen: welches Bild
        // ein Anhang bekommt, entscheidet erst die Zuordnung in png().
        $captions = [
            'Notenblatt Song 1 (Version 1)',
            'Anhang zu Aufgabe 4',
            'Beleg zu Laufnummer 12',
            'Logo Musikhaus Weber',
            'Mediadaten Kulturstiftung am Fluss',
            'Anhang zu Aufgabe 9',
        ];

        $contents = [];
        foreach ($captions as $caption) {
            $contents[] = DevSeedAttachmentFixtures::png($caption)['content'];
        }

        $this->assertGreaterThan(
            1,
            count(array_unique($contents)),
            'Alle Anhänge bekommen dasselbe Motiv'
        );
    }

    public function testEverySeedImageIsPresentOnDisk(): void
    {
        foreach (DevSeedAttachmentFixtures::seedImageNames() as $name) {
            $this->assertFileExists(
                DevSeedAttachmentFixtures::seedImagePath($name),
                $name . ': Bild fehlt - bin/generate_seed_images.php ausführen'
            );
        }
    }

    public function testTextCarriesItsBody(): void
    {
        $fixture = DevSeedAttachmentFixtures::text('Zeile mit Umlauten: ärgerlich, größer, über.');

        $this->assertSame('text/plain', $fixture['mime_type']);
        $this->assertSame('txt', $fixture['extension']);
        $this->assertStringContainsString('größer', $fixture['content']);
    }

    public function testWordDocumentIsNotPreviewable(): void
    {
        $fixture = DevSeedAttachmentFixtures::wordDocument('Konzept');

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $fixture['mime_type']
        );
        $this->assertSame('docx', $fixture['extension']);
        $this->assertFalse(AttachmentPreview::isModalPreviewable($fixture['mime_type']));
        $this->assertNotSame('', $fixture['content']);
    }

    public function testTheThreePreviewableFixturesReallyAre(): void
    {
        $previewable = [
            DevSeedAttachmentFixtures::pdf('x'),
            DevSeedAttachmentFixtures::png('x'),
            DevSeedAttachmentFixtures::text('x'),
        ];

        foreach ($previewable as $fixture) {
            $this->assertTrue(AttachmentPreview::isModalPreviewable($fixture['mime_type']), $fixture['mime_type']);
        }
    }

    /**
     * Die Reihum-Auswahl ist das, was den Bereichen ihre Mischung gibt. Über
     * vier aufeinanderfolgende Plätze muss jeder der vier Typen genau einmal
     * vorkommen - sonst bekäme ein Bereich womöglich nur darstellbare Anhänge
     * und der Fall "kein Vorschau-Knopf" wäre in Dev nicht zu sehen.
     */
    public function testRotationYieldsEachTypeOncePerFourSlots(): void
    {
        $types = [];
        for ($slot = 1; $slot <= 4; $slot++) {
            $types[] = DevSeedAttachmentFixtures::forSlot($slot, 'Probe')['mime_type'];
        }

        sort($types);

        $this->assertSame([
            'application/pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'image/png',
            'text/plain',
        ], $types);
    }

    public function testRotationRepeatsAfterFourSlots(): void
    {
        $this->assertSame(
            DevSeedAttachmentFixtures::forSlot(1, 'Probe')['mime_type'],
            DevSeedAttachmentFixtures::forSlot(5, 'Probe')['mime_type']
        );
    }

    /**
     * Jedes Lied mit vier Anhängen bekommt alle vier Typen - auch ein PDF -,
     * gleich wie viele Lieder es gibt. Vorher lief der Typ über die laufende
     * Nummer aller Anhänge; bei 8 Liedern (ein Vielfaches von 4) bekam jedes
     * Lied in jeder Runde denselben Typ, das Probenmaterial zeigte im
     * laufenden Projekt nie die Gruppe "Noten".
     *
     * @return array<string, array{int}>
     */
    public static function songCounts(): array
    {
        return [
            'drei Lieder' => [3],
            'vier Lieder' => [4],
            'acht Lieder wie im Seed' => [8],
            'elf Lieder' => [11],
            'zwölf Lieder' => [12],
        ];
    }

    #[DataProvider('songCounts')]
    public function testEverySongGetsAllFourTypesOverFourSlots(int $songCount): void
    {
        for ($songIndex = 0; $songIndex < $songCount; $songIndex++) {
            $types = [];
            for ($slot = 1; $slot <= 4; $slot++) {
                $types[] = DevSeedAttachmentFixtures::forSong($songIndex, $slot, 'Probe')['mime_type'];
            }
            sort($types);

            $this->assertSame([
                'application/pdf',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'image/png',
                'text/plain',
            ], $types, 'Lied ' . $songIndex . ' von ' . $songCount);
        }
    }

    /**
     * Schon die erste Runde - ein Anhang je Lied - mischt die Typen, damit auch
     * ein Seed mit wenigen Anhängen beide Zustände der Vorschau zeigt.
     */
    public function testFirstRoundAcrossFourSongsMixesAllTypes(): void
    {
        $types = [];
        for ($songIndex = 0; $songIndex < 4; $songIndex++) {
            $types[] = DevSeedAttachmentFixtures::forSong($songIndex, 1, 'Probe')['mime_type'];
        }

        $this->assertCount(4, array_unique($types));
    }
}
