<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Die Datenbankzeile eines Anhangs zeigt auf eine Datei, die es auf der Platte
 * nicht gibt. Trägt nur die ID - Datei- und Personennamen gehören in keine
 * Meldung.
 */
final class AttachmentContentMissingException extends \RuntimeException
{
    public function __construct(public readonly int $attachmentId)
    {
        parent::__construct('Attachment content is missing for attachment ' . $attachmentId . '.');
    }
}
