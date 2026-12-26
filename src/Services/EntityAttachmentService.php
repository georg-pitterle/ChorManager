<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attachment;
use App\Services\Files\FileQuotaService;
use App\Util\UploadValidator;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;

/**
 * Anhänge einer beliebigen Entität (`attachments.entity_type`).
 *
 * Hochladen, Ausliefern und Löschen lagen vorher in jedem Controller als
 * eigene Kopie: derselbe UploadValidator-Ablauf, dasselbe Namensschema, derselbe
 * von Hand gebaute Content-Disposition-Header. Die Kopien liefen bereits
 * auseinander, und ein Fix an der Upload-Prüfung hätte an jeder einzelnen
 * nachgezogen werden müssen.
 *
 * Zwei Eigenschaften sind hier bewusst festgelegt, weil sie in den Kopien
 * teilweise fehlten:
 *
 *  - Jede Abfrage bindet `entity_type` **und** `entity_id` ein. Ein Anhang, der
 *    nicht zur angefragten Entität gehört, wird damit gar nicht erst geladen -
 *    vorher las der Server erst den kompletten Datei-Inhalt und verwarf ihn dann
 *    mit einem 403.
 *  - Für alles außer dem Download werden nur die Metadaten-Spalten gelesen.
 *    `file_content` ist ein BLOB; wer ihn für eine Namensliste mitlädt, zieht
 *    bei ein paar Vertrags-PDFs zweistellige Megabytes durch den Speicher.
 */
class EntityAttachmentService
{
    /**
     * `attachments.filename` und `attachments.original_name` sind je
     * `varchar(255)`; MySQL zählt dort Zeichen, nicht Bytes.
     */
    private const NAME_MAX_LENGTH = 255;

    /** 32 Hex-Zeichen Zufall plus der trennende Unterstrich. */
    private const STORED_NAME_PREFIX_LENGTH = 33;

    /**
     * Alles darüber ist kein Dateisuffix mehr, sondern Teil des Namens - und
     * würde beim Kürzen den ganzen Platz belegen.
     */
    private const MAX_EXTENSION_LENGTH = 20;

    /**
     * Alles außer `file_content`. Als Eager-Load- und Abfragefilter zu nutzen,
     * damit Übersichten den Datei-Inhalt nicht anfassen.
     *
     * @var list<string>
     */
    public const METADATA_COLUMNS = Attachment::METADATA_COLUMNS;

    /** Blockgröße beim Löschen: Zeilen und Dateien werden blockweise entfernt. */
    private const DELETE_CHUNK_SIZE = 200;

    private LoggerInterface $logger;

    private AttachmentStore $store;

    /**
     * Gesammelte Dateien, solange deferringFileDeletes() läuft; sonst null.
     *
     * @var list<array{0: string, 1: ?string}>|null
     */
    private ?array $deferredFiles = null;

    /**
     * `$quota` ist freiwillig: Ohne gesetztes Gesamtkontingent gibt es nichts
     * zu prüfen, und die Dienste, die sich diesen hier selbst bauen (Tests,
     * Konsolenbefehle), sollen deswegen nicht die halbe Dateiablage mitbauen
     * müssen. Im Container ist er verdrahtet - siehe Dependencies.php und
     * DependenciesContainerWiringTest.
     */
    public function __construct(
        LoggerInterface $logger,
        ?AttachmentStore $store = null,
        private readonly ?FileQuotaService $quota = null
    ) {
        $this->logger = $logger;
        $this->store = $store ?? AttachmentStore::fromEnvironment();
    }

