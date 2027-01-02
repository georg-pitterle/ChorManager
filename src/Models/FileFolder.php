<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Ordner der Dateiverwaltung. Ohne `parent_id` ist es ein Teamordner: nur dort
 * gilt ein Kontingent, und nur dort legt jemand mit "Dateiverwaltung verwalten"
 * neue Wurzeln an.
 *
 * Der Papierkorb ist `deleted_at` (SoftDeletes). Landet ein Ordner darin, bleiben
 * seine Unterordner und Dateien unverändert - sie sind über den Vorfahren
 * unerreichbar und kommen mit ihm zurück.
 */
class FileFolder extends Model
{
    use SoftDeletes;

    protected $table = 'file_folders';

    protected $fillable = [
        'parent_id',
        'name',
        'quota_bytes',
        'created_by',
        'deleted_by',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'quota_bytes' => 'integer',
        'created_by' => 'integer',
        'deleted_by' => 'integer',
    ];

    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * Der Ordner darüber - auch dann, wenn er im Papierkorb liegt.
     *
     * `withTrashed()` ist hier keine Bequemlichkeit, sondern die Bedingung
     * dafür, dass die Beziehung nicht lügt: Landet ein Ordner im Papierkorb,
     * bleiben seine Unterordner unverändert stehen (siehe Klassenkommentar),
     * `parent_id` zeigt weiter auf ihn. Ohne `withTrashed()` antwortet so ein
     * Unterordner auf die Frage nach seinem Vorfahren trotzdem mit `null`, und
     * das ist im Dateibereich nicht "weiß nicht", sondern eine Aussage: Ohne
     * Vorfahren ist ein Ordner ein Teamordner (`isRoot()`), und nur dort gilt
     * ein Kontingent und legt jemand mit "Dateiverwaltung verwalten" neue
     * Wurzeln an. Ein begrabener Unterordner stünde damit als Teamordner da.
     *
     * Dieselbe Grenze und dieselbe Begründung wie bei `StoredFile::folder()`
     * und `FileVersion::file()`, die beide aus genau diesem Grund
     * `withTrashed()` tragen: Die Zugehörigkeit ist Struktur, die Löschung ein
     * eigenes Merkmal daneben. Auch `FileAccessService::folderTree()` liest den
     * Baum über `FileFolder::withTrashed()` und führt die Löschung als eigenes
     * Feld - es umgeht diese Beziehung bisher, statt sich auf sie zu stützen.
     *
     * Die Freigaben gehen bewusst den anderen Weg: `FileShare::file()` und
     * `FileFolderShare::folder()` bleiben ohne `withTrashed()`, denn eine
     * Freigabe auf ein gelöschtes Ziel soll leer bleiben und nicht in den
     * Papierkorb führen.
     *
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<StoredFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(StoredFile::class, 'folder_id');
    }

    /** @return HasMany<FileFolderShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(FileFolderShare::class, 'folder_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->select(User::qualifiedListColumns());
    }
}
