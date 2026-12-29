<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EventController;
use App\Controllers\EventSeriesController;
use App\Controllers\AttendanceController;
use App\Controllers\DashboardController;
use App\Controllers\EvaluationController;
use App\Controllers\FinanceController;
use App\Controllers\PasswordResetController;
use App\Controllers\ProfileController;
use App\Controllers\RegistrationController;
use App\Controllers\SponsorController;
use App\Controllers\TaskController;
use App\Controllers\UserController;
use App\Controllers\VoiceGroupController;
use App\Controllers\SongLibraryController;
use App\Controllers\SponsorshipController;
use App\Controllers\VoiceGroupListController;
use App\Persistence\ProjectPersistence;
use App\Persistence\SongPersistence;
use App\Persistence\SponsorshipPersistence;
use App\Persistence\UserPersistence;
use App\Persistence\VoiceGroupListPersistence;
use App\Policies\EventPolicy;
use App\Policies\NewsletterPolicy;
use App\Policies\SponsoringPolicy;
use App\Policies\TaskPolicy;
use App\Policies\VoiceGroupListPolicy;
use App\Policies\UserEditPolicy;
use App\Queries\CommentQuery;
use App\Queries\EvaluationQuery;
use App\Queries\ProjectQuery;
use App\Queries\SongQuery;
use App\Queries\UserQuery;
use App\Queries\VoiceGroupListQuery;
use App\Queries\VoiceGroupQuery;
use App\Services\AccountLoginRevocationService;
use App\Services\AttendanceScopeService;
use App\Services\CalendarFeedService;
use App\Services\CalendarSubscriptionService;
use App\Services\EntityCleanupService;
use App\Services\EventAudienceNotifier;
use App\Services\EventAudienceService;
use App\Services\ImapConnectionProbe;
use App\Services\NewsletterPlaceholderService;
use App\Services\Oidc\AuthorizationCodeService;
use App\Services\PendingRegistrationSummaryService;
use App\Services\PollAudienceService;
use App\Services\RememberLoginService;
use App\Services\BankStatementImportService;
use App\Services\BudgetService;
use App\Services\EntityAttachmentService;
use App\Services\EventWriteService;
use App\Services\FinanceAccountService;
use App\Services\FinanceBookingService;
use App\Services\FinanceCsvExportService;
use App\Services\FinanceJournalService;
use App\Services\FinanceReportPdfService;
use App\Services\HtmlSanitizer;
use App\Services\TaskWriteService;
use App\Services\VoiceGroupListRows;
use App\Services\MailCredentialCryptoService;
use App\Services\MailQueueAdminService;
use App\Services\MailQueueService;
use App\Services\NameFormatterService;
use App\Services\ParticipationWriter;
use App\Services\PasswordPolicyService;
use App\Services\Pdf\TcLibPdfCanvas;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use ReflectionMethod;
use ReflectionParameter;

/**
 * Baut Controller für Tests: Abhängigkeiten beim Namen, der Rest aus Vorgaben.
 *
 * Bis November 2026 bauten 97 Testdateien zwölf Controller mit festen
 * Positionsargumenten. Die Parameterreihenfolge war damit eine Schnittstelle:
 * Eine neue Abhängigkeit musste optional sein und hinten stehen, bekam einen
 * Rückfall `?? new Foo()` im Konstruktor und - weil PHP-DI optionale Parameter
 * nicht füllt - einen Handeintrag in Dependencies.php.
 *
 * Die Schlüssel von `$with` sind die Parameternamen des Konstruktors. Eine
 * Vorgabe gibt es nur für Pflichtparameter und nie für `view`. Bekommt ein
 * Konstruktor einen neuen Pflichtparameter, wird hier eine Zeile ergänzt -
 * nicht jede Testdatei.
 */
trait BuildsControllers
{
    /** @param array<string, mixed> $with */
    protected function eventController(array $with = []): EventController
    {
        // Der Benachrichtigungsdienst erreicht den Versand seit der Trennung vom
        // 17.11.2026 über den EventAudienceNotifier. Wer ihn hier vorgibt
        // (vierzehn Testdateien tun das), soll ihn nicht zusätzlich in einen
        // Notifier einpacken müssen - das macht derselbe Aufbau wie in
        // Dependencies.php an dieser Stelle.
        if (!array_key_exists('notifier', $with)) {
            $with['notifier'] = new EventAudienceNotifier(
                $with['audienceService'] ?? new EventAudienceService(),
                new UserQuery(new NameFormatterService()),
                $with['notificationService'] ?? null
            );
        }
        unset($with['notificationService']);

        return $this->buildController(EventController::class, $with, [
            'nameFormatter' => static fn (): NameFormatterService => new NameFormatterService(),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            'projectQuery' => static fn (): ProjectQuery => new ProjectQuery(new NameFormatterService()),
            'eventWriter' => static fn (): EventWriteService => new EventWriteService(),
            'audienceService' => static fn (): EventAudienceService => new EventAudienceService(),
            'subscriptions' => static fn (): CalendarSubscriptionService => new CalendarSubscriptionService(),
            'calendarFeed' => static fn (): CalendarFeedService => new CalendarFeedService(new NameFormatterService()),
            'notifier' => static fn (): EventAudienceNotifier => new EventAudienceNotifier(
                new EventAudienceService(),
                new UserQuery(new NameFormatterService())
            ),
            'policy' => static fn (): EventPolicy => new EventPolicy($_SESSION ?? []),
            'commentQuery' => static fn (): CommentQuery => new CommentQuery(),
        ]);
    }

