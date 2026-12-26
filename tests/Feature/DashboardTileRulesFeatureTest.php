<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\DashboardController;
use App\Models\Newsletter;
use App\Models\Project;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestContainer;

/**
 * Die Kacheln für Newsletter und Projektplanung erscheinen nur mit Modul und Recht und
 * zeigen den richtigen Eintrag.
 */
final class DashboardTileRulesFeatureTest extends TestCase
{
    use RendersRealPages;

    /**
     * @param array<string, mixed> $session
     * @param array<string, bool> $modules
     */
    private function dashboard(array $session, array $modules = []): DOMXPath
    {
        $this->container = TestContainer::build();
        $settings = $this->container->get('settings');
        $settings['modules'] = $modules + array_fill_keys(array_keys($settings['modules']), true);
        $this->container->set('settings', $settings);

        return $this->page($this->controllerFor(DashboardController::class, $session)->index(
            $this->makeRequest('GET', '/dashboard'),
            $this->makeResponse()
        ));
    }

    public function testTheNewsletterTileShowsTheLatestOneThatWasSent(): void
    {
        $editor = $this->person('Redaktion');
        $create = static fn (string $title, string $status, ?string $sentAt): Newsletter => Newsletter::create([
            'title' => $title,
            'content_html' => '<p>Text</p>',
            'status' => $status,
            'sent_at' => $sentAt,
            'created_by' => $editor->id,
        ]);
        $latest = $create('Neuester', Newsletter::STATUS_SENT, '2036-05-02 10:00:00');
        $create('Älterer', Newsletter::STATUS_SENT, '2036-05-01 10:00:00');
        $create('Entwurf', Newsletter::STATUS_DRAFT, '2036-05-03 10:00:00');
        $session = ['user_id' => (int) $editor->id, 'can_manage_newsletters' => true];
        $tile = '//*[@data-newsletter-modal-url]/@data-newsletter-modal-url';

        $page = $this->dashboard($session);
        $this->assertSame('/newsletters/' . $latest->id . '/preview?modal=1', $this->textOf($page, $tile));

        $this->assertSame(0, $this->matchCount($this->dashboard($session, ['newsletter' => false]), $tile));
    }

    public function testTheProjectTileNeedsTheTaskModuleAndTheTaskPermission(): void
    {
        $project = Project::create([
            'name' => 'Kachelprojekt ' . bin2hex(random_bytes(3)),
            'start_date' => date('Y-m-d', strtotime('-1 day')),
            'end_date' => date('Y-m-d', strtotime('+1 day')),
        ]);
        $plain = ['user_id' => (int) $this->person('Mitglied')->id];
        $planner = $plain + ['can_manage_tasks' => true];
        $tile = '//main//*[contains(text(), "' . $project->name . '")]';

        $this->assertGreaterThan(0, $this->matchCount($this->dashboard($planner), $tile));
        $this->assertSame(0, $this->matchCount($this->dashboard($plain), $tile));
        $this->assertSame(0, $this->matchCount($this->dashboard($planner, ['tasks' => false]), $tile));
    }
}
