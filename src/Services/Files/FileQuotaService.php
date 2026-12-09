<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\Attachment;
use App\Models\FileFolder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Belegung und Kontingente. Gezählt wird, was tatsächlich Platz belegt: alle
 * Versionen, auch die im Papierkorb. Teilen sich zwei Versionen denselben
 * Speicherpfad (nach dem Zurückholen einer alten Version), zählt er einmal.
 *
 * Zur Gesamtbelegung gehören auch die Anhänge auf der Platte (Antwort 2 aus
 * Review-Lauf 92). Sie liegen seit dem Umzug aus der Datenbank im selben
 * Volume wie die Dateiablage; gezählt wurden aber nur `file_versions`, und
 * damit lief die größere der beiden Hälften gegen keine Grenze. Füllten die
 * Anhänge das Volume, scheiterten danach Datei-Uploads und das Backup - das
 * Kontingent hatte den freien Platz nur nicht gesehen.
 *
 * Nur in der Gesamtsumme, nicht im Teilbaum: Ein Anhang gehört zu einer
 * Entität und zu keinem Teamordner, also kann er kein Ordner-Kontingent
 * belasten. Der Altbestand in `file_content` zählt ebenfalls nicht mit - er
 * liegt im Dump und nicht im Volume (DatabaseUsageProvider).
 */
final class FileQuotaService
{
    /**
     * Die eine Meldung für ein erschöpftes Gesamtkontingent - für die
     * Dateiablage und für den Anhang-Upload dieselbe, weil es derselbe Speicher
     * ist. Sie nennt das auch: Wer in der Dateiablage abgewiesen wird, räumt
     * sonst dort auf, während die Anhänge den Platz belegen.
     */
    public const TOTAL_EXHAUSTED_MESSAGE = 'Der gesamte Speicherplatz ist erschöpft. '
        . 'Dateiablage und Anhänge teilen sich denselben Speicher.';

    public function __construct(
        private readonly FileAccessService $access,
        private readonly int $totalQuotaBytes,
        private readonly LoggerInterface $logger = new NullLogger()
    ) {
    }

    public function usedBytesInSubtree(int $folderId): int
    {
        return $this->sumForFolders($this->access->subtreeIds($folderId));
    }

    public function totalUsedBytes(): int
    {
        return $this->sumForFolders(null) + $this->attachmentBytes();
    }

    /**
     * Die Anhänge auf der Platte. Jeder Ablageort entsteht aus einem eigenen
     * `put()` und kommt deshalb nur einmal vor - anders als bei den Versionen
     * gibt es hier nichts zu entdoppeln.
     *
     * `file_content` kommt in der Abfrage nicht vor, auch nicht in einem
     * COALESCE: InnoDB liest einen genannten BLOB für jede Zeile von der Platte.
     */
    private function attachmentBytes(): int
    {
        return (int) DB::table('attachments')
            ->where('storage_driver', Attachment::DRIVER_LOCAL)
            ->sum('file_size');
    }

    public function totalQuotaBytes(): int
    {
        return $this->totalQuotaBytes;
    }

    /**
     * @throws FileManagementException wenn das Kontingent des Teamordners oder
     *                                 das Gesamtlimit überschritten würde
     */
    public function assertFits(int $rootFolderId, int $additionalBytes): void
    {
        if ($additionalBytes <= 0) {
            return;
        }

        $root = FileFolder::withTrashed()->find($rootFolderId);
        $quota = $root?->quota_bytes;
        if ($quota !== null && $this->usedBytesInSubtree($rootFolderId) + $additionalBytes > $quota) {
            throw new FileManagementException(
                'Das Speicherkontingent dieses Teamordners reicht dafür nicht aus.',
                413
            );
        }

        if (!$this->totalFits($additionalBytes)) {
            throw new FileManagementException(self::TOTAL_EXHAUSTED_MESSAGE, 413);
        }
    }

    /**
     * Ist im gemeinsamen Speicher noch Platz für diese Bytes?
     *
     * Die fragende Fassung neben assertFits(): Der Anhang-Upload sammelt
     * Beanstandungen je Datei und gibt sie zurück, statt mit einer Ausnahme
     * abzubrechen (EntityAttachmentService::storeUploads()) - eine
     * FileManagementException quer über die Bereichsgrenze müsste er nur wieder
     * in eine Meldung zurückverwandeln.
     *
     * `0` heißt "kein Gesamtkontingent" und damit immer Platz; dann wird auch
     * nicht gezählt, die Abfrage kostet in dieser Einstellung also nichts.
     *
     * Protokolliert wird hier und nicht beim Aufrufer: Beide Wege sollen
     * dieselbe Zeile schreiben, und ein vollgelaufenes Volume ist ein
     * Betriebsproblem - ohne Protokoll merkt es erst der nächste, dem ein
     * Upload scheitert.
     */
    public function totalFits(int $additionalBytes): bool
    {
        if ($additionalBytes <= 0 || $this->totalQuotaBytes <= 0) {
            return true;
        }

        $used = $this->totalUsedBytes();
        if ($used + $additionalBytes <= $this->totalQuotaBytes) {
            return true;
        }

        $this->logger->warning('Shared storage quota exhausted.', [
            'event' => 'files.quota.exhausted',
            'used_bytes' => $used,
            'quota_bytes' => $this->totalQuotaBytes,
            'additional_bytes' => $additionalBytes,
        ]);

        return false;
    }

    /**
     * @param list<int>|null $folderIds null = alle Ordner
     */
    private function sumForFolders(?array $folderIds): int
    {
        if ($folderIds === []) {
            return 0;
        }

        $inner = DB::table('file_versions')
            ->join('files', 'files.id', '=', 'file_versions.file_id')
            ->select('file_versions.storage_path', 'file_versions.size')
            ->distinct();
        if ($folderIds !== null) {
            $inner->whereIn('files.folder_id', $folderIds);
        }

        $sum = DB::query()->fromSub($inner, 'distinct_versions')->sum('size');

        return (int) $sum;
    }
}
