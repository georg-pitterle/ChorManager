<?php

declare(strict_types=1);

namespace App\Services\Files\Concerns;

use App\Services\Files\FileActor;

/**
 * Die Protokollzeile einer Abweisung in der Dateiablage: `files.access_denied`
 * mit der betroffenen Zeile, der verlangten und der tatsächlichen Stufe.
 *
 * Protokolliert wird nur die zu niedrige Stufe, nicht der unsichtbare Ordner:
 * Wer ihn gar nicht sieht, bekommt 404, und im Protokoll stünde sonst, dass es
 * ihn gibt.
 *
 * Warum hier: Dieselben fünf Zeilen gehören zu vier Wächtern -
 * FileFolderService::requireLevel(), FileService::findWithFileLevel(),
 * FileShareService::requireManage() und
 * FileTrashService::requireContainerLevel() (Antwort B aus Review-Lauf 98).
 * Geschrieben hat sie nur der erste; die drei anderen warfen still. Der Name
 * des Ereignisses und die Form des Kontexts gehören an eine Stelle, wie
 * `authz.denied` in Controllers\Concerns\AccessDenial.
 *
 * Erwartet von der benutzenden Klasse: `$this->logger`
 * (Psr\Log\LoggerInterface).
 */
trait LogsAccessDenial
{
    private function logFolderAccessDenied(
        FileActor $actor,
        ?int $folderId,
        int $requiredLevel,
        int $actualLevel
    ): void {
        $this->logAccessDenied($actor, ['folder_id' => $folderId], $requiredLevel, $actualLevel);
    }

    private function logFileAccessDenied(
        FileActor $actor,
        int $fileId,
        int $requiredLevel,
        int $actualLevel
    ): void {
        $this->logAccessDenied($actor, ['file_id' => $fileId], $requiredLevel, $actualLevel);
    }

    /**
     * @param array<string, int|null> $subject Die betroffene Zeile - `folder_id` oder `file_id`
     */
    private function logAccessDenied(
        FileActor $actor,
        array $subject,
        int $requiredLevel,
        int $actualLevel
    ): void {
        $this->logger->warning('File management action denied.', ['event' => 'files.access_denied'] + $subject + [
            'required_level' => $requiredLevel,
            'actual_level' => $actualLevel,
            'user_id' => $actor->userId,
        ]);
    }
}
