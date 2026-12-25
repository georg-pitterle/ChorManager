<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Project;
use App\Models\Song;
use App\Util\AttachmentPreview;
use App\Util\RehearsalFileGroups;

/**
 * Baut die Dateiliste, aus der das Gerät "Offline üben" speist (public/js/offline-store.js).
 *
 * Gliederung und Beschriftung kommen aus RehearsalFileGroups wie auf der Seite
 * "Probenmaterial". Links fehlen bewusst: Sie zeigen auf fremde Seiten und nützen ohne
 * Netz nichts.
 */
final class OfflineManifestBuilder
{
    /**
     * @param iterable<Project> $projects mit assignedSongs.attachments
     * @param list<string> $voiceNames Stimmgruppen in Anzeigereihenfolge
     * @return array{user_id: int, projects: list<array<string, mixed>>}
     */
    public function build(int $userId, iterable $projects, array $voiceNames): array
    {
        $entries = [];
        foreach ($projects as $project) {
            $songs = [];
            foreach ($project->assignedSongs as $song) {
                $songs[] = $this->song($song, $voiceNames);
            }

            $entries[] = [
                'id' => (int) $project->id,
                'name' => (string) $project->name,
                'songs' => $songs,
            ];
        }

        return ['user_id' => $userId, 'projects' => $entries];
    }

    /**
     * @param list<string> $voiceNames
     * @return array<string, mixed>
     */
    private function song(Song $song, array $voiceNames): array
    {
        $groups = [];
        foreach (RehearsalFileGroups::build($song->attachments, (string) $song->title, $voiceNames) as $group) {
            $files = [];
            foreach ($group['files'] as $file) {
                $attachment = $file['attachment'];
                $files[] = [
                    'id' => (int) $attachment->id,
                    'label' => $file['label'],
                    'name' => (string) $attachment->original_name,
                    'mime' => AttachmentPreview::normalize((string) $attachment->mime_type),
                    'size' => (int) $attachment->file_size,
                    'previewable' => AttachmentPreview::isInlineServable((string) $attachment->mime_type),
                ];
            }

            $groups[] = ['kind' => $group['kind'], 'label' => $group['label'], 'files' => $files];
        }

        return [
            'id' => (int) $song->id,
            'title' => (string) $song->title,
            'credits' => $this->credits($song),
            'groups' => $groups,
        ];
    }

    /** Dieselbe Zeile wie in templates/partials/downloads_project.twig. */
    private function credits(Song $song): string
    {
        $credits = [];
        foreach (['composer' => 'Komponist', 'arranger' => 'Arrangement', 'publisher' => 'Verlag'] as $field => $label) {
            $value = trim((string) $song->{$field});
            if ($value !== '') {
                $credits[] = $label . ': ' . $value;
            }
        }

        return implode(' · ', $credits);
    }
}
