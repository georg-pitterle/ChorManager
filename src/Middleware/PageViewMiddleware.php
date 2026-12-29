<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Logging\PageViewPseudonym;
use App\Util\RequestFormat;
use Carbon\Carbon;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Routing\RouteContext;

/**
 * Schreibt je erfolgreich ausgelieferter HTML-Seite eine Zeile `page_view` für die
 * Nutzungsstatistik in Grafana.
 *
 * Diese Zeilen bleiben 25 Monate in Loki, alle anderen 14 Tage. Deshalb steht darin
 * nur das Routen-Muster (`/events/{id}`) statt des Pfads und statt der Benutzer-ID
 * die monatlich wechselnde Kennung aus PageViewPseudonym. Der Logger dafür hat
 * bewusst keinen RequestContextProcessor - der hängte IP, Pfad und Benutzer-ID an.
 *
 * Gezählt wird nur, was eine Person als Seite sieht: GET, Status 2xx, HTML. Absenden,
 * Weiterleitungen, JSON-Abrufe, Downloads und Fehlerseiten zählen nicht, ebenso wenig
 * Skripte, Monitore und Bots.
 */
final class PageViewMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly PageViewPseudonym $pseudonym
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if (!$this->isPageView($request, $response)) {
            return $response;
        }

        $route = RouteContext::fromRequest($request)->getRoute();
        if ($route === null) {
            return $response;
        }

        $context = ['event' => 'page_view', 'route' => $route->getPattern()];

        // Ab Annahme durch PHP-FPM, nicht ab hier: Diese Middleware hängt ganz innen,
        // Sitzungsstart und CSRF-Prüfung davor zählten sonst nicht.
        $startedAt = $request->getServerParams()['REQUEST_TIME_FLOAT'] ?? null;
        if (is_float($startedAt) || is_int($startedAt)) {
            $context['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
        }

        // Erst nach dem Controller gelesen: Die Anmeldeseite setzt die ID erst dort.
        $userId = $_SESSION['user_id'] ?? null;
        if (is_numeric($userId)) {
            $visitor = $this->pseudonym->forUser((int) $userId, Carbon::now());
            if ($visitor !== null) {
                $context['visitor'] = $visitor;
            }
        }

        $this->logger->info('Seitenaufruf', $context);

        return $response;
    }

    private function isPageView(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();

        return $request->getMethod() === 'GET'
            && $status >= 200 && $status < 300
            && str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/html')
            && $this->isNavigation($request)
            && $this->isBrowser($request);
    }

    /**
     * Messschleifen per curl und Uptime Kuma riefen die Anmeldeseite alle 15 Sekunden
     * auf und stellten jede echte Seite in den Schatten. Gezählt wird deshalb nur, was
     * sich als Browser ausgibt. Der User-Agent wird nur geprüft, nie protokolliert.
     *
     * "bot" zählt nur mit Trenner danach (`Googlebot/2.1`, `UptimeRobot/2.0;`), weil
     * Handymarken wie CUBOT sonst als Bot gälten. `HeadlessChrome` erfasst Monitore mit
     * Browser-Engine.
     */
    private function isBrowser(ServerRequestInterface $request): bool
    {
        $userAgent = trim($request->getHeaderLine('User-Agent'));
        if ($userAgent === '') {
            return false;
        }

        return preg_match(
            '~curl/|wget/|uptime-kuma|headlesschrome|python-|go-http-client|okhttp|libwww|bot[/;)]|crawl|spider~i',
            $userAgent
        ) !== 1;
    }

    /**
     * Mehrere Seiten laden HTML-Fragmente per `fetch` nach (Newsletter, Benutzerliste)
     * oder zeigen Vorschauen im iframe. Browser kennzeichnen eine echte Navigation mit
     * `Sec-Fetch-Dest: document`; fehlt der Kopf (ältere Browser), bleibt die Kennung,
     * die die eigenen Skripte mitschicken und RequestFormat auswertet.
     *
     * Steuert der Service Worker die Seite (public/sw.js), reicht er die Navigation per
     * `fetch` weiter, und der Browser meldet `empty`. Der `Accept`-Kopf der Navigation
     * bleibt dabei erhalten; ein Skript-Abruf nennt dort kein `text/html`.
     */
    private function isNavigation(ServerRequestInterface $request): bool
    {
        $destination = strtolower(trim($request->getHeaderLine('Sec-Fetch-Dest')));
        $passedOnByServiceWorker = $destination === 'empty' && RequestFormat::asksForHtml($request);
        if ($destination !== '' && $destination !== 'document' && !$passedOnByServiceWorker) {
            return false;
        }

        return !RequestFormat::expectsJson($request);
    }
}
