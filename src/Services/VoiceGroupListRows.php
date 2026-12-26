<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\VoiceGroupList;
use App\Models\VoiceGroupListColumn;
use App\Models\VoiceGroupListEntry;

/**
 * Welche Mitglieder in einer Stimmgruppen-Liste stehen, und wie weit jede
 * Häkchen-Spalte ist.
 *
 * Zeilen sind die aktiven Mitglieder der Stimmgruppe, gleich welche Teilstimme;
 * hat die Liste ein Projekt, nur die Projektmitglieder darunter. Gespeichert
 * wird das nicht: Ein neues Mitglied steht ohne Zutun in der Liste. Wer
 * herausfällt - archiviert, aus Stimmgruppe oder Projekt entfernt -, behält
 * seine Einträge in der Datenbank; sie werden nur weder gezeigt noch gezählt.
 */
class VoiceGroupListRows
{
    /**
     * @return list<array{user: User, sub_voice_name: ?string}>
     */
    public function members(VoiceGroupList $list): array
    {
        // Nur die Listenspalten und nicht `users.*`: Die Modelle gehen unverändert in
        // voice_group_lists/show.twig, und ein `select *` zog den Passwort-Hash mit in
        // die Vorlage - dieselbe Lücke, die vorher die Personenauswahl des Sponsorings
        // und die Empfängervorschau des Newsletters hatten. Gelesen werden dort nur
        // `id` und der formatierte Name. Seitdem wacht
        // UserColumnExposureFeatureTest auch über diese Zeilen.
        $columns = array_map(static fn (string $column): string => 'users.' . $column, User::LIST_COLUMNS);

        $query = User::query()
            ->select([...$columns, 'sub_voices.name as sub_voice_name'])
            ->join('user_voice_groups', 'user_voice_groups.user_id', '=', 'users.id')
            ->leftJoin('sub_voices', 'sub_voices.id', '=', 'user_voice_groups.sub_voice_id')
            ->where('user_voice_groups.voice_group_id', (int) $list->voice_group_id)
            ->where('users.is_active', 1);

        if ($list->project_id !== null) {
            $projectId = (int) $list->project_id;
            $query->whereExists(static function ($sub) use ($projectId): void {
                $sub->selectRaw('1')
                    ->from('project_users')
                    ->whereColumn('project_users.user_id', 'users.id')
                    ->where('project_users.project_id', $projectId);
            });
        }

        // Ohne Teilstimme zuletzt, darin nach Name - wie eine Probenaufstellung.
        $users = $query
            ->orderByRaw('sub_voices.name IS NULL')
            ->orderBy('sub_voices.name')
            ->orderBy('users.last_name')
            ->orderBy('users.first_name')
            ->orderBy('users.id')
            ->get();

        $rows = [];
        foreach ($users as $user) {
            $subVoiceName = $user->getAttribute('sub_voice_name');
            $rows[] = ['user' => $user, 'sub_voice_name' => $subVoiceName === null ? null : (string) $subVoiceName];
        }

        return $rows;
    }

    /**
     * @return list<int>
     */
    public function memberIds(VoiceGroupList $list): array
    {
        return array_map(static fn(array $row): int => (int) $row['user']->id, $this->members($list));
    }

    public function isRow(VoiceGroupList $list, int $userId): bool
    {
        return in_array($userId, $this->memberIds($list), true);
    }

