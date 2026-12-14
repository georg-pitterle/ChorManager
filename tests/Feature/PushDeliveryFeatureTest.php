<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Commands\ProcessPushQueueCommand;
use App\Models\PushQueueEntry;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\PushSender;
use App\Services\Push\PushSendResult;
use App\Services\PushDeliveryService;
use App\Util\PasswordHasher;
use App\Util\PushConfig;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\FakePushSender;
use Tests\Unit\Bootstrap;

/**
 * Der Versand der Push-Warteschlange: zugestellt, wiederholt, aufgegeben - und
 * Geräte, die der Push-Dienst als verschwunden meldet, fliegen raus.
 */
final class PushDeliveryFeatureTest extends TestCase
{
    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();

        $this->anna = User::create([
            'first_name' => 'Anna',
            'last_name' => 'Versand',
            'email' => 'anna.versand.' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => PasswordHasher::hash('test123'),
            'is_active' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testSuccessMarksSent(): void
    {
        $device = $this->device('a');
        $entry = $this->entry($device);

        $stats = $this->service(new FakePushSender([]))->processDueEntries();

        $entry->refresh();
        $this->assertSame(PushQueueEntry::STATUS_SENT, (string) $entry->status);
        $this->assertNotNull($entry->sent_at);
        $this->assertNotNull($device->fresh()?->last_success_at);
        $this->assertSame(1, $stats['sent']);
    }

    public function testGoneDeviceRemovesOnlyThatDevice(): void
    {
        $gone = $this->device('gone');
        $healthy = $this->device('healthy');
        $goneEntry = $this->entry($gone);
        $healthyEntry = $this->entry($healthy);

        $stats = $this->service(new FakePushSender([
            $goneEntry->id => new PushSendResult(false, true, '410 Gone'),
        ]))->processDueEntries();

        $this->assertNull(PushSubscription::find($gone->id));
        $this->assertNull(PushQueueEntry::find($goneEntry->id));
        $this->assertNotNull(PushSubscription::find($healthy->id));
        $this->assertSame(PushQueueEntry::STATUS_SENT, (string) $healthyEntry->fresh()?->status);
        $this->assertSame(1, $stats['gone']);
    }

    public function testTransientFailureIsRetried(): void
    {
        Carbon::setTestNow('2026-12-14 20:00:00');
        $entry = $this->entry($this->device('a'));

        $this->service(new FakePushSender([$entry->id => new PushSendResult(false, false, '503')]))
            ->processDueEntries();

        $entry->refresh();
        $this->assertSame(PushQueueEntry::STATUS_FAILED, (string) $entry->status);
        $this->assertSame(1, (int) $entry->attempts);
        $this->assertTrue($entry->next_attempt_at->greaterThan(Carbon::now()));
        $this->assertSame('503', $entry->last_error);
    }

    public function testThirdFailureIsDead(): void
    {
        $entry = $this->entry($this->device('a'), ['attempts' => 2, 'status' => PushQueueEntry::STATUS_FAILED]);

        $stats = $this->service(new FakePushSender([$entry->id => new PushSendResult(false, false, '500')]))
            ->processDueEntries();

        $this->assertSame(PushQueueEntry::STATUS_DEAD, (string) $entry->fresh()?->status);
        $this->assertSame(1, $stats['dead']);
    }

    public function testFutureEntryIsNotSent(): void
    {
        $this->entry($this->device('a'), ['next_attempt_at' => Carbon::now()->addHour()]);
        $sender = new FakePushSender([]);

        $this->service($sender)->processDueEntries();

        $this->assertSame([], $sender->sentIds);
    }

    public function testPruneRemovesOldSentEntries(): void
    {
        $device = $this->device('a');
        $old = $this->entry($device, ['status' => PushQueueEntry::STATUS_SENT, 'updated_at' => Carbon::now()->subDays(20)]);
        $fresh = $this->entry($device, ['status' => PushQueueEntry::STATUS_SENT]);
        $pending = $this->entry($device, ['updated_at' => Carbon::now()->subDays(20)]);

        $this->assertSame(1, $this->service(new FakePushSender([]))->pruneFinished(14));

        $this->assertNull(PushQueueEntry::find($old->id));
        $this->assertNotNull(PushQueueEntry::find($fresh->id));
        $this->assertNotNull(PushQueueEntry::find($pending->id));
    }

    public function testCommandWithoutConfigDoesNothing(): void
    {
        $this->entry($this->device('a'));
        $sender = new FakePushSender([]);
        $command = new ProcessPushQueueCommand(
            new PushDeliveryService($sender, new NullLogger()),
            new PushConfig('', '', ''),
            new NullLogger()
        );

        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        $this->assertSame(0, $exitCode);
        $this->assertSame([], $sender->sentIds);
    }

    private function service(PushSender $sender): PushDeliveryService
    {
        return new PushDeliveryService($sender, new NullLogger());
    }

    private function device(string $suffix): PushSubscription
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/' . $suffix . '-' . bin2hex(random_bytes(4));

        return PushSubscription::create([
            'user_id' => $this->anna->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'BPublicKeyPlaceholder',
            'auth_token' => 'AuthPlaceholder',
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function entry(PushSubscription $device, array $overrides = []): PushQueueEntry
    {
        $entry = PushQueueEntry::create(array_merge([
            'push_subscription_id' => $device->id,
            'notification_type' => 'event_created',
            'payload' => ['title' => 'Neuer Termin', 'body' => null, 'url' => '/events/1', 'tag' => 'event_created:event:1'],
            'status' => PushQueueEntry::STATUS_PENDING,
            'attempts' => 0,
            'max_attempts' => 3,
            'next_attempt_at' => Carbon::now()->subMinute(),
        ], array_diff_key($overrides, ['updated_at' => true])));

        if (isset($overrides['updated_at'])) {
            PushQueueEntry::query()->whereKey($entry->id)->update(['updated_at' => $overrides['updated_at']]);
            $entry->refresh();
        }

        return $entry;
    }
}
