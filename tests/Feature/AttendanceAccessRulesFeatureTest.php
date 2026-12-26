<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AttendanceController;
use App\Models\Attendance;
use App\Models\AudienceFilter;
use App\Models\Event;
use App\Models\User;
use App\Models\VoiceGroup;
use App\Util\ParticipantStateFingerprint;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\TestContainer;

/**
 * Eine Stimmvertretung sieht und trägt nur die eigene Stimmgruppe ein, und nur bei Terminen,
 * die diese betreffen. Die Terminauswahl reicht zwölf Monate zurück.
 */
final class AttendanceAccessRulesFeatureTest extends TestCase
{
    use RendersRealPages;

    private VoiceGroup $own;
    private VoiceGroup $other;
    private User $rep;

    private function createGroups(): void
    {
        $this->own = VoiceGroup::create(['name' => 'Alt ' . bin2hex(random_bytes(3))]);
        $this->other = VoiceGroup::create(['name' => 'Bass ' . bin2hex(random_bytes(3))]);
        $this->rep = $this->memberOf($this->own, 'Vertretung');
    }

    private function memberOf(VoiceGroup $group, string $name): User
    {
        $user = $this->person($name);
        $user->voiceGroups()->attach($group->id);

        return $user;
    }

    private function event(string $title, Carbon $start, ?VoiceGroup $audience = null): Event
    {
        $event = Event::create([
            'title' => $title,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(2),
            'attendance_required' => true,
        ]);
        $filter = AudienceFilter::create(['event_id' => $event->id]);
        if ($audience !== null) {
            $filter->conditions()->create(['category' => 'voice_group', 'reference_id' => $audience->id]);
        }

        return $event;
    }

    private function show(?Event $event, array $query = []): ResponseInterface
    {
        return $this->attendance()->show(
            $this->makeRequest('GET', '/attendance', [], $query),
            $this->makeResponse(),
            $event === null ? [] : ['event_id' => (string) $event->id]
        );
    }

    private function save(Event $event, User $member): ResponseInterface
    {
        return $this->attendance()->save(
            $this->makeRequest('POST', '/attendance/' . $event->id, [
                'attendance' => [$member->id => 'present'],
                'state_hash' => ParticipantStateFingerprint::of(Attendance::class, (int) $event->id, [(int) $member->id]),
            ]),
            $this->makeResponse(),
            ['event_id' => (string) $event->id]
        );
    }

    private function attendance(): AttendanceController
    {
        $this->container = TestContainer::build();

        return $this->controllerFor(AttendanceController::class, [
            'user_id' => (int) $this->rep->id,
            'can_manage_own_voice_group' => true,
            'voice_group_ids' => [(int) $this->own->id],
        ]);
    }

    public function testOnlyTheOwnVoiceGroupIsListedAndSaved(): void
    {
        $this->createGroups();
        $mine = $this->memberOf($this->own, 'Altistin');
        $foreign = $this->memberOf($this->other, 'Bassist');
        $event = $this->event('Gesamtprobe', Carbon::now()->addDay());

        $page = $this->page($this->show($event));
        $field = '//*[@name="attendance[%d]"]';
        $this->assertGreaterThan(0, $this->matchCount($page, sprintf($field, $mine->id)));
        $this->assertSame(0, $this->matchCount($page, sprintf($field, $foreign->id)));

        $this->save($event, $foreign);
        $this->assertSame(0, Attendance::where('event_id', $event->id)->count());

        $this->save($event, $mine);
        $this->assertSame(
            [(int) $mine->id],
            Attendance::where('event_id', $event->id)->pluck('user_id')->map('intval')->all()
        );
    }

    /** Auch ohne fremde Namen in der Liste verrät schon die Antwort, dass es den Termin gibt. */
    public function testAnEventOfAnotherVoiceGroupIsRefused(): void
    {
        $this->createGroups();
        $event = $this->event('Bassprobe', Carbon::now()->addDay(), $this->other);

        $response = $this->save($event, $this->memberOf($this->own, 'Altistin'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString(
            'Sie haben keine Berechtigung für die Anwesenheitsliste dieses Termins.',
            (string) $response->getBody()
        );
    }

    public function testOlderEventsAreOfferedOnlyOnRequest(): void
    {
        $this->createGroups();
        $recent = $this->event('Vor elf Monaten', Carbon::now()->subMonths(11));
        $old = $this->event('Vor dreizehn Monaten', Carbon::now()->subMonths(13));
        $offers = fn (ResponseInterface $response, Event $event): bool => $this->matchCount(
            $this->page($response),
            sprintf('//option[@value="%1$d"] | //a[contains(@href, "/attendance/%1$d")]', $event->id)
        ) > 0;

        $this->assertTrue($offers($this->show(null), $recent));
        $this->assertFalse($offers($this->show(null), $old));
        $this->assertTrue($offers($this->show(null, ['show_old_events' => '1']), $old));
        // Ein Lesezeichen auf den alten Termin geht weiter auf.
        $this->assertTrue($offers($this->show($old), $old));
    }
}