    /**
     * Speichert alle hochgeladenen Dateien und meldet die erste Beanstandung
     * zurück. Eine abgelehnte Datei bricht den Lauf nicht ab - die übrigen
     * werden weiterhin gespeichert, wie es die Vorgängerfassung tat.
     *
     * Die *erste* und nicht die letzte: Eine schlichte Zuweisung überschrieb den
     * Wert bei jeder weiteren Ablehnung, sodass bei mehreren beanstandeten
     * Dateien die letzte Meldung gewann. Wer fünf Dateien wählt und bei der
     * ersten etwas falsch macht, soll darüber lesen und nicht über die fünfte.
     *
     * @param UploadedFileInterface|list<UploadedFileInterface>|null $files
     * @param callable(int, string): array<string, mixed>|null $extraColumns Zusätzliche
     *        Spalten je Datei, abgeleitet aus Größe und MIME-Typ. Der Dienst kennt ihre
     *        Bedeutung nicht - der Newsletter setzt darüber seinen Zustellmodus, und ohne
     *        diesen Weg bräuchte er entweder eine eigene Kopie des Upload-Ablaufs oder
     *        einen Nachlauf, der die eben geschriebenen Zeilen wieder sucht.
     * @param callable(int, string): array{valid: bool, error?: string, reason?: string}|null $validate
     *        Eigene Regel für Typ und Größe statt UploadValidator::validateFileSize() - die
     *        Logo-Dateien eines Sponsors erlauben Vektor- und Archivformate bis 50 MB
     *        (App\Util\SponsorLogoUpload). Alles Übrige am Ablauf bleibt gleich.
     * @param callable(string): string|null $rename Macht aus dem Namen des Hochladenden den
     *        Namen, unter dem die Datei geführt wird - Verträge an einer Sponsoring-Anfrage
     *        heißen nach Firma, Projekt und Paket (App\Util\SponsorshipFileName).
     * @return array{stored: int, error: ?string, ids: list<int>}
     */
    public function storeUploads(
        mixed $files,
        string $entityType,
        int $entityId,
        ?callable $extraColumns = null,
        ?callable $validate = null,
        ?callable $rename = null
    ): array {
        if ($files === null) {
            return ['stored' => 0, 'error' => null, 'ids' => []];
        }

        if (!is_array($files)) {
            $files = [$files];
        }

        $stored = 0;
        $error = null;
        $ids = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFileInterface) {
                continue;
            }

            $uploadError = UploadValidator::getUploadErrorMessage($file->getError(), 'Anhang');
            if ($uploadError !== null) {
                $error ??= $uploadError;
                continue;
            }

            if ($file->getError() !== UPLOAD_ERR_OK) {
                continue;
            }

