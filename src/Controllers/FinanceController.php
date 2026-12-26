<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\FlashMessages;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use App\Models\Finance;
use App\Models\FinanceAccount;
use App\Models\FinanceGroup;
use App\Models\FinanceRevision;
use App\Models\Attachment;
use App\Models\Setting;
use App\Policies\GrantPolicy;
use App\Queries\GrantQuery;
use App\Services\BankStatementImportService;
use App\Services\EntityAttachmentService;
use App\Services\FinanceAccountService;
use App\Services\FinanceBookingService;
use App\Services\FinanceCsvExportService;
use App\Services\FinanceGroupConflictException;
use App\Services\FinancePeriodLockedException;
use App\Services\FinanceJournalService;
use App\Services\BudgetService;
use App\Services\FinanceReportPdfService;
use App\Services\ModalFormService;
use App\Services\Grants\GrantItemResolver;
use App\Services\Grants\ResolvedGrantItem;
use App\Services\Grants\UnavailableGrantItemException;
use Carbon\Carbon;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use App\Util\AmountNormalizer;
use App\Util\UploadValidator;
use App\Util\DownloadFileName;
use App\Util\InputValidator;
use App\Util\SafeRedirect;

class FinanceController
{
    use FlashMessages;

    /** Belege, die an der Buchung hängen. */
    /** Derselbe Wert wie am Modell - festgelegt wird er nur dort. */
    public const ENTITY_TYPE = Finance::ENTITY_TYPE;

    /** Seconds a parsed statement stays available for confirmation. */
    private const IMPORT_TTL = 3600;
    private const IMPORT_SESSION_KEY = 'finance_import';

    /** Sitzungsbereich des Buchungsdialogs (ModalFormService). */
    private const BOOKING_FORM_SCOPE = 'finance_booking';

    /** Felder, die ein abgewiesener Buchungsdialog zurückbekommt. */
    private const BOOKING_FORM_FIELDS = [
        'id', 'invoice_date', 'payment_date', 'payment_open', 'description',
        'type', 'finance_account_id', 'amount', 'grant_item_id',
    ];

    /**
     * Felder, die nach "Speichern und nächste" für den nächsten Beleg stehen
     * bleiben. Beschreibung und Betrag gehören zum gerade gespeicherten Beleg.
     */
    private const BOOKING_STICKY_FIELDS = [
        'invoice_date', 'payment_date', 'payment_open', 'type', 'finance_account_id',
    ];

    private Twig $view;
    private BudgetService $budgetService;
    private LoggerInterface $logger;
    private FinanceReportPdfService $pdfService;
    private BankStatementImportService $importService;
    private FinanceAccountService $accountService;
    private FinanceJournalService $journal;
    private FinanceCsvExportService $csvExportService;
    private FinanceBookingService $bookings;
    private EntityAttachmentService $attachments;
    private GrantItemResolver $grantItems;
    private GrantQuery $grantQuery;
    private GrantPolicy $grantPolicy;

    /**
     * `$attachments` steht am Ende und optional, weil mehrere Tests diesen
     * Controller mit festen Positionsargumenten bauen. Ausfallen kann er nicht:
     * Der Dienst braucht nur einen Logger, und den hat der Konstruktor schon.
     * Dasselbe gilt für die Teile der Förderungen; `$grantsEnabled` ist das
     * Modul `grants` - ohne es gibt es weder Spalte noch Feld.
     */
    public function __construct(
        Twig $view,
        BudgetService $budgetService,
        LoggerInterface $logger,
        FinanceReportPdfService $pdfService,
        BankStatementImportService $importService,
        FinanceAccountService $accountService,
        FinanceJournalService $journal,
        FinanceCsvExportService $csvExportService,
        FinanceBookingService $bookings,
        ?EntityAttachmentService $attachments = null,
        ?GrantItemResolver $grantItems = null,
        ?GrantQuery $grantQuery = null,
        ?GrantPolicy $grantPolicy = null,
        private readonly bool $grantsEnabled = false
    ) {
        $this->view = $view;
        $this->budgetService = $budgetService;
        $this->logger = $logger;
        $this->pdfService = $pdfService;
        $this->importService = $importService;
        $this->accountService = $accountService;
        $this->journal = $journal;
        $this->csvExportService = $csvExportService;
        $this->bookings = $bookings;
        $this->attachments = $attachments ?? new EntityAttachmentService($logger);
        $this->grantItems = $grantItems ?? new GrantItemResolver();
        $this->grantQuery = $grantQuery ?? new GrantQuery();
        $this->grantPolicy = $grantPolicy ?? new GrantPolicy($_SESSION ?? []);
    }

    private function getFiscalConfig(): array
    {
        return $this->budgetService->getFiscalConfig();
    }

    private function datesForYear(int $startYear, int $day, int $month): array
    {
        return $this->budgetService->datesForYear($startYear, $day, $month);
    }

    private function defaultStartYear(int $day, int $month): int
    {
        $now = Carbon::now();
        return self::computeDefaultStartYear((int) $now->year, (int) $now->month, (int) $now->day, $day, $month);
    }

    public static function computeDefaultStartYear(
        int $currentYear,
        int $currentMonth,
        int $currentDay,
        int $fiscalDay,
        int $fiscalMonth
    ): int {
        return ($currentMonth > $fiscalMonth || ($currentMonth === $fiscalMonth && $currentDay >= $fiscalDay))
            ? $currentYear
            : $currentYear - 1;
    }

    /**
     * Kalendarisch gültiges Datum im Speicherformat? `createFromFormat` allein
     * genügt nicht: Es rollt den 30. Februar stillschweigend auf den 2. März
     * weiter, deshalb muss der Rückweg denselben Text ergeben.
     */
    private static function isValidDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    public static function normalizeAmountInput(string $amount): string
    {
        return AmountNormalizer::normalize($amount);
    }

    private function buildAvailableYears(int $day, int $month): array
    {
        $allDates = Finance::selectRaw('MIN(payment_date) as min_d, MAX(payment_date) as max_d')->toBase()->first();
        $years = [];
        $def = $this->defaultStartYear($day, $month);
        [$sDef, $eDef] = $this->datesForYear($def, $day, $month);
        $years[$def] = $sDef->format('d.m.Y') . ' – ' . $eDef->format('d.m.Y');

        if ($allDates && $allDates->min_d) {
            $minYear = (int) Carbon::parse($allDates->min_d)->format('Y');
            $maxYear = (int) Carbon::parse($allDates->max_d)->format('Y') + 1;
            for ($y = $minYear - 2; $y <= $maxYear + 2; $y++) {
                if (isset($years[$y])) {
                    continue;
                }
                [$s, $e] = $this->datesForYear($y, $day, $month);
                $count = Finance::whereBetween('payment_date', [$s->format('Y-m-d'), $e->format('Y-m-d')])->count();
                if ($count > 0) {
                    $years[$y] = $s->format('d.m.Y') . ' – ' . $e->format('d.m.Y');
                }
            }
        }
        ksort($years);
        return $years;
    }