    /**
     * Der Stand der ersten Häkchen-Spalte je Liste - daran erkennt die Übersicht,
     * welche Liste noch offen ist. Listen ohne Häkchen-Spalte fehlen im Ergebnis;
     * die Vorlage liest den Eintrag mit `|default(null)` und schreibt dafür "keine
     * Häkchen-Spalte".
     *
     * Eine Methode für alle Listen und nicht eine Frage je Liste: Zuvor rechnete
     * VoiceGroupListController::summary() den Stand je Liste einzeln und kostete
     * dabei drei Abfragen - die Spalte, die Zeilen und die gesetzten Häkchen. Bei
     * zwanzig Listen waren das sechzig Rundreisen für eine Übersicht, und
     * archivierte Listen bleiben darin stehen.
     *
     * Gebündelt wird über die Zeilen-Signatur aus Stimmgruppe und Projekt: Welche
     * Mitglieder in einer Liste stehen, hängt an genau diesen beiden Angaben
     * (members()), zwei Listen derselben Stimmgruppe im selben Projekt haben also
     * zwangsläufig dieselben Zeilen. Dieselbe Bündelung wie in
     * EventAudienceService::userIdsForEvents(), die die Zielgruppe über ihre
     * Signatur wiederverwendet. Danach hängt die Zahl der Abfragen an der Zahl der
     * verschiedenen Zeilenmengen, nicht mehr an der Zahl der Listen.
     *
     * Die Spalten sollten vorab geladen sein (`with('columns')`, siehe
     * VoiceGroupListQuery::listsForVoiceGroups()), sonst holt Eloquent sie je Liste
     * nach und die Zahl der Abfragen wächst wieder mit den Listen.
     *
     * @param iterable<VoiceGroupList> $lists
     * @return array<int, array{label: string, done: int, total: int}>
     */
    public function summaries(iterable $lists): array
    {
        /** @var array<string, list<VoiceGroupList>> $listsBySignature */
        $listsBySignature = [];
        /** @var array<int, VoiceGroupListColumn> $columnByList */
        $columnByList = [];

        foreach ($lists as $list) {
            $column = $this->firstCheckboxColumn($list);
            if ($column === null) {
                continue;
            }

            $columnByList[(int) $list->id] = $column;
            $listsBySignature[$this->rowSignature($list)][] = $list;
        }

        $summaries = [];
        foreach ($listsBySignature as $group) {
            // Dieselbe Signatur, dieselben Zeilen - einmal ermittelt reicht.
            $memberIds = $this->memberIds($group[0]);

            $columnIds = [];
            foreach ($group as $list) {
                $columnIds[] = (int) $columnByList[(int) $list->id]->id;
            }

            // Eine Zählung über alle Spalten dieser Zeilenmenge, gruppiert nach
            // Spalte - nicht eine Zählung je Liste.
            $done = $this->checkedCounts($columnIds, $memberIds);

            foreach ($group as $list) {
                $column = $columnByList[(int) $list->id];
                $summaries[(int) $list->id] = [
                    'label' => (string) $column->label,
                    'done' => $done[(int) $column->id] ?? 0,
                    'total' => count($memberIds),
                ];
            }
        }

        return $summaries;
    }

    /**
     * Woran die Zeilen einer Liste hängen: ihre Stimmgruppe und ihr Projekt. Zwei
     * Listen mit derselben Signatur haben dieselben Zeilen - siehe members().
     *
     * "Ohne Projekt" bekommt einen eigenen Wert und nicht die leere Zeichenkette:
     * Sonst fiele die Signatur einer Liste ohne Projekt mit der einer Liste
     * zusammen, deren Projekt die Kennung 0 trüge.
     */
    private function rowSignature(VoiceGroupList $list): string
    {
        $projectId = $list->project_id === null ? 'none' : (string) (int) $list->project_id;

        return (int) $list->voice_group_id . '|' . $projectId;
    }

