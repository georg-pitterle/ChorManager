<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Project;
use App\Models\SponsoringContact;
use App\Models\Sponsorship;
use App\Policies\SponsoringPolicy;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Deckt die Projektprüfung der Sponsoring-Policy ab. Die Entscheidung fällt für
 * eine nicht vorhandene Kennung ohne Datenbankzugriff, deshalb reicht hier ein
 * reiner Unit-Test.
 */
final class SponsoringPolicyTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $sessionBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionBackup = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        parent::tearDown();
    }

    public function testWithoutContributionRightNoProjectIsAllowed(): void
    {
        $_SESSION = ['user_id' => 7];

        $policy = new SponsoringPolicy($_SESSION);

        $this->assertFalse($policy->canUseProject(null));
        $this->assertFalse($policy->canUseProject(5));
    }

    /**
     * "Kein Projekt" ist eine allgemeine Anfrage ohne Projektbezug und bleibt
     * erlaubt - der Controller schickt dafür null.
     */
    public function testAGeneralRequestWithoutProjectIsAllowed(): void
    {
        $_SESSION = ['user_id' => 7, 'can_create_own_sponsorships' => true];

        $this->assertTrue((new SponsoringPolicy($_SESSION))->canUseProject(null));
    }

    /**
     * Eine Kennung, die kein Projekt sein kann, wird abgewiesen statt als
     * "kein Projekt" durchgewinkt. Sonst reicht SponsorshipController::create()
     * den Wert unverändert an Sponsorship::create() weiter, der Fremdschlüssel
     * auf projects weist ihn ab, und die Eingabe kommt als nichtssagendes
     * "Fehler beim Anlegen" zurück statt als Hinweis auf das Projekt.
     */
    public function testAnImpossibleProjectIdIsRejectedInsteadOfTreatedAsNoProject(): void
    {
        $_SESSION = ['user_id' => 7, 'can_create_own_sponsorships' => true];
        $contributor = new SponsoringPolicy($_SESSION);

        $this->assertFalse($contributor->canUseProject(0));
        $this->assertFalse($contributor->canUseProject(-5));

        // Auch das Vollrecht prüft die Kennung - es darf jedes Projekt wählen,
        // aber keines, das es nicht geben kann.
        $_SESSION = ['user_id' => 7, 'can_manage_sponsoring' => true];
        $manager = new SponsoringPolicy($_SESSION);

        $this->assertFalse($manager->canUseProject(0));
        $this->assertFalse($manager->canUseProject(-5));
        $this->assertTrue($manager->canUseProject(null));
    }

    /**
     * Antwort 2A aus Review-Lauf 108: Die zuständige Person liest die
     * Gesprächsnotiz der Kontakte zu ihrer Vereinbarung.
     *
     * Sie darf die Wiedervorlage abhaken (canCompleteFollowUp()), sah auf der
     * Übersicht aber nur "ruf da wieder an", ohne nachlesen zu können, was
     * beim letzten Mal besprochen wurde. Beim Betrag war dieselbe Frage mit
     * canSeeSponsorshipDetails() längst andersherum entschieden - mit genau
     * der Begründung, die zuständige Person solle keine Zusage erfüllen
     * müssen, deren Inhalt ihr verdeckt bleibt.
     */
    public function testTheAssignedPersonMayReadTheSummaryOnTheirAgreement(): void
    {
        $_SESSION = ['user_id' => 7, 'can_create_own_sponsorships' => true];
        $policy = new SponsoringPolicy($_SESSION);

        $this->assertTrue($policy->canSeeContactDetails(
            $this->foreignContactOnAgreementAssignedTo(7)
        ));
    }

    public function testAForeignSummaryOnSomebodyElsesAgreementStaysHidden(): void
    {
        $_SESSION = ['user_id' => 7, 'can_create_own_sponsorships' => true];
        $policy = new SponsoringPolicy($_SESSION);

        $this->assertFalse($policy->canSeeContactDetails(
            $this->foreignContactOnAgreementAssignedTo(99)
        ));
        // Ohne eingetragene Zuständigkeit ebenfalls nicht.
        $this->assertFalse($policy->canSeeContactDetails(
            $this->foreignContactOnAgreementAssignedTo(null)
        ));
    }

    /**
     * Ein Kontakt ohne Vereinbarung hat keine zuständige Person und bleibt
     * deshalb beim Urheber - dieselbe Grenze wie in canCompleteFollowUp().
     */
    public function testAContactWithoutAnAgreementStaysWithItsOwner(): void
    {
        $_SESSION = ['user_id' => 7, 'can_create_own_sponsorships' => true];
        $policy = new SponsoringPolicy($_SESSION);

        $contact = new SponsoringContact();
        $contact->setRawAttributes(['id' => 1, 'user_id' => 99, 'summary' => 'Angerufen'], true);
        $contact->setRelation('sponsorship', null);

        $this->assertFalse($policy->canSeeContactDetails($contact));
    }

    /**
     * Die Zuständigkeit erweitert nur den Zugang von Beitragenden, sie ersetzt
     * ihn nicht - dieselbe Grenze wie in assignmentCounts(). Sonst bliebe die
     * Notiz lesbar, nachdem das Sponsoring-Recht entzogen wurde.
     */
    public function testWithoutTheContributionRightResponsibilityOpensNothing(): void
    {
        $_SESSION = ['user_id' => 7];
        $policy = new SponsoringPolicy($_SESSION);

        $this->assertFalse($policy->canSeeContactDetails(
            $this->foreignContactOnAgreementAssignedTo(7)
        ));
    }

    /** Selbst angelegt zu haben genügt nicht: Nach dem Entzug des Rechts ist Schluss. */
    public function testWithoutTheContributionRightOwnRecordsStayClosed(): void
    {
        $sponsorship = (new Sponsorship())->forceFill(['created_by_user_id' => 7]);
        $contributor = new SponsoringPolicy(['user_id' => 7, 'can_create_own_sponsorships' => true]);
        $formerContributor = new SponsoringPolicy(['user_id' => 7]);

        $this->assertTrue($contributor->canEditSponsorship($sponsorship));
        $this->assertFalse($formerContributor->canEditSponsorship($sponsorship));
    }

    /** Jede Vereinbarung behält ihr abgeschlossenes Projekt, auch nach einer ohne. */
    public function testRetainedProjectsCoverEveryAgreement(): void
    {
        $running = (new Project())->forceFill(['id' => 1]);
        $past = (new Project())->forceFill(['id' => 2]);
        $older = (new Project())->forceFill(['id' => 3]);
        $agreements = [];
        foreach ([11 => null, 12 => $past, 13 => $running, 14 => $older] as $id => $project) {
            $agreements[] = (new Sponsorship())->forceFill(['id' => $id])->setRelation('project', $project);
        }

        $retained = (new SponsoringPolicy([]))->retainedProjects($agreements, new Collection([$running]));

        $this->assertSame([12 => $past, 14 => $older], $retained);
    }

    private function foreignContactOnAgreementAssignedTo(?int $assignedUserId): SponsoringContact
    {
        $sponsorship = new Sponsorship();
        $sponsorship->setRawAttributes(
            ['id' => 3, 'created_by_user_id' => 99, 'assigned_user_id' => $assignedUserId],
            true
        );

        $contact = new SponsoringContact();
        $contact->setRawAttributes(
            ['id' => 1, 'sponsorship_id' => 3, 'user_id' => 99, 'summary' => 'Angerufen'],
            true
        );
        $contact->setRelation('sponsorship', $sponsorship);

        return $contact;
    }
}
