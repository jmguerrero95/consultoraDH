<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Live stage progress for an in-flight AI assistant turn.
 *
 * Broadcasts immediately over the user's already-authorised private channel
 * (`App.Models.User.{id}`) without carrying any client PII or secrets: only the
 * conversation id, a coarse stage key and a short Spanish label so the UI can
 * show step-by-step progress instead of a silent spinner.
 */
final class AiTurnProgress implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;

    public function __construct(
        public readonly int $userId,
        public readonly int $conversationId,
        public readonly string $stage,
        public readonly string $label,
        public readonly int $step = 1,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'ai.turn.progress';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'stage' => $this->stage,
            'label' => $this->label,
            'step' => $this->step,
        ];
    }
}
