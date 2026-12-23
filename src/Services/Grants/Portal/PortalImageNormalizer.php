<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

/**
 * Bereitet Bildbelege fürs Förderportal auf: richtig gedreht (EXIF), lange Seite höchstens
 * 2000 px, als JPEG mit Qualität 80 auf weißem Grund. Nur GD - in Produktion gibt es
 * kein Imagick.
 */
final class PortalImageNormalizer
{
    public const MAX_LONG_SIDE = 2000;
    public const JPEG_QUALITY = 80;

    /**
     * Obergrenze vor dem Entpacken: 50 MP brauchen in GD rund 200 MB. Ein klein komprimiertes
     * Bild mit riesigen Maßen sprengte sonst das Speicherlimit und brach den ganzen Download ab.
     */
    public const MAX_PIXELS = 50_000_000;

    /** @var array<string, int> MIME-Typ => GD-Bit aus imagetypes() */
    private const READABLE = [
        'image/jpeg' => IMG_JPG,
        'image/png' => IMG_PNG,
        'image/gif' => IMG_GIF,
        'image/webp' => IMG_WEBP,
    ];

    public function canRead(string $mimeType): bool
    {
        $bit = self::READABLE[$mimeType] ?? null;

        return $bit !== null && (imagetypes() & $bit) !== 0;
    }

    /**
     * Null, wenn GD das Bild nicht lesen kann. Die Temp-Datei löscht der Aufrufer.
     *
     * @param string|null $directory Zielverzeichnis des verkleinerten Bildes; ohne Angabe
     *                               das Temp-Verzeichnis des Systems. Gleiche Rolle wie bei
     *                               `GrantAttachmentFiles::copyToTemp()`: Der Paketbau legt
     *                               alle Arbeitsdateien in sein eigenes Verzeichnis, statt
     *                               sie nachträglich dorthin zu verschieben.
     */
    public function normalize(string $path, string $mimeType, ?string $directory = null): ?NormalizedImage
    {
        if (!$this->canRead($mimeType)) {
            return null;
        }
        $size = @getimagesize($path);
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        $data = @file_get_contents($path);
        $source = $data === false || $data === '' ? false : @imagecreatefromstring($data);
        unset($data);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1.0, self::MAX_LONG_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        // Weißer Grund: durchsichtige Flächen eines PNG werden sonst schwarz.
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        unset($source);
        // Erst nach dem Verkleinern drehen: imagerotate legt eine zweite Kopie an.
        $target = self::orient($target, $mimeType === 'image/jpeg' ? self::exifOrientation($path) : 1);
        $targetWidth = imagesx($target);
        $targetHeight = imagesy($target);

        $output = tempnam($directory ?? sys_get_temp_dir(), 'grant-image');
        if ($output === false || !imagejpeg($target, $output, self::JPEG_QUALITY)) {
            if ($output !== false) {
                @unlink($output);
            }
            throw new \RuntimeException('Could not write the normalized image.');
        }
        clearstatcache(true, $output);

        return new NormalizedImage($output, $targetWidth, $targetHeight, (int) filesize($output));
    }

    /** EXIF-Orientierung 1-8; ohne exif-Erweiterung oder Angabe 1. */
    private static function exifOrientation(string $path): int
    {
        if (!\function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path);
        $orientation = \is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /** GD dreht bei positivem Winkel gegen den Uhrzeigersinn. */
    private static function orient(\GdImage $image, int $orientation): \GdImage
    {
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            5, 8 => imagerotate($image, 90, 0),
            6, 7 => imagerotate($image, -90, 0),
            default => $image,
        };
        if ($rotated === false) {
            return $image;
        }
        match ($orientation) {
            2 => imageflip($rotated, IMG_FLIP_HORIZONTAL),
            4, 5, 7 => imageflip($rotated, IMG_FLIP_VERTICAL),
            default => null,
        };

        return $rotated;
    }
}
