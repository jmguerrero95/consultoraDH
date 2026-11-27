<?php

declare(strict_types=1);

namespace App\Domain\Operations\Actions;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Operations\LockedTask;
use App\Domain\Operations\OperationNotApplicable;
use App\Domain\Operations\TaskAssignee;
use App\Jobs\SendWebPushNotification;
use App\Models\OperationalTask;
use App\Models\User;

final class ReassignTask
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function handle(OperationalTask $task, User $newAssignee, User $actor): OperationalTask
    {
        // Checked before the lock so a bad assignee is refused without taking one: the
        // answer does not depend on the task's state.
        TaskAssignee::assertAssignable($newAssignee);

        $previousAssignee = null;

        $result = LockedTask::of(
            (int) $task->id,
            function (OperationalTask $authoritative) use ($newAssignee, $actor, &$previousAssignee): OperationalTask {
                if ($authoritative->status->isTerminal()) {
                    throw OperationNotApplicable::wrongState(
                        $authoritative->status->value,
                        'in_progress',
                    );
                }

                $from = $authoritative->assigned_to;
                $previousAssignee = $from;

                $authoritative->forceFill(['assigned_to' => $newAssignee->id])->save();

                $this->audit->record(AuditAction::TaskReassigned, $actor, [
                    'from' => $from,
                    'to' => $newAssignee->id,
                ], null, $authoritative);

                return $authoritative;
            },
        );

        if ((int) $newAssignee->id !== (int) $actor->id && (int) $previousAssignee !== (int) $newAssignee->id) {
            $dueHint = $result->due_on
                ? 'Vence el '.$result->due_on->format('d/m/Y')
                : 'Sin fecha límite';

            SendWebPushNotification::dispatch(
                (int) $newAssignee->id,
                'Tarea reasignada a tu cargo',
                "{$result->title}\n{$dueHint}",
                [
                    'type' => 'task_reassigned',
                    'category' => 'tasks',
                    'task_id' => (int) $result->id,
                    'tag' => 'task-'.(int) $result->id,
                    'url' => '/operacion/tareas/'.(int) $result->id,
                    'private_title' => 'Tarea reasignada · Consultora DH',
                    'private_body' => 'Tienes una tarea operativa reasignada.',
                ],
            );
        }

        return $result;
    }
}
