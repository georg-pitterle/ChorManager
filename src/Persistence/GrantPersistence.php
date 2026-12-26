<?php

declare(strict_types=1);

namespace App\Persistence;

use App\Models\FinanceGroup;
use App\Models\GrantItem;
use App\Models\GrantProject;
use App\Models\GrantProjectPlanItem;
use App\Queries\GrantQuery;
use App\Services\Grants\GrantItemAssignmentException;
use App\Services\Grants\GrantItemInUseException;
use App\Services\Grants\GrantProjectException;
use App\Util\DecimalCents;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;

/**
 * Schreibt Posten der Förderübersicht und ihre Zuordnung zu Kassabuch-Gruppen.
 *
 * Fachliche Prüfungen, die der Datenbank nicht anzusehen sind (Verwendung, Projektgruppe,
 * ausgeblendeter Posten), stehen hier und nicht im Controller.
 */
class GrantPersistence
{
    public function __construct(private readonly GrantQuery $query)
    {
    }

    /** Hängt den Posten ans Ende der Reihenfolge. Ein vergebener Name wirft die Duplikat-Ausnahme der Datenbank. */
    public function createItem(string $name): GrantItem
    {
        return GrantItem::create([
            'name' => $name,
            'sort_order' => (int) GrantItem::query()->max('sort_order') + 1,
            'is_active' => true,
        ]);
    }

    public function updateItem(int $id, string $name, bool $isActive): void
    {
        GrantItem::query()->findOrFail($id)->update(['name' => $name, 'is_active' => $isActive]);
    }

    /** Tauscht den Posten mit seinem Nachbarn in der angezeigten Reihenfolge; am Rand passiert nichts. */
    public function moveItem(int $id, string $direction): void
    {
        Capsule::connection()->transaction(function () use ($id, $direction): void {
            $items = GrantItem::query()->ordered()->lockForUpdate()->get()->values();
            $position = $items->search(static fn(GrantItem $item): bool => (int) $item->id === $id);
            if ($position === false) {
                throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(GrantItem::class, [$id]);
            }

            $target = $direction === 'up' ? $position - 1 : $position + 1;
            if ($target < 0 || $target >= $items->count()) {
                return;
            }

            // Erst die Reihenfolge eindeutig durchnummerieren (Posten dürfen gleiche Werte tragen),
            // dann die beiden Nachbarn tauschen.
            $order = $items->all();
            [$order[$position], $order[$target]] = [$order[$target], $order[$position]];
            foreach ($order as $index => $item) {
                if ($item->sort_order !== $index) {
                    $item->update(['sort_order' => $index]);
                }
            }
        });
    }

    /**
     * @throws GrantItemInUseException wenn der Posten irgendwo verwendet wird
     * @throws ModelNotFoundException wenn es den Posten nicht mehr gibt
     * @throws QueryException wenn die Datenbank das Löschen abweist
     */
    public function deleteItem(int $id): void
    {
        $item = GrantItem::query()->findOrFail($id);
        if ($this->query->isItemInUse($id)) {
            throw new GrantItemInUseException('Der Posten wird verwendet und kann nur ausgeblendet werden.');
        }

        $item->delete();
    }

    /**
     * Setzt oder leert den Posten einer Gruppe.
     *
     * @throws GrantItemAssignmentException bei Projektgruppen und bei ausgeblendeten Posten
     * @throws ModelNotFoundException wenn es Gruppe oder Posten nicht mehr gibt
     */
    public function assignGroupItem(int $groupId, ?int $itemId): void
    {
        $group = FinanceGroup::query()->with('grantProject')->findOrFail($groupId);

        if ($itemId === null) {
            $this->setGroupItem($group, null);

            return;
        }

        if ($group->grantProject !== null) {
            throw new GrantItemAssignmentException('Einer Projektgruppe kann kein Posten zugeordnet werden.');
        }

        $item = GrantItem::query()->findOrFail($itemId);
        // Bleibt ein inzwischen ausgeblendeter Posten, der schon an der Gruppe hängt, unverändert, ist das keine Neuzuordnung.
        if (!$item->is_active && (int) $group->grant_item_id !== $itemId) {
            throw new GrantItemAssignmentException('Ein ausgeblendeter Posten kann keiner Gruppe zugeordnet werden.');
        }

        $this->setGroupItem($group, $itemId);
    }