    public function index(Request $request, Response $response): Response
    {
        [$day, $month, $startStr] = $this->getFiscalConfig();
        $availableYears = $this->buildAvailableYears($day, $month);
        $defaultYear = $this->defaultStartYear($day, $month);
        $query = $request->getQueryParams();

        // Direktlink auf eine Buchung (etwa aus der Förderübersicht): Das Geschäftsjahr
        // folgt ihrem Zahldatum, wie die Liste selbst; die Seite öffnet dann die Buchung.
        $openBooking = isset($query['booking']) ? Finance::find((int) $query['booking']) : null;
        if ($openBooking !== null && !isset($query['year']) && $openBooking->payment_date !== null) {
            $paid = Carbon::parse($openBooking->payment_date);
            $defaultYear = self::computeDefaultStartYear($paid->year, $paid->month, $paid->day, $day, $month);
        }
        $selectedYear = InputValidator::year($query['year'] ?? null, $defaultYear);

        [$startDate, $endDate] = $this->datesForYear($selectedYear, $day, $month);

        // Zufluss-Abfluss-Prinzip: maßgeblich ist der Tag der Zahlung. Buchungen
        // ohne Zahldatum sind noch kein Kassavorgang und gehören daher in kein
        // Geschäftsjahr - sie erscheinen jahresunabhängig als offene Posten.
        // Nach Zahldatum, nicht nach Laufnummer: Die Laufnummer läuft global in der
        // Reihenfolge der Erfassung, deshalb rutschte eine nacherfasste alte Buchung
        // an den Anfang der Liste. Innerhalb eines Tages entscheidet weiterhin die
        // Laufnummer, damit die Reihenfolge eindeutig bleibt.
        // Anhänge ohne file_content: Die Liste zeigt Name, Typ und Größe, nie den
        // Inhalt. Mit dem BLOB zog ein Geschäftsjahr voller Rechnungs-PDFs
        // zweistellige Megabytes durch den Speicher, nur um Dateinamen zu rendern.
        $attachmentMetadata = static fn($query) => $query->select(EntityAttachmentService::METADATA_COLUMNS);

        $finances = Finance::with([
            'attachments' => $attachmentMetadata,
            'financeAccount',
            'reversedBy',
            'groups',
        ])
            ->whereBetween('payment_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->orderBy('payment_date', 'desc')
            ->orderBy('running_number', 'desc')
            ->get();

        $openItems = Finance::with(['attachments' => $attachmentMetadata, 'financeAccount', 'groups', 'reversedBy'])
            ->whereNull('payment_date')
            ->orderBy('invoice_date', 'asc')
            ->get();

        $groups = FinanceGroup::orderBy('name')->pluck('name');

        ['success' => $success, 'error' => $error] = $this->takeFlash();

        // Abgewiesene Eingaben oder die Vorgaben für den nächsten Beleg: Der Dialog
        // öffnet damit beim Laden wieder, statt die Kassierin von vorn tippen zu lassen.
        $bookingForm = new ModalFormService(self::BOOKING_FORM_SCOPE);
        $bookingFormState = $bookingForm->getState();
        $bookingForm->clear();
        $bookingFormId = (int) ($bookingFormState['form']['id'] ?? 0);
        $closedUntil = $this->journal->closedUntil();

        return $this->view->render($response, 'finances/index.twig', $this->grantViewData($finances, $openItems) + [
            'finances' => $finances,
            'open_items' => $openItems,
            'accounts' => $this->accountService->activeAccounts(),
            'account_statement' => $this->accountService->statement($startDate, $endDate),
            'groups' => $groups,
            'success' => $success,
            'error' => $error,
            'booking_form' => $bookingFormState,
            // Die bearbeitete Buchung samt Belegen: Der wieder geöffnete Dialog soll
            // dieselbe Belegliste zeigen wie beim ersten Öffnen.
            'booking_form_item' => $bookingFormId > 0
                ? Finance::with(['attachments' => $attachmentMetadata, 'groups'])->find($bookingFormId)
                : null,
            'fiscal_start' => $startDate->format('d.m.Y'),
            'fiscal_end' => $endDate->format('d.m.Y'),
            'fiscal_setting' => $startStr,
            'closed_until_value' => $closedUntil?->format('Y-m-d') ?? '',
            'closed_until_label' => $closedUntil?->format('d.m.Y'),
            'available_years' => $availableYears,
            'selected_year' => $selectedYear,
            'open_booking_id' => $openBooking?->id,
        ]);
    }

    /**
     * Was das Kassabuch für die Förderungen braucht: Spalte „Posten“, Feld im Dialog,
     * Posten-Aktionen der Stapelbearbeitung. Ohne Modul nur die Schalter.
     *
     * @param iterable<Finance> $finances
     * @param iterable<Finance> $openItems
     * @return array<string, mixed>
     */
    private function grantViewData(iterable $finances, iterable $openItems): array
    {
        if (!$this->grantsEnabled) {
            return ['grants_enabled' => false, 'can_assign_grant_items' => false];
        }

        $bookings = [];
        foreach ([$finances, $openItems] as $list) {
            foreach ($list as $finance) {
                $bookings[] = $finance;
            }
        }

        // Eine Abfrage je Beziehung für alle Zeilen, nicht je Buchung.
        $labels = [];
        foreach ($this->grantItems->resolveMany($bookings) as $financeId => $resolved) {
            $labels[$financeId] = self::grantItemLabel($resolved);
        }
        foreach ($bookings as $finance) {
            if ($finance->type === Finance::TYPE_INCOME) {
                $labels[(int) $finance->id] = '';
            }
        }

        // Gruppe -> Posten für die Anzeige „aus der Gruppe: …“ im Dialog. Gruppen eines
        // Förderprojekts liefern keinen Posten und fehlen deshalb.
        $groupItems = [];
        foreach ($this->grantQuery->groupsWithItems() as $group) {
            if ($group->grantProject === null && $group->grantItem !== null) {
                $groupItems[mb_strtolower((string) $group->name)] = (string) $group->grantItem->name;
            }
        }

        return [
            'grants_enabled' => true,
            'can_assign_grant_items' => $this->grantPolicy->canAssignItem(),
            'grant_item_labels' => $labels,
            'grant_items' => $this->grantQuery->items(),
            'grant_item_groups' => $groupItems,
        ];
    }

    private static function grantItemLabel(ResolvedGrantItem $resolved): string
    {
        return match ($resolved->state) {
            ResolvedGrantItem::STATE_OWN, ResolvedGrantItem::STATE_GROUP => (string) $resolved->item?->name,
            ResolvedGrantItem::STATE_AMBIGUOUS => 'nicht eindeutig',
            default => '',
        };
    }

    /**
     * Posten aus einem Formular: leer heißt „aus der Gruppe“ (`null`). Alles, was keine
     * Zahl ist, wird zur 0 - die gibt es nicht, der Dienst weist sie ab.
     */
    private static function postedGrantItemId(mixed $value): ?int
    {
        $text = trim(InputValidator::asString($value));
        if ($text === '') {
            return null;
        }

        return ctype_digit($text) ? (int) $text : 0;
    }

    /**
     * Weist eine Buchung ab, ohne die Eingaben zu verlieren: Die Meldung steht im
     * wieder geöffneten Dialog, alle Felder tragen, was die Kassierin getippt hat.
     * Dateien kann der Browser nicht vorbelegen - darauf weist die Meldung hin.
     *
     * @param array<string, mixed> $data
     */
    private function rejectBooking(Request $request, Response $response, string $message, array $data): Response
    {
        if ($this->hasUploadedReceipts($request)) {
            $message .= ' Ausgewählte Belege bitte erneut anhängen.';
        }

        $form = [];
        foreach (self::BOOKING_FORM_FIELDS as $field) {
            $form[$field] = InputValidator::asString($data[$field] ?? null);
        }
        $form['group_names'] = self::postedGroupNames($data['group_names'] ?? null);

        // Die Meldung steht zusätzlich wie bisher in $_SESSION['error']; das Template
        // zeigt sie aber nur im Dialog, wenn sie dieselbe ist.
        (new ModalFormService(self::BOOKING_FORM_SCOPE))->setError($message, $form);

        return $response->withHeader('Location', '/finances')->withStatus(302);
    }

    /**
     * "Speichern und nächste": Konto, Art, Daten und Gruppe bleiben für den
     * nächsten Beleg vom Stapel stehen, der Dialog öffnet nach dem Neuladen von
     * selbst. Ein einfaches Speichern räumt den Dialog dagegen ab, ebenso jedes
     * Bearbeiten - dort gibt es keinen nächsten Beleg.
     *
     * @param array<string, mixed> $data
     */
    private function prepareNextBooking(array $data, ?int $id): void
    {
        $bookingForm = new ModalFormService(self::BOOKING_FORM_SCOPE);
        $bookingForm->clear();
        if ($id !== null || empty($data['save_and_next'])) {
            return;
        }

        $sticky = [];
        foreach (self::BOOKING_STICKY_FIELDS as $field) {
            $sticky[$field] = InputValidator::asString($data[$field] ?? null);
        }
        $sticky['group_names'] = self::postedGroupNames($data['group_names'] ?? null);
        $bookingForm->remember($sticky);
    }

    /**
     * Gruppen aus einer Mehrfachauswahl: nur Zeichenketten, getrimmt, ohne Leere.
     *
     * @return list<string>
     */
    private static function postedGroupNames(mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [] as $name) {
            $trimmed = trim(InputValidator::asString($name));
            if ($trimmed !== '') {
                $names[] = $trimmed;
            }
        }

        return array_values(array_unique($names));
    }

