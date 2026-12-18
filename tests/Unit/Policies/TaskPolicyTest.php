<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Task;
use App\Models\User;
use App\Policies\TaskPolicy;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Zwei Fragen, zwei Antworten: Verwalten darf, wer das Recht hat; lesen
 * zusätzlich, wem die Aufgabe zugewiesen ist.
 *
 * Die zweite Frage kam mit Antwort 1C aus Review-Lauf 78 dazu. Vorher hing
 * die Aufgabenseite allein am Recht, während der Kalender-Feed jedem
 * Zugewiesenen seine Aufgabe schickte - mit einem Link, der ins Leere führte.
 */
final class TaskPolicyTest extends TestCase
{
    public function testManagementRightAlonePermitsManaging(): void
    {
        $this->assertTrue((new TaskPolicy(['can_manage_tasks' => true]))->canManageTasks());
        $this->assertFalse((new TaskPolicy(['can_manage_tasks' => false]))->canManageTasks());
        $this->assertFalse((new TaskPolicy([]))->canManageTasks());
    }

    public function testTheManagementRightAlsoPermitsReadingAnyTask(): void
    {
        $policy = new TaskPolicy(['user_id' => 11, 'can_manage_tasks' => true]);

        $this->assertTrue($policy->canViewTask($this->taskAssignedTo(42)));
    }

    public function testAnAssigneeMayReadTheirTaskWithoutTheManagementRight(): void
    {
        $policy = new TaskPolicy(['user_id' => 42]);

        $this->assertTrue($policy->canViewTask($this->taskAssignedTo(7, 42)));
    }

    public function testSomebodyElseMayNotReadTheTask(): void
    {
        $policy = new TaskPolicy(['user_id' => 99]);

        $this->assertFalse($policy->canViewTask($this->taskAssignedTo(7, 42)));
    }

    /**
     * Ohne angemeldete Person lautet die Antwort nein. Sonst entschiede eine
     * Aufgabe ohne Zuständige über den Zugang, weil 0 gegen 0 stimmte.
     */
    public function testWithoutASessionUserNobodyMayRead(): void
    {
        $policy = new TaskPolicy([]);

        $this->assertFalse($policy->canViewTask($this->taskAssignedTo(0)));
        $this->assertFalse($policy->canViewTask($this->taskWithoutAssignees()));
    }

    /**
     * Antwort 1A aus Review-Lauf 108: Die zuständige Person meldet ihre eigene
     * Aufgabe selbst als erledigt - und öffnet sie wieder. Vorher musste das
     * jemand aus der Aufgabenverwaltung tun, obwohl die Aufgabenseite der
     * zugewiesenen Person seit Lauf 78 ohnehin offensteht.
     */
    public function testAnAssigneeMayChangeTheStatusOfTheirTask(): void
    {
        $policy = new TaskPolicy(['user_id' => 42]);

        $this->assertTrue($policy->canChangeTaskStatus($this->taskAssignedTo(7, 42)));
    }

    public function testTheManagementRightAlsoPermitsChangingAnyStatus(): void
    {
        $policy = new TaskPolicy(['user_id' => 11, 'can_manage_tasks' => true]);

        $this->assertTrue($policy->canChangeTaskStatus($this->taskAssignedTo(42)));
    }

    public function testSomebodyElseMayNotChangeTheStatus(): void
    {
        $policy = new TaskPolicy(['user_id' => 99]);

        $this->assertFalse($policy->canChangeTaskStatus($this->taskAssignedTo(7, 42)));
    }

    /**
     * Dieselbe Null-Falle wie beim Lesen: Ohne angemeldete Person entschiede
     * eine Aufgabe ohne Zuständige über den Schreibweg, weil 0 gegen 0
     * stimmte.
     */
    public function testWithoutASessionUserNobodyMayChangeTheStatus(): void
    {
        $policy = new TaskPolicy([]);

        $this->assertFalse($policy->canChangeTaskStatus($this->taskAssignedTo(0)));
        $this->assertFalse($policy->canChangeTaskStatus($this->taskWithoutAssignees()));
    }

    /**
     * Der Status ist der einzige Schreibweg, den die Zuständigkeit öffnet.
     * Umbenennen, neu zuweisen, löschen, kommentieren und hochladen bleiben
     * beim Recht - geprüft über canManageTasks(), das die Aufgabe gar nicht
     * erst kennt.
     */
    public function testTheAssigneeGetsNoOtherWriteAccess(): void
    {
        $policy = new TaskPolicy(['user_id' => 42]);

        $this->assertTrue($policy->canChangeTaskStatus($this->taskAssignedTo(42)));
        $this->assertFalse($policy->canManageTasks());
    }

    private function taskAssignedTo(int ...$userIds): Task
    {
        $assignees = [];
        foreach ($userIds as $userId) {
            $user = new User();
            $user->setRawAttributes(['id' => $userId], true);
            $assignees[] = $user;
        }

        $task = new Task();
        $task->setRawAttributes(['id' => 5, 'name' => 'Programmhefte holen'], true);
        $task->setRelation('assignees', new Collection($assignees));

        return $task;
    }

    private function taskWithoutAssignees(): Task
    {
        $task = new Task();
        $task->setRawAttributes(['id' => 5, 'name' => 'Programmhefte holen'], true);
        $task->setRelation('assignees', new Collection());

        return $task;
    }
}
