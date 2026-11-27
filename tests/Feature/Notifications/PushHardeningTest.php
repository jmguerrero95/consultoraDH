<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Events\AiTaskCompleted;
use App\Listeners\SendTaskCompletionPush;
use App\Models\AiTask;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

beforeEach(function (): void {
    seedRoles();
    config([
        'services.webpush.public_key' => null,
        'services.webpush.private_key' => null,
        'services.webpush.subject' => 'https://jose.tail4dfd70.ts.net',
    ]);
});

test('storing an endpoint detaches it from any previous user on the same shared browser', function (): void {
    $userA = User::factory()->create(['account_type' => 'staff']);
    $userA->assignRole('Support');
    $userB = User::factory()->create(['account_type' => 'staff']);
    $userB->assignRole('Support');

    $endpoint = 'https://fcm.googleapis.com/fcm/send/shared-device-token-123';
    $payload = [
        'endpoint' => $endpoint,
        'keys' => [
            'p256dh' => base64_encode(random_bytes(32)),
            'auth' => base64_encode(random_bytes(16)),
        ],
    ];

    $this->actingAs($userA)->postJson('/api/push/subscriptions', $payload)->assertCreated();
    expect(PushSubscription::where('user_id', $userA->id)->count())->toBe(1);

    $this->actingAs($userB)->postJson('/api/push/subscriptions', $payload)->assertCreated();
    expect(PushSubscription::where('user_id', $userA->id)->count())->toBe(0);
    expect(PushSubscription::where('user_id', $userB->id)->count())->toBe(1);
});

test('destroying current subscription removes only the exact browser endpoint', function (): void {
    $user = User::factory()->create(['account_type' => 'staff']);
    $user->assignRole('Support');

    $pcEndpoint = 'https://fcm.googleapis.com/fcm/send/pc-browser-token';
    $phoneEndpoint = 'https://fcm.googleapis.com/fcm/send/phone-browser-token';

    $this->actingAs($user)
        ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36')
        ->postJson('/api/push/subscriptions', [
            'endpoint' => $pcEndpoint,
            'keys' => ['p256dh' => base64_encode(random_bytes(32)), 'auth' => base64_encode(random_bytes(16))],
        ])
        ->assertCreated();

    $this->actingAs($user)
        ->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/131.0.0.0 Mobile Safari/537.36')
        ->postJson('/api/push/subscriptions', [
            'endpoint' => $phoneEndpoint,
            'keys' => ['p256dh' => base64_encode(random_bytes(32)), 'auth' => base64_encode(random_bytes(16))],
        ])
        ->assertCreated();

    $devices = $this->actingAs($user)->getJson('/api/push/devices')->assertOk()->json('data');
    $labels = collect($devices)->pluck('label')->all();
    expect($labels)->toContain('Chrome en Windows')->toContain('Chrome en Android');

    $this->actingAs($user)
        ->deleteJson('/api/push/subscriptions/current', ['endpoint' => $pcEndpoint])
        ->assertOk()
        ->assertJsonPath('deleted', 1);

    expect(PushSubscription::where('user_id', $user->id)->count())->toBe(1);
    expect(PushSubscription::where('user_id', $user->id)->first()->endpoint_hash)->toBe(hash('sha256', $phoneEndpoint));
});

test('administrator with notification_channels.manage can revoke another users device and purge failed ones', function (): void {
    $staff = User::factory()->create(['account_type' => 'staff']);
    $staff->assignRole('Support');
    $admin = User::factory()->create(['account_type' => 'staff']);
    $admin->assignRole('Super Admin');

    $active = PushSubscription::create([
        'user_id' => $staff->id,
        'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/active-1'),
        'endpoint' => encrypt('https://fcm.googleapis.com/fcm/send/active-1'),
        'p256dh' => encrypt(base64_encode(random_bytes(32))),
        'auth' => encrypt(base64_encode(random_bytes(16))),
    ]);

    $failed = PushSubscription::create([
        'user_id' => $staff->id,
        'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/failed-1'),
        'endpoint' => encrypt('https://fcm.googleapis.com/fcm/send/failed-1'),
        'p256dh' => encrypt(base64_encode(random_bytes(32))),
        'auth' => encrypt(base64_encode(random_bytes(16))),
        'failed_at' => now()->subDay(),
    ]);

    $this->actingAs($admin)
        ->deleteJson('/api/push/devices/failed')
        ->assertOk()
        ->assertJsonPath('deleted', 1);

    expect(PushSubscription::find($failed->id))->toBeNull();
    expect(PushSubscription::find($active->id))->not->toBeNull();

    $this->actingAs($admin)
        ->deleteJson("/api/push/subscriptions/{$active->id}")
        ->assertOk();

    expect(PushSubscription::find($active->id))->toBeNull();
});

test('vapid subject validation rejects .local and vapid key generation requires confirmation on rotation', function (): void {
    $admin = User::factory()->create(['account_type' => 'staff']);
    $admin->assignRole('Super Admin');

    $this->actingAs($admin)
        ->putJson('/api/push/vapid-keys', ['subject' => 'mailto:test@e2e.local'])
        ->assertStatus(422);

    $this->actingAs($admin)
        ->putJson('/api/push/vapid-keys', ['subject' => 'https://jose.tail4dfd70.ts.net'])
        ->assertOk()
        ->assertJsonPath('subject_valid', true);

    $first = $this->actingAs($admin)
        ->postJson('/api/push/vapid-keys/generate', ['confirm' => false])
        ->assertOk()
        ->assertJsonMissingPath('private_key');

    expect($first->json('public_key'))->toBeString()->not->toBeEmpty();

    // Already configured: rotating again without confirmation must return 409.
    $this->actingAs($admin)
        ->postJson('/api/push/vapid-keys/generate', ['confirm' => false])
        ->assertStatus(409)
        ->assertJsonPath('requires_confirmation', true);

    $second = $this->actingAs($admin)
        ->postJson('/api/push/vapid-keys/generate', ['confirm' => true])
        ->assertOk()
        ->assertJsonMissingPath('private_key');

    expect($second->json('public_key'))->not->toBe($first->json('public_key'));
});

test('SendTaskCompletionPush respects push preference and does not pass operational task_id', function (): void {
    $user = User::factory()->create([
        'account_type' => 'staff',
        'notification_preferences' => ['in_app' => true, 'push' => false],
    ]);

    $task = AiTask::create([
        'user_id' => $user->id,
        'kind' => AiTask::KIND_RESEARCH,
        'status' => AiTask::STATUS_SUCCEEDED,
        'dedupe_key' => 'test-research-1',
        'input' => ['query' => 'test'],
    ]);

    $mockPush = Mockery::mock(WebPushService::class);
    $mockPush->shouldNotReceive('sendNotification');

    (new SendTaskCompletionPush($mockPush))->handle(new AiTaskCompleted($task->id, $user->id));

    // Re-enable push: now it sends with ai_task_id (never operational task_id).
    $user->forceFill(['notification_preferences' => ['in_app' => true, 'push' => true]])->save();

    $mockPush2 = Mockery::mock(WebPushService::class);
    $mockPush2->shouldReceive('sendNotification')
        ->once()
        ->withArgs(function (User $recipient, string $title, string $body, array $data) use ($user, $task): bool {
            return $recipient->id === $user->id
                && ! array_key_exists('task_id', $data)
                && ($data['ai_task_id'] ?? null) === $task->id
                && ($data['tag'] ?? null) === 'ai-task-'.$task->id;
        });

    (new SendTaskCompletionPush($mockPush2))->handle(new AiTaskCompleted($task->id, $user->id));
});
