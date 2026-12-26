<?php

declare(strict_types=1);

namespace App\Util;

use Psr\Http\Message\UploadedFileInterface;

class UploadValidator
{
    // Size constants in bytes
    public const MAX_IMAGE_SIZE = 2 * 1024 * 1024;           // 2 MB
    public const MAX_NON_IMAGE_SIZE = 10 * 1024 * 1024;      // 10 MB
    public const MAX_AUDIO_SIZE = 30 * 1024 * 1024;          // 30 MB

    // Image MIME types allowed
    /** @var list<string> */
    private static array $imageMimeTypes = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /**
     * Übungsaufnahmen am Lied. Eigene Grenze, weil die zehn MB für sonstige
     * Dateien für eine Probeaufnahme nicht reichen - eine Stunde Chorprobe als
     * MP3 liegt darüber. Was hier steht, gibt zugleich vor, was
     * DownloadController streamen darf; beides auseinanderlaufen zu lassen,
     * hatte den Abspieler auf der Download-Seite unerreichbar gemacht.
     */
    /** @var list<string> */
    private static array $audioMimeTypes = [
        'audio/mpeg',
        'audio/midi',
        'audio/x-midi',
        'application/x-midi',
    ];

    // Non-image (document) MIME types allowed
    /** @var list<string> */
    private static array $nonImageMimeTypes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain',
    ];

    /**
     * Validate image file size against 2 MB limit.
     * Returns array with 'valid' (bool) and optional 'error' (string).
     */
    public static function validateImageSize(int $sizeBytes, string $mimeType): array
    {
        $mimeType = self::normalizeMimeType($mimeType);

        if (!self::isImageMimeType($mimeType)) {
            return [
                'valid' => false,
                'error' => "MIME type '$mimeType' ist kein erlaubtes Bildformat.",
                'reason' => 'invalid_mime_type',
            ];
        }

        if ($sizeBytes <= 0) {
            return [
                'valid' => false,
                'error' => 'Bilddatei hat keine gültige Größe.',
                'reason' => 'invalid_size',
            ];
        }

        if ($sizeBytes > self::MAX_IMAGE_SIZE) {
            return [
                'valid' => false,
                'error' => sprintf(
                    'Bilddatei zu groß: %s MB. Maximal erlaubt: 2 MB.',
                    round($sizeBytes / (1024 * 1024), 1)
                ),
                'reason' => 'size_exceeded',
            ];
        }

        return ['valid' => true];
    }

    /**
     * Validate file size (image or non-image) against appropriate limit.
     * Returns array with 'valid' (bool) and optional 'error' (string).
     */
    public static function validateFileSize(int $sizeBytes, string $mimeType): array
    {
        $mimeType = self::normalizeMimeType($mimeType);

        // Gleiche Grenze wie validateImageSize(): 0-Byte-Uploads sind nie ein gültiger Anhang.
        if ($sizeBytes <= 0) {
            return [
                'valid' => false,
                'error' => 'Datei hat keine gültige Größe.',
                'reason' => 'invalid_size',
            ];
        }

        if (!self::isAllowedMimeType($mimeType)) {
            return [
                'valid' => false,
                'error' => "MIME type '$mimeType' ist kein erlaubter Dateityp.",
                'reason' => 'invalid_mime_type',
            ];
        }

        [$limit, $limitMB, $type] = match (true) {
            self::isImageMimeType($mimeType) => [self::MAX_IMAGE_SIZE, 2, 'Bilddatei'],
            self::isAudioMimeType($mimeType) => [self::MAX_AUDIO_SIZE, 30, 'Audiodatei'],
            default => [self::MAX_NON_IMAGE_SIZE, 10, 'Datei'],
        };

        if ($sizeBytes > $limit) {
            return [
                'valid' => false,
                'error' => sprintf(
                    '%s zu groß: %s MB. Maximal erlaubt: %d MB.',
                    $type,
                    round($sizeBytes / (1024 * 1024), 1),
                    $limitMB
                ),
                'reason' => 'size_exceeded',
            ];
        }

        return ['valid' => true];
    }

    /**
     * Check if a MIME type is categorized as an image.
     */
    public static function isImageMimeType(string $mimeType): bool
    {
        return in_array(self::normalizeMimeType($mimeType), self::$imageMimeTypes, true);
    }

    /**
     * Check if a MIME type is a playable rehearsal recording.
     */
    public static function isAudioMimeType(string $mimeType): bool
    {
        return in_array(self::normalizeMimeType($mimeType), self::$audioMimeTypes, true);
    }

    public static function isAllowedMimeType(string $mimeType): bool
    {
        return in_array(self::normalizeMimeType($mimeType), self::getAllowedMimeTypes(), true);
    }

    public static function normalizeMimeType(string $mimeType): string
    {
        return trim(strtolower($mimeType));
    }

    public static function detectMimeType(UploadedFileInterface $file): string
    {
        $uri = $file->getStream()->getMetadata('uri');
        if (is_string($uri) && $uri !== '' && is_file($uri)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->file($uri);
            if (is_string($mimeType) && $mimeType !== '') {
                return self::normalizeMimeType($mimeType);
            }
        }

        return self::normalizeMimeType($file->getClientMediaType() ?: 'application/octet-stream');
    }

    /**
     * Translate PHP upload error code to a user-friendly error message.
     * Returns null when there is no actionable error for the user.
     */
    public static function getUploadErrorMessage(int $errorCode, string $fileLabel = 'Datei'): ?string
    {
        $label = trim($fileLabel) !== '' ? trim($fileLabel) : 'Datei';

        return match ($errorCode) {
            UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
                '%s ist zu groß und überschreitet das Upload-Limit. Bitte Datei verkleinern und erneut hochladen.',
                $label
            ),
            UPLOAD_ERR_PARTIAL => sprintf('%s wurde nur teilweise hochgeladen. Bitte erneut versuchen.', $label),
            UPLOAD_ERR_NO_TMP_DIR => 'Upload temporär nicht verfügbar (Temp-Verzeichnis fehlt).',
            UPLOAD_ERR_CANT_WRITE => 'Upload fehlgeschlagen (Datei konnte nicht gespeichert werden).',
            UPLOAD_ERR_EXTENSION => 'Upload wurde durch eine Server-Erweiterung abgebrochen.',
            default => 'Beim Upload ist ein unbekannter Fehler aufgetreten.',
        };
    }

    /**
     * Get list of allowed image MIME types.
     *
     * @return list<string>
     */
    public static function getImageMimeTypes(): array
    {
        return self::$imageMimeTypes;
    }

    /**
     * Get list of allowed non-image MIME types.
     *
     * @return list<string>
     */
    public static function getNonImageMimeTypes(): array
    {
        return self::$nonImageMimeTypes;
    }

    /**
     * Get list of allowed audio MIME types.
     *
     * @return list<string>
     */
    public static function getAudioMimeTypes(): array
    {
        return self::$audioMimeTypes;
    }

    /**
     * Grenzen für die Vorprüfung im Browser (public/js/upload-helper.js). Sie kommen von
     * hier, damit Browser und Server dieselben Zahlen verwenden.
     *
     * @return array{image: int, audio: int, default: int, imageTypes: list<string>, audioTypes: list<string>,
     *     maxFiles: int}
     */
    public static function clientLimits(): array
    {
        return [
            'image' => self::MAX_IMAGE_SIZE,
            'audio' => self::MAX_AUDIO_SIZE,
            'default' => self::MAX_NON_IMAGE_SIZE,
            'imageTypes' => self::$imageMimeTypes,
            'audioTypes' => self::$audioMimeTypes,
            'maxFiles' => UploadFileCountGuard::MAX_FILES,
        ];
    }

    /**
     * Get all allowed MIME types in one array.
     *
     * @return list<string>
     */
    public static function getAllowedMimeTypes(): array
    {
        return array_merge(self::$imageMimeTypes, self::$nonImageMimeTypes, self::$audioMimeTypes);
    }
}
