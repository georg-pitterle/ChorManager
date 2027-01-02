<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Comment extends Model
{
    protected $table = 'comments';
    public $timestamps = false; // We define created_at and updated_at explicitly or manage them

    protected $fillable = [
        'entity_type',
        'entity_id',
        'user_id',
        'comment',
        'is_private',
        'created_at',
        'updated_at'
    ];

    protected $casts = [
        'is_private' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Der Verfasser der Notiz - nur mit den Listenspalten.
     *
     * Die Notizen gehen samt Verfasser unverändert in die Vorlagen
     * (`events/detail.twig`, `partials/comments.twig`), und die lesen davon Vor-
     * und Nachnamen. Geladen wurde trotzdem die ganze Zeile samt Passwort-Hash -
     * dieselbe Lücke, die Lauf 74 an `UserQuery::findIncludingArchived()` und Lauf
     * 67 an der Personenauswahl des Sponsorings geschlossen hat. `User::$hidden`
     * hält den Hash nur aus `toArray()` heraus, nicht aus einem
     * `{{ note.user.password }}`.
     *
     * Die Auswahl steht an der Beziehung und nicht an den Aufrufern: `CommentQuery`
     * lädt sie für die Terminseite, `TaskController` über `comments.user` für die
     * Aufgabenseite, und beide zeigen dieselbe Vorlage. Zwei Stellen für dieselbe
     * Auswahl wären die Abschrift, die beim nächsten Eingriff auseinanderläuft.
     * `id` bleibt in der Auswahl, sonst fände das Eager Loading seine Zeilen nicht
     * mehr.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->select(User::qualifiedListColumns());
    }

    /**
     * Die neueste zuerst, `id` bricht den Gleichstand: `comments.created_at` steht
     * auf Sekunden genau, und zwei Notizen aus derselben Sekunde sind keine
     * Ausnahme. Ohne den zweiten Schlüssel wechselt ihre Reihenfolge zwischen zwei
     * Aufrufen - MySQL gibt sie dann in Index-Reihenfolge heraus, also gerade
     * andersherum als gewollt.
     *
     * Die Reihenfolge steht hier und nicht an den Aufrufern: `HasEntityComments`
     * hatte den Zweitschlüssel, die handgeschriebenen Abfragen im EventController
     * nicht (Review-Lauf 119). Beide lesen sie jetzt von hier.
     *
     * @param Builder<Comment> $query
     * @return Builder<Comment>
     */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    /**
     * Sichtbare Notizen: alle öffentlichen und die eigenen privaten. Eine
     * private Notiz gehört nur der Person, die sie geschrieben hat - ohne
     * angemeldete Person ist deshalb nur der öffentliche Teil sichtbar.
     *
     * @param Builder<Comment> $query
     * @return Builder<Comment>
     */
    public function scopeVisibleTo(Builder $query, ?int $userId): Builder
    {
        return $query->where(function (Builder $grouped) use ($userId): void {
            $grouped->where('is_private', false);

            if ($userId !== null && $userId > 0) {
                $grouped->orWhere(function (Builder $own) use ($userId): void {
                    $own->where('is_private', true)->where('user_id', $userId);
                });
            }
        });
    }
}
