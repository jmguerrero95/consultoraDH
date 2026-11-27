<?php

declare(strict_types=1);

namespace App\Domain\Support\Events;

use App\Domain\Audit\AuditableEvent;
use App\Domain\Audit\AuditAction;
use App\Domain\Audit\SubjectAware;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SupportReadStateUpdated implements AuditableEvent, ShouldBroadcast, SubjectAware
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public SupportConversation $conversation,
        public User $user,
        public ?int $lastReadMessageId
    ) {}

    public function action(): string
    {
        return 'support.read.updated';
    }

    public function subject(): object
    {
        return $this->conversation;
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('support.conversation.'.$this->conversation->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'read.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'user_id' => $this->user->id,
            'user_name' => $this->user->name,
            'user_account_type' => $this->user->account_type,
            'last_read_message_id' => $this->lastReadMessageId,
            'event' => 'read.updated',
        ];
    }

    public function auditAction(): AuditAction
    {
        return AuditAction::SupportReadStateUpdated;
    }

    public function auditActor(): ?Authenticatable
    {
        return $this->user;
    }

    public function auditSubject(): ?Model
    {
        return $this->conversation;
    }

    /**
     * @return array<string, mixed>
     */
    public function auditMetadata(): array
    {
        return [
            'queue_id' => $this->conversation->queue_id,
            'last_read_message_id' => $this->lastReadMessageId,
        ];
    }
}
