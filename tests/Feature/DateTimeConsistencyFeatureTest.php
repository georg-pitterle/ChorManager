<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class DateTimeConsistencyFeatureTest extends TestCase
{
    public function testDateAndDateTimeFieldsAreExplicitlyCastInModels(): void
    {
        $models = [
            'Activity' => ["'created_at' => 'datetime'"],
            'Attachment' => ["'created_at' => 'datetime'"],
            'Comment' => ["'created_at' => 'datetime'", "'updated_at' => 'datetime'"],
            'Event' => ["'starts_at' => 'datetime'", "'ends_at' => 'datetime'"],
            'EventSeries' => ["'end_date' => 'date'"],
            'Finance' => ["'invoice_date' => 'date'", "'payment_date' => 'date'"],
            'Newsletter' => ["'created_at' => 'datetime'", "'updated_at' => 'datetime'", "'locked_at' => 'datetime'", "'sent_at' => 'datetime'"],
            'NewsletterArchive' => ["'sent_at' => 'datetime'"],
            'NewsletterTemplate' => ["'created_at' => 'datetime'", "'updated_at' => 'datetime'"],
            'PasswordReset' => ["'created_at' => 'datetime'"],
            'Project' => ["'start_date' => 'date'", "'end_date' => 'date'"],
            'RememberLogin' => ["'expires_at' => 'datetime'", "'created_at' => 'datetime'", "'last_used_at' => 'datetime'"],
            'SponsoringContact' => ["'contact_date'   => 'date'", "'follow_up_date' => 'date'"],
            'Sponsorship' => ["'start_date' => 'date'", "'end_date'   => 'date'"],
            'Task' => ["'start_date' => 'date'", "'end_date' => 'date'", "'created_at' => 'datetime'", "'updated_at' => 'datetime'"],
        ];

        foreach ($models as $model => $needles) {
            $content = file_get_contents(dirname(__DIR__) . '/../src/Models/' . $model . '.php');

            $this->assertIsString($content);
            $this->assertStringContainsString('protected $casts', $content, 'Missing casts array in model ' . $model);

            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $content, sprintf('Missing cast %s in model %s', $needle, $model));
            }
        }
    }
}