    /**
     * Legt ein Förderprojekt an. Die Gruppe darf weder schon Projektgruppe sein noch einen Posten tragen.
     *
     * @throws GrantProjectException wenn die Gruppe nicht frei ist
     * @throws ModelNotFoundException wenn es die Gruppe nicht mehr gibt
     */
    public function createProject(
        string $name,
        int $groupId,
        ?string $startDate,
        ?string $endDate,
        ?string $notes
    ): GrantProject {
        return Capsule::connection()->transaction(function () use ($name, $groupId, $startDate, $endDate, $notes) {
            $group = FinanceGroup::query()->lockForUpdate()->findOrFail($groupId);
            if (GrantProject::query()->where('finance_group_id', $groupId)->exists()) {
                throw new GrantProjectException('Diese Gruppe gehört schon zu einem Förderprojekt.');
            }
            if ($group->grant_item_id !== null) {
                throw new GrantProjectException(
                    'Diese Gruppe ist einem Posten zugeordnet. Die Zuordnung muss zuerst entfernt werden.'
                );
            }

            return GrantProject::create([
                'name' => $name,
                'finance_group_id' => $groupId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'notes' => $notes,
            ]);
        });
    }

    /** Ändert die Stammdaten; die Gruppe bleibt, denn an ihr hängen die Buchungen des Projekts. */
    public function updateProject(int $id, string $name, ?string $startDate, ?string $endDate, ?string $notes): void
    {
        GrantProject::query()->findOrFail($id)->update([
            'name' => $name,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'notes' => $notes,
        ]);
    }

    /** Löscht Projekt und Kostenplan, nie Buchungen oder die Gruppe. Anhänge räumt der Aufrufer ab. */
    public function deleteProject(int $id): void
    {
        Capsule::connection()->transaction(function () use ($id): void {
            $project = GrantProject::query()->findOrFail($id);
            GrantProjectPlanItem::query()->where('grant_project_id', $id)->delete();
            $project->delete();
        });
    }

    /**
     * Ersetzt den ganzen Kostenplan. Ein ausgeblendeter Posten bleibt nur, wenn er schon im Plan steht.
     *
     * @param list<array{grant_item_id: int, cents: int, note: ?string}> $lines
     * @throws GrantProjectException bei unbekanntem oder neu hinzugefügtem ausgeblendetem Posten
     * @throws ModelNotFoundException wenn es das Förderprojekt nicht mehr gibt
     */
    public function replacePlan(int $projectId, array $lines): void
    {
        Capsule::connection()->transaction(function () use ($projectId, $lines): void {
            GrantProject::query()->lockForUpdate()->findOrFail($projectId);
            $existing = array_map('intval', GrantProjectPlanItem::query()
                ->where('grant_project_id', $projectId)->pluck('grant_item_id')->all());
            $items = GrantItem::query()
                ->whereIn('id', array_unique(array_column($lines, 'grant_item_id')))
                ->get()
                ->keyBy('id');

            foreach ($lines as $line) {
                $item = $items->get($line['grant_item_id']);
                if ($item === null) {
                    throw new GrantProjectException('Ein gewählter Posten existiert nicht mehr.');
                }
                if (!$item->is_active && !in_array($line['grant_item_id'], $existing, true)) {
                    throw new GrantProjectException('Ein ausgeblendeter Posten kann nicht neu in den Plan.');
                }
            }

            GrantProjectPlanItem::query()->where('grant_project_id', $projectId)->delete();
            foreach (array_values($lines) as $index => $line) {
                GrantProjectPlanItem::create([
                    'grant_project_id' => $projectId,
                    'grant_item_id' => $line['grant_item_id'],
                    'planned_amount' => DecimalCents::format($line['cents']),
                    'note' => $line['note'],
                    'sort_order' => $index + 1,
                ]);
            }
        });
    }

    private function setGroupItem(FinanceGroup $group, ?int $itemId): void
    {
        // grant_item_id ist bewusst nicht massenzuweisbar: nur dieser Weg setzt sie.
        $group->forceFill(['grant_item_id' => $itemId])->save();
    }
}
