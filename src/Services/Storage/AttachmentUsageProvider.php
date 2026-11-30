<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\Attachment;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Anhänge auf der Platte, nach Bereich. Gerechnet aus `file_size` der Zeilen mit
 * `storage_driver = local` - die Dateien liegen im Speicher der Dateiablage,
 * gehören aber nicht zu ihr: deren Zahlen müssen zum Kontingent passen, und das
 * zählt nur `file_versions`. Anhänge, die noch als BLOB in der Datenbank liegen,
 * zeigt DatabaseUsageProvider.
 */
final class AttachmentUsageProvider implements StorageUsageProvider
{
    public function key(): string
    {
        return 'attachments';
    }

    public function label(): string
    {
        return 'Anhänge';
    }

    public function usage(): StorageUsageNode
    {
        // file_content nie nennen: InnoDB läse den BLOB sonst für jede Zeile.
        $rows = DB::table('attachments')
            ->where('storage_driver', Attachment::DRIVER_LOCAL)
            ->selectRaw('entity_type, COUNT(*) AS file_count, COALESCE(SUM(file_size), 0) AS payload')
            ->groupBy('entity_type')
            ->get();

        $children = [];
        $count = 0;
        foreach ($rows as $row) {
            $type = (string) $row->entity_type;
            $children[] = new StorageUsageNode(
                'attachments.' . $type,
                DatabaseUsageProvider::ATTACHMENT_LABELS[$type] ?? $type,
                (int) $row->payload,
                (int) $row->file_count
            );
            $count += (int) $row->file_count;
        }

        usort($children, static fn (StorageUsageNode $a, StorageUsageNode $b): int => $b->bytes <=> $a->bytes);

        return StorageUsageNode::sum('attachments', $this->label(), $children, $count);
    }
}
