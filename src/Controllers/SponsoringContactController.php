<?php

declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Models\Sponsor;
use App\Models\SponsoringContact;
use App\Models\Sponsorship;
use App\Controllers\Concerns\AccessDenial;
use App\Policies\SponsoringPolicy;
use App\Services\NameFormatterService;
use App\Util\InputValidator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use App\Util\SponsoringUrl;
use App\Util\SponsorshipStatus;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class SponsoringContactController
{
    use AccessDenial;

    /** Siehe `SponsoringContact::TYPES` - die Werte spiegeln das ENUM der Spalte. */
    private const ALLOWED_CONTACT_TYPES = SponsoringContact::TYPES;
    private const MAX_SUMMARY_LENGTH = 2000;

    public const BLOCKED_ERROR = 'Dieser Sponsor hat sich weitere Anfragen verbeten.';
    public const STATUS_ERROR = 'Ungültiger Status für die Anfrage.';

    /**
     * Erfolgsmeldung für einen Kontakt ohne Anfrage. Kein Fehler - ein
     * Dankschreiben nach der Saison gehört zu keiner Anfrage -, aber im ersten
     * Praxistest blieb der Sponsor so auf "Keine Anfrage", obwohl längst
     * angefragt war.
     */
    public const NO_REQUEST_NOTICE = 'Kontakt protokolliert - er gehört zu keiner Anfrage. '
        . 'Hast du den Sponsor angefragt, lege über "Neue Anfrage" eine an und ordne den Kontakt ihr zu.';

    /** Begründung auf der 403-Seite - für jede Abweisung dieses Controllers dieselbe. */
    private const DENIED_MESSAGE = 'Du hast keine Berechtigung für diesen Kontakt.';

    private Twig $view;
    private SponsoringPolicy $policy;

    private NameFormatterService $nameFormatter;

    private LoggerInterface $logger;

    /**
     * Logger und Namensformatierer dürfen fehlen - gleiche Form wie bei den
     * Nachbarn im Sponsoring. Im Betrieb kommen beide aus Dependencies.php, und
     * zwar aus einer eigenen Fabrik: PHP-DI autowired optionale Parameter
     * überhaupt nicht, sondern nimmt immer den PHP-Vorgabewert. Ohne die Fabrik
     * bekäme dieser Controller also still einen NullLogger, und die
     * authz.denied-Einträge der Kontaktpflege kämen nie im Protokoll an. Darüber
     * wacht DependenciesContainerWiringTest.
     */
    public function __construct(
        Twig $view,
        SponsoringPolicy $policy,
        ?NameFormatterService $nameFormatter = null,
        ?LoggerInterface $logger = null
    ) {
        $this->view = $view;
        $this->policy = $policy;
        $this->nameFormatter = $nameFormatter ?? new NameFormatterService();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Alle protokollierten Kontakte. Die Übersicht zeigt nur die letzten fünf;
     * wer nachsehen will, was im Frühjahr besprochen wurde, fand es bisher nur
     * Sponsor für Sponsor.
     *
     * Dieselbe Sichtbarkeit wie "Letzte Kontakte" auf der Übersicht: mit dem
     * Vollrecht alle, sonst die eigenen (SponsoringPolicy::ownContactUserIdFilter()).
     * Die Zusammenfassung geht zusätzlich je Zeile durch canSeeContactDetails().
     */
    public function index(Request $request, Response $response): Response
    {
        if (!$this->policy->canContribute()) {
            return $this->deny($response, 'sponsoring_contact.index.forbidden');
        }

        $ownUserId = $this->policy->ownContactUserIdFilter();
        $statusLabels = SponsorshipStatus::labels();
        $today = date('Y-m-d');

        $contacts = SponsoringContact::with(['sponsor', 'user', 'sponsorship.project'])
            ->when($ownUserId !== null, static fn ($query) => $query->where('user_id', $ownUserId))
            ->orderBy('contact_date', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(function (SponsoringContact $contact) use ($statusLabels, $today): array {
                $sponsorship = $contact->sponsorship;
                $type = (string) ($contact->type ?? SponsoringContact::TYPE_OTHER);
                $followUp = $contact->follow_up_date?->format('Y-m-d');

                return [
                    'id' => (int) $contact->id,
                    'contact_date_display' => $contact->contact_date?->format('d.m.Y') ?? '–',
                    'contact_date_sort' => $contact->contact_date?->format('Y-m-d') ?? '',
                    'sponsor_name' => (string) ($contact->sponsor->name ?? '–'),
                    'sponsor_url' => '/sponsoring/sponsors/' . $contact->sponsor_id,
                    'has_request' => $sponsorship !== null,
                    'request_label' => $sponsorship === null
                        ? ''
                        : ($sponsorship->project ? (string) $sponsorship->project->name : 'Ohne Projekt'),
                    'request_status' => $sponsorship === null ? '' : ($statusLabels[$sponsorship->status] ?? ''),
                    'type_label' => SponsoringContact::TYPE_LABELS[$type]
                        ?? SponsoringContact::TYPE_LABELS[SponsoringContact::TYPE_OTHER],
                    'summary' => $this->policy->canSeeContactDetails($contact) ? (string) $contact->summary : null,
                    'owner_name' => $contact->user !== null ? $this->nameFormatter->formatPerson($contact->user) : '–',
                    // Die Adresse nur für das Sponsoring-Team, das nicht jedes
                    // Mitglied kennt (dieselbe Regel wie auf der Übersicht).
                    'owner_email' => $contact->user !== null && $this->policy->canManageAll()
                        ? (string) $contact->user->email
                        : null,
                    'follow_up_display' => $contact->follow_up_date?->format('d.m.Y'),
                    'follow_up_sort' => $followUp ?? '',
                    'follow_up_done' => (bool) $contact->follow_up_done,
                    'follow_up_overdue' => $followUp !== null && !$contact->follow_up_done && $followUp < $today,
                ];
            })
            ->all();

        return $this->view->render($response, 'sponsoring/contacts/index.twig', [
            'contacts' => $contacts,
            'shows_own_only' => $ownUserId !== null,
            'active_nav' => 'sponsoring',
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        if (!$this->policy->canContribute()) {
            return $this->deny($response, 'sponsoring_contact.create.forbidden');
        }

        $data      = (array) $request->getParsedBody();
        $sponsorId = (int) ($data['sponsor_id'] ?? 0);

        $validation = $this->validateContactInput($data);
        if ($validation['error'] !== null) {
            $_SESSION['error'] = $validation['error'];
            return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
        }

        // Ein neuer Kontakt zu einem Sponsor, der sich Anfragen verbeten hat,
        // ist genau das, was die Generalabsage verhindern soll.
        if ($this->isBlocked($sponsorId)) {
            $_SESSION['error'] = self::BLOCKED_ERROR;
            return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
        }

        // Der Kontakt darf den Status seiner Anfrage gleich mit ändern: Eine
        // Absage am Telefon ist ein Kontakt UND ein neuer Status, und als zwei
        // getrennte Schritte blieb der zweite liegen.
        $newStatus = trim(InputValidator::asString($data['sponsorship_status'] ?? null));
        if ($newStatus !== '' && !SponsorshipStatus::isValid($newStatus)) {
            $_SESSION['error'] = self::STATUS_ERROR;
            return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
        }

        $sponsorshipId = $validation['values']['sponsorship_id'];

        try {
            Capsule::connection()->transaction(function () use ($validation, $sponsorId, $sponsorshipId, $newStatus): void {
                SponsoringContact::create($validation['values'] + [
                    'sponsor_id'     => $sponsorId,
                    'user_id'        => $this->policy->currentUserId(),
                    'follow_up_done' => 0,
                ]);

                if ($newStatus !== '' && $sponsorshipId !== null) {
                    $this->applyStatus((int) $sponsorshipId, $newStatus);
                }
            });
            $_SESSION['success'] = $sponsorshipId === null
                ? self::NO_REQUEST_NOTICE
                : 'Kontakt erfolgreich protokolliert.';
        } catch (\Throwable $e) {
            $this->logger->error('Saving a sponsoring contact failed.', [
                'event' => 'sponsoring_contact.create.failed',
                'sponsor_id' => $sponsorId,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Fehler beim Speichern des Kontakts.';
        }

        return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
    }

    public function markDone(Request $request, Response $response, array $args): Response
    {
        $id   = (int) $args['id'];
        $data = (array) $request->getParsedBody();
        $queryParams = $request->getQueryParams();
        $redirectTo = InputValidator::asString($data['redirect_to'] ?? $queryParams['redirect_to'] ?? null);
        $providedSponsorId = (int) ($data['sponsor_id'] ?? $queryParams['sponsor_id'] ?? 0);

        try {
            $contact = SponsoringContact::findOrFail($id);

            if ($providedSponsorId > 0 && $providedSponsorId !== (int) $contact->sponsor_id) {
                return $this->deny($response, 'sponsoring_contact.mark_done.sponsor_mismatch', (int) $contact->id);
            }

            // Abhaken darf, wem die Wiedervorlage gehört.
            if (!$this->policy->canCompleteFollowUp($contact)) {
                return $this->deny($response, 'sponsoring_contact.mark_done.forbidden', (int) $contact->id);
            }

            $contact->update(['follow_up_done' => 1]);
            $sponsorId = (int) $contact->sponsor_id;
            $_SESSION['success'] = 'Erinnerung als erledigt markiert.';
        } catch (ModelNotFoundException $e) {
            // Der häufigste Weg hierher: Die Seite lag offen, während jemand
            // anderes den Eintrag entfernt hat. Kein Betriebsfehler, deshalb
            // auch keine Protokollzeile - wie in SponsorPackageController.
            $_SESSION['error'] = 'Die Erinnerung wurde nicht gefunden. '
                . 'Möglicherweise wurde sie bereits gelöscht.';
            $sponsorId = $providedSponsorId;
        } catch (\Throwable $e) {
            $this->logger->error('Marking a sponsoring follow-up as done failed.', [
                'event' => 'sponsoring_contact.mark_done.failed',
                'sponsoring_contact_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Fehler beim Aktualisieren der Erinnerung.';
            $sponsorId = $providedSponsorId;
        }

        // Vom Dashboard geht es dorthin zurück; ohne Sponsor ebenfalls, denn die
        // Wiedervorlage stand genau dort in der Liste.
        $redirectPath = $redirectTo === 'dashboard' || $sponsorId <= 0
            ? '/sponsoring'
            : SponsoringUrl::sponsorDetail($sponsorId);

        return $response->withHeader('Location', $redirectPath)->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id   = (int) ($args['id'] ?? 0);
        $data = (array) $request->getParsedBody();

        if (!$this->policy->canContribute()) {
            return $this->deny($response, 'sponsoring_contact.update.forbidden');
        }

        $sponsorId = (int) ($data['sponsor_id'] ?? 0);

        $validation = $this->validateContactInput($data);
        if ($validation['error'] !== null) {
            $_SESSION['error'] = $validation['error'];
            return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
        }

        try {
            $contact = SponsoringContact::findOrFail($id);

            if ($contact->sponsor_id !== $sponsorId) {
                return $this->deny($response, 'sponsoring_contact.update.sponsor_mismatch', (int) $contact->id);
            }

            // Einen fremden Protokolleintrag ändert nur das Sponsoring-Team.
            if (!$this->policy->canEditContact($contact)) {
                return $this->deny($response, 'sponsoring_contact.update.contact_forbidden', (int) $contact->id);
            }

            $contact->update($validation['values']);

            $_SESSION['success'] = 'Kontakt erfolgreich aktualisiert.';
        } catch (ModelNotFoundException $e) {
            $_SESSION['error'] = 'Der Kontakt wurde nicht gefunden. '
                . 'Möglicherweise wurde er bereits gelöscht.';
        } catch (\Throwable $e) {
            $this->logger->error('Updating a sponsoring contact failed.', [
                'event' => 'sponsoring_contact.update.failed',
                'sponsoring_contact_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Fehler beim Aktualisieren des Kontakts.';
        }

        return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id   = (int) $args['id'];
        $data = (array) $request->getParsedBody();
        $providedSponsorId = (int) ($data['sponsor_id'] ?? 0);

        try {
            $contact   = SponsoringContact::findOrFail($id);

            if ($providedSponsorId > 0 && $providedSponsorId !== (int) $contact->sponsor_id) {
                return $this->deny($response, 'sponsoring_contact.delete.sponsor_mismatch', (int) $contact->id);
            }

            if (!$this->policy->canEditContact($contact)) {
                return $this->deny($response, 'sponsoring_contact.delete.forbidden', (int) $contact->id);
            }

            $sponsorId = (int) $contact->sponsor_id;
            $contact->delete();
            $_SESSION['success'] = 'Kontakt erfolgreich gelöscht.';
        } catch (ModelNotFoundException $e) {
            $_SESSION['error'] = 'Der Kontakt wurde nicht gefunden. '
                . 'Möglicherweise wurde er bereits gelöscht.';
            $sponsorId = $providedSponsorId;
        } catch (\Throwable $e) {
            $this->logger->error('Deleting a sponsoring contact failed.', [
                'event' => 'sponsoring_contact.delete.failed',
                'sponsoring_contact_id' => $id,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Fehler beim Löschen des Kontakts.';
            $sponsorId = $providedSponsorId;
        }

        return $response->withHeader('Location', SponsoringUrl::sponsorDetail($sponsorId))->withStatus(302);
    }

    /**
     * Setzt den Status der Anfrage, sofern die Person sie ändern darf. Fehlt das
     * Recht, bleibt der Status stehen und der Kontakt wird trotzdem gespeichert:
     * Protokollieren darf jedes beitragende Mitglied, das Formular bietet den
     * Status bei fremden Anfragen gar nicht erst an.
     *
     * Ein Paket bleibt nur an einem Status, der eines trägt - dieselbe Regel
     * wie in SponsorshipController.
     */
    private function applyStatus(int $sponsorshipId, string $status): void
    {
        $sponsorship = Sponsorship::find($sponsorshipId);
        if ($sponsorship === null || !$this->policy->canEditSponsorship($sponsorship)) {
            return;
        }

        $changes = ['status' => $status];
        if (!SponsorshipStatus::allowsPackage($status)) {
            $changes['package_id'] = null;
        }

        $sponsorship->update($changes);
    }

    /**
     * Abweisung mit sichtbarer Begründung; die Form steht im Concern AccessDenial.
     *
     * Der Grund kommt je Aufrufstelle, die betroffene Zeile als `contact_id`.
     * `*.sponsor_mismatch` meint keine fehlende Berechtigung, sondern eine
     * `sponsor_id` im Formular, die nicht zum Kontakt gehört.
     */
    private function deny(Response $response, string $reason, ?int $contactId = null): Response
    {
        $context = ['reason' => $reason];
        if ($contactId !== null) {
            $context['contact_id'] = $contactId;
        }

        return $this->denyAccess($response, self::DENIED_MESSAGE, $context);
    }

    private function isBlocked(int $sponsorId): bool
    {
        return Sponsor::whereKey($sponsorId)->where('requests_blocked', true)->exists();
    }

    /**
     * Prüft einen Protokolleintrag und gibt entweder die erste Beanstandung
     * oder die fertigen Spaltenwerte zurück. Anlegen und Ändern hatten dieselbe
     * Kette vorher doppelt; eine zusätzliche Regel wäre nur in einem der beiden
     * Wege gelandet.
     *
     * @param array<string, mixed> $data
     * @return array{error: ?string, values: array<string, mixed>}
     */
    private function validateContactInput(array $data): array
    {
        $fail = static fn (string $message): array => ['error' => $message, 'values' => []];

        $sponsorId     = (int) ($data['sponsor_id'] ?? 0);
        $contactDate   = trim(InputValidator::asString($data['contact_date'] ?? null));
        $summary       = trim(InputValidator::asString($data['summary'] ?? null));
        $type          = InputValidator::asString($data['type'] ?? null);
        $followUpDate  = trim(InputValidator::asString($data['follow_up_date'] ?? null));
        $sponsorshipId = $this->normalizeOptionalId($data['sponsorship_id'] ?? null);

        if (!$sponsorId || !$contactDate || !$summary || !$type) {
            return $fail('Sponsor, Datum, Art und Zusammenfassung sind Pflichtfelder.');
        }

        if (!in_array($type, self::ALLOWED_CONTACT_TYPES, true)) {
            return $fail('Ungültige Kontaktart.');
        }

        if (!$this->isValidDate($contactDate)) {
            return $fail('Ungültiges Kontaktdatum.');
        }

        if ($followUpDate !== '' && !$this->isValidDate($followUpDate)) {
            return $fail('Ungültiges Erinnerungsdatum.');
        }

        if (mb_strlen($summary) > self::MAX_SUMMARY_LENGTH) {
            return $fail('Die Zusammenfassung ist zu lang (max. 2000 Zeichen).');
        }

        if ($sponsorshipId !== null && !$this->isSponsorshipLinkedToSponsor($sponsorshipId, $sponsorId)) {
            return $fail('Ungültige Anfrage für diesen Sponsor.');
        }

        return [
            'error' => null,
            'values' => [
                'sponsorship_id' => $sponsorshipId,
                'contact_date'   => $contactDate,
                'type'           => $type,
                'summary'        => $summary,
                'follow_up_date' => $followUpDate !== '' ? $followUpDate : null,
            ],
        ];
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function normalizeOptionalId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    private function isSponsorshipLinkedToSponsor(int $sponsorshipId, int $sponsorId): bool
    {
        return Sponsorship::where('id', $sponsorshipId)
            ->where('sponsor_id', $sponsorId)
            ->exists();
    }
}