    private function hasUploadedReceipts(Request $request): bool
    {
        $files = $request->getUploadedFiles()['attachments'] ?? [];
        $files = is_array($files) ? $files : [$files];
        foreach ($files as $file) {
            if ($file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                return true;
            }
        }

        return false;
    }

    public function save(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $id = isset($data['id']) && $data['id'] ? (int) $data['id'] : null;

        $amount = self::normalizeAmountInput(InputValidator::asString($data['amount'] ?? '0'));
        if (!is_numeric($amount) || (float) $amount <= 0) {
            return $this->rejectBooking(
                $request,
                $response,
                'Ungültiger Betrag. Bitte eine positive Zahl eingeben.',
                $data
            );
        }

        $type = InputValidator::asString($data['type'] ?? null);
        if (!in_array($type, Finance::TYPES, true)) {
            return $this->rejectBooking(
                $request,
                $response,
                'Ungültige Buchungsart. Bitte "Einnahme" oder "Ausgabe" wählen.',
                $data
            );
        }

        // Die Datumsfelder werden als Zeichenkette verglichen und gespeichert. Ohne
        // Formatprüfung landet ein unsinniger Wert als 0000-00-00 in den Büchern,
        // sobald der SQL-Modus nicht strikt ist.
        $invoiceDate = InputValidator::asString($data['invoice_date'] ?? null);
        if (!self::isValidDate($invoiceDate)) {
            return $this->rejectBooking($request, $response, 'Bitte ein gültiges Rechnungsdatum angeben.', $data);
        }

        // "Noch nicht bezahlt" schlägt ein Zahldatum: Das Datumsfeld ist mit heute
        // vorbelegt, ein offener Posten ist der Sonderfall und muss angehakt werden.
        $paymentDate = empty($data['payment_open']) && !empty($data['payment_date'])
            ? InputValidator::asString($data['payment_date'])
            : null;
        if ($paymentDate !== null && !self::isValidDate($paymentDate)) {
            return $this->rejectBooking($request, $response, 'Bitte ein gültiges Zahlungsdatum angeben.', $data);
        }

        if ($paymentDate !== null && $paymentDate < $invoiceDate) {
            return $this->rejectBooking(
                $request,
                $response,
                'Das Zahlungsdatum darf nicht vor dem Rechnungsdatum liegen.',
                $data
            );
        }

        // Pflichtfeld auch serverseitig: das `required` im Formular hält nur die
        // Oberfläche auf, und eine Buchung ohne Text ist im Kassabuch später
        // niemandem mehr zuzuordnen.
        $description = trim(InputValidator::asString($data['description'] ?? null));
        if ($description === '') {
            return $this->rejectBooking($request, $response, 'Bitte eine Beschreibung angeben.', $data);
        }

        $account = $this->resolveAccount($data);
        if ($account === null) {
            return $this->rejectBooking(
                $request,
                $response,
                'Bitte ein Konto auswählen. Konten werden unter "Konten" verwaltet.',
                $data
            );
        }

        // Eine Zahlung vor dem Stichtag des Kontos wäre bereits im Anfangsbestand
        // enthalten und würde den Kassabericht doppelt belasten.
        $openingDate = FinanceAccountService::openingDate($account);
        if ($paymentDate !== null && $openingDate !== '' && $paymentDate < $openingDate) {
            return $this->rejectBooking($request, $response, sprintf(
                'Das Zahlungsdatum liegt vor dem Stichtag des Kontos "%s" (%s). '
                    . 'Solche Zahlungen stecken bereits im Anfangsbestand.',
                $account->name,
                Carbon::parse($openingDate)->format('d.m.Y')
            ), $data);
        }

        $finance = null;
        $committed = false;
        try {
            $groupNames = self::postedGroupNames($data['group_names'] ?? null);
            $recordData = [
                'invoice_date' => $invoiceDate,
                'payment_date' => $paymentDate,
                'description' => $description,
                'type' => $type,
                'amount' => $amount,
                'finance_account_id' => $account->id,
                // Zahlungsart als Spiegelfeld des Kontotyps, damit Auswertung, PDF
                // und Tabellensortierung unverändert weiterlaufen.
                'payment_method' => $account->paymentMethod(),
            ];
            // Posten für Förderungen nur mit Modul, nur bei Ausgaben. Fehlt das Feld
            // (gesperrt bei Storno-Paaren), bleibt der Posten der Buchung stehen.
            if ($this->grantsEnabled && array_key_exists('grant_item_id', $data)) {
                $recordData['grant_item_id'] = $type === Finance::TYPE_EXPENSE
                    ? self::postedGrantItemId($data['grant_item_id'])
                    : null;
            }

            // null heißt: Der Zeitraum ist gesperrt, nichts wurde geschrieben.
            $finance = $this->bookings->save(
                $id ? (int) $id : null,
                $recordData,
                $groupNames,
                $this->currentUserId()
            );
            $committed = $finance !== null;
            if ($finance === null) {
                return $this->rejectBooking($request, $response, $this->lockMessage(), $data);
            }

            $_SESSION['success'] = sprintf(
                $id ? 'Buchung %d geändert.' : 'Buchung %d verbucht.',
                (int) $finance->running_number
            );
            $this->prepareNextBooking($data, $id);

            // Belege über den gemeinsamen Dienst, wie jeder andere Anhang.
            $uploadResult = $this->attachments->storeUploads(
                $request->getUploadedFiles()['attachments'] ?? null,
                self::ENTITY_TYPE,
                (int) $finance->id
            );

            // Der Beleg ist die Beilage, die Buchung die Hauptsache: Eine
            // beanstandete Datei macht das Verbuchen nicht rückgängig, sie wird
            // neben der Erfolgsmeldung gemeldet. So war es vorher auch.
            if ($uploadResult['error'] !== null) {
                $_SESSION['error'] = $uploadResult['error'];
            }
        } catch (FinanceGroupConflictException $e) {
            // Zwei Budget-Gruppen im selben Geschäftsjahr: nichts ist verbucht,
            // der Dialog kommt mit Meldung und Eingaben zurück.
            return $this->rejectBooking($request, $response, $e->getMessage(), $data);
        } catch (UnavailableGrantItemException $e) {
            // Ein unbekannter oder ausgeblendeter Posten: ebenfalls nichts verbucht.
            return $this->rejectBooking($request, $response, $e->getMessage(), $data);
        } catch (\Exception $e) {
            $this->logger->error('Finance booking save failed.', [
                'event' => 'finance.save.failed',
                'finance_id' => $id,
                'exception' => $e,
            ]);
            // Erst wenn nichts verbucht ist, darf der Dialog mit den Eingaben
            // zurückkommen - sonst entstünde beim zweiten Versuch eine Dublette.
            if (!$committed) {
                unset($_SESSION['success']);
                return $this->rejectBooking(
                    $request,
                    $response,
                    'Die Buchung konnte nicht gespeichert werden. Bitte noch einmal versuchen.',
                    $data
                );
            }
            $_SESSION['error'] = 'Die Buchung ist verbucht, danach ging aber etwas schief. Bitte die Liste prüfen.';
        }
        return $response->withHeader('Location', '/finances')->withStatus(302);
    }

