<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AppSettingController;
use App\Controllers\AttachmentController;
use App\Controllers\AttendanceController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\EvaluationController;
use App\Controllers\RegistrationController;
use App\Controllers\SponsorController;
use App\Controllers\EventController;
use App\Controllers\EventTypeController;
use App\Controllers\FinanceController;
use App\Controllers\GrantController;
use App\Controllers\GrantItemController;
use App\Controllers\GrantProjectController;
use App\Controllers\MailQueueController;
use App\Controllers\PasswordResetController;
use App\Controllers\ProfileController;
use App\Controllers\RoleController;
use App\Controllers\SongLibraryController;
use App\Controllers\VoiceGroupListController;
use App\Controllers\SponsoringContactController;
use App\Controllers\SponsorPackageController;
use App\Controllers\SponsorshipController;
use App\Services\EntityAttachmentService;
use App\Controllers\TaskController;
use App\Controllers\UserController;
use App\Controllers\VoiceGroupController;
use App\Logging\DatabaseWriteLogger;
use App\Middleware\CsrfMiddleware;
use App\Middleware\MailBadgeRefreshMiddleware;
use App\Persistence\ProjectPersistence;
use App\Persistence\UserPersistence;
use App\Queries\ProjectQuery;
use App\Services\AttachmentAccessRegistry;
use App\Services\BackupService;
use App\Services\MailDeliveryService;
use App\Services\FinanceReportPdfService;
use App\Services\NameFormatterService;
use App\Services\Pdf\PdfCanvas;
use App\Services\Programs\ProgramPdfService;
use App\Services\Mailer;
use App\Services\MailCredentialCryptoService;
use App\Services\RememberLoginService;
use App\Services\SessionInvalidationService;
use DI\Container;
use DI\ContainerBuilder;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Tests\Unit\Bootstrap;

/**
 * Guards against DI container misregistration: Dependencies.php must resolve
 * every ::class key it registers to the same fully-qualified name the rest
 * of the app (e.g. Middleware.php) requests it under. A missing `use` import
 * in Dependencies.php previously made MailBadgeRefreshMiddleware::class
 * resolve to the bare global-namespace string there, so the container had no
 * definition under the real App\Middleware\MailBadgeRefreshMiddleware key and
 * fell back to broken autowiring on every request.
 *
 * It also guards against the more subtle sibling bug: PHP-DI's reflection
 * autowiring skips OPTIONAL typed constructor parameters entirely (it never
 * autowires them from the container, it always uses the PHP default). A class
 * with `?LoggerInterface $logger = null` and no explicit factory here silently
 * gets a NullLogger in production even though every unit test that constructs
 * it manually passes a real logger and stays green. `instanceof` alone would
 * not catch this - the classes below are asserted to actually hold a real
 * Monolog\Logger instance, not just to resolve to the right class.
 */
final class DependenciesContainerWiringTest extends TestCase
{
    /**
     * Builds the real DI container from Settings.php + Dependencies.php,
     * exactly as public/index.php does for a real request. A real DB
     * connection is booted first: some factories (e.g. Twig::class) read
     * AppSetting rows during construction, and without a global Eloquent
     * connection that fails with an unrelated "connection() on null" error
     * that has nothing to do with the logger wiring under test here.
     */
    private function buildContainer(): Container
    {
        Bootstrap::setupTestDatabase();

        $containerBuilder = new ContainerBuilder();

        $settings = require dirname(__DIR__, 2) . '/src/Settings.php';
        $settings($containerBuilder);

        $dependencies = require dirname(__DIR__, 2) . '/src/Dependencies.php';
        $dependencies($containerBuilder);

        return $containerBuilder->build();
    }

    /**
     * Reflection is the only honest way to test this: the point is not that
     * the object resolves, but that its private $logger property was actually
     * populated with the real logger the container built, not a NullLogger
     * fallback silently swallowed at construction time.
     */
    private function loggerPropertyOf(object $object): LoggerInterface
    {
        $reflection = new ReflectionClass($object);
        $property = $reflection->getProperty('logger');

        /** @var LoggerInterface $logger */
        $logger = $property->getValue($object);

        return $logger;
    }

