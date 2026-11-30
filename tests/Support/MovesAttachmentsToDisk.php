<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Attachment;
use App\Services\AttachmentStore;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Zieht einen in der Datenbank angelegten Anhang auf die Platte um - in das
 * Testverzeichnis aus FILES_STORAGE_PATH (tests/bootstrap.php), das auch jeder
 * ohne Container gebaute Dienst über AttachmentStore::fromEnvironment() liest.
 *
 * So bleiben die vorhandenen Fixtures (Attachment::create mit file_content)
 * nutzbar, und ein Test prüft denselben Weg für Zeilen auf der Platte.
 */
trait MovesAttachmentsToDisk
{
    /**
     * @return string der Pfad der Datei im Speicher
     */
    protected function moveAttachmentToDisk(int $attachmentId): string
    {
        $row = Capsule::table('attachments')->where('id', $attachmentId)->first(['file_content']);
        if ($row === null) {
            throw new \RuntimeException('Attachment ' . $attachmentId . ' does not exist.');
        }

        $source = (string) tempnam(sys_get_temp_dir(), 'move-attachment-');
        file_put_contents($source, (string) $row->file_content);
        try {
            $stored = AttachmentStore::fromEnvironment()->store($source);
        } finally {
            unlink($source);
        }

        Capsule::table('attachments')->where('id', $attachmentId)->update([
            'storage_driver' => Attachment::DRIVER_LOCAL,
            'storage_path' => $stored['storage_path'],
            'sha256' => $stored['sha256'],
            'file_content' => null,
        ]);

        return $stored['storage_path'];
    }

    protected function attachmentFileExists(string $storagePath): bool
    {
        return is_file(rtrim((string) getenv('FILES_STORAGE_PATH'), '/') . '/' . $storagePath);
    }

    protected function deleteAttachmentFileOnDisk(string $storagePath): void
    {
        AttachmentStore::fromEnvironment()->deleteFile(Attachment::DRIVER_LOCAL, $storagePath);
    }
}