    /**
     * @param array<string, mixed> $with
     */
    protected function eventSeriesController(array $with = []): EventSeriesController
    {
        if (!array_key_exists('notifier', $with)) {
            $with['notifier'] = new EventAudienceNotifier(
                new EventAudienceService(),
                new UserQuery(new NameFormatterService()),
                $with['notificationService'] ?? null
            );
        }
        unset($with['notificationService']);

        return $this->buildController(EventSeriesController::class, $with, [
            'policy' => static fn (): EventPolicy => new EventPolicy($_SESSION ?? []),
            'eventWriter' => static fn (): EventWriteService => new EventWriteService(),
            'cleanup' => static fn (): EntityCleanupService => new EntityCleanupService(),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function sponsorController(array $with = []): SponsorController
    {
        return $this->buildController(SponsorController::class, $with, [
            'policy' => static fn (): SponsoringPolicy => new SponsoringPolicy($_SESSION),
            'attachments' => static fn (): EntityAttachmentService => new EntityAttachmentService(new NullLogger()),
            'cleanup' => static fn (): EntityCleanupService => new EntityCleanupService(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function registrationController(array $with = []): RegistrationController
    {
        return $this->buildController(RegistrationController::class, $with, [
            'scopeService' => static fn (): AttendanceScopeService => new AttendanceScopeService($_SESSION),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            'nameFormatter' => static fn (): NameFormatterService => new NameFormatterService(),
            'writer' => static fn (): ParticipationWriter => new ParticipationWriter(),
            'audienceService' => static fn (): EventAudienceService => new EventAudienceService(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function attendanceController(array $with = []): AttendanceController
    {
        return $this->buildController(AttendanceController::class, $with, [
            'scopeService' => static fn (): AttendanceScopeService => new AttendanceScopeService($_SESSION),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            'nameFormatter' => static fn (): NameFormatterService => new NameFormatterService(),
            'writer' => static fn (): ParticipationWriter => new ParticipationWriter(),
            'audienceService' => static fn (): EventAudienceService => new EventAudienceService(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function evaluationController(array $with = []): EvaluationController
    {
        return $this->buildController(EvaluationController::class, $with, [
            'projectQuery' => static fn (): ProjectQuery => new ProjectQuery(new NameFormatterService()),
            'evaluationQuery' => static fn (): EvaluationQuery => new EvaluationQuery(),
            'audienceService' => static fn (): EventAudienceService => new EventAudienceService(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function profileController(array $with = []): ProfileController
    {
        return $this->buildController(ProfileController::class, $with, [
            'userQuery' => static fn (): UserQuery => new UserQuery(new NameFormatterService()),
            'passwordPolicyService' => static fn (): PasswordPolicyService => new PasswordPolicyService(),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            // `final` und damit nicht doublebar: der echte Dienst, die Tests verschlüsseln nichts.
            'crypto' => static fn (): MailCredentialCryptoService => new MailCredentialCryptoService(),
            'loginRevocation' => static fn (): AccountLoginRevocationService => self::loginRevocation(),
            'imapProbe' => static fn (): ImapConnectionProbe => new ImapConnectionProbe(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function passwordResetController(array $with = []): PasswordResetController
    {
        return $this->buildController(PasswordResetController::class, $with, [
            'loginRevocation' => static fn (): AccountLoginRevocationService => self::loginRevocation(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function dashboardController(array $with = []): DashboardController
    {
        return $this->buildController(DashboardController::class, $with, [
            'mailQueueAdminService' => static fn (): MailQueueAdminService => new MailQueueAdminService(),
            'taskPolicy' => static fn (): TaskPolicy => new TaskPolicy($_SESSION),
            'newsletterPolicy' => static fn (): NewsletterPolicy => new NewsletterPolicy($_SESSION),
            'audienceService' => static fn (): EventAudienceService => new EventAudienceService(),
            'pollAudience' => static fn (): PollAudienceService => new PollAudienceService(),
            'placeholders' => static fn (): NewsletterPlaceholderService => new NewsletterPlaceholderService(
                new NameFormatterService()
            ),
            'registrationSummaryService' => static fn (): PendingRegistrationSummaryService => new PendingRegistrationSummaryService(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function voiceGroupListController(array $with = []): VoiceGroupListController
    {
        return $this->buildController(VoiceGroupListController::class, $with, [
            'policy' => static fn (): VoiceGroupListPolicy => new VoiceGroupListPolicy($_SESSION),
            'rows' => static fn (): VoiceGroupListRows => new VoiceGroupListRows(),
            'names' => static fn (): NameFormatterService => new NameFormatterService(),
            'persistence' => static fn (): VoiceGroupListPersistence => new VoiceGroupListPersistence(),
            'listQuery' => static fn (): VoiceGroupListQuery => new VoiceGroupListQuery(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function sponsorshipController(array $with = []): SponsorshipController
    {
        return $this->buildController(SponsorshipController::class, $with, [
            // Nur für errors/403.twig - siehe die Begründung am Feld im Controller.
            // Das Doppel gibt die Antwort durch, damit der mit withStatus(403)
            // gesetzte Code aus der Abweisung wieder herauskommt.
            'view' => function (): Twig {
                $twig = $this->createStub(Twig::class);
                $twig->method('render')->willReturnCallback(
                    static fn (ResponseInterface $response): ResponseInterface => $response
                );

                return $twig;
            },
            'policy' => static fn (): SponsoringPolicy => new SponsoringPolicy($_SESSION),
            'attachments' => static fn (): EntityAttachmentService => new EntityAttachmentService(new NullLogger()),
            'persistence' => static fn (): SponsorshipPersistence => new SponsorshipPersistence(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function songLibraryController(array $with = []): SongLibraryController
    {
        return $this->buildController(SongLibraryController::class, $with, [
            'songs' => static fn (): SongPersistence => new SongPersistence(),
            'songQuery' => static fn (): SongQuery => new SongQuery(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function voiceGroupController(array $with = []): VoiceGroupController
    {
        return $this->buildController(VoiceGroupController::class, $with, [
            'voiceGroupQuery' => static fn (): VoiceGroupQuery => new VoiceGroupQuery(),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function taskController(array $with = []): TaskController
    {
        return $this->buildController(TaskController::class, $with, [
            'htmlSanitizer' => static fn (): HtmlSanitizer => new HtmlSanitizer(),
            'policy' => static fn (): TaskPolicy => new TaskPolicy($_SESSION),
            'nameFormatter' => static fn (): NameFormatterService => new NameFormatterService(),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            'taskWriter' => static fn (): TaskWriteService => new TaskWriteService(),
            'subscriptions' => static fn (): CalendarSubscriptionService => new CalendarSubscriptionService(),
            'calendarFeed' => static fn (): CalendarFeedService => new CalendarFeedService(new NameFormatterService()),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function financeController(array $with = []): FinanceController
    {
        return $this->buildController(FinanceController::class, $with, [
            'budgetService' => static fn (): BudgetService => new BudgetService(),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            'pdfService' => static fn (): FinanceReportPdfService => new FinanceReportPdfService(new TcLibPdfCanvas()),
            'importService' => static fn (): BankStatementImportService => new BankStatementImportService(
                new NullLogger()
            ),
            'accountService' => static fn (): FinanceAccountService => new FinanceAccountService(),
            'journal' => static fn (): FinanceJournalService => new FinanceJournalService(),
            'csvExportService' => static fn (): FinanceCsvExportService => new FinanceCsvExportService(),
            'bookings' => static fn (): FinanceBookingService => new FinanceBookingService(new FinanceJournalService()),
        ]);
    }

    /** @param array<string, mixed> $with */
    protected function userController(array $with = []): UserController
    {
        return $this->buildController(UserController::class, $with, [
            'userQuery' => static fn (): UserQuery => new UserQuery(new NameFormatterService()),
            'userPersistence' => static fn (): UserPersistence => new UserPersistence(new NullLogger()),
            'projectPersistence' => static fn (): ProjectPersistence => new ProjectPersistence(),
            'mailQueueService' => fn (): MailQueueService => $this->createStub(MailQueueService::class),
            'logger' => static fn (): LoggerInterface => new NullLogger(),
            'userEditPolicy' => static fn (): UserEditPolicy => new UserEditPolicy($_SESSION),
            'nameFormatter' => static fn (): NameFormatterService => new NameFormatterService(),
        ]);
    }

    /** Beendet alle Anmeldungen eines Kontos: Angemeldet-bleiben-Token, Sitzungen, Zugangstoken. */
    private static function loginRevocation(): AccountLoginRevocationService
    {
        return new AccountLoginRevocationService(
            new RememberLoginService(),
            new AuthorizationCodeService(new NullLogger()),
            new NullLogger()
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $with
     * @param array<string, \Closure(): mixed> $defaults
     * @return T
     */
    private function buildController(string $class, array $with, array $defaults): object
    {
        $known = array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            (new ReflectionMethod($class, '__construct'))->getParameters()
        );

        $unknown = array_diff(array_keys($with), $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                '%s kennt keinen Konstruktor-Parameter %s.',
                $class,
                implode(', ', $unknown)
            ));
        }

        $arguments = $with;
        foreach ($defaults as $name => $default) {
            if (!array_key_exists($name, $arguments)) {
                $arguments[$name] = $default();
            }
        }

        return new $class(...$arguments);
    }
}
