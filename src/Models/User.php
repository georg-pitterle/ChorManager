<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class User extends Model
{
    protected $table = 'users';
    public $timestamps = false;

    /**
     * Spalten, die Listenabfragen laden dürfen. Solche Abfragen reichen ihre
     * Modelle unverändert an die View-Schicht durch; der Passwort-Hash hat dort
     * nichts verloren, `last_project_id` ist reiner Sitzungszustand.
     *
     * `id` muss enthalten bleiben, sonst lassen sich die Relationen nicht zuordnen.
     *
     * @var list<string>
     */
    public const LIST_COLUMNS = [
        'id',
        'email',
        'first_name',
        'last_name',
        'is_active',
    ];

    /**
     * Dieselben Spalten mit vorangestelltem Tabellennamen - für die Beziehungen,
     * die auf ein Konto zeigen.
     *
     * Eine Beziehung braucht die qualifizierte Form, weil die
     * `belongsToMany`-Beziehungen über eine Pivot-Tabelle joinen
     * (`Project::users()`, `Role::users()`, `VoiceGroup::users()`,
     * `SubVoice::users()`, `Task::assignees()`). Heute trägt keine dieser
     * Tabellen eine Spalte `id`, `email`, `first_name`, `last_name` oder
     * `is_active`, unqualifiziert ginge also auch - aber eine einzige neue
     * Pivot-Spalte machte daraus ein "Column 'id' in field list is ambiguous",
     * und die Beziehungen sollen nicht in zwei Schreibweisen dastehen. Dieselbe
     * Form wie die Sortierung von `Task::assignees()`.
     *
     * Abgeleitet und nicht ein zweites Mal aufgezählt: LIST_COLUMNS bleibt die
     * eine Stelle, an der steht, was eine Liste laden darf.
     *
     * @return list<string>
     */
    public static function qualifiedListColumns(): array
    {
        return array_values(array_map(
            static fn (string $column): string => 'users.' . $column,
            self::LIST_COLUMNS
        ));
    }

    /**
     * Spalten, die die Detailmasken laden dürfen: alles außer dem Passwort-Hash.
     *
     * Der Unterschied zu LIST_COLUMNS ist der Zweck, nicht die Vorsicht. Eine
     * Liste zeigt je Zeile Name, Adresse und Zustand. Eine Detailmaske zeigt und
     * bearbeitet das ganze Konto und braucht deshalb auch den Kalender-Anschluss,
     * die Kennung in der angeschlossenen Anwendung, die Einladung und die letzte
     * Anmeldung.
     *
     * Was sie nicht braucht, ist der Hash. Bis Lauf 74 lud
     * UserQuery::findIncludingArchived() ihn mit, weil die Grenze "Listen eng,
     * Detailmasken vollständig" lautete - und `$hidden` hält ihn nur aus
     * `toArray()` und `toJson()` heraus, nicht aus einem `{{ user.password }}`.
     * Der Passwortwechsel ist davon unberührt: ProfileController::updatePassword()
     * holt sich das Konto für `password_verify()` selbst.
     *
     * Die Spalten stehen aufgezählt da, statt aus dem Schema abgezogen zu werden:
     * Eine neue Spalte soll eine Entscheidung verlangen und nicht lautlos in die
     * Vorlagen wandern. Dass die Aufzählung samt `password` die Tabelle genau
     * abdeckt, hält
     * UserColumnExposureFeatureTest::testDetailColumnsCoverTheWholeTable() fest.
     *
     * @var list<string>
     */
    public const DETAIL_COLUMNS = [
        'id',
        'email',
        'first_name',
        'last_name',
        'is_active',
        'last_project_id',
        'calendar_task_feed',
        'calendar_task_format',
        'external_uid',
        'last_login_at',
        'invitation_sent_at',
        // Sitzungsgrenze des Kontos (AccountLoginRevocationService). Ein reiner
        // Zeitstempel ohne Geheimnis; die Detailmasken zeigen ihn nicht an.
        'sessions_valid_after',
    ];

    /**
     * Ob und wie die eigenen Aufgaben im abonnierten Kalender ankommen. Die
     * Werte spiegeln das ENUM aus Migration 20260830130000.
     */
    public const CALENDAR_TASK_FEED_NONE = 'none';
    public const CALENDAR_TASK_FEED_COMBINED = 'combined';
    public const CALENDAR_TASK_FEED_SEPARATE = 'separate';

    /** @var list<string> */
    public const CALENDAR_TASK_FEEDS = [
        self::CALENDAR_TASK_FEED_NONE,
        self::CALENDAR_TASK_FEED_COMBINED,
        self::CALENDAR_TASK_FEED_SEPARATE,
    ];

    public const CALENDAR_TASK_FORMAT_EVENT = 'event';
    public const CALENDAR_TASK_FORMAT_TODO = 'todo';

    /** @var list<string> */
    public const CALENDAR_TASK_FORMATS = [
        self::CALENDAR_TASK_FORMAT_EVENT,
        self::CALENDAR_TASK_FORMAT_TODO,
    ];

    protected $fillable = [
        'email',
        'password',
        'first_name',
        'last_name',
        'is_active',
        // Die Kennung in einer angeschlossenen Anwendung. Leer heißt: das
        // Anmeldezeugnis trägt die abgeleitete Form `cm-<id>`.
        'external_uid',
    ];

    /**
     * Zweite Absicherung neben LIST_COLUMNS: Wo ein Nutzer doch einmal mit allen
     * Spalten geladen und danach serialisiert wird, bleibt der Passwort-Hash aus
     * der Ausgabe. Auf `$user->password` wirkt sich das nicht aus - der
     * Login-Abgleich liest die Eigenschaft direkt.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];

    /**
     * `is_active` ist tinyint(1) und kam ohne Cast als 1/0 zurück. Templates
     * prüfen die Spalte auf Wahrheitswert, das bleibt unverändert; neuer Code
     * mit `=== true` liest jetzt aber das, was dasteht.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_active' => 'boolean',
        'last_login_at' => 'datetime',
        'invitation_sent_at' => 'datetime',
    ];

    /**
     * Ab hier werden Anmeldungen erfasst (Migration 20261017120000). Davor sagt
     * ein leeres last_login_at nichts.
     */
    public const ACTIVITY_TRACKED_SINCE = '2026-10-17 00:00:00';

    /**
     * Ob eine Einladung nachweislich noch offen ist: verschickt nach Beginn der
     * Erfassung und seither keine Anmeldung. Ältere Einladungen gelten nie als
     * offen - für sie fehlt der Vergleich, und "offen" wäre geraten.
     */
    public function invitationPending(): bool
    {
        $sentAt = $this->invitation_sent_at;
        if ($sentAt === null || $sentAt->lt(Carbon::parse(self::ACTIVITY_TRACKED_SINCE))) {
            return false;
        }

        $lastLogin = $this->last_login_at;

        return $lastLogin === null || $lastLogin->lt($sentAt);
    }

    /**
     * Ob die Person die App nachweislich nutzt: angemeldet nach der letzten
     * Einladung (oder ganz ohne Einladung). Eine Sammel-Einladung überspringt
     * sie - ein neuer Link zum Passwortsetzen wäre für sie nur verwirrend.
     */
    public function usesApp(): bool
    {
        $lastLogin = $this->last_login_at;
        if ($lastLogin === null) {
            return false;
        }

        $sentAt = $this->invitation_sent_at;

        return $sentAt === null || $lastLogin->gte($sentAt);
    }

    /**
     * Hält eine neue Anmeldung fest - per Passwort oder über "angemeldet
     * bleiben".
     *
     * Als gezielte Abfrage statt über `save()`: Das Modell in der Hand des
     * Aufrufers kann Eingaben tragen, die mit der Anmeldung nichts zu tun haben,
     * und `save()` schriebe sie unbemerkt mit.
     */
    public static function recordLogin(int $userId): void
    {
        self::query()->whereKey($userId)->update(['last_login_at' => Carbon::now()]);
    }

    /**
     * Die Rollen dieser Person, das höchste Hierarchie-Level zuerst, der Name
     * bricht den Gleichstand.
     *
     * Dieselbe Reihenfolge wie die Rollenverwaltung (`RoleController::index()`),
     * und aus demselben Grund absteigend: Wer die Abzeichen eines Mitglieds
     * liest, sucht zuerst das, was es über die Mitgliedschaft hinaus hält.
     *
     * Die Sortierung steht hier und nicht an der Aufrufstelle - gleiche
     * Begründung wie bei `Event::audienceFilters()`: Vorher kam die Beziehung
     * ohne `ORDER BY` zurück, und weder `users/manage.twig` noch
     * `profile/index.twig` sortierten nach. Dieselbe Person konnte ihre
     * Abzeichen auf den beiden Seiten in verschiedener Reihenfolge tragen, und
     * das Hierarchie-Level war daran überhaupt nicht zu erkennen.
     *
     * Die Spalten sind qualifiziert, weil die Beziehung über `user_roles` joint.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id')
            ->orderBy('roles.hierarchy_level', 'desc')
            ->orderBy('roles.name');
    }

    /**
     * Die höchste Stufe, die dieses Mitglied über seine Rollen hält - oder null,
     * sobald eine davon ihre Stufe gar nicht geladen hat.
     *
     * Die eine Stelle für diese Frage. Sie stand zweimal da: einmal in
     * SessionAuthService, das die Stufe beim Anmelden in die Sitzung schreibt,
     * einmal in UserEditPolicy für das Ziel einer Bearbeitung - jede mit eigener
     * Schleife über dieselbe Beziehung. Solange beide Abschriften
     * übereinstimmten, blieb jeder Test grün; aufgefallen ist es erst, als eine
     * davon die nicht geladene Spalte anders deutete als die andere
     * (Review-Lauf 122, Antwort 1a).
     *
     * Ohne jede Rolle gilt Stufe 0 und nicht "unbekannt": Ein Mitglied ohne
     * Rolle hält nichts über die reine Mitgliedschaft hinaus, und genau das ist
     * die Aussage. Eine einzige Rolle ohne geladene Stufe macht die Antwort
     * dagegen unbekannt - das Maximum über eine Menge mit einem fehlenden Glied
     * ist keine Zahl, und die höchste der übrigen Stufen zurückzugeben wäre die
     * stille Untertreibung, gegen die `Role::loadedHierarchyLevel()` gebaut ist.
     *
     * Was das null bedeutet, bleibt bei den Aufrufern - siehe dort.
     *
     * Die Beziehung ist an jeder Aufrufstelle vorgeladen (UserQuery::
     * findForSession(), ::getActiveUsers(), ::findIncludingArchived()), eine
     * zusätzliche Abfrage entsteht nicht.
     */
    public function highestRoleLevel(): ?int
    {
        $highest = 0;

        foreach ($this->roles as $role) {
            $level = $role->loadedHierarchyLevel();

            if ($level === null) {
                return null;
            }

            if ($level > $highest) {
                $highest = $level;
            }
        }

        return $highest;
    }

    /**
     * Aktive Mitglieder, die den Sponsoring-Bereich betreten dürfen - und damit
     * als Zuständige etwas tun können. Ohne eines der beiden Rechte zählt eine
     * eingetragene Zuständigkeit nicht (SponsoringPolicy::assignmentCounts()).
     *
     * @param \Illuminate\Database\Eloquent\Builder<User> $query
     * @return \Illuminate\Database\Eloquent\Builder<User>
     */
    public function scopeWithSponsoringAccess($query)
    {
        return $query
            ->where('is_active', 1)
            ->whereHas('roles', static function ($role): void {
                $role->where('can_manage_sponsoring', 1)->orWhere('can_create_own_sponsorships', 1);
            });
    }

    /**
     * Dieselbe Frage wie scopeWithSponsoringAccess(), nur am geladenen Modell.
     *
     * Gebraucht wird sie dort, wo die Antwort an einem bereits geladenen
     * Mitglied hängt und keine zweite Abfrage wert ist - SponsorResponsibility
     * fasst die Vorgänge eines Sponsors in PHP zusammen.
     *
     * Die Rollen sollten vorab geladen sein (`assignedUser.roles`), sonst holt
     * Eloquent sie je Mitglied nach. Falsch wird die Antwort dadurch nicht, nur
     * teuer.
     *
     * Dass die Regel zweimal formuliert ist - einmal in SQL, einmal hier -, hält
     * SponsoringResponsibilityFeatureTest::testBothFormsOfTheSponsoringAccessRuleAgree()
     * zusammen.
     */
    public function hasSponsoringAccess(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        foreach ($this->roles as $role) {
            if ($role->can_manage_sponsoring || $role->can_create_own_sponsorships) {
                return true;
            }
        }

        return false;
    }

    /** @return BelongsToMany<Project, $this> */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_users', 'user_id', 'project_id');
    }

    /** @return BelongsToMany<VoiceGroup, $this> */
    public function voiceGroups(): BelongsToMany
    {
        return $this->belongsToMany(VoiceGroup::class, 'user_voice_groups', 'user_id', 'voice_group_id')
            ->withPivot('sub_voice_id')
            ->orderBy('voice_groups.id');
    }

    /** @return BelongsToMany<SubVoice, $this> */
    public function subVoices(): BelongsToMany
    {
        return $this->belongsToMany(SubVoice::class, 'user_voice_groups', 'user_id', 'sub_voice_id')
            ->withPivot('voice_group_id')
            ->orderBy('sub_voices.name');
    }

    /** @return HasMany<Attendance, $this> */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'user_id', 'id');
    }

    /** @return HasMany<EventRegistration, $this> */
    public function eventRegistrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class, 'user_id', 'id');
    }

    /** @return HasMany<NewsletterRecipient, $this> */
    public function newsletterRecipients(): HasMany
    {
        return $this->hasMany(NewsletterRecipient::class, 'user_id', 'id');
    }

    /** @return BelongsToMany<Task, $this> */
    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'task_assignees', 'user_id', 'task_id');
    }

    /** @return HasMany<Comment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'user_id', 'id');
    }

    /**
     * Was diese Person getan hat, das Neueste zuerst. `id` bricht den
     * Gleichstand aus demselben Grund wie bei `Task::activities()`.
     *
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'user_id', 'id')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');
    }

    /** @return HasOne<UserMailAccount, $this> */
    public function mailAccount(): HasOne
    {
        return $this->hasOne(UserMailAccount::class, 'user_id', 'id');
    }
}
