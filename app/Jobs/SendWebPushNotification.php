<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Users\UserStatus;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Asynchronous Web Push delivery for non-blocking notifications (support SLA,
 * scheduled reports, broadcasts).
 *
 * Always re-checks that the user is still active and still allows Push in their
 * personal preferences before touching the network.
 */
final class SendWebPushNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [15, 60];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
    ) {
        $this->onQueue('notifications');
    }

    public function handle(WebPushService $push): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null || $user->status !== UserStatus::Active) {
            return;
        }

        $category = is_string($this->data['category'] ?? null) ? $this->data['category'] : null;

        if (! $user->allowsPushCategory($category)) {
            return;
        }

        $type = is_string($this->data['type'] ?? null) ? $this->data['type'] : null;
        $bypassQuiet = (bool) ($this->data['bypass_quiet_hours'] ?? false)
            || in_array($type, ['sla_breach', 'push_test'], true);

        if (! $bypassQuiet && $user->isInPushQuietHours()) {
            return;
        }

        $push->sendNotification($user, $this->title, $this->body, $this->data);
    }
}
