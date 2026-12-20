<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Dateiinhalte für die Seed-Anhänge.
 *
 * Vorher trugen alle Seed-Anhänge entweder `text/plain` oder ein PDF-MIME mit
 * reinem Text dahinter. Im Vorschau-Modal blieb der PDF-Rahmen damit leer, und
 * ein Bild kam in den Testdaten überhaupt nicht vor - man konnte die Vorschau in
 * Dev also nicht sehen, obwohl sie funktionierte.
 *
 * Die Inhalte sind bewusst winzig: sie sollen zeigen, dass die Anzeige greift,
 * nicht die Datenbank füllen.
 */
final class DevSeedAttachmentFixtures
{
    /**
     * Ein kurzer vierstimmiger Satz als Standard-MIDI-Datei (Format 1): acht
     * Takte Kadenz in C-Dur, je Stimme eine Spur mit „Choir Aahs“ (Programm 52),
     * davor eine Tempospur mit 100 Schlägen je Minute. Gut 19 Sekunden - genug,
     * um im MIDI-Player Position, Tempo und Anhalten auszuprobieren.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function midi(): array
    {
        $ticksPerQuarter = 480;
        $bar = 4 * $ticksPerQuarter;
        // Sopran, Alt, Tenor, Bass je Takt: C F G C a d G C.
        $voices = [
            [72, 72, 71, 72, 72, 74, 71, 72],
            [67, 69, 67, 67, 69, 69, 67, 67],
            [64, 65, 62, 64, 64, 65, 62, 64],
            [48, 53, 43, 48, 45, 50, 43, 48],
        ];

        // Tempo 600000 µs je Viertel = 100 bpm, 4/4-Takt.
        $tracks = ["\x00\xFF\x51\x03\x09\x27\xC0" . "\x00\xFF\x58\x04\x04\x02\x18\x08"];
        foreach ($voices as $channel => $pitches) {
            $events = "\x00" . chr(0xC0 | $channel) . chr(52);
            foreach ($pitches as $pitch) {
                $events .= "\x00" . chr(0x90 | $channel) . chr($pitch) . chr(80);
                $events .= self::midiDelta($bar) . chr(0x80 | $channel) . chr($pitch) . "\x40";
            }
            $tracks[] = $events;
        }

        $content = 'MThd' . pack('Nnnn', 6, 1, count($tracks), $ticksPerQuarter);
        foreach ($tracks as $events) {
            $events .= "\x00\xFF\x2F\x00";
            $content .= 'MTrk' . pack('N', strlen($events)) . $events;
        }

        return ['mime_type' => 'audio/midi', 'extension' => 'mid', 'content' => $content];
    }

    /**
     * Zeitabstand als MIDI-Zahl variabler Länge: 7 Bit je Byte, gesetztes
     * oberstes Bit heißt „es folgt noch ein Byte“.
     */
    private static function midiDelta(int $ticks): string
    {
        $bytes = chr($ticks & 0x7F);
        $ticks >>= 7;
        while ($ticks > 0) {
            $bytes = chr(($ticks & 0x7F) | 0x80) . $bytes;
            $ticks >>= 7;
        }

        return $bytes;
    }

