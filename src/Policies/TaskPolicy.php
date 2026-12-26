<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Task;
use App\Util\SessionRights;

/**
 * Policy for task management authorization.
 *
 * Determines whether a user can create, view, update, or delete tasks
 * within a specific project.
 *
 * Zwei Stufen: Das Recht can_manage_tasks trägt den ganzen Bereich; die
 * Zuständigkeit für eine einzelne Aufgabe trägt deren Seite (canViewTask())
 * und deren Status (canChangeTaskStatus()), sonst nichts.
 */
class TaskPolicy
{
    private bool $canManageTasks;

    private int $userId;

    /**
     * Die Sitzung kommt von außen - siehe
     * tests/Unit/Policies/PoliciesReceiveTheSessionTest.
     *
     * @param array<string, mixed> $session
     */
    public function __construct(array $session)
    {
        $rights = SessionRights::of($session);
        // Auf Wahrheitswert prüfen, nicht strikt auf true - RoleMiddleware
        // liest denselben Schlüssel ebenfalls nur truthy.
        $this->canManageTasks = $rights->has('can_manage_tasks');
        $this->userId = (int) ($session['user_id'] ?? 0);
    }

    /**
     * Check if the user can manage tasks.
     *
     * Ausschlaggebend ist allein das explizite Recht can_manage_tasks -
     * Mitgliederverwaltung ist kein Ersatz dafür, sonst hätten Rollenverwalter
     * still Zugriff auf Projektaufgaben.
     *
     * Die Entscheidung fällt bewusst projektunabhängig: eine eigene
     * Projektmitgliedschaft wird nicht verlangt, weil die Planung eines frisch
     * angelegten Projekts noch keine Mitglieder hat und sonst für niemanden
     * erreichbar wäre.
     */
    public function canManageTasks(): bool
    {
        return $this->canManageTasks;
    }

    /**
     * Darf diese Person die Aufgabe lesen?
     *
     * Zwei Wege: das Recht, oder die eigene Zuständigkeit. Der zweite kam mit
     * Antwort 1C aus Review-Lauf 78 dazu. Bis dahin hing die Aufgabenseite
     * allein am Recht, während das Kalender-Abo jedem Zugewiesenen seine
     * Aufgaben schickte - samt Link, der für diese Personen ins Leere führte.
     *
     * Lesen und - seit Antwort 1A aus Review-Lauf 108 - der Status, siehe
     * canChangeTaskStatus(). Ändern, Kommentieren, Hochladen und Löschen
     * bleiben bei `canManageTasks()`: Wer eine Aufgabe zugewiesen bekommt, hat
     * damit noch keine Hoheit über ihren Zuschnitt.
     *
     * Ohne angemeldete Person lautet die Antwort nein. Sonst öffnete eine
     * Aufgabe mit einer Null in `task_users.user_id` den Zugang für jeden
     * Abruf ohne Sitzung.
     */
    public function canViewTask(Task $task): bool
    {
        if ($this->canManageTasks) {
            return true;
        }

        return $this->isAssignee($task);
    }

    /**
     * Darf diese Person den Status der Aufgabe setzen - sie also abhaken und
     * wieder öffnen?
     *
     * Dieselben zwei Wege wie beim Lesen (Antwort 1A aus Review-Lauf 108). Bis
     * dahin hing jeder Schreibweg am Recht, und eine zugewiesene Person konnte
     * ihre eigene Aufgabe nicht als erledigt melden: Sie sah die Aufgabenseite,
     * las dort ihren Auftrag und musste anschließend jemanden aus der
     * Aufgabenverwaltung bitten, den Haken zu setzen.
     *
     * Der Status ist der einzige Schreibweg, den die Zuständigkeit öffnet.
     * Umbenennen, neu zuweisen, Löschen, Kommentieren und Hochladen bleiben bei
     * canManageTasks(): Sie ändern den Zuschnitt der Aufgabe, und den gibt vor,
     * wer sie vergeben hat. Wie weit der Status selbst reicht, grenzt die
     * Aufgabenseite ab - sie bietet "Als erledigt markieren" und "Wieder
     * öffnen" an. Welchen der vier Werte die Zuständige darüber hinaus setzen
     * darf, bleibt bewusst offen: Es ist der Fortschritt ihrer eigenen Aufgabe,
     * und ein "In Bearbeitung" oder "Blockiert" daran ist dieselbe Aussage wie
     * der Haken, nur früher.
     */
    public function canChangeTaskStatus(Task $task): bool
    {
        if ($this->canManageTasks) {
            return true;
        }

        return $this->isAssignee($task);
    }

    /**
     * Ist die anfragende Person für diese Aufgabe eingetragen?
     *
     * Ohne angemeldete Person nein - sonst stimmte bei einer Aufgabe mit einer
     * Null in `task_users.user_id` die 0 gegen die 0, und jeder Abruf ohne
     * Sitzung käme herein. Die Frage steht an beiden Entscheidungen oben und
     * war dort Zeile für Zeile dieselbe.
     */
    private function isAssignee(Task $task): bool
    {
        if ($this->userId <= 0) {
            return false;
        }

        $userId = $this->userId;

        return $task->assignees->contains(
            static fn ($assignee): bool => (int) $assignee->id === $userId
        );
    }
}
