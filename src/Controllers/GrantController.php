<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Attachment;
use App\Models\Finance;
use App\Policies\GrantPolicy;
use App\Queries\GrantQuery;
use App\Services\AttachmentDelivery;
use App\Services\Files\FileResponseFactory;
use App\Services\Grants\GrantInvoiceArchiveService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\GrantOverview;
use App\Services\Grants\GrantOverviewService;
use App\Services\Grants\Portal\GrantPortalPackageService;
use App\Util\AttachmentPreview;
use Carbon\CarbonImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;

/**
 * Förderübersicht: laufende Kosten und Projekte, dazu die Rechnungen einzeln, als ZIP und als
 * Paket fürs Förderportal.
 */
class GrantController
{
    public function __construct(
        private readonly Twig $view,
        private readonly GrantOverviewService $overviewService,
        private readonly GrantQuery $query,
        private readonly GrantPolicy $policy,
        private readonly AttachmentDelivery $delivery,
        private readonly GrantInvoiceArchiveService $archiveService,
        private readonly FileResponseFactory $files,
        private readonly GrantItemResolver $resolver,
        private readonly GrantPortalPackageService $portalPackage,
        private readonly LoggerInterface $logger
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        ['from' => $from, 'to' => $to, 'error' => $error, 'shares' => $shares] = self::view($request->getQueryParams());
        $overview = $this->overviewService->runningCosts($from, $to, $shares);
        $uri = $request->getUri();

        return $this->view->render($response, 'grants/index.twig', [
            'overview' => $overview,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'error' => $error,
            'archive_query' => self::archiveQuery($from, $to, $overview),
            'portal_plan' => $this->portalPackage->plan($overview->rows),
            'can_assign_item' => $this->policy->canAssignItem(),
            'active_items' => $this->query->items(true),
            'projects' => $this->query->projects(),
            'return_to' => $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : ''),
        ]);
    }

    /**
     * Alle Rechnungen der Ansicht (gleiche Parameter wie die Seite) als ZIP. Die Temp-Datei
     * ist beim Ausliefern geöffnet und darf deshalb sofort aus dem Verzeichnis verschwinden.
     */
    public function archive(Request $request, Response $response): Response
    {
        ['from' => $from, 'to' => $to, 'shares' => $shares] = self::view($request->getQueryParams());
        $overview = $this->overviewService->runningCosts($from, $to, $shares);

        $path = $this->archiveService->build($overview->rows, true);
        $name = 'Foerderuebersicht_' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.zip'; // naming:ascii
        try {
            return $this->files->localFile($response, $path, $name, 'application/zip');
        } finally {
            @unlink($path);
        }
    }

    /**
     * Paket fürs Förderportal mit denselben Parametern wie die Seite: Aufstellung und Belege als
     * PDF unter 10 MB, Office-Belege als eigene Dateien.
     */
    public function portalPackage(Request $request, Response $response): Response
    {
        ['from' => $from, 'to' => $to, 'shares' => $shares] = self::view($request->getQueryParams());
        $overview = $this->overviewService->runningCosts($from, $to, $shares);
        $period = $from->format('d.m.Y') . '–' . $to->format('d.m.Y');

        $path = $this->portalPackage->build($overview->rows, true, 'Förderübersicht laufende Kosten ' . $period);
        try {
            return $this->files->localFile($response, $path, 'Förderportal ' . $period . '.zip', 'application/zip');
        } finally {
            @unlink($path);
        }
    }

    /**
     * Rechnung öffnen: im Browser, wenn der Typ das zulässt, sonst als Download.
     *
     * @param array<string, string> $args
     */
    public function invoice(Request $request, Response $response, array $args): Response
    {
        $metadata = $this->servableInvoice((int) ($args['attachment_id'] ?? 0));
        if ($metadata === null) {
            return $this->invoiceNotFound($response, (int) ($args['attachment_id'] ?? 0));
        }

        return AttachmentPreview::isInlineServable((string) $metadata->mime_type)
            ? $this->delivery->preview($request, $response, $metadata)
            : $this->delivery->download($response, $metadata);
    }

    /** @param array<string, string> $args */
    public function invoiceDownload(Request $request, Response $response, array $args): Response
    {
        $metadata = $this->servableInvoice((int) ($args['attachment_id'] ?? 0));
        if ($metadata === null) {
            return $this->invoiceNotFound($response, (int) ($args['attachment_id'] ?? 0));
        }

        return $this->delivery->download($response, $metadata);
    }

    /**
     * Der Anhang, wenn seine Buchung in einer Postenzeile einer Förderansicht stehen kann:
     * Ausgabe ohne Stornopaar (GrantQuery) mit wirksamem Posten (eigener oder eindeutig über
     * die Gruppe). Buchungen nur aus der Hinweisliste (ohne Posten, nicht eindeutig) bleiben
     * dem Finanzrecht vorbehalten - auch die einer Projektgruppe.
     */
    private function servableInvoice(int $attachmentId): ?Attachment
    {
        $metadata = $this->query->invoiceAttachment($attachmentId);
        $finance = $metadata === null ? null : Finance::find((int) $metadata->entity_id);
        if ($finance === null) {
            return null;
        }
        $resolved = $this->resolver->resolve($finance);

        return $resolved->item !== null ? $metadata : null;
    }

    /**
     * Einnahme, stornierte Buchung, fremder Anhang oder gar keiner: dieselbe 404 wie am
     * allgemeinen Anhang-Weg, mit eigenem Event.
     */
    private function invoiceNotFound(Response $response, int $attachmentId): Response
    {
        $this->logger->info('Grant invoice access denied.', [
            'event' => 'grant.invoice.access.denied',
            'attachment_id' => $attachmentId,
        ]);

        return $this->delivery->notFound($response);
    }

    /**
     * Zeitraum und Anteile der Ansicht aus der Adresse. Vorgabe: 1.1.-30.6. des laufenden
     * Jahres; ungültige Daten oder `from > to` ergeben die Vorgabe und eine Meldung.
     *
     * @param array<string, mixed> $params
     * @return array{from: CarbonImmutable, to: CarbonImmutable, error: ?string, shares: array<int, int>}
     */
    private static function view(array $params): array
    {
        $today = CarbonImmutable::now();
        $defaultFrom = $today->setDate((int) $today->format('Y'), 1, 1)->startOfDay();
        $defaultTo = $today->setDate((int) $today->format('Y'), 6, 30)->startOfDay();

        $from = self::parseDate($params['from'] ?? null);
        $to = self::parseDate($params['to'] ?? null);
        $error = null;
        $hasPeriod = isset($params['from']) || isset($params['to']);
        if ($hasPeriod && ($from === null || $to === null || $from > $to)) {
            $error = $from !== null && $to !== null
                ? 'Das Startdatum liegt nach dem Enddatum. Es gilt wieder der Standardzeitraum.'
                : 'Ungültiges Datum. Es gilt wieder der Standardzeitraum.';
            $from = null;
            $to = null;
        }

        $shares = [];
        $rawShares = $params['share'] ?? [];
        foreach (is_array($rawShares) ? $rawShares : [] as $itemId => $percent) {
            $shares[(int) $itemId] = is_numeric($percent) ? (int) $percent : 100;
        }

        return ['from' => $from ?? $defaultFrom, 'to' => $to ?? $defaultTo, 'error' => $error, 'shares' => $shares];
    }

    /** Adressteil für den ZIP-Knopf: derselbe Zeitraum und die wirksamen Anteile der Ansicht. */
    private static function archiveQuery(CarbonImmutable $from, CarbonImmutable $to, GrantOverview $overview): string
    {
        $shares = [];
        foreach ($overview->rows as $row) {
            $shares[(int) $row->item->id] = $row->sharePercent;
        }

        return http_build_query(
            ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'share' => $shares],
            '',
            '&',
            PHP_QUERY_RFC3986
        );
    }

    /** Strenges Datum `YYYY-MM-DD`; alles andere (auch 2026-02-31) ergibt null. */
    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
