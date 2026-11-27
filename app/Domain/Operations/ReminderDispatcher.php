<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Users\UserStatus;
use App\Models\OperationalTask;
use App\Models\User;
use App\Notifications\TaskReminderNotification;
use App\Services\Telegram\TelegramNotifier;
use App\Services\WebPushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The task reminder engine.
 *
 * A reminder is not "a notification row exists". It is a sequence with three
 * distinct moments, and each one is recorded so the next run can tell them
 * apart:
 *
 *   1. **Initial** — `reminder_at` has arrived and nothing was sent yet.
 *      Records `reminder_sent_at`.
 *   2. **Technical retry** — sent, but the device never acknowledged receipt.
 *      Retried with a five-minute interval (`reminder_sent_at` is moved to the
 *      last attempt, `reminder_attempts` counts them).
 *   3. **Second reminder** — the device acknowledged receipt but the person
 *      did not dismiss the task. Sent once, ten minutes after the
 *      acknowledgement, recorded in `reminder_second_sent_at`.
 *
 * A dismissal (`reminder_dismissed_at`) stops all three. A completed or
 * cancelled task stops all three. No path marks reception on the service's
 * acceptance of the push: `reminder_received_at` is written only by the device
 * acknowledgement endpoint.
 */
final class ReminderDispatcher
{
    public const RETRY_AFTER_MINUTES = 5;

    public const SECOND_AFTER_MINUTES = 10;

    /**
     * Maximum number of technical retries when a device never acknowledges
     * receipt (e.g. a user with Push enabled in preferences but no active
     * browser subscription or permanently offline device). Twelve retries at
     * five-minute intervals gives one full hour before settling.
     */
    public const MAX_RETRY_ATTEMPTS = 12;

    /**
     * How long a reservation is considered owned by a live worker.
     *
     * After this, a reservation without an in-app notification is treated as
     * "the worker never sent anything" and can be claimed again. With one, the
     * stage is settled: the user-visible reminder exists, and the Push outcome
     * is unknown rather than retried — which is the only way to keep the second
     * notice unique.
     */
    public const DELIVERY_LEASE_MINUTES = 5;

    public function __construct(
        private readonly WebPushService $push,
        private readonly TelegramNotifier $telegram,
    ) {}