    /**
     * Ein von Hand gebautes, gültiges PDF. Kein Generator nötig - die Datei
     * besteht aus fünf Objekten, der Querverweistabelle mit den Byte-Abständen
     * und einem Trailer. Ohne die Tabelle bauen Betrachter den Verweisbaum
     * selbst neu auf, der Importer des Förderportal-Pakets aber lehnt die
     * Datei als beschädigt ab.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function pdf(string $caption): array
    {
        // Rückstrich und Klammern beenden in PDF eine Textzeichenkette. Ein
        // Betreff wie "Beleg (Kopie)" machte die Datei sonst unlesbar.
        // Helvetica liest die Bytes als WinAnsi (Windows-1252); UTF-8 käme als
        // „Ã¶“ statt „ö“ heraus. Zeichen außerhalb davon werden zu „?“.
        $winAnsi = (string) mb_convert_encoding($caption, 'Windows-1252', 'UTF-8');
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $winAnsi);
        $stream = 'BT /F1 18 Tf 60 700 Td (' . $escaped . ') Tj ET';

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                . '/Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            '<< /Length ' . strlen($stream) . " >> stream\n" . $stream . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        $content = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($content);
            $content .= ($index + 1) . " 0 obj " . $object . " endobj\n";
        }
        $xref = strlen($content);
        // Jeder Eintrag ist genau 20 Bytes lang, das Zeilenende eingeschlossen.
        $content .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $content .= sprintf("%010d 00000 n \n", $offset);
        }
        $content .= "trailer << /Root 1 0 R /Size " . (count($objects) + 1) . " >>\n"
            . "startxref\n" . $xref . "\n%%EOF\n";

        return ['mime_type' => 'application/pdf', 'extension' => 'pdf', 'content' => $content];
    }

    /**
     * Ein Kassenbon als Handyfoto: 4000 x 3000 Pixel, über 3 MB. Zeigt im Paket fürs
     * Förderportal, dass große Bilder verkleinert werden. Erzeugt mit GD (im Produktions-
     * Image vorhanden) aus einem festen Startwert, damit jeder Lauf dasselbe Bild liefert.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function receiptPhoto(): array
    {
        mt_srand(4711);
        $image = imagecreatetruecolor(4000, 3000);
        for ($y = 0; $y < 3000; $y += 4) {
            $base = 200 - intdiv($y, 30);
            for ($x = 0; $x < 4000; $x += 4) {
                $shade = $base + mt_rand(-40, 40);
                $color = (int) imagecolorallocate(
                    $image,
                    max(0, min(255, $shade)),
                    max(0, min(255, $shade - 10)),
                    max(0, min(255, $shade - 30))
                );
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, $color);
            }
        }
        mt_srand();
        ob_start();
        imagejpeg($image, null, 90);

        return ['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'content' => (string) ob_get_clean()];
    }

    /**
     * Minimales Textdokument (ODF), das Collabora öffnet.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function odt(string $text): array
    {
        $mimeType = 'application/vnd.oasis.opendocument.text';

        return [
            'mime_type' => $mimeType,
            'extension' => 'odt',
            'content' => self::zip([
                'mimetype' => $mimeType,
                'META-INF/manifest.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                    . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0"'
                    . ' manifest:version="1.2">'
                    . '<manifest:file-entry manifest:full-path="/" manifest:media-type="' . $mimeType . '"/>'
                    . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                    . '</manifest:manifest>',
                'content.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                    . '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
                    . ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" office:version="1.2">'
                    . '<office:body><office:text><text:p>' . htmlspecialchars($text, ENT_XML1) . '</text:p>'
                    . '</office:text></office:body></office:document-content>',
            ]),
        ];
    }

    /**
     * Minimales Word-Dokument (OOXML), das Collabora öffnet.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function docx(string $text): array
    {
        return [
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => 'docx',
            'content' => self::zip([
                '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                    . '<Default Extension="xml" ContentType="application/xml"/>'
                    . '<Override PartName="/word/document.xml"'
                    . ' ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                    . '</Types>',
                '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    . '<Relationship Id="rId1"'
                    . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
                    . ' Target="word/document.xml"/>'
                    . '</Relationships>',
                'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                    . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                    . '<w:body><w:p><w:r><w:t>' . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p></w:body>'
                    . '</w:document>',
            ]),
        ];
    }

    /**
     * Packt Einträge in ein ZIP. Der erste bleibt unkomprimiert - ODF verlangt das
     * für `mimetype`, OOXML stört es nicht.
     *
     * @param array<string, string> $entries
     */
    private static function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'seedzip');
        if ($path === false) {
            throw new \RuntimeException('Could not create temporary file.');
        }

        try {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Could not create zip archive.');
            }
            $first = true;
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, $content);
                if ($first) {
                    $zip->setCompressionName($name, \ZipArchive::CM_STORE);
                    $first = false;
                }
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Ein 1x1 Pixel großes PNG, base64-kodiert abgelegt. Kleiner geht ein
     * gültiges PNG nicht.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    /**
     * Die Motive, die unter assets/seed/ liegen.
     *
     * @return list<string>
     */
    public static function seedImageNames(): array
    {
        return ['notenblatt', 'sponsorenlogo', 'auftrittsfoto'];
    }

    /**
     * Der Ablageort eines Motivs. Getrennt vom Namen, damit der Generator und
     * die Tests nicht je einen eigenen Pfad zusammensetzen.
     */
    public static function seedImagePath(string $name): string
    {
        return dirname(__DIR__, 2) . '/assets/seed/' . $name . '.png';
    }

    /**
     * Ein echtes Bild aus assets/seed/.
     *
     * Vorher stand hier ein 1x1-Pixel als base64: technisch ein gültiges PNG,
     * in der Vorschau aber eine leere Fläche - der Grund, warum sich die
     * Bildvorschau in Dev nicht ansehen ließ.
     *
     * Gezeichnet werden die Motive von bin/generate_seed_images.php, und zwar
     * einmalig. Der Seed liest sie nur: ein Seed-Lauf soll keine Bildbibliothek
     * voraussetzen, und die Testdaten sollen sich zwischen zwei Läufen nicht
     * unbemerkt ändern.
     *
     * Welches Motiv es wird, entscheidet der Name - fest, damit ein zweiter
     * Lauf dasselbe Bild an dieselbe Stelle legt.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function png(string $caption): array
    {
        $names = self::seedImageNames();
        $name = $names[crc32($caption) % count($names)];
        $path = self::seedImagePath($name);

        $content = is_readable($path) ? file_get_contents($path) : false;

        if ($content === false || $content === '') {
            // Absichtlich ein Abbruch statt eines Ersatzbildes: ein stiller
            // Rückfall auf einen Platzhalter war genau der Zustand, der hier
            // behoben wurde.
            throw new \RuntimeException(
                'Seed-Bild fehlt: ' . $path . ' - bitte bin/generate_seed_images.php ausführen.'
            );
        }

        return [
            'mime_type' => 'image/png',
            'extension' => 'png',
            'content'   => $content,
        ];
    }

    /**
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function text(string $body): array
    {
        return ['mime_type' => 'text/plain', 'extension' => 'txt', 'content' => $body];
    }

    /**
     * Kein echtes Office-Dokument, sondern ein Platzhalter mit dem passenden
     * MIME-Typ. Er dient genau einem Zweck: zu zeigen, dass ein nicht
     * darstellbarer Anhang in der Oberfläche keinen Vorschau-Knopf bekommt.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function wordDocument(string $caption): array
    {
        return [
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => 'docx',
            'content'   => 'Platzhalter für ein Word-Dokument: ' . $caption
                . '. Dieser Anhang hat bewusst keine Vorschau.',
        ];
    }

    /**
     * Die vier Typen reihum. Damit bekommt jeder Bereich, der mehr als drei
     * Anhänge anlegt, sowohl darstellbare als auch nicht darstellbare - beide
     * Zustände der Oberfläche sind in Dev also sofort zu sehen.
     *
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function forSlot(int $slot, string $caption): array
    {
        return match ($slot % 4) {
            1 => self::pdf($caption),
            2 => self::png($caption),
            3 => self::text($caption . ' - Testinhalt als reiner Text.'),
            default => self::wordDocument($caption),
        };
    }

    /**
     * Der Typ für den n-ten Anhang eines Lieds. Die Rotation läuft über Lied
     * und Platz zusammen: Innerhalb einer Runde wechselt der Typ von Lied zu
     * Lied, und jedes Lied durchläuft über vier Plätze alle vier Typen - also
     * auch ein PDF für die Gruppe "Noten" auf dem Probenmaterial.
     *
     * Eine Rotation über die laufende Nummer aller Anhänge wäre bei einer
     * Liedzahl, die durch 4 teilbar ist, für jedes Lied immer derselbe Typ.
     *
     * @param int $songIndex Position des Lieds, ab 0
     * @param int $slot      Nummer des Anhangs am Lied, ab 1
     * @return array{mime_type: string, extension: string, content: string}
     */
    public static function forSong(int $songIndex, int $slot, string $caption): array
    {
        return self::forSlot($songIndex + $slot, $caption);
    }
}