    /**
     * Generic private-property reader for nested wiring checks (e.g. the
     * attachment service held inside SongLibraryController).
     */
    private function propertyOf(object $object, string $name): mixed
    {
        $reflection = new ReflectionClass($object);
        $property = $reflection->getProperty($name);

        return $property->getValue($object);
    }

    /**
     * The other pre-existing instance of the same PHP-DI trap: Mailer had
     * `?LoggerInterface $logger = null` and Dependencies.php wired it with plain
     * \DI\autowire(), so mail.send.skipped/.success/.failed never reached the
     * log stream from a container-built Mailer.
     */
    public function testMailerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $mailer = $container->get(Mailer::class);

        $this->assertInstanceOf(Mailer::class, $mailer);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($mailer));
    }

    /**
     * Dieselbe Falle am Queue-Worker: Mit \DI\autowire() bliebe der Logger
     * null, und invitation.sent_at.record_failed käme nie im Log an.
     */
    public function testMailDeliveryServiceResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $service = $container->get(MailDeliveryService::class);

        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($service));
    }

    /**
     * Same trap on MailCredentialCryptoService: mail_credential.decrypt.failed
     * never reached the log stream from a container-built instance. A random
     * valid key is provided for the duration of this test only, since the
     * constructor throws without a configured MAIL_CREDENTIAL_KEY and the
     * point here is the logger wiring, not key management.
     */
    public function testMailCredentialCryptoServiceResolvesWithRealLogger(): void
    {
        $originalKey = $_ENV['MAIL_CREDENTIAL_KEY'] ?? null;
        $_ENV['MAIL_CREDENTIAL_KEY'] = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        try {
            $container = $this->buildContainer();

            $service = $container->get(MailCredentialCryptoService::class);

            $this->assertInstanceOf(MailCredentialCryptoService::class, $service);
            $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($service));
        } finally {
            if ($originalKey === null) {
                unset($_ENV['MAIL_CREDENTIAL_KEY']);
            } else {
                $_ENV['MAIL_CREDENTIAL_KEY'] = $originalKey;
            }
        }
    }

    /** Programm-PDFs stehen im Hochformat, der Finanzbericht bleibt im Querformat. */
    public function testProgramPdfsArePortraitAndTheFinanceReportIsLandscape(): void
    {
        $container = $this->buildContainer();

        $program = $this->propertyOf($container->get(ProgramPdfService::class), 'canvas');
        $finance = $this->propertyOf($container->get(FinanceReportPdfService::class), 'canvas');

        $this->assertInstanceOf(PdfCanvas::class, $program);
        $this->assertInstanceOf(PdfCanvas::class, $finance);
        $this->assertGreaterThan($program->contentWidth(), $program->contentBottom());
        $this->assertGreaterThan($finance->contentBottom(), $finance->contentWidth());
    }

    public function testMailBadgeRefreshMiddlewareResolvesFromContainer(): void
    {
        $container = $this->buildContainer();

        $middleware = $container->get(MailBadgeRefreshMiddleware::class);

        $this->assertInstanceOf(MailBadgeRefreshMiddleware::class, $middleware);
    }

    public function testCsrfMiddlewareResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $middleware = $container->get(CsrfMiddleware::class);

        $this->assertInstanceOf(CsrfMiddleware::class, $middleware);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($middleware));
    }

    public function testGrantControllersResolveWithRealLogger(): void
    {
        $container = $this->buildContainer();

        foreach ([GrantController::class, GrantItemController::class, GrantProjectController::class] as $class) {
            $controller = $container->get($class);

            $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller), $class);
        }
    }

    public function testVoiceGroupListControllerResolvesWithRealLogger(): void
    {
        $controller = $this->buildContainer()->get(VoiceGroupListController::class);

        $this->assertInstanceOf(VoiceGroupListController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testSongLibraryControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(SongLibraryController::class);

        // Der Controller protokolliert nicht selbst; der abgewiesene Upload geht
        // über den Anhang-Dienst ins Log.
        $attachments = $this->propertyOf($controller, 'attachments');
        $this->assertInstanceOf(EntityAttachmentService::class, $attachments);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($attachments));
    }

    /**
     * Dieselbe Falle bei den beiden Stammdaten-Controllern: Beide bekamen im
     * Review-Lauf über src/Controllers einen optionalen Logger, damit ein
     * gescheitertes Anlegen, Ändern oder Löschen überhaupt eine Spur
     * hinterlässt. Ohne eigene Factory hier bliebe genau diese Spur aus.
     */
    public function testEventTypeControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(EventTypeController::class);

        $this->assertInstanceOf(EventTypeController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testVoiceGroupControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(VoiceGroupController::class);

        $this->assertInstanceOf(VoiceGroupController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testMailQueueControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(MailQueueController::class);

        $this->assertInstanceOf(MailQueueController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testPasswordResetControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(PasswordResetController::class);

        $this->assertInstanceOf(PasswordResetController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testRoleControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(RoleController::class);

        $this->assertInstanceOf(RoleController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    /**
     * The defect this whole file exists to catch: RememberLoginService had
     * `?LoggerInterface $logger = null` and no Dependencies.php entry, so
     * every production instance silently ran with a NullLogger and the
     * auth.remember_me.used/.rejected events never reached the log stream.
     */
    public function testRememberLoginServiceResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $service = $container->get(RememberLoginService::class);

        $this->assertInstanceOf(RememberLoginService::class, $service);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($service));
    }

    public function testAppSettingControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(AppSettingController::class);

        $this->assertInstanceOf(AppSettingController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testAuthControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(AuthController::class);

        $this->assertInstanceOf(AuthController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testFinanceControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(FinanceController::class);

        $this->assertInstanceOf(FinanceController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    /**
     * BackupService baut den SessionInvalidationService notfalls selbst (Vorgabewert
     * im Konstruktor), damit die bestehenden Aufrufstellen mit neun Argumenten
     * gültig bleiben. Genau das kann eine fehlende Container-Verdrahtung verdecken:
     * Die Sperre liefe dann still mit einem NullLogger statt mit dem echten.
     */
    public function testBackupServiceResolvesWithTheContainerBuiltSessionInvalidation(): void
    {
        $container = $this->buildContainer();

        $service = $container->get(BackupService::class);
        $this->assertInstanceOf(BackupService::class, $service);

        $sessionInvalidation = $this->propertyOf($service, 'sessionInvalidation');
        $this->assertInstanceOf(SessionInvalidationService::class, $sessionInvalidation);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($sessionInvalidation));
    }

    public function testProfileControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(ProfileController::class);

        $this->assertInstanceOf(ProfileController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testSponsorshipControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(SponsorshipController::class);

        $this->assertInstanceOf(SponsorshipController::class, $controller);

        // Eine abgelehnte Datei protokolliert der gemeinsame Anhang-Dienst.
        $this->assertInstanceOf(
            Logger::class,
            $this->loggerPropertyOf($container->get(EntityAttachmentService::class))
        );

        // Seit Punkt 5 aus dem Review-Lauf 25 hat der Controller auch einen
        // eigenen Logger - und damit `?LoggerInterface $logger = null`, also
        // genau die Signatur, an der PHP-DI still vorbeiautowired.
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    /**
     * Die Kontaktpflege hatte bis Lauf 91 gar keinen Logger und deshalb auch
     * keinen Eintrag in Dependencies.php - sie kam allein über Autowiring. Mit
     * den authz.denied-Einträgen (Antwort 1A) braucht sie beides: eine eigene
     * Fabrik, und einen Logger als Pflichtangabe im Konstruktor, damit das
     * Weglassen der Fabrik nicht still in die Autowiring-Lücke fällt.
     */
    public function testSponsoringContactControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(SponsoringContactController::class);

        $this->assertInstanceOf(SponsoringContactController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));

        // Dieselbe Reihenfolge der Namen wie überall sonst, nicht ein zweiter
        // Formatierer in der Standardeinstellung.
        $this->assertSame(
            $container->get(NameFormatterService::class),
            $this->propertyOf($controller, 'nameFormatter')
        );
    }

    /**
     * Dieselbe Falle beim Paket-Controller: Ohne eigene Factory bekäme er im
     * Betrieb einen NullLogger, die frisch ergänzten
     * sponsor_package.*.failed-Einträge landeten nie im Protokoll - und
     * SponsoringErrorFeedbackFeatureTest bliebe mit seinem handgereichten
     * Logger trotzdem grün.
     */
    public function testSponsorPackageControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(SponsorPackageController::class);

        $this->assertInstanceOf(SponsorPackageController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testTaskControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(TaskController::class);

        $this->assertInstanceOf(TaskController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testUserControllerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(UserController::class);

        $this->assertInstanceOf(UserController::class, $controller);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($controller));
    }

    public function testUserPersistenceResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $persistence = $container->get(UserPersistence::class);

        $this->assertInstanceOf(UserPersistence::class, $persistence);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($persistence));
    }

    public function testDatabaseWriteLoggerResolvesWithRealLogger(): void
    {
        $container = $this->buildContainer();

        $writeLogger = $container->get(DatabaseWriteLogger::class);

        $this->assertInstanceOf(DatabaseWriteLogger::class, $writeLogger);
        $this->assertInstanceOf(Logger::class, $this->loggerPropertyOf($writeLogger));
    }

    /**
     * Die zentrale Anhang-Route resolvt ihre beiden Konstruktor-Parameter
     * (AttachmentAccessRegistry, AttachmentResponseFactory) korrekt aus dem
     * Container. Der bisherige Rauchtest der Route (HTTP 302, kein 500) hatte
     * das nicht bewiesen: das 302 stammt aus AuthMiddleware, die vor der
     * eigentlichen Auflösung des Routen-Callables aus dem Container läuft -
     * ein kaputter Eintrag hier hätte dieselbe Antwort ergeben.
     */
    public function testAttachmentControllerResolvesFromContainer(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(AttachmentController::class);

        $this->assertInstanceOf(AttachmentController::class, $controller);
    }

    /**
     * Die Registry braucht ihr drittes Konstruktor-Argument (das
     * Modul-Array aus den Settings) über eine eigene Fabrik statt reinem
     * Autowiring - derselbe Grund wie oben gilt auch hier.
     */
    public function testAttachmentAccessRegistryResolvesFromContainer(): void
    {
        $container = $this->buildContainer();

        $registry = $container->get(AttachmentAccessRegistry::class);

        $this->assertInstanceOf(AttachmentAccessRegistry::class, $registry);

        // instanceof allein trägt hier nicht: ein Tippfehler in der Fabrik
        // (settings['module'] statt settings['modules']) hätte der Registry ein
        // leeres Array gereicht. Sie hätte dann in der laufenden Anwendung
        // stillschweigend JEDEN Finanz-, Aufgaben- und Sponsoring-Anhang
        // gesperrt, und keine Zeile der Suite wäre rot geworden - die übrigen
        // Registry-Tests bauen sie mit einem eigenen Modul-Array.
        $modules = $this->propertyOf($registry, 'modules');
        $this->assertIsArray($modules);
        foreach (['finance', 'sponsoring', 'tasks'] as $module) {
            $this->assertArrayHasKey($module, $modules, $module . ' fehlt im Modul-Array der Registry');
        }
    }

    /**
     * Antwort 3 aus dem Review-Lauf 25: EventController baute sich seine
     * ProjectQuery zweimal pro Anfrage selbst, obwohl der Container dieselbe
     * Klasse längst bereithält.
     *
     * Geprüft wird die Identität, nicht nur der Typ. Ein `new ProjectQuery(...)`
     * im Rumpf hätte denselben Typ - nur eben nicht dieselbe Instanz, die der
     * Container gebaut hat. Genau diesen Rückfall soll der Test bemerken.
     */
    public function testEventControllerReceivesTheContainersProjectQuery(): void
    {
        $container = $this->buildContainer();

        $controller = $container->get(EventController::class);

        $this->assertInstanceOf(EventController::class, $controller);
        $this->assertSame(
            $container->get(ProjectQuery::class),
            $this->propertyOf($controller, 'projectQuery'),
            'EventController muss die ProjectQuery des Containers bekommen, keine eigene.'
        );
    }

    /**
     * UserPersistence schreibt Mitglied und Projektzuordnung in einer Transaktion
     * und braucht dafür dieselbe ProjectPersistence wie der Container. Der
     * Parameter ist optional; ohne ausdrücklichen Eintrag bliebe es bei einer
     * eigenen Instanz, wie bei jedem optionalen Parameter unter PHP-DI.
     */
    public function testUserPersistenceReceivesTheContainersProjectPersistence(): void
    {
        $container = $this->buildContainer();

        $persistence = $container->get(UserPersistence::class);

        $this->assertSame(
            $container->get(ProjectPersistence::class),
            $this->propertyOf($persistence, 'projects')
        );
    }

    /**
     * Die Startseite rendert den Betreff des letzten Newsletters mit dem
     * eingestellten Namensformat - so, wie er in der Mail ankam.
     *
     * Der DashboardController baute sich den Platzhalterdienst früher selbst mit
     * `new NameFormatterService()`, also im Standardformat: Wer "Nachname Vorname"
     * eingestellt hatte, las auf der Startseite einen anderen Betreff als in der
     * Mail. Geprüft wird die Identität bis zum Formatter des Containers, denn nur
     * der kennt die Einstellung `name_display_format`.
     */
    public function testDashboardRendersNewsletterSubjectsWithTheConfiguredNameFormat(): void
    {
        $container = $this->buildContainer();

        $placeholders = $this->propertyOf($container->get(DashboardController::class), 'placeholders');

        $this->assertSame(
            $container->get(NameFormatterService::class),
            $this->propertyOf($placeholders, 'nameFormatter')
        );
    }

    /**
     * Die Meldungen der Sammelaktionen ("... übersprungen") nennen Mitglieder im
     * eingestellten Namensformat. Auch hier stand früher ein eigener
     * `new NameFormatterService()` im Standardformat.
     */
    public function testUserControllerNamesMembersWithTheConfiguredNameFormat(): void
    {
        $container = $this->buildContainer();

        $this->assertSame(
            $container->get(NameFormatterService::class),
            $this->propertyOf($container->get(UserController::class), 'nameFormatter')
        );
    }

    /**
     * Die zwölf Controller, die Tests über BuildsControllers bauen.
     *
     * Die Tests bauen sie nicht über den Container, deshalb merkt keiner von ihnen,
     * wenn ein Handeintrag in Dependencies.php hinter einem geänderten Konstruktor
     * zurückbleibt. Dieser Test holt jeden aus dem echten Container.
     *
     * @return array<string, array{class-string}>
     */
    public static function layeredControllers(): array
    {
        $classes = [
            EventController::class,
            UserController::class,
            SponsorController::class,
            TaskController::class,
            FinanceController::class,
            RegistrationController::class,
            AttendanceController::class,
            EvaluationController::class,
            ProfileController::class,
            PasswordResetController::class,
            DashboardController::class,
            VoiceGroupController::class,
        ];

        return array_combine(
            array_map(static fn (string $class): string => substr($class, (int) strrpos($class, '\\') + 1), $classes),
            array_map(static fn (string $class): array => [$class], $classes)
        );
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('layeredControllers')]
    public function testEveryLayeredControllerResolvesFromTheContainer(string $class): void
    {
        $this->assertInstanceOf($class, $this->buildContainer()->get($class));
    }

    /**
     * Dieselbe PHP-DI-Falle wie beim Mailer: Ein optionaler Konstruktor-
     * parameter wird von \DI\autowire() übersprungen. Die Dienste bauten sich
     * dann ihren Speicher selbst aus FILES_STORAGE_PATH statt den gebundenen
     * zu nehmen - liefe die Auflösung in Settings je auseinander, schrieben
     * Uploads woanders hin, als Backup und Umzug lesen.
     */
    public function testAttachmentServicesUseTheBoundAttachmentStore(): void
    {
        $container = $this->buildContainer();
        $store = $container->get(\App\Services\AttachmentStore::class);

        foreach (
            [
                \App\Services\EntityAttachmentService::class,
                \App\Services\AttachmentResponseFactory::class,
                \App\Services\NewsletterAttachmentService::class,
            ] as $class
        ) {
            $this->assertSame($store, $this->propertyOf($container->get($class), 'store'), $class);
        }

        // Ohne Vormerkliste löschte der Speicher Dateien auch mitten in einem
        // Backup, dessen Dump die Zeile noch enthält.
        $deferred = $this->propertyOf($store, 'deferred');
        $this->assertInstanceOf(\App\Services\Files\DeferredFileDeletes::class, $deferred);
        $this->assertSame($container->get('settings')['backup']['dir'], $this->propertyOf($deferred, 'backupDir'));
        // Mit dem NullLogger der Vorgabe bliebe die unlesbare Sperrdatei
        // stumm - und das ist die eine Lage, in der die Liste von sich aus
        // melden muss, dass etwas mit dem Backup-Verzeichnis nicht stimmt.
        $this->assertSame(
            $container->get(\Psr\Log\LoggerInterface::class),
            $this->propertyOf($deferred, 'logger'),
            'DeferredFileDeletes'
        );

        $cleanupAttachments = $this->propertyOf($container->get(\App\Services\EntityCleanupService::class), 'attachments');
        $this->assertSame($store, $this->propertyOf($cleanupAttachments, 'store'), 'EntityCleanupService');
    }

    /**
     * Dieselbe Falle ein drittes Mal: Das Kontingent ist ein optionaler
     * Parameter, und ohne ihn prüft der Anhang-Upload gar nichts. Anhänge
     * zählen seit Review-Lauf 92 gegen das Gesamtkontingent - gebremst werden
     * sie erst seit Antwort 1A aus Lauf 99, und zwar nur, wenn sie den Dienst
     * aus dem Container bekommen.
     */
    public function testTheAttachmentServiceUsesTheBoundQuota(): void
    {
        $container = $this->buildContainer();

        $quota = $this->propertyOf($container->get(EntityAttachmentService::class), 'quota');

        $this->assertSame($container->get(\App\Services\Files\FileQuotaService::class), $quota);
        // Ohne echten Logger bliebe das vollgelaufene Volume stumm.
        $this->assertSame(
            $container->get(\Psr\Log\LoggerInterface::class),
            $this->propertyOf($quota, 'logger'),
            'FileQuotaService'
        );
    }

    /**
     * Auch die Controller, die Anhänge anlegen oder löschen, müssen den Dienst
     * aus dem Container bekommen - ein optionaler Parameter, den die Factory
     * nicht übergibt, baut sonst einen eigenen Speicher aus der Umgebung.
     * Kassenbelege sind die heikelste Anhangsart.
     */
    /**
     * Ohne Transaktionsmanager kennt die Verbindung kein afterCommit - der
     * Anhang-Dienst löschte Dateien dann sofort, auch wenn ihre Zeilen per
     * Rollback zurückkommen.
     */
    public function testCapsuleConnectionHasATransactionManager(): void
    {
        $capsule = $this->buildContainer()->get(\Illuminate\Database\Capsule\Manager::class);

        try {
            $manager = $this->propertyOf($capsule->getConnection(), 'transactionsManager');
            $this->assertInstanceOf(\Illuminate\Database\DatabaseTransactionsManager::class, $manager);
        } finally {
            // Der Container setzt seine Verbindung global; die übrigen Tests
            // arbeiten mit der aus Tests\Unit\Bootstrap.
            \Tests\Unit\Bootstrap::setupTestDatabase();
        }
    }

    public function testControllersHoldingAttachmentsUseTheBoundAttachmentStore(): void
    {
        $_SESSION = [];
        $container = $this->buildContainer();
        $store = $container->get(\App\Services\AttachmentStore::class);

        $holders = [
            \App\Controllers\FinanceController::class => ['attachments'],
            \App\Controllers\TaskController::class => ['attachments', 'cleanup.attachments'],
            \App\Controllers\SongLibraryController::class => ['attachments', 'cleanup.attachments'],
            \App\Controllers\SponsorController::class => ['attachments'],
            \App\Controllers\SponsorshipController::class => ['attachments'],
            \App\Controllers\NewsletterController::class => ['entityAttachments', 'cleanup.attachments'],
            \App\Controllers\EventController::class => ['cleanup.attachments'],
        ];

        foreach ($holders as $class => $paths) {
            $controller = $container->get($class);
            foreach ($paths as $path) {
                $object = $controller;
                foreach (explode('.', $path) as $property) {
                    $object = $this->propertyOf($object, $property);
                }
                $this->assertSame($store, $this->propertyOf($object, 'store'), $class . ' -> ' . $path);
            }
        }
    }
}
