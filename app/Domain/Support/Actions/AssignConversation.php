<?php

declare(strict_types=1);

namespace App\Domain\Support\Actions;

use App\Domain\Support\Events\SupportConversationAssigned;
use App\Jobs\SendWebPushNotification;
use App\Models\SupportConversation;
use App\Models\SupportQueueMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Dispatch;

class AssignConversation
{
    public function execute(SupportConversation $conversation, ?User $assignee, User $actor): SupportConversation
    {
        // `null` means unassign, which is a legitimate outcome — the record keeps no
        // assignee rather than keeping a stale one.
        if ($assignee !== null && ($assignee->account_type !== 'staff' || $assignee->status->value !== 'active')) {
            throw new \InvalidArgumentException('Assignee must be an active staff user');
        }

        return DB::transaction(function () use ($conversation, $assignee, $actor) {
            // Re-read conversation under row lock to ensure authoritative state
            $conversation = SupportConversation::query()
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($conversation->isTerminal()) {
                throw new \DomainException('Cannot assign a terminal conversation');
            }

            // Check queue membership unless actor has support.view_all
            if ($assignee !== null && ! $actor->hasPermissionTo('support.view_all')) {
                $isMember = SupportQueueMember::where('queue_id', $conversation->queue_id)
                    ->where('user_id', $assignee->id)
                    ->exists();

                if (! $isMember) {
                    throw new \DomainException('Assignee is not a member of the conversation queue');
                }
            }

            $conversation->assigned_to_user_id = $assignee?->id;
            $conversation->save();

            // Dispatch broadcast after commit
            DB::afterCommit(function () use ($conversation, $assignee, $actor) {
                $fresh = $conversation->fresh(['assignee', 'queue']);
                event(new SupportConversationAssigned($fresh, $assignee, $actor));

                if ($assignee !== null && (int) $assignee->id !== (int) $actor->id) {
                    $queueName = $fresh->queue?->name ?? 'Soporte';
                    $subject = mb_substr((string) ($fresh->subject ?: "Conversación #{$fresh->id}"), 0, 90);

                    SendWebPushNotification::dispatch(
                        (int) $assignee->id,
                        "Conversación asignada · {$queueName}",
                        "Conversación #{$fresh->id} · {$subject}",
                        [
                            'type' => 'support_assigned',
                            'category' => 'support',
                            'conversation_id' => (int) $fresh->id,
                            'tag' => 'support-conv-'.(int) $fresh->id,
                            'url' => "/soporte/{$fresh->id}",
                            'private_title' => 'Conversación asignada · Soporte',
                            'private_body' => "Se te ha asignado la conversación #{$fresh->id}.",
                        ],
                    );
                }
            });

            return $conversation->fresh(['assignee']);
        });
    }
}