    /**
     * Die erste Häkchen-Spalte einer Liste, in der Reihenfolge von
     * VoiceGroupList::columns() (`sort_order`, dann `id`).
     *
     * Gelesen wird die Beziehung und nicht ihre Abfrage (`$list->columns` statt
     * `$list->columns()`): Mit vorgeladenen Spalten kostet das keine Abfrage.
     */
    private function firstCheckboxColumn(VoiceGroupList $list): ?VoiceGroupListColumn
    {
        foreach ($list->columns as $column) {
            if ($column->isCheckbox()) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Einträge der aktuellen Zeilen, nach Spalte und Mitglied.
     *
     * @param list<int>|null $memberIds schon berechnete Zeilen, sonst neu ermittelt
     * @return array<int, array<int, VoiceGroupListEntry>>
     */
    public function entriesByColumnAndUser(VoiceGroupList $list, ?array $memberIds = null): array
    {
        $memberIds ??= $this->memberIds($list);
        if ($memberIds === []) {
            return [];
        }

        $entries = VoiceGroupListEntry::query()
            ->with('updatedBy')
            ->whereIn('column_id', $list->columns()->pluck('id'))
            ->whereIn('user_id', $memberIds)
            ->get();

        $byColumn = [];
        foreach ($entries as $entry) {
            $byColumn[(int) $entry->column_id][(int) $entry->user_id] = $entry;
        }

        return $byColumn;
    }

    /**
     * Fortschritt je Häkchen-Spalte, gezählt über die aktuellen Zeilen.
     *
     * Eine Abfrage für alle Spalten, nicht eine je Spalte: Die Ansicht zeigt sie
     * ohnehin alle zusammen, und bei fünf Spalten waren das fünf Abfragen für
     * einen Seitenaufbau.
     *
     * @param list<int>|null $memberIds schon berechnete Zeilen, sonst neu ermittelt
     * @return array<int, array{done: int, total: int}>
     */
    public function progress(VoiceGroupList $list, ?array $memberIds = null): array
    {
        $memberIds ??= $this->memberIds($list);

        $columnIds = [];
        foreach ($list->columns()->get() as $column) {
            if ($column->isCheckbox()) {
                $columnIds[] = (int) $column->id;
            }
        }
        if ($columnIds === []) {
            return [];
        }

        $done = $this->checkedCounts($columnIds, $memberIds);

        $progress = [];
        foreach ($columnIds as $columnId) {
            $progress[$columnId] = ['done' => $done[$columnId] ?? 0, 'total' => count($memberIds)];
        }

        return $progress;
    }

    /**
     * Fortschritt einer einzelnen Spalte, null für eine Spalte ohne Häkchen.
     *
     * Für die Stellen, die genau eine Spalte brauchen - sie ließen zuvor den Stand
     * aller Spalten berechnen und warfen alles bis auf einen Eintrag weg.
     *
     * @param list<int>|null $memberIds schon berechnete Zeilen, sonst neu ermittelt
     * @return array{done: int, total: int}|null
     */
    public function progressFor(
        VoiceGroupList $list,
        VoiceGroupListColumn $column,
        ?array $memberIds = null
    ): ?array {
        if (!$column->isCheckbox()) {
            return null;
        }

        $memberIds ??= $this->memberIds($list);
        $columnId = (int) $column->id;

        return [
            'done' => $this->checkedCounts([$columnId], $memberIds)[$columnId] ?? 0,
            'total' => count($memberIds),
        ];
    }

    /**
     * Gesetzte Häkchen je Spalte, gezählt über die angegebenen Zeilen.
     *
     * @param list<int> $columnIds
     * @param list<int> $memberIds
     * @return array<int, int>
     */
    private function checkedCounts(array $columnIds, array $memberIds): array
    {
        if ($columnIds === [] || $memberIds === []) {
            return [];
        }

        $query = VoiceGroupListEntry::query()
            ->whereIn('column_id', $columnIds)
            ->whereIn('user_id', $memberIds)
            ->whereNotNull('checked_at');

        // Eine Spalte braucht kein Gruppieren; die Ansicht mit allen Spalten schon.
        if (count($columnIds) === 1) {
            return [$columnIds[0] => $query->count()];
        }

        $counts = [];
        foreach ($query->groupBy('column_id')->selectRaw('column_id, COUNT(*) as checked')->toBase()->get() as $row) {
            $counts[(int) $row->column_id] = (int) $row->checked;
        }

        return $counts;
    }
}
