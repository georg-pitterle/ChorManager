<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    /**
     * Das höchste Hierarchie-Level. Das Rollenformular lässt 0 bis 100 zu, und
     * die Erstinstallation gibt es der Admin-Rolle (AuthController::processSetup).
     * Wer es hält, darf jedes Recht vergeben (RoleController) und fremde
     * Newsletter-Sperren aufheben (NewsletterController::forceUnlock).
     */
    public const MAX_HIERARCHY_LEVEL = 100;

    /**
     * Jedes einzeln setzbare Recht einer Rolle.
     *
     * Die Liste stand vorher nur als Aufzählung in `$fillable`, in `$casts` und
     * ausgeschrieben im SessionAuthService. Wer ein Recht ergänzte, musste alle
     * Stellen treffen. Hier ist sie einmal benannt und ansprechbar - `$fillable`
     * und `casts()` leiten sich daraus ab, ein neues Recht wird also nur noch
     * hier eingetragen.
     *
     * Das Hierarchie-Level gehört bewusst nicht dazu: Es vergibt kein Recht,
     * sondern entscheidet allein, wessen Zuordnungen jemand ändern darf.
     *
     * Ohne `@var list<string>`: Damit verlöre PHPStan die einzelnen Namen und könnte einen
     * vertippten in SessionRights::has() nicht mehr melden.
     */
    public const PERMISSIONS = [
        'can_manage_users',
        'can_manage_roles',
        'can_edit_users',
        'can_manage_attendance_all',
        'can_manage_events',
        'can_manage_project_members',
        'can_read_finances',
        'can_manage_finances',
        'can_manage_master_data',
        'can_manage_sponsoring',
        'can_create_own_sponsorships',
        'can_manage_song_library',
        'can_manage_newsletters',
        'can_manage_mail_queue',
        'can_manage_sheet_archive',
        'can_manage_budget',
        'can_manage_tasks',
        'can_manage_backups',
        'can_manage_files',
        'can_manage_storage',
        'can_manage_own_voice_group',
        'can_assign_own_voice_group_to_project',
        'can_keep_voice_group_lists',
        'can_manage_polls',
        'can_manage_programs',
        'can_manage_grants',
    ];

    /**
     * Vollrechte, die ein kleineres Recht einschließen. Wer die Finanzen
     * verwalten darf, darf sie auch lesen; wer das Sponsoring verwaltet, darf
     * auch eigene Patenschaften anlegen. Die Umkehrung gilt nicht.
     *
     * @var array<string, list<string>>
     */
    public const IMPLIED_PERMISSIONS = [
        'can_manage_finances' => ['can_read_finances'],
        'can_manage_sponsoring' => ['can_create_own_sponsorships'],
    ];

    protected $table = 'roles';
    public $timestamps = false;

    /**
     * Das niedrigste vergebene Hierarchie-Level - der Maßstab dafür, ob ein
     * Mitglied noch etwas hält, das über die reine Mitgliedschaft hinausgeht.
     *
     * Bewusst abgefragt statt auf 0 festgelegt: Die Rollen sind je Installation
     * frei konfigurierbar, und nichts garantiert, dass eine davon auf 0 liegt.
     * Wäre 0 fest verdrahtet, ließe sich in einer Installation mit der
     * niedrigsten Rolle auf 10 überhaupt niemand mehr archivieren.
     *
     * Ohne jede Rolle gilt 0; ein Mitglied ohne Rolle hält dann ebenfalls
     * nichts darüber.
     */
    public static function minimalHierarchyLevel(): int
    {
        return (int) (static::query()->min('hierarchy_level') ?? 0);
    }

    /**
     * Die Stufe dieser Rolle, oder null, wenn die Spalte gar nicht geladen ist.
     *
     * Die eine Stelle, an der die Stufe einer geladenen Zeile gelesen wird, und
     * damit die eine Stelle, an der die Richtung für den Zweifelsfall steht:
     * Ein nicht geladenes Attribut kommt bei Eloquent als `null` zurück und wäre
     * über `$role->hierarchy_level ?? 0` von der Stufe 0 nicht zu unterscheiden.
     * Eine Abfrage mit engerer Spaltenauswahl liest sich damit als Rolle ganz
     * unten - und genau daran hängen zwei Sicherheitsschranken
     * (RoleAssignmentPolicy::outranksActor() und
     * UserEditPolicy::targetOutranksActor()). Nur array_key_exists() hält die
     * fehlende Spalte vom geladenen Leerwert auseinander; die Spalte steht auf
     * `NOT NULL DEFAULT 0`, ein geladenes `null` bleibt deshalb Stufe 0.
     *
     * Was das null bedeutet, entscheidet der Aufrufer. Für die eigene Stufe der
     * angemeldeten Person ist die unterste Stufe die sichere Richtung
     * (SessionAuthService), für die Stufe eines fremden Ziels die oberste
     * (UserEditPolicy). Eine gemeinsame Vorgabe hier wäre für eine der beiden
     * Seiten die falsche.
     */
    public function loadedHierarchyLevel(): ?int
    {
        $attributes = $this->getAttributes();

        if (!array_key_exists('hierarchy_level', $attributes)) {
            return null;
        }

        return (int) $attributes['hierarchy_level'];
    }

    /**
     * Die Rechte kommen aus PERMISSIONS dazu, statt dort ein zweites Mal zu
     * stehen. Sonst wäre ein neues Recht anlegbar, ohne massenzuweisbar zu sein -
     * das Formular schriebe es dann stillschweigend nicht.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'hierarchy_level',
        // Die Gruppe, die dieser Rolle in einer angeschlossenen Anwendung
        // entspricht. Ohne Wert geht die Rolle gar nicht hinaus.
        'external_group',
        ...self::PERMISSIONS,
    ];

    /**
     * Die Rechte sind tinyint(1) und kamen ohne Cast als 1/0 zurück. Ein
     * `$role->can_manage_users === true` wäre damit still falsch gewesen,
     * obwohl das Recht gesetzt ist. Templates prüfen die Rechte auf
     * Wahrheitswert oder über `? '1' : '0'` - beides bleibt unverändert.
     *
     * Als Methode und nicht als `$casts`-Eigenschaft, weil die Liste erst
     * berechnet werden muss: `array_fill_keys()` ist in einem
     * Eigenschafts-Initialisierer nicht erlaubt.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hierarchy_level' => 'integer',
            ...array_fill_keys(self::PERMISSIONS, 'boolean'),
        ];
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_roles', 'role_id', 'user_id')
            ->select(User::qualifiedListColumns());
    }
}
