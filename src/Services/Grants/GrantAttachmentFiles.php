<?php

declare(strict_types=1);

namespace App\Services\Grants;

use App\Models\Attachment;
use App\Models\Finance;
use App\Services\AttachmentContentMissingException;
use App\Services\AttachmentStore;
use Psr\Log\LoggerInterface;

/**
 * Was die Downloads der Förderübersicht (ZIP mit allen Rechnungen, Paket fürs Förderportal)
 * gemeinsam brauchen: Anhänge als Temp-Datei und Namen, die sich unter Windows entpacken lassen.
 */
final class GrantAttachmentFiles
{
    public function __construct(
        private readonly AttachmentStore $store,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Kopiert den Inhalt in eine Temp-Datei; fehlt die Datei auf der Platte, null und eine
     * Warnung unter `$missingEvent`. Der Dateiname kommt nicht ins Protokoll (er stammt von
     * der hochladenden Person).
     *
     * @param list<string> $tempFiles nimmt die Temp-Datei auf, sobald es sie gibt - auch wenn
     *                                das Kopieren danach scheitert, räumt der Aufrufer sie weg
     * @param string|null $directory  Zielverzeichnis; ohne Angabe das Temp-Verzeichnis des Systems
     */
    public function copyToTemp(
        Attachment $metadata,
        array &$tempFiles,
        string $missingEvent,
        ?string $directory = null
    ): ?string {
        $attachment = Attachment::find((int) $metadata->id);
        try {
            if ($attachment === null) {
                throw new AttachmentContentMissingException((int) $metadata->id);
            }
            $source = $this->store->readStream($attachment);
        } catch (AttachmentContentMissingException $exception) {
            $this->logger->warning('Attachment content missing while building a grant download.', [
                'event' => $missingEvent,
                'attachment_id' => $exception->attachmentId,
            ]);

            return null;
        }

        $path = tempnam($directory ?? sys_get_temp_dir(), 'grant-file');
        if ($path !== false) {
            $tempFiles[] = $path;
        }
        $target = $path === false ? false : fopen($path, 'wb');
        if ($path === false || $target === false) {
            fclose($source);
            throw new \RuntimeException('Could not create temporary file for an attachment.');
        }
        try {
            stream_copy_to_stream($source, $target);
        } finally {
            fclose($source);
            fclose($target);
        }

        return $path;
    }

    /**
     * Die Anhänge einer Buchung in Hochlade-Reihenfolge, nur Metadaten (die Beziehung
     * lädt `file_content` nie mit, siehe `Concerns\HasEntityAttachments`).
     *
     * Dieselbe Zeile stand im ZIP der Rechnungen und im Paket fürs Förderportal, und
     * die Reihenfolge ist in beiden dieselbe Zusage: Die Nummerierung der Dateien und
     * die Fundstelle in der Aufstellung müssen zu derselben Abfolge gehören.
     *
     * @return list<Attachment>
     */
    public static function ofFinance(Finance $finance): array
    {
        return $finance->attachments->sortBy('id')->values()->all();
    }

    /**
     * Die Namen, die Windows für Geräte reserviert. Sie lassen sich dort bis heute nicht
     * als Datei anlegen - auch nicht mit Endung (`NUL.pdf`) und unabhängig von der
     * Schreibweise. Ein einziger so benannter Beleg blockierte sonst das Entpacken des
     * ganzen Archivs.
     */
    private const RESERVED_STEMS = '/^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i';

    /**
     * Name als ein Pfadteil im ZIP: keine Pfadtrenner, kein `..`, keine Steuerzeichen,
     * kein Gerätename und nichts, was Windows beim Entpacken ablehnt.
     */
    public static function safeName(string $name, string $fallback): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '_', $name);
        $name = str_replace(['/', '\\', '..', ':', '*', '?', '"', '<', '>', '|'], '_', $name);
        $name = trim($name);
        // Windows verwirft Punkte und Leerzeichen am Ende eines Namens.
        $name = (string) preg_replace('/[. ]+$/', '_', $name);
        $name = self::withoutReservedStem($name);

        return $name !== '' ? $name : $fallback;
    }

    /**
     * Hängt einen Unterstrich an einen Gerätenamen (`NUL.pdf` wird zu `NUL_.pdf`).
     *
     * Verglichen wird der Teil vor dem **ersten** Punkt - genau den sieht Windows als
     * Gerätenamen an, weshalb auch `prn.tar.gz` betroffen ist. Umbenannt wird nur bei
     * voller Übereinstimmung: `CONTRACT.pdf` und `COM10.pdf` bleiben, wie sie sind.
     */
    private static function withoutReservedStem(string $name): string
    {
        $dot = strpos($name, '.');
        $stem = $dot === false ? $name : substr($name, 0, $dot);
        if (preg_match(self::RESERVED_STEMS, $stem) !== 1) {
            return $name;
        }

        return $stem . '_' . ($dot === false ? '' : substr($name, $dot));
    }

    /**
     * Hängt bei einem schon vergebenen Namen `_2`, `_3` … vor die Endung. Groß-/Kleinschreibung
     * zählt nicht, damit sich die Dateien auch unter Windows nebeneinander entpacken lassen.
     *
     * @param array<string, true> $used
     */
    public static function uniqueName(array &$used, string $name): string
    {
        $dot = strrpos($name, '.');
        $stem = $dot !== false && $dot > 0 ? substr($name, 0, $dot) : $name;
        $extension = $dot !== false && $dot > 0 ? substr($name, $dot) : '';

        $candidate = $name;
        for ($counter = 2; isset($used[mb_strtolower($candidate)]); $counter++) {
            $candidate = $stem . '_' . $counter . $extension;
        }
        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }
}
