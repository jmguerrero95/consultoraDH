<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Operations\Actions\CancelTask;
use App\Domain\Operations\Actions\CompleteTask;
use App\Domain\Operations\Actions\ReassignTask;
use App\Domain\Operations\OperationNotApplicable;
use App\Domain\Operations\TaskAssignee;
use App\Domain\Operations\TaskPriority;
use App\Domain\Operations\TaskStatus;
use App\Domain\Operations\TaskSubject;
use App\Http\Controllers\Controller;
use App\Jobs\SendWebPushNotification;
use App\Models\OperationalTask;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TaskController extends Controller
{
    public function __construct(
        private readonly CompleteTask $completer,
        private readonly CancelTask $canceller,
        private readonly ReassignTask $reassigner,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * One task for the deep-link detail screen.
     *
     * The paginated list (`index`, 25 rows) is never used to look up a
     * single id: a task outside the first page would never be found. The
     * route is guarded by `tasks.view`; implicit binding 404s an unknown
     * id, and a user without the permission gets a 403 from the `can:`
     * middleware before this runs. No additional scope is applied here -
     * `tasks.view` is the existing authorisation and it is preserved as-is.
     */
    public function show(OperationalTask $task): JsonResponse
    {
        $task->loadMissing(['assignee', 'client']);

        return response()->json($this->present($task));
    }

    public function index(Request $request): JsonResponse
    {
        $query = OperationalTask::query()->with(['assignee', 'client'])->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->string('priority')->toString());
        }
        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->integer('assigned_to'));
        }
        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }

        $tasks = $query->paginate(max(1, min($request->integer('per_page', 20), 100)));

        return response()->json([
            'data' => $tasks->map(fn (OperationalTask $t): array => $this->present($t))->all(),
            'pagination' => [
                'current_page' => $tasks->currentPage(),
                'last_page' => $tasks->lastPage(),
                'per_page' => $tasks->perPage(),
                'total' => $tasks->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'novelty_id' => ['nullable', 'integer', 'exists:client_novelties,id'],
            'document_request_id' => ['nullable', 'integer', 'exists:client_document_requests,id'],
            'contribution_sheet_id' => ['nullable', 'integer', 'exists:contribution_sheets,id'],
            'title' => ['required', 'string', 'max:200'],
            // The database CHECK requires at least one subject. Without this
            // rule the request reaches PostgreSQL and the user gets a 500.
            'description' => [
                'nullable',
                'string',
                'required_without_all:client_id,novelty_id,document_request_id,contribution_sheet_id',
            ],
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'priority' => ['required', 'string', 'in:'.implode(',', array_column(TaskPriority::options(), 'value'))],
            'due_on' => ['nullable', 'date'],
            'reminder_at' => ['nullable', 'date'],
        ]);

        // §R1: an internal task goes to a colleague, never to a portal account.
        try {
            TaskAssignee::assertAssignable(User::query()->findOrFail($data['assigned_to']));
            TaskSubject::assertConsistent($data);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'La cuenta asignada no existe.', 'code' => 'assignee_not_found'], 422);
        } catch (OperationNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], 422);
        }

        $task = OperationalTask::query()->create($data + [
            'status' => TaskStatus::Pending->value,
            'created_by' => $request->user()->id,
        ]);

        $this->audit->record(AuditAction::TaskCreated, $request->user(), [
            'title' => $task->title,
            'assigned_to' => $task->assigned_to,
        ], null, $task);

        if ((int) $task->assigned_to !== (int) $request->user()->id) {
            $dueHint = $task->due_on ? 'Vence el '.$task->due_on->format('d/m/Y') : 'Sin fecha límite';
            SendWebPushNotification::dispatch(
                (int) $task->assigned_to,
                'Nueva tarea asignada',
                "{$task->title}\n{$dueHint}",
                [
                    'type' => 'task_assigned',
                    'category' => 'tasks',
                    'task_id' => (int) $task->id,
                    'tag' => 'task-'.(int) $task->id,
                    'url' => '/operacion/tareas/'.(int) $task->id,
                    'private_title' => 'Nueva tarea asignada · Consultora DH',
                    'private_body' => 'Se te ha asignado una nueva tarea operativa.',
                ],
            );
        }

        return response()->json($this->present($task), 201);
    }

    public function complete(OperationalTask $task, Request $request): JsonResponse
    {
        try {
            $result = $this->completer->handle($task, $request->user());
        } catch (OperationNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->present($result));
    }

    public function cancel(OperationalTask $task, Request $request): JsonResponse
    {
        try {
            $result = $this->canceller->handle($task, $request->user());
        } catch (OperationNotApplicable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }

        return response()->json($this->present($result));
    }

    public function reassign(OperationalTask $task, Request $request): JsonResponse
    {
        $newAssigneeId = $request->integer('assigned_to');

        try {
            $newAssignee = User::query()->findOrFail($newAssigneeId);
            $result = $this->reassigner->handle($task, $newAssignee, $request->user());
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'La cuenta asignada no existe.', 'code' => 'assignee_not_found'], 422);
        } catch (OperationNotApplicable $e) {
            // A refused assignee is bad input (422); a refused state is a conflict (409).
            $esEntrada = in_array($e->reason, ['assignee_not_staff', 'assignee_not_active'], true);

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], $esEntrada ? 422 : 409);
        }

        return response()->json($this->present($result));
    }

    /**
     * The values a task form needs: priorities, statuses, and who it can be assigned to.
     *
     * ## Why the assignees are here
     *
     * "Crear tarea" asked for `Responsable (id)` in a number field. The list of people a task may
     * be assigned to is part of the same form's vocabulary as its priority and its due date, and
     * this endpoint already answered for those — so it answers for this too rather than the form
     * growing a second lookup that would only ever return the same kind of list.
     *
     * `tasks.view` is the permission the route requires, and the list is **active staff only, by
     * name and id**. Naming who may be made responsible for work is what `tasks.view` already
     * discloses through every task row's `assignee_name`; this adds no authority, and it exposes
     * no client account.
     */
    public function vocabulary(Request $request): JsonResponse
    {
        return response()->json([
            'priorities' => TaskPriority::options(),
            'statuses' => TaskStatus::options(),
            'assignees' => User::query()
                ->where('account_type', 'staff')
                // `status = active` through the model's scope — the column is `status`, not
                // `is_active`. A deactivated user cannot sign in to do the task, so offering them
                // as somebody to assign it to would be offering work nobody can pick up.
                ->active()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (User $user): array => [
                    'id' => (int) $user->id,
                    'name' => $user->name,
                ])
                ->values(),
            // The operator signed in, so the form can offer them as the initial responsible party.
            // Only a default: assignment rules are unchanged, and whoever holds `tasks.manage` may
            // still choose somebody else.
            'current_user_id' => $request->user()?->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(OperationalTask $task): array
    {
        return [
            'id' => (int) $task->id,
            'client_id' => $task->client_id,
            'client_name' => $task->client?->fullName(),
            'title' => $task->title,
            'description' => $task->description,
            'assigned_to' => (int) $task->assigned_to,
            'assignee_name' => $task->assignee?->name,
            'priority' => $task->priority->value,
            'priority_label' => $task->priority->label(),
            'status' => $task->status->value,
            'status_label' => $task->status->label(),
            'due_on' => $task->due_on?->format('Y-m-d'),
            'reminder_at' => $task->reminder_at?->toIso8601String(),
            'reminder_sent_at' => $task->reminder_sent_at?->toIso8601String(),
            'completed_at' => $task->completed_at?->toIso8601String(),
            'created_at' => $task->created_at->toIso8601String(),
        ];
    }
}