            $mimeType = UploadValidator::detectMimeType($file);
            // Der Inhalt geht als Datei auf die Platte statt als Zeichenkette
            // durch den Speicher - eine 30-MB-Audiodatei lag sonst ganz im
            // PHP-Prozess. Eine eigens angelegte Kopie räumt `finally` auch bei
            // `continue` weg; die Upload-Datei von PHP bleibt PHP überlassen.
            [$tempPath, $ownsTempFile] = self::sourceFileOf($file);
            try {
                $size = (int) filesize($tempPath);

                $validation = $validate !== null
                    ? $validate($size, $mimeType)
                    : UploadValidator::validateFileSize($size, $mimeType);
                if (!$validation['valid']) {
                    // Ohne Dateiname: der Name stammt vom Hochladenden und hat in
                    // einer Protokollzeile nichts verloren. Erkannter Typ, Größe und
                    // Bereich bleiben drin, sonst lässt sich ein Angriff nicht von
                    // einem fehlenden erlaubten Dateityp unterscheiden. Der Typ kann
                    // vom Browser stammen, darum gekürzt.
                    $this->logger->warning('File upload rejected.', [
                        'event' => 'security.upload.rejected',
                        'reason' => $validation['reason'],
                        'mime_type' => mb_substr($mimeType, 0, 100),
                        'size_bytes' => $size,
                        'entity_type' => $entityType,
                    ]);
                    $error ??= $validation['error'];
                    continue;
                }

                // Nach der Typ- und Größenprüfung: Eine Datei, die ohnehin
                // nicht erlaubt ist, soll ihren eigenen Grund zu lesen bekommen
                // und nicht den vollen Speicher.
                //
                // Gezählt wird je Datei neu, nicht einmal für den ganzen Lauf:
                // Die eben gespeicherten Zeilen stehen schon in `attachments`
                // und zählen damit von selbst mit. Zwei Dateien, die einzeln
                // passen und zusammen nicht, kämen sonst beide durch.
                if ($this->quota !== null && !$this->quota->totalFits($size)) {
                    $error ??= FileQuotaService::TOTAL_EXHAUSTED_MESSAGE;
                    continue;
                }

                $clientFilename = trim((string) $file->getClientFilename());

                // Ein Browser schickt immer einen Namen mit. Fehlt er, ist die Anfrage
                // von Hand gebaut, und ohne Namen ließe sich der Anhang später weder
                // zuordnen noch sinnvoll herunterladen. Die Prüfung stand vorher nur
                // in der Kopie in SongLibraryController und gilt jetzt für jeden Weg.
                if ($clientFilename === '') {
                    $error ??= 'Dateiname fehlt.';
                    continue;
                }

                if ($rename !== null) {
                    $clientFilename = $rename($clientFilename);
                }

                $columns = [
                    'entity_type'   => $entityType,
                    'entity_id'     => $entityId,
                    'filename'      => self::storedName($clientFilename),
                    'original_name' => self::originalName($clientFilename),
                    'mime_type'     => UploadValidator::normalizeMimeType($mimeType),
                    'file_size'     => $size,
                ];

                if ($extraColumns !== null) {
                    $columns = array_merge($columns, $extraColumns($size, $mimeType));
                }

                $ids[] = $this->createOnDisk($columns, $tempPath);
                $stored++;
            } finally {
                if ($ownsTempFile) {
                    @unlink($tempPath);
                }
            }
        }

        return ['stored' => $stored, 'error' => $error, 'ids' => $ids];
    }

    /**
     * Erst die Datei, dann die Zeile: Scheitert die Zeile, wird die eben
     * abgelegte Datei wieder entfernt - es bleibt weder eine Zeile ohne Datei
     * noch eine verwaiste Datei zurück.
     *
     * @param array<string, mixed> $columns
     */
    private function createOnDisk(array $columns, string $sourcePath): int
    {
        $stored = $this->store->store($sourcePath);

        try {
            $attachment = Attachment::create(array_merge($columns, [
                'storage_driver' => Attachment::DRIVER_LOCAL,
                'storage_path' => $stored['storage_path'],
                'sha256' => $stored['sha256'],
            ]));
        } catch (\Throwable $exception) {
            $this->store->deleteFile(Attachment::DRIVER_LOCAL, $stored['storage_path']);
            throw $exception;
        }

        return (int) $attachment->id;
    }

    /**
     * Die Datei, aus der abgelegt wird, und ob sie eine eigene Kopie ist.
     *
     * Ein echter Upload liegt schon als Datei vor (PHP legt ihn in /tmp ab);
     * dann wird direkt von dort abgelegt, ohne zweite Kopie. Nur ein reiner
     * Stream ohne Datei dahinter wird in eine temporäre Datei kopiert.
     *
     * @return array{0: string, 1: bool}
     */
    private static function sourceFileOf(UploadedFileInterface $file): array
    {
        $uri = $file->getStream()->getMetadata('uri');
        if (is_string($uri) && $uri !== '' && is_file($uri)) {
            return [$uri, false];
        }

        return [self::copyToTempFile($file), true];
    }

    /**
     * Kopiert den Upload stückweise in eine temporäre Datei. Wird nicht alles
     * geschrieben (volle Platte), bricht es ab, statt eine abgeschnittene Datei
     * mit passender Prüfsumme abzulegen.
     */
    private static function copyToTempFile(UploadedFileInterface $file): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'attachment-');
        if ($tempPath === false) {
            throw new \RuntimeException('Could not create temporary upload file.');
        }

        $target = fopen($tempPath, 'wb');
        if ($target === false) {
            @unlink($tempPath);
            throw new \RuntimeException('Could not open temporary upload file.');
        }

        try {
            $stream = $file->getStream();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            while (!$stream->eof()) {
                $chunk = $stream->read(1 << 20);
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('Could not write temporary upload file.');
                }
            }
        } catch (\Throwable $exception) {
            fclose($target);
            @unlink($tempPath);
            throw $exception;
        }
        fclose($target);

        return $tempPath;
    }

    /**
     * Der Name, unter dem der Anhang abgelegt wird: Zufallspräfix gegen
     * Kollisionen, dahinter der gekürzte Name des Hochladenden.
     *
     * Öffentlich, weil FinanceController, SongLibraryController und
     * TaskController ihren Upload noch selbst abwickeln und sonst jeder seine
     * eigene - bisher fehlende - Kürzung bräuchte. Solange sie nicht auf
     * storeUploads() umgestellt sind, ist das hier die eine Stelle, die das
     * Namensschema und die Spaltenbreite kennt.
     */
    public static function storedName(string $clientFilename): string
    {
        return bin2hex(random_bytes(16)) . '_' . self::shortenName(
            $clientFilename,
            self::NAME_MAX_LENGTH - self::STORED_NAME_PREFIX_LENGTH
        );
    }

    /**
     * Der Name, wie ihn die Oberfläche zeigt und der Download trägt - gekürzt
     * auf die Spaltenbreite, siehe storedName().
     */
    public static function originalName(string $clientFilename): string
    {
        return self::shortenName($clientFilename, self::NAME_MAX_LENGTH);
    }

    /**
     * Kürzt einen Dateinamen auf die Spaltenbreite und behält dabei das Suffix.
     *
     * Der Name kommt vom Hochladenden und ist beliebig lang; ungekürzt lehnt
     * MySQL den Datensatz ab und der Upload endet in einer Fehlerseite statt in
     * einem gespeicherten Anhang. Das Suffix bleibt stehen, weil sich sonst
     * weder der Dateityp ablesen noch die Datei nach dem Herunterladen öffnen
     * lässt.
     */
    private static function shortenName(string $name, int $maxLength): string
    {
        if (mb_strlen($name) <= $maxLength) {
            return $name;
        }

        $suffix = '';
        $dotPosition = mb_strrpos($name, '.');
        if ($dotPosition !== false && $dotPosition > 0) {
            $candidate = mb_substr($name, $dotPosition);
            // Ein "Suffix" von halber Namenslänge ist keines, sondern ein Punkt
            // mitten im Namen. Es abzuschneiden wäre schlimmer als es zu verlieren.
            if (mb_strlen($candidate) <= self::MAX_EXTENSION_LENGTH + 1) {
                $suffix = $candidate;
            }
        }

        $baseLength = max(1, $maxLength - mb_strlen($suffix));

        return mb_substr($name, 0, $baseLength) . $suffix;
    }

    /**
     * Löscht einen einzelnen Anhang der Entität. Gibt false zurück, wenn es ihn
     * dort nicht gibt (falsche Entität oder bereits gelöscht).
     */
    public function deleteForEntity(string $entityType, int $entityId, int $attachmentId): bool
    {
        return $this->deleteWhere(
            Attachment::query()
                ->where('entity_type', $entityType)
                ->where('entity_id', $entityId)
                ->whereKey($attachmentId)
        ) > 0;
    }

    /**
     * Löscht mehrere Anhänge einer Entität und gibt zurück, wie viele es wirklich
     * waren. IDs fremder Entitäten bleiben dabei unberührt - die Liste kommt aus
     * einem Formular und sagt nichts darüber, wem ein Anhang gehört.
     *
     * @param list<int> $attachmentIds
     */
    public function deleteManyForEntity(string $entityType, int $entityId, array $attachmentIds): int
    {
        if ($attachmentIds === []) {
            return 0;
        }

        return $this->deleteWhere(
            Attachment::query()
                ->where('entity_type', $entityType)
                ->where('entity_id', $entityId)
                ->whereKey($attachmentIds)
        );
    }

    /**
     * Räumt alle Anhänge mehrerer Entitäten ab. Nötig, weil `attachments`
     * polymorph ist und keinen Fremdschlüssel hat: Löscht die Datenbank eine
     * Zeile per Kaskade weg, bleiben ihre Anhänge sonst unerreichbar liegen.
     *
     * @param list<int> $entityIds
     */
    public function deleteAllForEntities(string $entityType, array $entityIds): int
    {
        if ($entityIds === []) {
            return 0;
        }

        return $this->deleteWhere(
            Attachment::query()
                ->where('entity_type', $entityType)
                ->whereIn('entity_id', $entityIds)
        );
    }

    /**
     * Für Controller, die den Anhang schon geladen und geprüft haben
     * (Kassabuch-Sperre, Aufgabenrecht). Entfernt Zeile und Datei.
     */
    public function deleteAttachment(Attachment $attachment): void
    {
        $this->deleteWhere(Attachment::query()->whereKey((int) $attachment->id));
    }

    /**
     * Erst die Zeilen, dann die Dateien: Bricht es dazwischen ab, bleibt
     * höchstens eine verwaiste Datei liegen - nie eine Zeile, die auf eine
     * fehlende Datei zeigt. Query-Builder-Löschungen feuern keine
     * Model-Events, deshalb räumt der Dienst die Platte selbst auf.
     *
     * @param \Illuminate\Database\Eloquent\Builder<Attachment> $query
     */
    private function deleteWhere(\Illuminate\Database\Eloquent\Builder $query): int
    {
        $deleted = 0;
        $query->select(['id'])
            ->chunkById(self::DELETE_CHUNK_SIZE, function ($chunk) use (&$deleted): void {
                $ids = $chunk->pluck('id')->map(static fn ($id): int => (int) $id)->all();

                // Ablageort unter Zeilensperre nachlesen und im selben Zug
                // löschen: Ein gleichzeitig laufender Umzug kann die Zeile
                // sonst zwischen Lesen und Löschen auf `local` umschreiben,
                // und seine Datei bliebe verwaist zurück. Mit der Sperre wartet
                // sein UPDATE, trifft danach keine Zeile mehr und räumt die
                // eigene Datei wieder weg.
                $rows = DB::connection()->transaction(static function () use ($ids, &$deleted) {
                    $rows = Attachment::query()
                        ->whereKey($ids)
                        ->lockForUpdate()
                        ->get(['id', 'storage_driver', 'storage_path']);
                    $deleted += Attachment::query()->whereKey($ids)->delete();

                    return $rows;
                });

                $files = [];
                foreach ($rows as $row) {
                    $files[] = [(string) $row->storage_driver, $row->storage_path];
                }
                $this->removeFiles($files);
            });

        return $deleted;
    }

    /**
     * Entfernt Dateien erst, wenn ihre Zeilen sicher weg sind:
     * - innerhalb von deferringFileDeletes(): gesammelt bis zu dessen Ende,
     * - sonst über den Transaktionsmanager nach dem Commit der äußersten
     *   Transaktion (ohne offene Transaktion sofort, bei Rollback gar nicht),
     * - ohne Manager (Tests mit eigener Verbindung, CLI ohne Container) sofort.
     *
     * @param list<array{0: string, 1: ?string}> $files
     */
    private function removeFiles(array $files): void
    {
        if ($files === []) {
            return;
        }
        if ($this->deferredFiles !== null) {
            array_push($this->deferredFiles, ...$files);

            return;
        }

        $remove = function () use ($files): void {
            $this->store->deleteFiles($files);
        };

        try {
            DB::connection()->afterCommit($remove);
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'Transactions Manager has not been set.') {
                throw $exception;
            }
            $remove();
        }
    }

    /**
     * Für Löschungen innerhalb einer Transaktion: `$work` umschließt die ganze
     * Transaktion. Die Dateien werden erst entfernt, wenn `$work` erfolgreich
     * zurückkehrt - wirft es, rollt die Datenbank die Zeilen zurück, und ihre
     * Dateien bleiben liegen. Ohne diesen Rahmen wären die Dateien schon weg,
     * während die Zeilen wiederkämen, und jeder Abruf endete im 404.
     *
     * @template TResult
     * @param \Closure(): TResult $work
     * @return TResult
     */
    public function deferringFileDeletes(\Closure $work): mixed
    {
        if ($this->deferredFiles !== null) {
            return $work();
        }

        $this->deferredFiles = [];
        try {
            $result = $work();
            $files = $this->deferredFiles ?? [];
        } finally {
            $this->deferredFiles = null;
        }

        $this->store->deleteFiles($files);

        return $result;
    }
}
