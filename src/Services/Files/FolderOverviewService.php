<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\FileFolder;
use App\Models\FileFolderShare;

/**
 * Kurzübersicht der Ordner, die für eine Person freigegeben sind - für die Startseite.
 *
 * Dieselben Einstiege wie die Dateiablage: zuerst die Teamordner, die die Person
 * betreten darf, dann tiefer liegende Ordner mit eigener Freigabe, deren Teamordner
 * ihr verschlossen bleibt. Unterordner eines erreichbaren Ordners zählen nicht
 * eigens - sie liegen im Teamordner, und die Liste soll kurz bleiben.
 */
final class FolderOverviewService
{
    public function __construct(private readonly FileAccessService $access)
    {
    }

    /**
     * @return array{
     *     items: list<array{id: int, name: string, level_label: string, location: ?string, is_root: bool}>,
     *     total: int
     * }
     */
    public function forActor(FileActor $actor, int $limit = 6): array
    {
        $levels = $this->access->folderLevels($actor);
        if ($levels === []) {
            return ['items' => [], 'total' => 0];
        }

        $roots = $this->access->rootsFor($actor);
        $entries = $this->access->sharedEntryPointsFor($actor);
        $paths = $this->access->pathsFor($entries->pluck('id')->map(fn ($id): int => (int) $id)->values()->all());

        $items = [];
        foreach ($roots as $root) {
            $items[] = $this->item($root, $levels, null);
        }
        foreach ($entries as $entry) {
            $parents = array_slice($paths[(int) $entry->id] ?? [], 0, -1);
            $location = implode(' / ', array_column($parents, 'name'));
            $items[] = $this->item($entry, $levels, $location === '' ? null : $location);
        }

        return [
            'items' => array_slice($items, 0, max(0, $limit)),
            'total' => count($items),
        ];
    }

    /**
     * @param array<int, int> $levels
     * @return array{id: int, name: string, level_label: string, location: ?string, is_root: bool}
     */
    private function item(FileFolder $folder, array $levels, ?string $location): array
    {
        $level = $levels[(int) $folder->id] ?? FileFolderShare::LEVEL_NONE;

        return [
            'id' => (int) $folder->id,
            'name' => (string) $folder->name,
            'level_label' => FileFolderShare::LEVEL_LABELS[$level] ?? '',
            'location' => $location,
            'is_root' => $folder->parent_id === null,
        ];
    }
}
