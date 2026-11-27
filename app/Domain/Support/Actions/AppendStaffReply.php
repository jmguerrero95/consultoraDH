<?php

declare(strict_types=1);

namespace App\Domain\Support\Actions;

use App\Domain\Support\Events\SupportMessageCreated;
use App\Domain\Support\Events\SupportReadStateUpdated;
use App\Domain\Support\SupportMessageChannel;
use App\Domain\Support\SupportMessageKind;
use App\Domain\Support\SupportMessageSenderKind;
use App\Domain\Users\UserStatus;
use App\Jobs\SendSupportFallbackEmail;
use App\Jobs\SendWebPushNotification;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\SupportReadState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Dispatch;

class AppendStaffReply
{
    public function __construct(
        private readonly LinkSupportAttachments $attachments,
    ) {}

    public function execute(SupportConversation $conversation, string $bodyText, User $author, array $attachmentIds = []): SupportMessage
    {
        $result = DB::transaction(function () use ($conversation, $bodyText, $author, $attachmentIds) {
            // Re-read conversation under row lock to ensure authoritative state
            $conversation = SupportConversation::query()
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($conversation->isTerminal()) {
                throw new \DomainException('Cannot reply to a terminal conversation');
            }

            $message = SupportMessage::create([
                'conversation_id' => $conversation->id,
                'author_user_id' => $author->id,
                'sender_kind' => SupportMessageSenderKind::Staff,
                'message_kind' => SupportMessageKind::Message,
                'channel' => SupportMessageChannel::Staff,
                'body_text' => $bodyText,
                'client_visible' => true,
            ]);

            if (! empty($attachmentIds)) {
                $this->attachments->execute($conversation, (int) $message->id, $attachmentIds, $author);
            }

            $conversation->status = $conversation->status->onStaffClientVisibleReply();
            $conversation->last_message_id = $message->id;
            $conversation->last_message_at = now();
            $conversation->next_staff_response_due_at = null;
            $conversation->first_responded_at = $conversation->first_responded_at ?? now();
            $conversation->save();

            // Schedule next response SLA if queue has config
            if ($conversation->queue && $conversation->queue->next_response_minutes) {
                $conversation->update([
                    'next_staff_response_due_at' => now()->addMinutes($conversation->queue->next_response_minutes),
                ]);
            }

            // Clear unread for author
            $readState = SupportReadState::firstOrCreate(
                ['conversation_id' => $conversation->id, 'user_id' => $author->id],
                ['last_read_message_id' => $message->id, 'read_at' => now()]
            );
            if ($readState->last_read_message_id === null || $readState->last_read_message_id < $message->id) {
                $readState->update(['last_read_message_id' => $message->id, 'read_at' => now()]);
            }

            // Dispatch broadcast after commit
            DB::afterCommit(function () use ($message, $conversation, $author) {
                event(new SupportMessageCreated($message->fresh(['author', 'attachments'])));
                event(new SupportReadStateUpdated($conversation, $author, $message->id));
            });

            // Schedule fallback email for client if offline
            $this->scheduleClientFallback($conversation, $message);

            return $message->fresh(['attachments']);
        });

        // Notify client portal user(s) who opted into Web Push.
        $freshConv = $conversation->fresh();
        if ($freshConv !== null && $freshConv->client_id) {
            $portalUserIds = User::query()
                ->where('account_type', 'client')
                ->where('client_id', $freshConv->client_id)
                ->where('status', UserStatus::Active->value)
                ->pluck('id');

            $subject = mb_substr((string) ($freshConv->subject ?: "Conversación #{$freshConv->id}"), 0, 90);

            foreach ($portalUserIds as $portalUserId) {
                SendWebPushNotification::dispatch(
                    (int) $portalUserId,
                    'Respuesta de Consultora DH',
                    "Tienes una respuesta en «{$subject}».\nToca para abrir la conversación.",
                    [
                        'type' => 'portal_support_reply',
                        'category' => 'support',
                        'conversation_id' => (int) $freshConv->id,
                        'tag' => 'support-conv-'.(int) $freshConv->id,
                        'url' => "/portal/soporte/{$freshConv->id}",
                        'private_title' => 'Respuesta de soporte · Consultora DH',
                        'private_body' => 'El equipo de Consultora DH respondió tu consulta.',
                    ],
                );
            }
        }

        return $result;
    }

    private function scheduleClientFallback(SupportConversation $conversation, SupportMessage $message): void
    {
        if (! $conversation->client_id) {
            return;
        }

        $queue = $conversation->queue;

        // The queue's own setting wins when it has one, so a queue can promise a
        // faster acknowledgement than the deployment default. Falls back to the
        // configured value, which is authoritative for the rest.
        //
        // A delay of zero is not a legitimate value: it would send a fallback
        // email for every reply, which is precisely the noise the fallback
        // exists to avoid. Treated as the default rather than honoured.
        $configured = (int) config('support.fallback_delay_minutes', 15);
        $delay = (int) ($queue?->fallback_email_delay_minutes ?? $configured);
        $delay = $delay > 0 ? $delay : $configured;

        SendSupportFallbackEmail::dispatch($message->id, $conversation->client_id)
            ->delay(now()->addMinutes($delay))
            ->onQueue('notifications');
    }
}