    /**
     * Resolves the payment account of a booking. Falls back to the default account
     * of the posted payment method so older forms and imports keep working.
     *
     * @param array<string, mixed> $data
     */
    private function resolveAccount(array $data): ?FinanceAccount
    {
        $accountId = isset($data['finance_account_id']) ? (int) $data['finance_account_id'] : 0;
        if ($accountId > 0) {
            $account = FinanceAccount::find($accountId);
            if ($account !== null) {
                return $account;
            }
        }

        $paymentMethod = InputValidator::asString($data['payment_method'] ?? Finance::PAYMENT_METHOD_BANK_TRANSFER);

        return $this->accountService->defaultAccountForPaymentMethod($paymentMethod);
    }

    /**
     * Step 1 of the bank statement import: validate and parse the upload, then show
     * the parsed rows for review. Nothing is persisted here.
     */
    public function importPreview(Request $request, Response $response): Response
    {
        $uploadedFile = $request->getUploadedFiles()['statement'] ?? null;
        if (!$uploadedFile instanceof UploadedFileInterface) {
            $_SESSION['error'] = 'Bitte eine CSV-Datei auswählen.';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        $uploadError = UploadValidator::getUploadErrorMessage($uploadedFile->getError(), 'Kontoauszug');
        if ($uploadError !== null || $uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $_SESSION['error'] = $uploadError ?? 'Der Kontoauszug konnte nicht hochgeladen werden.';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        $filename = DownloadFileName::sanitize((string) $uploadedFile->getClientFilename());
        $validationError = BankStatementImportService::validateUpload(
            $filename,
            (int) $uploadedFile->getSize(),
            UploadValidator::detectMimeType($uploadedFile)
        );
        if ($validationError !== null) {
            $this->logger->warning('Bank statement upload rejected.', [
                'event' => 'security.upload.rejected',
                'reason' => 'bank_statement_invalid_file',
            ]);
            $_SESSION['error'] = $validationError;
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        $parsed = $this->importService->parse($uploadedFile->getStream()->getContents());
        if ($parsed['errors'] !== []) {
            $_SESSION['error'] = implode(' ', $parsed['errors']);
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        $rows = $this->flagKnownRows($parsed['rows']);
        // Konto über die IBAN des Auszugs vorbelegen, damit der Kassier den
        // Zahlungskreis nicht bei jedem Import neu suchen muss.
        $suggestedAccount = $this->accountService->findByIban($parsed['own_iban'] ?? null);
        $_SESSION[self::IMPORT_SESSION_KEY] = [
            'filename' => $filename,
            'created_at' => time(),
            'rows' => $rows,
            'detected_iban' => $parsed['own_iban'] ?? null,
        ];

        return $this->renderImportPreview($response, $filename, $rows, [
            'suggested_account_id' => $suggestedAccount?->id,
            'detected_iban' => $parsed['own_iban'] ?? null,
        ]);
    }

    /**
     * Vorschau des Kontoauszugs. Beim ersten Anzeigen sind alle importierbaren
     * Zeilen angehakt; nach einem abgewiesenen Import kommen Auswahl, Gruppen und
     * Meldungen je Zeile aus `$state`.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $state
     */
    private function renderImportPreview(
        Response $response,
        string $filename,
        array $rows,
        array $state,
        int $status = 200
    ): Response {
        return $this->view->render($response->withStatus($status), 'finances/import.twig', [
            'filename' => $filename,
            'rows' => $rows,
            'accounts' => $this->accountService->activeAccounts(),
            'suggested_account_id' => $state['suggested_account_id'] ?? null,
            'detected_iban' => $state['detected_iban'] ?? null,
            'selected_indexes' => $state['selected_indexes'] ?? null,
            'posted_groups' => $state['posted_groups'] ?? [],
            'row_messages' => $state['row_messages'] ?? [],
            'groups' => FinanceGroup::orderBy('name')->pluck('name'),
            'importable_count' => count(array_filter($rows, static fn(array $r): bool => $r['importable'])),
            'duplicate_count' => count(array_filter($rows, static fn(array $r): bool => $r['duplicate'])),
            'locked_count' => count(array_filter($rows, static fn(array $r): bool => $r['period_locked'])),
            'closed_until' => $this->journal->closedUntil()?->format('d.m.Y'),
            'error_count' => count(array_filter($rows, static fn(array $r): bool => $r['error'] !== null)),
            'estimated_payment_date_count' => count(array_filter(
                $rows,
                static fn(array $r): bool => $r['importable'] && ($r['payment_date_estimated'] ?? false)
            )),
        ]);
    }

    /**
     * Step 2 of the bank statement import: persist the rows the user selected.
     * Amounts and dates are read from the stashed session payload only, never from
     * the posted form, so the review step cannot be tampered with in the browser.
     */
    public function importConfirm(Request $request, Response $response): Response
    {
        $payload = $_SESSION[self::IMPORT_SESSION_KEY] ?? null;
        $createdAt = is_array($payload) ? (int) ($payload['created_at'] ?? 0) : 0;
        if (!is_array($payload) || !is_array($payload['rows'] ?? null) || time() - $createdAt > self::IMPORT_TTL) {
            unset($_SESSION[self::IMPORT_SESSION_KEY]);
            $_SESSION['error'] = 'Der Import ist abgelaufen. Bitte die Datei erneut hochladen.';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        $data = (array) $request->getParsedBody();
        // Doppelte Kennungen fallen weg: Die Vorschau schickt je Zeile ein
        // Kästchen, zweimal dieselbe kommt also nur aus einem zusammengebauten
        // Beitrag. Beide Durchgänge trügen dieselbe `import_hash`, und der
        // UNIQUE-Index darauf brächte die Transaktion zu Fall - mitsamt allen
        // einwandfreien Zeilen daneben, statt die Dublette still zu übergehen.
        $selected = array_values(array_unique(array_map('intval', (array) ($data['selected'] ?? []))));
        $postedGroups = [];
        foreach ((array) ($data['group_names'] ?? []) as $index => $names) {
            $postedGroups[(int) $index] = self::postedGroupNames($names);
        }

        $account = $this->resolveAccount($data);
        if ($account === null) {
            $_SESSION['error'] = 'Bitte ein Konto für den Import auswählen.';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        // Erneut gegen die Datenbank prüfen: zwischen Vorschau und Übernahme kann
        // jemand anderes dieselben Zeilen importiert haben.
        $rows = $this->flagKnownRows($payload['rows']);

        // Der Stichtag des Kontos steht erst hier fest - er hängt am gewählten
        // Konto, nicht am Auszug. Zahlungen davor stecken bereits im
        // Anfangsbestand und würden den Kassabericht doppelt belasten.
        $openingDate = FinanceAccountService::openingDate($account);

        $queued = [];
        $skipped = 0;
        foreach ($selected as $index) {
            $row = $rows[$index] ?? null;
            if (!is_array($row)) {
                continue;
            }
            if (!$row['importable']) {
                $skipped++;
                continue;
            }

            $paymentDate = $row['payment_date'] ?? null;
            if (is_string($paymentDate) && $openingDate !== '' && $paymentDate < $openingDate) {
                $skipped++;
                continue;
            }

            $row['group_names'] = $postedGroups[$index] ?? [];
            $queued[] = $row;
        }

        $imported = 0;
        try {
            if ($queued !== []) {
                $imported = $this->bookings->importRows($queued, $account, $this->currentUserId());
            }
        } catch (FinanceGroupConflictException | FinancePeriodLockedException $e) {
            // Beide Abweisungen nennen je Zeile ihren Grund und werden gleich
            // behandelt: Nichts ist importiert, der Auszug bleibt in der Sitzung,
            // und die Vorschau kommt mit allen Eingaben zurück und markiert die
            // betroffenen Zeilen. Ohne diesen Zweig fiele der abgeschlossene
            // Zeitraum in den allgemeinen Fehlerweg darunter - der verwirft den
            // Auszug und damit die ganze Arbeit der Kassierin.
            return $this->renderImportPreview($response, (string) ($payload['filename'] ?? ''), $rows, [
                'suggested_account_id' => (int) $account->id,
                'detected_iban' => $payload['detected_iban'] ?? null,
                'selected_indexes' => $selected,
                'posted_groups' => $postedGroups,
                'row_messages' => $e->rowMessages,
            ], 422);
        } catch (\Exception $e) {
            $this->logger->error('Bank statement import failed.', [
                'event' => 'finance.import.failed',
                'exception' => $e,
            ]);
            unset($_SESSION[self::IMPORT_SESSION_KEY]);
            $_SESSION['error'] = 'Fehler beim Import. Es wurde keine Buchung angelegt.';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        unset($_SESSION[self::IMPORT_SESSION_KEY]);
        $this->logger->info('Bank statement import completed.', [
            'event' => 'finance.import.completed',
            'imported' => $imported,
            'skipped' => $skipped,
        ]);
        $_SESSION['success'] = sprintf('%d Buchungen importiert, %d übersprungen.', $imported, $skipped);

        return $response->withHeader('Location', '/finances')->withStatus(302);
    }

    /**
     * Stapelbearbeitung: eine Gruppe zu den markierten Buchungen hinzufügen oder
     * von ihnen entfernen. Zurück geht es in das Geschäftsjahr, aus dem die
     * Auswahl kam.
     */
    public function bulkGroups(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $year = (int) ($data['year'] ?? 0);
        $location = $year > 0 ? '/finances?year=' . $year : '/finances';
        $redirect = $response->withHeader('Location', $location)->withStatus(302);

        $mode = InputValidator::asString($data['mode'] ?? null);
        $groupName = trim(InputValidator::asString($data['group_name'] ?? null));
        $ids = array_values(array_filter(
            array_map('intval', is_array($data['finance_ids'] ?? null) ? $data['finance_ids'] : []),
            static fn(int $id): bool => $id > 0
        ));

        if (!in_array($mode, [FinanceBookingService::BULK_ADD, FinanceBookingService::BULK_REMOVE], true)) {
            $_SESSION['error'] = 'Unbekannte Aktion.';
            return $redirect;
        }
        if ($groupName === '') {
            $_SESSION['error'] = 'Bitte eine Gruppe angeben.';
            return $redirect;
        }
        if ($ids === []) {
            $_SESSION['error'] = 'Bitte mindestens eine Buchung auswählen.';
            return $redirect;
        }

        try {
            $result = $this->bookings->bulkChangeGroup($ids, $groupName, $mode, $this->currentUserId());
        } catch (FinanceGroupConflictException $e) {
            $_SESSION['error'] = $e->getMessage();
            return $redirect;
        } catch (\Exception $e) {
            $this->logger->error('Finance bulk group change failed.', [
                'event' => 'finance.bulk_groups.failed',
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Die Gruppen konnten nicht geändert werden. Es wurde nichts gespeichert.';
            return $redirect;
        }

        $this->logger->info('Finance bulk group change completed.', [
            'event' => 'finance.bulk_groups.completed',
            'mode' => $mode,
            'changed' => $result->changed,
            'skipped' => count($result->skippedLocked) + count($result->skippedReversal)
                + count($result->skippedBudgetConflict),
        ]);
        $_SESSION['success'] = $result->message();

        return $redirect;
    }

    /**
     * Posten für Förderungen an den markierten Buchungen setzen (`grant_item_id`)
     * oder auf „aus der Gruppe“ zurücksetzen (leer). Zurück geht es nach
     * `return_to` (nur ein Pfad dieser Anwendung), sonst ins Geschäftsjahr der
     * Auswahl. Wer das darf, prüft GrantItemAssignmentMiddleware.
     */
    public function bulkGrantItem(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $year = (int) ($data['year'] ?? 0);
        $location = SafeRedirect::sanitize(InputValidator::asString($data['return_to'] ?? null))
            ?? ($year > 0 ? '/finances?year=' . $year : '/finances');
        $redirect = $response->withHeader('Location', $location)->withStatus(302);

        $ids = array_values(array_filter(
            array_map('intval', is_array($data['finance_ids'] ?? null) ? $data['finance_ids'] : []),
            static fn(int $id): bool => $id > 0
        ));
        if ($ids === []) {
            $_SESSION['error'] = 'Bitte mindestens eine Buchung auswählen.';
            return $redirect;
        }
        $grantItemId = self::postedGrantItemId($data['grant_item_id'] ?? null);

        try {
            $result = $this->bookings->setGrantItem($ids, $grantItemId, $this->currentUserId());
        } catch (UnavailableGrantItemException $e) {
            $_SESSION['error'] = $e->getMessage();
            return $redirect;
        } catch (\Exception $e) {
            $this->logger->error('Finance bulk grant item change failed.', [
                'event' => 'finance.bulk_grant_item.failed',
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Der Posten konnte nicht geändert werden. Es wurde nichts gespeichert.';
            return $redirect;
        }

        $this->logger->info('Finance bulk grant item change completed.', [
            'event' => 'finance.bulk_grant_item.completed',
            'grant_item_id' => $grantItemId,
            'changed' => $result->changed,
            'skipped' => count($result->skippedIncome) + count($result->skippedReversal),
        ]);
        $_SESSION['success'] = $result->message();

        return $redirect;
    }

    public function importCancel(Request $request, Response $response): Response
    {
        unset($_SESSION[self::IMPORT_SESSION_KEY]);
        $_SESSION['success'] = 'Import abgebrochen. Es wurde keine Buchung angelegt.';

        return $response->withHeader('Location', '/finances')->withStatus(302);
    }

    /**
     * Marks rows whose import hash is already stored, so neither the preview nor the
     * confirmation step can create the same booking twice. Zeilen aus einem
     * abgeschlossenen Zeitraum werden ebenso gesperrt: § 131 BAO lässt dort auch
     * über den Import keine neue Buchung mehr zu.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function flagKnownRows(array $rows): array
    {
        $hashes = array_values(array_filter(array_column($rows, 'import_hash')));
        $known = $hashes === []
            ? []
            : Finance::whereIn('import_hash', $hashes)->pluck('import_hash')->all();

        foreach ($rows as $index => $row) {
            $hash = $row['import_hash'] ?? null;
            $duplicate = $hash !== null && in_array($hash, $known, true);
            $paymentDate = $row['payment_date'] ?? null;
            $periodLocked = $this->journal->isLocked(is_string($paymentDate) ? $paymentDate : null);
            $rows[$index]['duplicate'] = $duplicate;
            $rows[$index]['period_locked'] = $periodLocked;
            $rows[$index]['importable'] = !$duplicate
                && !$periodLocked
                && $hash !== null
                && ($row['error'] ?? null) === null;
        }

        return $rows;
    }

    /**
     * Storniert eine Buchung durch eine Gegenbuchung. Gelöscht wird nichts:
     * § 131 BAO verlangt, dass eine Korrektur den ursprünglichen Inhalt nicht
     * unkenntlich macht.
     */
    public function reverse(Request $request, Response $response, array $args): Response
    {
        $financeId = (int) $args['id'];

        try {
            $original = Finance::find($financeId);
            if ($original === null) {
                $_SESSION['error'] = 'Die Buchung wurde nicht gefunden.';
                return $response->withHeader('Location', '/finances')->withStatus(302);
            }

            if ($original->reversal_of_id !== null) {
                $_SESSION['error'] = 'Eine Stornobuchung kann nicht erneut storniert werden.';
                return $response->withHeader('Location', '/finances')->withStatus(302);
            }

            // null heißt: Die Buchung ist bereits storniert, nichts wurde geschrieben.
            $reversal = $this->bookings->reverse($original, $this->currentUserId());
            if ($reversal === null) {
                $_SESSION['error'] = 'Diese Buchung wurde bereits storniert.';
                return $response->withHeader('Location', '/finances')->withStatus(302);
            }

            $this->logger->info('Finance booking reversed.', [
                'event' => 'finance.reverse.completed',
                'finance_id' => $original->id,
                'reversal_id' => $reversal->id,
            ]);
            $_SESSION['success'] = sprintf(
                'Buchung Nr. %d storniert. Die Gegenbuchung wurde als Nr. %d angelegt.',
                $original->running_number,
                (int) $reversal->running_number
            );
        } catch (\Exception $e) {
            $this->logger->error('Finance booking reversal failed.', [
                'event' => 'finance.reverse.failed',
                'finance_id' => $financeId,
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Fehler beim Stornieren. Bitte versuchen Sie es erneut.';
        }

        return $response->withHeader('Location', '/finances')->withStatus(302);
    }

    /**
     * Änderungsjournal: wer hat wann welche Buchung angelegt, geändert oder
     * storniert.
     */
    public function journal(Request $request, Response $response): Response
    {
        // Ohne `user`: Der angezeigte Name steht seit 20260901121000 in der Zeile
        // selbst, das Mitglied nachzuladen beantwortet keine Frage mehr.
        $revisions = FinanceRevision::with(['finance'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(500)
            ->get();

        // Änderungen schon hier in Klartext übersetzen: das Template hat keinen
        // Zugriff auf die Konto- und Gruppennamen hinter den Fremdschlüsseln.
        $changesByRevision = [];
        foreach ($revisions as $revision) {
            $changesByRevision[$revision->id] = $this->journal->describeChanges($revision->changeSet());
        }

        // Ohne eigenes Abholen der Flash-Meldungen: Diese Seite hat keinen
        // Platz, an dem sie erscheinen könnten, und hat sie zuvor aus der
        // Sitzung genommen, ohne sie anzuzeigen. Damit war auch
        // partials/flash.twig im Layout taub gestellt - das Netz, das jede
        // liegengelassene Meldung genau einmal zeigt. Jetzt bleibt sie liegen
        // und das Layout zeigt sie.
        return $this->view->render($response, 'finances/journal.twig', [
            'revisions' => $revisions,
            'changes_by_revision' => $changesByRevision,
            'closed_until' => $this->journal->closedUntil()?->format('d.m.Y'),
        ]);
    }

    private function currentUserId(): ?int
    {
        $userId = $_SESSION['user_id'] ?? null;

        return is_numeric($userId) ? (int) $userId : null;
    }

    private function lockMessage(): string
    {
        $closedUntil = $this->journal->closedUntil();

        return sprintf(
            'Der Zeitraum bis %s ist abgeschlossen. Korrekturen sind nur noch über eine Stornobuchung möglich.',
            $closedUntil?->format('d.m.Y') ?? '-'
        );
    }

    public function report(Request $request, Response $response): Response
    {
        [$day, $month] = $this->getFiscalConfig();
        $selectedYear = InputValidator::year(
            $request->getQueryParams()['year'] ?? null,
            $this->defaultStartYear($day, $month)
        );

        return $this->view->render($response, 'finances/report.twig', $this->buildReportData($selectedYear));
    }

    public function reportPdf(Request $request, Response $response): Response
    {
        [$day, $month] = $this->getFiscalConfig();
        $selectedYear = InputValidator::year(
            $request->getQueryParams()['year'] ?? null,
            $this->defaultStartYear($day, $month)
        );

        $reportData = $this->buildReportData($selectedYear);
        $pdf = $this->pdfService->render($reportData);
        $filename = $this->pdfService->filename($reportData);

        $response->getBody()->write($pdf);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader(
                'Content-Disposition',
                'attachment; filename="' . DownloadFileName::sanitize($filename) . '"'
                    . '; filename*=UTF-8\'\'' . rawurlencode($filename)
            );
    }

    /**
     * Rohdatenexport des Kassabuchs. Rechnungsprüfer und Steuerberater arbeiten
     * meist mit einer Tabellenkalkulation statt mit dem PDF.
     */
    public function exportCsv(Request $request, Response $response): Response
    {
        [$day, $month] = $this->getFiscalConfig();
        $selectedYear = InputValidator::year(
            $request->getQueryParams()['year'] ?? null,
            $this->defaultStartYear($day, $month)
        );
        [$startDate, $endDate] = $this->datesForYear($selectedYear, $day, $month);

        // Die Anhang-Spalte des Exports trägt eine Zahl, keinen Namen: withCount()
        // zählt in der Datenbank, statt jeden Beleg samt BLOB zu laden.
        $finances = Finance::with(['financeAccount', 'reversalOf', 'groups'])
            ->withCount('attachments')
            ->whereBetween('payment_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->orderBy('payment_date', 'asc')
            ->orderBy('running_number', 'asc')
            ->get();

        $csv = $this->csvExportService->build($finances);
        $filename = $this->csvExportService->fileName($startDate, $endDate);

        $this->logger->info('Finance CSV export created.', [
            'event' => 'finance.export.completed',
            'fiscal_year' => $selectedYear,
            'rows' => $finances->count(),
        ]);

        $response->getBody()->write($csv);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader(
                'Content-Disposition',
                'attachment; filename="' . DownloadFileName::sanitize($filename) . '"'
                    . '; filename*=UTF-8\'\'' . rawurlencode($filename)
            );
    }

    private function buildReportData(int $selectedYear): array
    {
        [$day, $month, $startStr] = $this->getFiscalConfig();
        $availableYears = $this->buildAvailableYears($day, $month);
        [$startDate, $endDate] = $this->datesForYear($selectedYear, $day, $month);

        // Ohne Anhänge: Weder der Bericht noch das PDF nennen einen Beleg, das
        // Vorabladen holte allein den BLOB jedes Belegs des Geschäftsjahres.
        $finances = Finance::with(['financeAccount', 'groups'])
            ->whereBetween('payment_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->orderBy('payment_date', 'asc')
            ->get();

        $totalIncome = (float) $finances->where('type', Finance::TYPE_INCOME)->sum('amount');
        $totalExpense = (float) $finances->where('type', Finance::TYPE_EXPENSE)->sum('amount');
        $balance = $totalIncome - $totalExpense;

        // Das Kassabuch bleibt brutto: § 131 BAO verlangt, dass jede Buchung
        // sichtbar bleibt, und eine Gegenbuchung ist selbst eine Buchung. Der
        // Saldo stimmt dadurch, die Brutto-Summen liegen aber über dem Ist der
        // Budgetauswertung, die stornierte Paare herausrechnet
        // (BudgetService::computeActual()). Ohne diesen Ausweis wäre die Differenz
        // zwischen den beiden Ansichten von außen nicht erklärbar.
        $reversedIds = $finances->pluck('reversal_of_id')
            ->filter()
            ->map(static fn($id): int => (int) $id)
            ->all();
        $reversalPairs = $finances->filter(
            static fn(Finance $finance): bool => $finance->reversal_of_id !== null
                || in_array((int) $finance->id, $reversedIds, true)
        );
        $reversedIncome = (float) $reversalPairs->where('type', Finance::TYPE_INCOME)->sum('amount');
        $reversedExpense = (float) $reversalPairs->where('type', Finance::TYPE_EXPENSE)->sum('amount');

        $cashIncome = (float) $finances->where('type', Finance::TYPE_INCOME)
            ->where('payment_method', Finance::PAYMENT_METHOD_CASH)->sum('amount');
        $cashExpense = (float) $finances->where('type', Finance::TYPE_EXPENSE)
            ->where('payment_method', Finance::PAYMENT_METHOD_CASH)->sum('amount');
        $bankIncome = (float) $finances->where('type', Finance::TYPE_INCOME)
            ->where('payment_method', Finance::PAYMENT_METHOD_BANK_TRANSFER)->sum('amount');
        $bankExpense = (float) $finances->where('type', Finance::TYPE_EXPENSE)
            ->where('payment_method', Finance::PAYMENT_METHOD_BANK_TRANSFER)->sum('amount');

        // Eine Buchung zählt in jeder ihrer Gruppen voll. Die Gruppensummen
        // überschneiden sich dann und ergeben zusammen mehr als das Ergebnis -
        // der Bericht sagt das dazu, sobald es vorkommt.
        $groupTotals = [];
        $groupsOverlap = false;
        foreach ($finances as $f) {
            $names = $f->groupNames();
            $groupsOverlap = $groupsOverlap || count($names) > 1;
            foreach ($names === [] ? ['(Keine Gruppe)'] : $names as $key) {
                $groupTotals[$key] ??= ['income' => 0.0, 'expense' => 0.0];
                if ($f->type === Finance::TYPE_INCOME) {
                    $groupTotals[$key]['income'] += (float) $f->amount;
                } else {
                    $groupTotals[$key]['expense'] += (float) $f->amount;
                }
            }
        }
        ksort($groupTotals);

        return [
            'finances' => $finances,
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'balance' => $balance,
            'reversed_income' => $reversedIncome,
            'reversed_expense' => $reversedExpense,
            'cash_income' => $cashIncome,
            'cash_expense' => $cashExpense,
            'bank_income' => $bankIncome,
            'bank_expense' => $bankExpense,
            'group_totals' => $groupTotals,
            'has_groups' => count($groupTotals) > 0,
            'groups_overlap' => $groupsOverlap,
            'account_statement' => $this->accountService->statement($startDate, $endDate),
            'fiscal_start' => $startDate->format('d.m.Y'),
            'fiscal_end' => $endDate->format('d.m.Y'),
            'available_years' => $availableYears,
            'selected_year' => $selectedYear,
        ];
    }

    public function updateSettings(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $startStr = trim(InputValidator::asString($data['fiscal_year_start'] ?? null));
        $matches = [];
        $matched = (bool) preg_match('/^(\d{2})\.(\d{2})\.$/', $startStr, $matches);
        $day = $matched ? (int) $matches[1] : 0;
        $month = $matched ? (int) $matches[2] : 0;
        if ($day < 1 || $day > 31 || $month < 1 || $month > 12) {
            $_SESSION['error'] = 'Ungültiges Format für das Geschäftsjahr. (Erwartet: DD.MM. mit Tag 01-31, Monat 01-12)';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        $closedUntilRaw = trim(InputValidator::asString($data['closed_until'] ?? null));
        if ($closedUntilRaw !== '' && !Carbon::canBeCreatedFromFormat($closedUntilRaw, 'Y-m-d')) {
            $_SESSION['error'] = 'Ungültiges Datum für den Buchungsabschluss.';
            return $response->withHeader('Location', '/finances')->withStatus(302);
        }

        Setting::updateOrCreate(
            ['setting_key' => Setting::KEY_FISCAL_YEAR_START],
            ['setting_value' => $startStr]
        );

        // Der Buchungsabschluss lässt sich zurückdatieren und öffnet damit einen
        // bereits geprüften Zeitraum wieder. Ohne Protokoll bliebe offen, wer das
        // wann getan hat.
        $previousClosedUntil = $this->journal->closedUntil()?->format('Y-m-d');
        $newClosedUntil = $closedUntilRaw === '' ? null : $closedUntilRaw;
        $this->journal->setClosedUntil($newClosedUntil);

        if ($previousClosedUntil !== ($this->journal->closedUntil()?->format('Y-m-d'))) {
            // Das Prüfjournal ist der Ort, an dem ein Rechnungsprüfer nachsieht;
            // das Anwendungslog liest dort niemand.
            $this->journal->recordLockChange(
                $previousClosedUntil,
                $this->journal->closedUntil()?->format('Y-m-d'),
                $this->currentUserId()
            );

            $this->logger->info('Finance booking lock changed.', [
                'event' => 'finance.closed_until.changed',
                'user_id' => $this->currentUserId(),
                'from' => $previousClosedUntil,
                'to' => $this->journal->closedUntil()?->format('Y-m-d'),
            ]);
        }

        $_SESSION['success'] = 'Konfiguration aktualisiert.';

        return $response->withHeader('Location', '/finances')->withStatus(302);
    }

    public function deleteAttachment(Request $request, Response $response, array $args): Response
    {
        try {
            $attachment = Attachment::where('entity_type', self::ENTITY_TYPE)->findOrFail((int) $args['id']);
            $finance = Finance::find((int) $attachment->entity_id);

            // Der Beleg gehört zur Buchung: Ist deren Zeitraum abgeschlossen,
            // darf der Nachweis zu einer geprüften Zahl nicht mehr verschwinden.
            if ($finance !== null && $this->journal->isFinanceLocked($finance)) {
                $_SESSION['error'] = $this->lockMessage();
                return $response->withHeader('Location', '/finances')->withStatus(302);
            }

            $filename = (string) $attachment->filename;
            $this->attachments->deleteAttachment($attachment);

            // Ohne Journaleintrag wäre ein gelöschter Beleg nicht nachvollziehbar.
            if ($finance !== null) {
                $this->journal->recordAttachmentDelete($finance, $filename, $this->currentUserId());
            }

            $_SESSION['success'] = 'Anhang erfolgreich gelöscht.';
        } catch (\Exception $e) {
            $this->logger->error('Finance attachment delete failed.', [
                'event' => 'finance.attachment.delete_failed',
                'attachment_id' => (int) $args['id'],
                'exception' => $e,
            ]);
            $_SESSION['error'] = 'Fehler beim Löschen des Anhangs.';
        }
        return $response->withHeader('Location', '/finances')->withStatus(302);
    }
}
