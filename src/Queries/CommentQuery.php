<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Comment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Die sichtbaren Notizen einer Entität - für eine wie für viele aus derselben Quelle.
 *
 * Die Beziehung `HasEntityComments::comments()` kennt die angemeldete Person nicht
 * und lässt deshalb jede private Notiz weg. Wo auch die eigenen privaten Notizen
 * gezeigt werden - auf der Terminseite -, braucht es `Comment::visibleTo()`, und
 * genau diese Abfrage stand zweimal von Hand im EventController: einmal für den
 * einen Termin, einmal für die Liste. Beide hatten die Sortierung ohne den
 * Zweitschlüssel aus `Comment::newestFirst()`, den die Beziehung längst hatte
 * (Review-Lauf 119).
 *
 * Einzelfall und Menge stehen hier nebeneinander und teilen sich `base()`;
 * `VisibleEntityNotesFeatureTest` vergleicht ihre Antworten.
 */
class CommentQuery
{
    /**
     * Die sichtbaren Notizen einer einzelnen Entität.
     *
     * @return Collection<int, Comment>
     */
    public function visibleForEntity(string $entityType, int $entityId, int $userId): Collection
    {
        return $this->base($entityType, $userId)
            ->where('entity_id', $entityId)
            ->get()
            ->values();
    }

    /**
     * Dieselbe Frage für mehrere Entitäten, nach `entity_id` geordnet abgelegt.
     * Eine Entität ohne sichtbare Notiz fehlt im Ergebnis - der Aufrufer setzt
     * dort eine leere Sammlung.
     *
     * @param list<int> $entityIds
     * @return array<int, Collection<int, Comment>>
     */
    public function visibleForEntities(string $entityType, array $entityIds, int $userId): array
    {
        if ($entityIds === []) {
            return [];
        }

        $grouped = [];
        foreach ($this->base($entityType, $userId)->whereIn('entity_id', $entityIds)->get() as $comment) {
            $grouped[(int) $comment->entity_id][] = $comment;
        }

        return array_map(
            /** @param list<Comment> $comments */
            static fn (array $comments): Collection => new Collection($comments),
            $grouped
        );
    }

    /** @return Builder<Comment> */
    private function base(string $entityType, int $userId): Builder
    {
        return Comment::with('user')
            ->where('entity_type', $entityType)
            ->visibleTo($userId)
            ->newestFirst();
    }
}
