<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailQueue;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zum Versand steht an, was neu eingereiht ist oder nach einem Fehlschlag wiederholt werden
 * darf - nicht vor seiner Zeit und nicht über die Höchstzahl der Versuche hinaus.
 */
final class MailQueueDueSoonFeatureTest extends TestCase
{
    use RendersRealPages;

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function entries(): iterable
    {
        $failed = ['status' => MailQueue::STATUS_FAILED, 'attempts' => 1, 'is_retryable' => true];

        yield 'neu' => [['status' => MailQueue::STATUS_QUEUED], true];
        yield 'neu, erst in einer Stunde' => [['status' => MailQueue::STATUS_QUEUED, 'wait' => 60], false];
        yield 'gescheitert, Wartezeit vorbei' => [$failed + ['wait' => -1], true];
        yield 'gescheitert, Wartezeit läuft' => [$failed + ['wait' => 60], false];
        yield 'gescheitert, nicht wiederholbar' => [['is_retryable' => false] + $failed, false];
        yield 'gescheitert, Höchstzahl erreicht' => [['attempts' => 3] + $failed, false];
        yield 'aufgegeben' => [['status' => MailQueue::STATUS_DEAD, 'attempts' => 3], false];
        yield 'versendet' => [['status' => MailQueue::STATUS_SENT], false];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('entries')]
    public function testOnlyDueEntriesAreOffered(array $attributes, bool $due): void
    {
        if (isset($attributes['wait'])) {
            $attributes['next_attempt_at'] = Carbon::now()->addMinutes($attributes['wait']);
            unset($attributes['wait']);
        }
        $entry = MailQueue::create($attributes + [
            'mail_type' => MailQueue::MAIL_TYPE_INVITATION,
            'recipient_email' => 'queue@example.test',
            'subject' => 'Betreff',
            'body_html' => '<p>Text</p>',
            'attempts' => 0,
            'max_attempts' => 3,
        ]);

        $this->assertSame($due, MailQueue::dueSoon()->whereKey($entry->id)->exists());
    }
}
