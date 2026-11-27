<?php

declare(strict_types=1);

namespace App\Domain\Support\Actions;

use App\Domain\Support\Events\SupportConversationCreated;
use App\Domain\Support\Events\SupportMessageCreated;
use App\Domain\Support\Events\SupportReadStateUpdated;
use App\Domain\Support\SupportAttachmentRejected;
use App\Domain\Support\SupportMessageChannel;
use App\Domain\Support\SupportMessageKind;
use App\Domain\Support\SupportMessageSenderKind;
use App\Domain\Users\UserStatus;
use App\Jobs\SendWebPushNotification;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\SupportReadState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Dispatch;

class AppendClientMessage
{
    public function __construct(
        private readonly LinkSupportAttachments $attachments,
    ) {}

    public function execute(SupportConversation $conversation, string $bodyText, ?User $author = null, array $attachmentIds = []): SupportMessage
    {
        if (! $conversation->canReceiveClientMessage()) {
            throw new \DomainException('Conversation cannot receive client messages');
        }

        $result = DB::transaction(function () use ($conversation, $bodyText, $author, $attachmentIds) {
            // Re-read conversation under row lock to ensure authoritative state
            $conversation = SupportConversation::query()
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $conversation->canReceiveClientMessage()) {
                throw new \DomainException('Conversation cannot receive client messages');
            }

            $message = SupportMessage::create([
                'conversation_id' => $conversation->id,
                'author_user_id' => $author?->id,
                'sender_kind' => SupportMessageSenderKind::Client,
                'message_kind' => SupportMessageKind::Message,
                'channel' => SupportMessageChannel::Portal,
                'body_text' => $bodyText,
                'client_visible' => true,
            ]);

            if (! empty($attachmentIds)) {
                // Every attachment must belong to this conversation and have been
                // uploaded by this sender; otherwise the whole message is rejected.
                if ($author === null) {
                    throw new SupportAttachmentRejected;
                }

                $this->attachments->execute($conversation, (int) $message->id, $attachmentIds, $author);
            }

            $wasWaitingStaff = $conversation->isWaitingStaff();

            $conversation->status = $conversation->status->onClientMessage($wasWaitingStaff);
            $conversation->last_message_id = $message->id;
            $conversation->last_message_at = now();
            $conversation->save();

            // If this is the first client message and conversation was waiting_staff,
            // ensure first response SLA is set from queue config
            if ($wasWaitingStaff && $conversation->queue) {
                $this->scheduleFirstResponseSla($conversation);
            }

            // Update client's read state when an authenticated author exists
            if ($author !== null) {
                $readState = SupportReadState::firstOrCreate(
                    ['conversation_id' => $conversation->id, 'user_id' => $author->id],
                    ['last_read_message_id' => $message->id, 'read_at' => now()]
                );
                $readState->update(['last_read_message_id' => $message->id, 'read_at' => now()]);
            }

            // Dispatch broadcast after commit
            DB::afterCommit(function () use ($message, $conversation, $author, $wasWaitingStaff) {
                event(new SupportMessageCreated($message->fresh(['author', 'attachments'])));

                if ($author !== null) {
                    event(new SupportReadStateUpdated($conversation, $author, $message->id));

                    // If this is a new conversation (no previous client messages), also broadcast conversation created
                    if ($wasWaitingStaff && $conversation->origin_channel === SupportMessageChannel::Portal) {
                        event(new SupportConversationCreated($conversation->fresh(['client', 'queue']), $author));
                    }
                }
            });

            return $message->fresh(['attachments']);
        });

        // Notify assigned staff member, or active queue members when unassigned.
        $freshConv = $conversation->fresh(['queue']);
        if ($freshConv !== null) {
            $recipientIds = [];
            if ($freshConv->assigned_to_user_id) {
                $recipientIds = [(int) $freshConv->assigned_to_user_id];
            } elseif ($freshConv->queue) {
                $recipientIds = $freshConv->queue->members()
                    ->whereHas('user', fn ($q) => $q->where('status', UserStatus::Active->value))
                    ->limit(15)
                    ->pluck('user_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
            }

            $queueName = $freshConv->queue?->name ?? 'Soporte';
            $subject = mb_substr((string) ($freshConv->subject ?: "Conversación #{$freshConv->id}"), 0, 90);

            foreach (array_unique($recipientIds) as $staffId) {
                SendWebPushNotification::dispatch(
                    $staffId,
                    "Nuevo mensaje en soporte · {$queueName}",
                    "Conversación #{$freshConv->id} · {$subject}\nEsperando respuesta del equipo.",
                    [
                        'type' => 'support_message',
                        'category' => 'support',
                        'conversation_id' => (int) $freshConv->id,
                        'tag' => 'support-conv-'.(int) $freshConv->id,
                        'url' => "/soporte/{$freshConv->id}",
                        'private_title' => 'Nuevo mensaje de cliente · Soporte',
                        'private_body' => "Tienes un mensaje pendiente en la conversación #{$freshConv->id}.",
                    ],
                );
            }
        }

        return $result;
    }

    private function scheduleFirstResponseSla(SupportConversation $conversation): void
    {
        if ($conversation->queue->first_response_minutes) {
            $conversation->update([
                'first_response_due_at' => now()->addMinutes($conversation->queue->first_response_minutes),
            ]);
        }
    }
}
