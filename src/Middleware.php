<?php

declare(strict_types=1);

use App\Handlers\LoggingErrorHandler;
use App\Logging\ExceptionLogContext;
use App\Middleware\CsrfMiddleware;
use App\Middleware\HtmlFormCsrfInjectorMiddleware;
use App\Middleware\MailBadgeRefreshMiddleware;
use App\Middleware\MailQueueProcessingMiddleware;
use App\Middleware\NotificationReminderMiddleware;
use App\Middleware\PageViewMiddleware;
use App\Middleware\RegistrationReminderMiddleware;
use App\Middleware\RequestContextMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use App\Middleware\UploadFileCountMiddleware;
use App\Util\AppEnvironment;
use App\Util\RequestFormat;
use App\Util\UnstorableInput;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

return function (App $app): void {
    $displayErrorDetails = AppEnvironment::isDebugEnabled();
    $logger = null;
    $container = $app->getContainer();
    if ($container instanceof ContainerInterface) {
        try {
            $resolvedLogger = $container->get(LoggerInterface::class);
            if ($resolvedLogger instanceof LoggerInterface) {
                $logger = $resolvedLogger;
            }
        } catch (\Throwable) {
            $logger = null;
        }
    }

    // Zuletzt hinzugefügt heißt zuerst ausgeführt: Der Request-Kontext steht
    // damit allen nachfolgenden Middlewares und Controllern zur Verfügung.
    //
    // Ganz innen und direkt hinter dem Routing: Nur dort kennt die Anfrage ihr
    // Routen-Muster (`/events/{id}`), und nur was bis zum Controller kommt, ist ein
    // Seitenaufruf. Ohne eigenes addRoutingMiddleware() routet Slim erst im
    // RouteRunner, und keine Middleware sähe die Route.
    $app->add(PageViewMiddleware::class);
    $app->addRoutingMiddleware();
    $app->add(HtmlFormCsrfInjectorMiddleware::class);
    $app->add(CsrfMiddleware::class);
    $app->add(MailQueueProcessingMiddleware::class);

    $settings = $container instanceof ContainerInterface ? $container->get('settings') : [];
    if ($settings['modules']['registration'] ?? false) {
        $app->add(RegistrationReminderMiddleware::class);
    }

    // Bewusst außerhalb des Registrierungs-Moduls: Die Benachrichtigungs-Erinnerungen
    // betreffen fällige Aufgaben und Sponsoring-Wiedervorlagen, nicht die Anmeldung zu
    // Terminen. Am Modul "registration" hängend blieben sie in der Voreinstellung
    // (FEATURE_REGISTRATION=false) unregistriert und die Mails kamen ohne eigenen
    // Cron-Lauf nie an. Welche Anlässe tatsächlich versendet werden, entscheidet
    // weiterhin NotificationService::isAvailable() je Anlass anhand seines Moduls.
    $app->add(NotificationReminderMiddleware::class);

    $app->add(MailBadgeRefreshMiddleware::class);

    // Außerhalb der CSRF-Prüfung und aller Controller: Hat PHP Dateien verworfen,
    // kommt die Anfrage gar nicht erst bis zu einer Stelle, die etwas speichert.
    //
    // Vor dem Fehler-Handler und nicht wie zuvor dahinter: Dahinter lag sie außen,
    // und eine Ausnahme von hier verließ `$app->handle()` ungefangen - ohne
    // Fehlerseite und ohne Protokollzeile, genau der Zustand, aus dem die inneren
    // Middlewares schon geholt wurden. Dass sie außerhalb der CSRF-Prüfung und aller
    // Controller hängt, bleibt unberührt: Die stehen alle weiter innen
    // (Review-Lauf 96).
    $app->add(UploadFileCountMiddleware::class);

    // Der Fehler-Handler kommt nach den inneren Middlewares und vor den beiden
    // äußeren: Er fängt damit alles von der Upload-Zählung einwärts, und die
    // Fehlerseite bekommt von der SecurityHeadersMiddleware weiterhin ihre
    // Kopfzeilen. Stand er - wie zuvor - vor allen `add`-Aufrufen, lag er ganz
    // innen: Eine Ausnahme aus CsrfMiddleware, HtmlFormCsrfInjectorMiddleware
    // oder einer der nebenbei laufenden Middlewares verließ `$app->handle()`
    // ungefangen - ohne Fehlerseite und ohne Protokollzeile.
    //
    // Außen bleiben nur die beiden, die auch die Fehlerseite noch anfassen müssen:
    // Kopfzeilen und Request-Kontext. MiddlewareErrorHandlingFeatureTest wacht
    // darüber, dass keine dritte dazukommt.
    $errorMiddleware = $app->addErrorMiddleware($displayErrorDetails, true, true, $logger);
    if ($logger !== null) {
        $errorMiddleware->setDefaultErrorHandler(
            new LoggingErrorHandler($app->getCallableResolver(), $app->getResponseFactory(), $logger)
        );
    }
    $defaultErrorHandler = $errorMiddleware->getDefaultErrorHandler();

    // ModelNotFoundException zählt hier wie eine unbekannte Route.
    //
    // findOrFail() wirft sie, wenn ein Datensatz nicht (mehr) existiert - ein
    // veraltetes Lesezeichen auf /tasks/26 oder ein Link auf einen inzwischen
    // gelöschten Eintrag reicht. Ohne eigene Behandlung landete das als
    // "Slim Application Error" mit vollem Stapelverlauf im Fehlerprotokoll und die
    // aufrufende Person sah eine 500-Seite, obwohl schlicht nichts zu finden war.
    $errorMiddleware->setErrorHandler(
        [HttpNotFoundException::class, ModelNotFoundException::class],
        function (
            Request $request,
            \Throwable $exception,
            bool $displayErrorDetails,
            bool $logErrors,
            bool $logErrorDetails
        ) use (
            $app,
            $container,
            $defaultErrorHandler
        ): Response {
            if (!$displayErrorDetails && $container instanceof ContainerInterface) {
                try {
                    $view = $container->get(Twig::class);
                    if ($view instanceof Twig) {
                        $response = $app->getResponseFactory()->createResponse(404);

                        return $view->render(
                            $response,
                            'errors/404.twig',
                            ['requested_path' => $request->getUri()->getPath()]
                        );
                    }
                } catch (\Throwable) {
                    // Fall through to Slim default error handler when Twig rendering fails.
                }
            }

            return $defaultErrorHandler($request, $exception, $displayErrorDetails, false, false);
        }
    );

    // Ein Wert, den die Spalte nicht fasst, ist eine Eingabe und kein Absturz: 422 mit
    // verständlicher Meldung statt 500. Nur bei POST - eine lesende Anfrage speichert
    // nichts von der Person, dort bliebe es ein Fehler des Betriebs.
    $errorMiddleware->setErrorHandler(
        QueryException::class,
        function (
            Request $request,
            QueryException $exception,
            bool $displayErrorDetails,
            bool $logErrors,
            bool $logErrorDetails
        ) use (
            $app,
            $container,
            $logger,
            $defaultErrorHandler
        ): Response {
            if ($request->getMethod() !== 'POST' || !UnstorableInput::matches($exception)) {
                return $defaultErrorHandler($request, $exception, $displayErrorDetails, $logErrors, $logErrorDetails);
            }

            $logger?->warning('Request rejected because a value does not fit its column.', [
                'event' => 'http.unstorable_input',
                'status' => 422,
            ] + ExceptionLogContext::build($exception));
            $response = $app->getResponseFactory()->createResponse(422);

            if (!RequestFormat::expectsJson($request) && $container instanceof ContainerInterface) {
                try {
                    return $container->get(Twig::class)->render(
                        $response,
                        'errors/422.twig',
                        ['error' => UnstorableInput::MESSAGE]
                    );
                } catch (\Throwable) {
                    // Ohne Vorlage bleibt die Meldung als JSON.
                }
            }

            $response->getBody()->write((string) json_encode([
                'success' => false,
                'error' => UnstorableInput::MESSAGE,
                'message' => UnstorableInput::MESSAGE,
            ]));

            return $response->withHeader('Content-Type', 'application/json');
        }
    );

    $app->add(SecurityHeadersMiddleware::class);
    $app->add(RequestContextMiddleware::class);
};