    /**
     * @return int Number of reminders sent in this run.
     */
    public function dispatchDue(): int
    {
        $now = now();
        $retryBefore = $now->copy()->subMinutes(self::RETRY_AFTER_MINUTES);
        $secondBefore = $now->copy()->subMinutes(self::SECOND_AFTER_MINUTES);
        $dispatched = 0;

        $candidates = OperationalTask::query()
            ->where('status', TaskStatus::Pending->value)
            ->whereNotNull('reminder_at')
            ->where('reminder_at', '<=', $now)
            ->whereNull('reminder_dismissed_at')
            ->whereNull('completed_at')
            ->whereNull('cancelled_at')
            ->whereRaw(
                '(reminder_sent_at IS NULL'
                .' OR (reminder_received_at IS NULL AND reminder_attempts < ? AND reminder_sent_at <= ?)'
                .' OR (reminder_received_at IS NOT NULL AND reminder_second_sent_at IS NULL AND reminder_received_at <= ?))',
                [self::MAX_RETRY_ATTEMPTS, $retryBefore, $secondBefore],
            )
            ->orderBy('id')
            // A cursor, not `get()`: the candidate set is unbounded and a large
            // backlog should be streamed instead of hydrated whole.
            ->cursor();

        foreach ($candidates as $candidate) {
            $claim = $this->claim($candidate->id, $now, $retryBefore, $secondBefore);

            if ($claim === null) {
                continue;
            }

            $task = OperationalTask::query()->find($claim['id']);

            // A dismissal or completion may have arrived between the claim and
            // this line. It wins: nothing is sent and the reservation is released.
            if ($task === null
                || $task->status !== TaskStatus::Pending
                || $task->completed_at !== null
                || $task->cancelled_at !== null
                || $task->reminder_dismissed_at !== null) {
                $this->clearDelivery($claim['token']);

                continue;
            }

            $assignee = $task->assignee;

            if (! $assignee instanceof User || $assignee->status !== UserStatus::Active) {
                // Preserved behaviour: a task whose assignee is inactive still
                // settles its stage, so it is not retried forever.
                Log::info('Task reminder skipped: no active assignee', [
                    'task_id' => $task->id,
                    'stage' => $claim['stage'],
                ]);

                $this->finalize($claim, $task, $now);

                continue;
            }

            // The in-app row and the "internal reminder written" marker are one
            // unit. Both are local database writes, so a transaction is cheap and
            // it removes the only way this stage could be retried after the
            // notification already existed: if the marker cannot be written, the
            // notification is rolled back with it and the next run writes both
            // again. No duplicate reaches the person.
            try {
                DB::transaction(function () use ($assignee, $task, $claim, $now): void {
                    // Only the `initial` stage creates an inbox row. A technical
                    // retry and the second reminder are Push-only: the person
                    // already has the visible reminder, and writing another row
                    // for the same task would duplicate it.
                    //
                    // The stage marker is written for every stage either way:
                    // it is what tells the next run (and a worker that resumes
                    // after a crash) that this stage already happened. `in_app`
                    // only gates the optional inbox row, never the marker.
                    if ($claim['stage'] === 'initial'
                        && $assignee->notificationPreference('in_app')) {
                        $assignee->notify(new TaskReminderNotification($task));
                    }

                    $this->markInternal($claim['token'], $now);
                });
            } catch (ReminderDeliveryLost $e) {
                // Another worker owns the reservation now. This worker's
                // transaction rolled the notification back, and it must not
                // touch (clear or update) the reservation that is no longer its
                // own. No Push follows this branch.
                Log::warning('Task reminder reservation lost before the internal marker; nothing sent', [
                    'task_id' => $task->id,
                    'stage' => $claim['stage'],
                ]);

                continue;
            } catch (\Throwable $e) {
                $this->clearDelivery($claim['token']);

                Log::error('Task reminder notification could not be written; delivery released', [
                    'task_id' => $task->id,
                    'stage' => $claim['stage'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            // The Push call is network I/O and stays outside every transaction.
            //
            // Telegram is attempted after the Push outcome, independently. A
            // Push failure must not silence the opt-in Telegram notice, and a
            // Telegram failure must not turn a delivered Push into a retry.
            $pushFailed = false;

            try {
                $this->sendPush($task, $claim['stage']);
            } catch (\Throwable $e) {
                // The internal reminder is already durable. The external outcome
                // is now unknown: it is not retried here, and the reservation is
                // settled by the lease instead of pretending the push never left.
                Log::error('Task reminder push outcome unknown; internal reminder kept', [
                    'task_id' => $task->id,
                    'stage' => $claim['stage'],
                    'error' => $e->getMessage(),
                ]);

                $pushFailed = true;
            }

            $this->sendTelegramReminder($task, $claim['stage']);

            if ($pushFailed) {
                continue;
            }

            $this->finalize($claim, $task, $now);
            $dispatched++;
        }

        return $dispatched;
    }

    /**
     * Reserve one reminder stage on a task, under the row lock.
     *
     * The transaction only re-reads the row, settles an abandoned reservation
     * and writes the new one. It performs no I/O, so a slow push cannot block
     * another worker, and "who sends this stage" is still serialised by the lock.
     *
     * @return array{id: int, stage: string, token: string}|null
     */
    private function claim(int $id, Carbon $now, Carbon $retryBefore, Carbon $secondBefore): ?array
    {
        $token = bin2hex(random_bytes(16));

        return DB::transaction(function () use ($id, $token, $now, $retryBefore, $secondBefore): ?array {
            // The row is re-read under a lock: the candidate list was built
            // before the transaction, and two workers (or a notifier and a
            // dismissal) can change the same task in between.
            $task = OperationalTask::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if ($task === null
                || $task->status !== TaskStatus::Pending
                || $task->completed_at !== null
                || $task->cancelled_at !== null
                || $task->reminder_dismissed_at !== null) {
                return null;
            }

            if ($this->settleAbandonedDelivery($task, $now)) {
                return null;
            }

            // Another worker's reservation is still inside its lease.
            if ($task->reminder_delivery_token !== null) {
                return null;
            }

            if ($task->reminder_sent_at === null) {
                $stage = 'initial';
            } elseif ($task->reminder_received_at === null) {
                if ($task->reminder_attempts >= self::MAX_RETRY_ATTEMPTS
                    || $task->reminder_sent_at->gt($retryBefore)) {
                    return null;
                }

                // Push desactivado: no hay nada que reintentar por Push y el
                // aviso inicial ya quedó registrado. Se devuelve null para no
                // reabrir una etapa `initial` (que reenviaría el aviso interno
                // y reiniciaría el contador en cada ejecución).
                if ($task->assignee instanceof User
                    && ! $task->assignee->notificationPreference('push')) {
                    return null;
                }

                $stage = 'retry';
            } elseif ($task->reminder_second_sent_at === null
                && $task->reminder_received_at->lte($secondBefore)) {
                // Igual que en el reintento: con Push desactivado no se crea
                // una nueva etapa Push. Si la recepción venía de un Push previo,
                // apagar el canal detiene el segundo recordatorio.
                if ($task->assignee instanceof User
                    && ! $task->assignee->notificationPreference('push')) {
                    return null;
                }

                $stage = 'second';
            } else {
                return null;
            }

            $task->forceFill([
                'reminder_delivery_stage' => $stage,
                'reminder_delivery_token' => $token,
                'reminder_delivery_started_at' => $now,
                'reminder_delivery_internal_at' => null,
            ])->save();

            return ['id' => $task->id, 'stage' => $stage, 'token' => $token];
        });
    }

    /**
     * Resolve a reservation left behind by a worker that stopped mid-delivery.
     *
     * Returns true when the stage was settled here and must not be claimed again
     * in this run.
     */
    private function settleAbandonedDelivery(OperationalTask $task, Carbon $now): bool
    {
        if ($task->reminder_delivery_token === null) {
            return false;
        }

        // The owner is still inside its lease.
        if ($task->reminder_delivery_started_at !== null
            && $task->reminder_delivery_started_at->gt($now->copy()->subMinutes(self::DELIVERY_LEASE_MINUTES))) {
            return true;
        }

        $stage = $task->reminder_delivery_stage;

        if ($task->reminder_delivery_internal_at !== null && $stage !== null) {
            // The user-visible reminder was written. The Push may or may not
            // have left; settling the stage is what keeps the second notice
            // unique and the retry cadence honest.
            $this->writeMarker($task, $stage, $task->reminder_delivery_internal_at);

            Log::warning('Task reminder abandoned after internal delivery; external outcome unknown', [
                'task_id' => $task->id,
                'stage' => $stage,
            ]);

            $task->forceFill($this->emptyDelivery())->save();

            return true;
        }

        // Nothing was delivered: the reservation can be claimed again.
        $task->forceFill($this->emptyDelivery())->save();

        return false;
    }

    private function markInternal(string $token, Carbon $at): void
    {
        $updated = DB::table('operational_tasks')
            ->where('reminder_delivery_token', $token)
            ->update(['reminder_delivery_internal_at' => $at]);

        // Exactly the live reservation, or nothing at all. A token mismatch
        // means this worker paused long enough for the lease to expire and for
        // another worker to take the stage: writing the marker anyway would let
        // this worker continue to Push a reminder somebody else is already
        // delivering, and the second notice would stop being unique.
        if ($updated !== 1) {
            throw ReminderDeliveryLost::claimChanged();
        }
    }

    private function clearDelivery(string $token): void
    {
        DB::table('operational_tasks')
            ->where('reminder_delivery_token', $token)
            ->update($this->emptyDelivery());
    }

    /**
     * @param  array{id: int, stage: string, token: string}  $claim
     */
    private function finalize(array $claim, OperationalTask $task, Carbon $at): void
    {
        DB::transaction(function () use ($claim, $task, $at): void {
            $fresh = OperationalTask::query()
                ->whereKey($task->id)
                ->lockForUpdate()
                ->first();

            if ($fresh === null
                || $fresh->reminder_delivery_token !== $claim['token']) {
                return;
            }

            $this->writeMarker($fresh, $claim['stage'], $at);
            $fresh->forceFill($this->emptyDelivery())->save();
        });
    }

    /**
     * Write the durable "this stage happened" marker.
     *
     * `reminder_sent_at` is the moment the attempt started, not the moment the
     * process happened to finish: the five-minute retry interval is measured
     * from it.
     */
    private function writeMarker(OperationalTask $task, string $stage, Carbon $at): void
    {
        if ($stage === 'second') {
            $task->forceFill([
                'reminder_second_sent_at' => $task->reminder_second_sent_at ?? $at,
            ])->save();

            return;
        }

        $task->forceFill([
            'reminder_sent_at' => $at,
            'reminder_attempts' => $stage === 'initial' ? 0 : (($task->reminder_attempts ?? 0) + 1),
        ])->save();
    }

    /**
     * @return array<string, null>
     */
    private function emptyDelivery(): array
    {
        return [
            'reminder_delivery_stage' => null,
            'reminder_delivery_token' => null,
            'reminder_delivery_started_at' => null,
            'reminder_delivery_internal_at' => null,
        ];
    }

    /**
     * The opt-in Telegram copy of the initial reminder.
     *
     * Only the `initial` stage is mirrored: the five-minute Push retry and the
     * unique second notice remain Push behaviour, and duplicating them in
     * Telegram would page somebody twice for one event. The delivery ledger is
     * keyed by task and stage, so a worker that repeats this line cannot send a
     * second message.
     */
    private function sendTelegramReminder(OperationalTask $task, string $stage): void
    {
        if ($stage !== 'initial') {
            return;
        }

        $assignee = $task->assignee;

        if (! $assignee instanceof User) {
            return;
        }

        try {
            $safeTitle = htmlspecialchars($task->title, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $priority = $task->priority->label();
            $dueHint = $task->due_on !== null
                ? 'Vence: '.$task->due_on->format('d/m/Y')
                : 'Sin fecha límite';

            $buttons = [
                ['text' => '✅ Completar', 'callback_data' => 'task_done:'.(int) $task->id],
                ['text' => '⏰ +15 min', 'callback_data' => 'task_snooze:'.(int) $task->id.':15'],
                ['text' => '⏰ +1 h', 'callback_data' => 'task_snooze:'.(int) $task->id.':60'],
            ];

            $keyboard = [$buttons];
            $appUrl = rtrim((string) config('app.url'), '/');
            if (str_starts_with($appUrl, 'https://')) {
                $keyboard[] = [['text' => '🔗 Abrir tarea', 'url' => $appUrl.'/operacion/tareas/'.(int) $task->id]];
            }

            $this->telegram->notifyPersonalIfEnabled(
                $assignee,
                'telegram_task_reminders',
                'task_reminder',
                "🔔 <b>Recordatorio de tarea</b> · {$priority}\n\n{$safeTitle}\n<i>{$dueHint}</i>",
                'task:'.$task->id.':initial',
                ['inline_keyboard' => $keyboard],
            );
        } catch (\Throwable $e) {
            // Telegram is an additional channel. The internal notification and
            // the Push already happened, so this cannot undo them.
            Log::warning('Task reminder could not be queued for Telegram', [
                'task_id' => $task->id,
                'error_class' => $e::class,
            ]);
        }
    }

    /**
     * The Web Push message for one stage.
     */
    private function sendPush(OperationalTask $task, string $stage): void
    {
        $assignee = $task->assignee;

        if (! $assignee instanceof User) {
            return;
        }

        // Push is optional and personal: the person may have turned it off.
        // The stage still settles (the caller finalizes it), so switching the
        // channel off does not turn the reminder into a retry loop.
        if (! $assignee->notificationPreference('push')) {
            return;
        }

        $priorityLabel = match ($task->priority->value ?? (string) $task->priority) {
            'urgent' => 'Urgente',
            'high' => 'Alta',
            'normal', 'medium' => 'Normal',
            'low' => 'Baja',
            default => null,
        };

        $dueHint = null;
        if ($task->due_on !== null) {
            $today = now()->startOfDay();
            $dueDay = $task->due_on->copy()->startOfDay();
            $dueHint = match (true) {
                $dueDay->lt($today) => 'Vencida desde '.$task->due_on->format('d/m/Y'),
                $dueDay->equalTo($today) => 'Vence hoy',
                default => 'Vence el '.$task->due_on->format('d/m/Y'),
            };
        }

        $baseTitle = match ($stage) {
            'second' => 'Sigue pendiente: recordatorio de tarea',
            'retry' => 'Recordatorio de tarea (reintento)',
            default => 'Recordatorio de tarea',
        };
        $title = $priorityLabel !== null && in_array($priorityLabel, ['Urgente', 'Alta'], true)
            ? "{$baseTitle} · {$priorityLabel}"
            : $baseTitle;

        $body = $dueHint !== null ? "{$task->title}\n{$dueHint}" : $task->title;

        // Its payload carries the signed acknowledgement, dismissal, snooze and
        // completion URLs so the device can act directly from the notification.
        $this->push->sendNotification(
            $assignee,
            $title,
            $body,
            [
                'type' => 'task_reminder',
                'category' => 'tasks',
                'task_id' => $task->id,
                'tag' => 'task-'.(int) $task->id,
                'private_title' => 'Recordatorio de tarea · Consultora DH',
                'private_body' => 'Tienes una tarea operativa pendiente. Toca para verla.',
                // Canonical deep link. Old payloads used
                // `/operacion/tareas?task=ID`; the Vue router redirects
                // those to this path, so both still resolve.
                'url' => '/operacion/tareas/'.(int) $task->id,
            ],
        );

        Log::info('Task reminder sent', [
            'task_id' => $task->id,
            'stage' => $stage,
            'attempt' => $task->reminder_attempts,
        ]);
    }
}
