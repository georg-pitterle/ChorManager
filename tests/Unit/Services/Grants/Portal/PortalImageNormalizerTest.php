<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Grants\Portal;

use App\Services\Grants\Portal\NormalizedImage;
use App\Services\Grants\Portal\PortalImageNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * Bildbelege werden fürs Förderportal verkleinert und als JPEG abgelegt
 * (lange Seite höchstens 2000 px, Qualität 80).
 */
final class PortalImageNormalizerTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../../../Fixtures/images/';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
    }

    public function testShrinksLongSideTo2000(): void
    {
        $source = $this->temp();
        imagejpeg(self::noise(4000, 3000), $source, 95);

        $image = $this->normalize($source, 'image/jpeg');

        self::assertSame([2000, 1500], [$image->widthPx, $image->heightPx]);
        self::assertSame([2000, 1500], array_slice((array) getimagesize($image->path), 0, 2));
        self::assertLessThan(filesize($source), $image->bytes);
        self::assertSame((int) filesize($image->path), $image->bytes);
    }

    public function testAppliesExifOrientation(): void
    {
        // tall.jpg: gespeichert 200 x 100, links ein blauer Streifen, EXIF-Orientierung 6.
        $image = $this->normalize(self::FIXTURES . 'tall.jpg', 'image/jpeg');

        self::assertSame([100, 200], [$image->widthPx, $image->heightPx]);
        $gd = imagecreatefromjpeg($image->path);
        self::assertNotFalse($gd);
        // Orientierung 6 heißt: 90° im Uhrzeigersinn drehen - der linke Streifen liegt dann oben.
        [$red, , $blue] = self::rgb($gd, 50, 10);
        self::assertGreaterThan($red, $blue);
        [$red, , $blue] = self::rgb($gd, 50, 190);
        self::assertGreaterThan($blue, $red);
    }

    public function testPngBecomesJpegOnWhite(): void
    {
        // alpha.png: links rot, rechts durchsichtig.
        $image = $this->normalize(self::FIXTURES . 'alpha.png', 'image/png');

        self::assertSame(IMAGETYPE_JPEG, getimagesize($image->path)[2] ?? null);
        $gd = imagecreatefromjpeg($image->path);
        self::assertNotFalse($gd);
        self::assertGreaterThan(240, min(self::rgb($gd, 80, 50)));
    }

    public function testSmallImageIsNotEnlarged(): void
    {
        $source = $this->temp();
        imagejpeg(self::noise(640, 480), $source, 80);

        $image = $this->normalize($source, 'image/jpeg');

        self::assertSame([640, 480], [$image->widthPx, $image->heightPx]);
    }

    public function testUnreadableImageReturnsNull(): void
    {
        $source = $this->temp();
        file_put_contents($source, 'kein Bild');

        self::assertNull((new PortalImageNormalizer())->normalize($source, 'image/jpeg'));
    }

    public function testImageWithTooManyPixelsIsRejectedBeforeDecoding(): void
    {
        // Einfarbig, als Datei winzig - entpackt wären es 9000 x 6000 Pixel (54 MP).
        $source = $this->temp();
        $huge = imagecreate(9000, 6000);
        imagecolorallocate($huge, 255, 255, 255);
        imagepng($huge, $source, 9);
        self::assertLessThan(100_000, filesize($source));

        self::assertNull((new PortalImageNormalizer())->normalize($source, 'image/png'));
    }

    /**
     * Das Paket legt seine Arbeitsdateien in einem eigenen Verzeichnis ab und räumt
     * dieses am Ende weg. Schrieb das verkleinerte Bild weiterhin ins Temp-Verzeichnis
     * des Systems, musste es der Aufrufer von dort erst herüberschieben - und genau
     * dieses Verschieben scheiterte still, wenn beide auf verschiedenen Dateisystemen
     * liegen.
     */
    public function testWritesIntoTheGivenDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/normalizer-dir-' . bin2hex(random_bytes(4));
        mkdir($directory, 0700);
        $source = $this->temp();
        imagejpeg(self::noise(200, 100), $source, 95);

        try {
            $image = (new PortalImageNormalizer())->normalize($source, 'image/jpeg', $directory);

            self::assertNotNull($image);
            $this->tempFiles[] = $image->path;
            self::assertSame($directory, dirname($image->path));
            self::assertFileExists($image->path);
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    public function testCanReadFollowsTheGdBuild(): void
    {
        $normalizer = new PortalImageNormalizer();

        self::assertTrue($normalizer->canRead('image/jpeg'));
        self::assertTrue($normalizer->canRead('image/png'));
        self::assertSame((imagetypes() & IMG_WEBP) !== 0, $normalizer->canRead('image/webp'));
        self::assertFalse($normalizer->canRead('application/pdf'));
    }

    private function normalize(string $source, string $mimeType): NormalizedImage
    {
        $image = (new PortalImageNormalizer())->normalize($source, $mimeType);
        self::assertNotNull($image);
        $this->tempFiles[] = $image->path;

        return $image;
    }

    private function temp(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'normalizer-test');
        $this->tempFiles[] = $path;

        return $path;
    }

    /** Rauschen, damit das JPEG nicht schon von sich aus winzig ist. */
    private static function noise(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xFFFFFF));
            }
        }

        return $image;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(\GdImage $image, int $x, int $y): array
    {
        $color = imagecolorat($image, $x, $y);

        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
    }
}
