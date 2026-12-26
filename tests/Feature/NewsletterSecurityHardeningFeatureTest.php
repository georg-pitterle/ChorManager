<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailQueue;
use PHPUnit\Framework\TestCase;

class NewsletterSecurityHardeningFeatureTest extends TestCase
{
    /**
     * Von Hand erneut versenden darf man nur einen endgültig liegengebliebenen
     * Eintrag. Ein `failed`-Eintrag mit freien Versuchen gehört dem automatischen
     * Weg (`scopeDueSoon()`) - vorher bejahte `canRetry()` ihn und widersprach
     * damit `MailQueueAdminService::retrySingle()`, das ihn abweist.
     */
    public function testMailQueueCanRetryOnlyAllowsDeadEntries(): void
    {
        $failedRetryable = new MailQueue();
        $failedRetryable->status = 'failed';
        $failedRetryable->is_retryable = true;
        $failedRetryable->attempts = 1;
        $failedRetryable->max_attempts = 3;

        $failedExhausted = new MailQueue();
        $failedExhausted->status = 'failed';
        $failedExhausted->is_retryable = true;
        $failedExhausted->attempts = 3;
        $failedExhausted->max_attempts = 3;

        $queued = new MailQueue();
        $queued->status = 'queued';

        $sent = new MailQueue();
        $sent->status = 'sent';

        $deadLetter = new MailQueue();
        $deadLetter->status = 'dead';
        $deadLetter->is_retryable = false;
        $deadLetter->attempts = 5;
        $deadLetter->max_attempts = 3;

        $this->assertTrue($deadLetter->canRetry());
        $this->assertFalse(
            $failedRetryable->canRetry(),
            'Den holt sich dueSoon() von selbst - der Handknopf ist dafür nicht da.'
        );
        $this->assertFalse($failedExhausted->canRetry());
        $this->assertFalse($queued->canRetry());
        $this->assertFalse($sent->canRetry());
    }
}
