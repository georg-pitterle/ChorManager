<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SponsoringDashboardController;
use App\Controllers\SponsorshipController;
use App\Models\Attachment;
use App\Models\Sponsor;
use App\Models\SponsoringContact;
use App\Models\Sponsorship;
use PHPUnit\Framework\TestCase;

/**
 * Mit einer Anfrage verschwinden ihre Dateien, und eine Anfrage lässt sich nur über ihren
 * eigenen Sponsor löschen. Die Übersicht nennt die jüngsten Kontakte zuerst.
 */
final class SponsoringRecordsFeatureTest extends TestCase
{
    use RendersRealPages;

    private const SESSION = ['can_manage_sponsoring' => true, 'can_create_own_sponsorships' => true];

    private function sponsor(string $name): Sponsor
    {
        return Sponsor::create(['name' => $name . ' ' . bin2hex(random_bytes(3)), 'type' => 'organization']);
    }

    public function testDeletingARequestTakesItsFilesAlong(): void
    {
        $actor = $this->person('Sponsoring');
        [$sponsor, $other] = [$this->sponsor('Bäckerei'), $this->sponsor('Bank')];
        [$request, $kept] = array_map(static function () use ($sponsor, $actor): Sponsorship {
            $sponsorship = Sponsorship::create([
                'sponsor_id' => $sponsor->id,
                'status' => Sponsorship::STATUSES[0],
                'created_by_user_id' => $actor->id,
            ]);
            Attachment::create([
                'entity_type' => Sponsorship::ENTITY_TYPE,
                'entity_id' => $sponsorship->id,
                'filename' => 'vertrag.pdf',
                'original_name' => 'Vertrag.pdf',
                'mime_type' => 'application/pdf',
                'file_size' => 4,
                'file_content' => '%PDF',
            ]);

            return $sponsorship;
        }, [1, 2]);
        $delete = fn (Sponsor $posted) => $this->controllerFor(
            SponsorshipController::class,
            ['user_id' => (int) $actor->id] + self::SESSION
        )->delete(
            $this->makeRequest('POST', '/', ['sponsor_id' => (string) $posted->id]),
            $this->makeResponse(),
            ['id' => (string) $request->id]
        );
        $files = static fn (Sponsorship $sponsorship): int => Attachment::where('entity_type', Sponsorship::ENTITY_TYPE)
            ->where('entity_id', $sponsorship->id)->count();

        $delete($other);
        $this->assertNotNull($request->fresh());
        $this->assertSame(1, $files($request));

        $delete($sponsor);
        $this->assertNull($request->fresh());
        $this->assertSame(0, $files($request));
        $this->assertSame(1, $files($kept));
    }

    public function testRecentContactsStartWithTheNewest(): void
    {
        $actor = $this->person('Sponsoring');
        $sponsor = $this->sponsor('Brauerei');
        foreach (['2036-01-02' => 'Mittlerer', '2036-01-03' => 'Jüngster', '2036-01-01' => 'Ältester'] as $date => $summary) {
            SponsoringContact::create([
                'sponsor_id' => $sponsor->id,
                'user_id' => $actor->id,
                'contact_date' => $date,
                'type' => 'email',
                'summary' => $summary,
            ]);
        }

        $page = $this->page($this->controllerFor(
            SponsoringDashboardController::class,
            ['user_id' => (int) $actor->id] + self::SESSION
        )->index($this->makeRequest('GET', '/sponsoring'), $this->makeResponse()));

        $texts = [];
        foreach ($page->query('//p[contains(@class, "work-item-text")]') ?: [] as $node) {
            $texts[] = trim((string) $node->textContent);
        }
        $this->assertSame(['Jüngster', 'Mittlerer', 'Ältester'], array_slice($texts, 0, 3));
    }
}
