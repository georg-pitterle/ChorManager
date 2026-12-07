<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Models\NewsletterArchive;
use App\Models\NewsletterTemplate;
use App\Models\User;
use App\Util\PasswordHasher;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Bootstrap;

/**
 * Wird ein Mitglied endgültig gelöscht, bleiben die von ihm verfassten
 * Newsletter und Vorlagen stehen - ohne Verfasser, aber mit Titel und Inhalt.
 * Seine Empfangsbestätigungen gehen dagegen mit.
 *
 * `newsletters.created_by`, `newsletter_templates.created_by` und
 * `newsletter_archive.user_id` verwiesen ohne `ON DELETE` auf `users`, also mit
 * RESTRICT - die Löschung wäre an der Datenbank gescheitert. In derselben
 * Tabelle trägt `newsletters.locked_by` längst SET NULL; es war ein Versehen,
 * keine Absicht. 20261123140000 hat genau das für `tasks` schon aufgelöst und
 * dabei die beiden Newsletter-Spalten ausdrücklich als die verbliebenen
 * RESTRICT-Fälle benannt. Gefunden im Review-Lauf 97 (db/migrations), so
 * entschieden in der Nacharbeit dazu.
 *
 * Heute fällt das nicht auf, weil Mitglieder nur archiviert werden -
 * `UserPersistence::delete()` hat keinen Aufrufer und ist im Kommentar
 * ausdrücklich für eine spätere DSGVO-Löschung vorgesehen. Genau dann zählt es.
 */
final class NewsletterSurvivesCreatorDeletionFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bootstrap::setupTestDatabase();
        Capsule::connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = Capsule::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testDeletingTheAuthorLeavesNewsletterAndTemplateWithoutAnAuthor(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $author = $this->createUser('newsletter.author.' . $suffix);

        $newsletter = Newsletter::create([
            'title' => 'Rundbrief ' . $suffix,
            'content_html' => '<p>Grüße an alle Stimmen</p>',
            'created_by' => $author->id,
        ]);

        $template = NewsletterTemplate::create([
            'name' => 'Vorlage ' . $suffix,
            'content_html' => '<p>Platzhalter</p>',
            'created_by' => $author->id,
        ]);

        $author->delete();

        $keptNewsletter = Newsletter::find($newsletter->id);
        $keptTemplate = NewsletterTemplate::find($template->id);

        $this->assertNotNull($keptNewsletter, 'Der Newsletter darf mit seinem Verfasser nicht verschwinden.');
        $this->assertNull($keptNewsletter->created_by, 'Der Verfasser ist danach unbekannt, nicht ein fremdes Mitglied.');
        $this->assertSame('Rundbrief ' . $suffix, $keptNewsletter->title);

        $this->assertNotNull($keptTemplate, 'Die Vorlage darf mit ihrem Verfasser nicht verschwinden.');
        $this->assertNull($keptTemplate->created_by);
    }

    /**
     * Die Archivzeile ist die Bestätigung, dass dieses Mitglied diesen
     * Newsletter bekommen hat - mitsamt seiner E-Mail-Adresse. Ohne das
     * Mitglied hat sie keinen Gegenstand, und eine DSGVO-Löschung muss genau
     * diese Adresse mitnehmen. Deshalb CASCADE und nicht SET NULL.
     */
    public function testDeletingARecipientTakesTheirArchiveEntryButNotTheNewsletter(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $author = $this->createUser('archive.author.' . $suffix);
        $recipient = $this->createUser('archive.recipient.' . $suffix);

        $newsletter = Newsletter::create([
            'title' => 'Versandter Rundbrief ' . $suffix,
            'content_html' => '<p>Inhalt</p>',
            'created_by' => $author->id,
        ]);

        $archive = NewsletterArchive::create([
            'newsletter_id' => $newsletter->id,
            'user_id' => $recipient->id,
            'email' => 'archive.recipient.' . $suffix . '@example.test',
        ]);

        $recipient->delete();

        $this->assertNull(
            NewsletterArchive::find($archive->id),
            'Die Empfangsbestätigung trägt die Adresse des Mitglieds und geht mit ihm.'
        );
        $this->assertNotNull(
            Newsletter::find($newsletter->id),
            'Der Newsletter selbst bleibt - er gehört dem Chor, nicht einem Empfänger.'
        );
    }

    private function createUser(string $mailbox): User
    {
        return User::create([
            'first_name' => 'Nora',
            'last_name' => 'Nachrichtlich',
            'email' => $mailbox . '@example.test',
            'password' => PasswordHasher::hash('irrelevant'),
            'is_active' => 1,
        ]);
    }
}
