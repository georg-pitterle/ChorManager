<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProjectController;
use App\Models\Project;
use PHPUnit\Framework\TestCase;

/**
 * Beginn und Ende eines Projekts landen beim Anlegen und beim Ändern in der Zeile,
 * und ein geleertes Feld leert auch die Spalte.
 *
 * Kein Test sah das nach: Beide Wege ließen sich ohne die Datumsfelder speichern,
 * und die Suite blieb grün (Schärfeprobe vom 26.12.2026).
 */
final class ProjectDatesFeatureTest extends TestCase
{
    use RendersRealPages;

    public function testCreatingAndUpdatingStoreThePeriod(): void
    {
        $controller = $this->controllerFor(ProjectController::class, [
            'user_id' => (int) $this->person('Verwalterin')->id,
            'can_manage_master_data' => true,
            'can_manage_users' => true,
        ]);
        $name = 'Zeitraum ' . bin2hex(random_bytes(4));

        $controller->create(
            $this->makeRequest('POST', '/projects', [
                'name' => $name,
                'start_date' => '2026-09-01',
                'end_date' => '2027-01-31',
            ]),
            $this->makeResponse()
        );
        $project = Project::query()->where('name', $name)->firstOrFail();
        $this->assertSame(['2026-09-01', '2027-01-31'], $this->period($project));

        $controller->update(
            $this->makeRequest('POST', '/projects/' . $project->id, [
                'name' => $name,
                'start_date' => '2026-10-01',
                'end_date' => '',
            ]),
            $this->makeResponse(),
            ['id' => (string) $project->id]
        );
        $this->assertSame(['2026-10-01', null], $this->period($project->refresh()));
    }

    /** @return array{?string, ?string} */
    private function period(Project $project): array
    {
        return [$project->start_date?->format('Y-m-d'), $project->end_date?->format('Y-m-d')];
    }
}
