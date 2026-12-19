<?php

declare(strict_types=1);

namespace App\Services\Grants\Portal;

/** Ein Hinweis zum Paket, auf der Seite und am Ende der Aufstellung. */
final class PortalHint
{
    public const TOO_MANY_FILES = 'too_many_files';
    public const OVERSIZE_BOOKING = 'oversize_booking';
    public const UNSUPPORTED_FORMAT = 'unsupported_format';
    public const NO_ATTACHMENT = 'no_attachment';
    public const UNREADABLE = 'unreadable';
    public const OVERSIZE_FILE = 'oversize_file';

    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly ?int $runningNumber = null,
    ) {
    }
}
