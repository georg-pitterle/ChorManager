<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

/**
 * Grenzen des Förderportals laut Rückmeldung der Obfrau (Dezember 2026): 10 MB je Upload,
 * ein Dokument je Upload, höchstens 6 Dateien je Antrag, nur bestimmte Dateitypen.
 */
final class PortalLimits
{
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    /** Geteilt wird schon bei 9,5 MB: die Schätzung ist nicht auf das Byte genau. */
    public const SPLIT_BYTES = 9_961_472;

    public const MAX_FILES = 6;

    /** Zuschlag für die Aufstellung in der ersten Datei. */
    public const SUMMARY_ESTIMATE_BYTES = 200 * 1024;

    /** Schätzung je Bild nach dem Verkleinern (2000 px, JPEG-Qualität 80). */
    public const IMAGE_ESTIMATE_CAP = 700 * 1024;

    /** @var list<string> Office-Belege, die das Portal annimmt; sie gehen als eigene Datei. */
    public const OFFICE_MIME_TYPES = [
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public const PDF_MIME_TYPE = 'application/pdf';
}
