<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Domain\Operations\Actions\ReassignTask;
use App\Domain\Operations\TaskPriority;
use App\Domain\Operations\TaskStatus;
use App\Domain\Portal\ProfileUpdateHandler;
use App\Domain\Support\Actions\AppendClientMessage;
use App\Domain\Support\Actions\AppendStaffReply;
use App\Domain\Support\SupportConversationPriority;
use App\Domain\Support\SupportConversationStatus;
use App\Domain\Support\SupportMessageChannel;
use App\Jobs\SendWebPushNotification;
use App\Models\Client;
use App\Models\OperationalTask;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\SupportQueue;
use App\Models\SupportReadState;
use App\Models\User;
use App\Services\WebPushService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

beforeEach(function (): void {
    seedRoles();
});

test('granular push preferences, privacy mode and quiet hours validate and persist', function (): void {
    $staff = User::factory()->create(['account_type' => 'staff']);
    $staff->assignRole('Support');

    $show = $this->actingAs($staff)->getJson('/api/notifications/preferences')->assertOk();
    expect($show->json('preferences.push_tasks'))->toBeTrue();
    expect($show->json('preferences.push_privacy_mode'))->toBeFalse();
    expect($show->json('preferences.push_quiet_hours_enabled'))->toBeFalse();
    expect($show->json('preferences.push_quiet_start'))->toBe('20:00');
    expect($show->json('preferences.push_quiet_end'))->toBe('07:00');
    expect($show->json('push_categories'))->toHaveKeys([
        'push_tasks',
        'push_support',
        'push_documents',
        'push_reports_ai',
        'push_system',
    ]);

    $this->actingAs($staff)
        ->patchJson('/api/notifications/preferences', [
            'push_tasks' => false,
            'push_privacy_mode' => true,
            'push_quiet_hours_enabled' => true,
            'push_quiet_start' => '21:30',
            'push_quiet_end' => '06:45',
        ])
        ->assertOk()
        ->assertJsonPath('preferences.push_tasks', false)
        ->assertJsonPath('preferences.push_privacy_mode', true)
        ->assertJsonPath('preferences.push_quiet_hours_enabled', true)
        ->assertJsonPath('preferences.push_quiet_start', '21:30')
        ->assertJsonPath('preferences.push_quiet_end', '06:45');

    $fresh = $staff->fresh();
    expect($fresh->allowsPushCategory('tasks'))->toBeFalse();
    expect($fresh->allowsPushCategory('support'))->toBeTrue();
    expect($fresh->prefersPrivatePush())->toBeTrue();

    // Overnight quiet hours (21:30 -> 06:45 America/Bogota).
    expect($fresh->isInPushQuietHours(CarbonImmutable::parse('2026-05-10 22:00:00', 'America/Bogota')))->toBeTrue();
    expect($fresh->isInPushQuietHours(CarbonImmutable::parse('2026-05-11 06:30:00', 'America/Bogota')))->toBeTrue();
    expect($fresh->isInPushQuietHours(CarbonImmutable::parse('2026-05-11 10:00:00', 'America/Bogota')))->toBeFalse();

    // Invalid HH:MM format is rejected with 422.
    $this->actingAs($staff)
        ->patchJson('/api/notifications/preferences', ['push_quiet_start' => '25:99'])
        ->assertStatus(422);
});

test('SendWebPushNotification respects category mute and quiet hours while bypassing SLA breaches', function (): void {
    $user = User::factory()->create([
        'account_type' => 'staff',
        'notification_preferences' => [
            'push' => true,
            'push_tasks' => false,
            'push_support' => true,
            'push_quiet_hours_enabled' => true,
            'push_quiet_start' => '00:00',
            'push_quiet_end' => '23:59',
        ],
    ]);

    $mock = Mockery::mock(WebPushService::class);
    $mock->shouldNotReceive('sendNotification');

    // Muted category is skipped.
    (new SendWebPushNotification($user->id, 'Tarea', 'Cuerpo', [
        'type' => 'task_assigned',
        'category' => 'tasks',
    ]))->handle($mock);

    // Non-critical support message during quiet hours is skipped.
    (new SendWebPushNotification($user->id, 'Soporte', 'Cuerpo', [
        'type' => 'support_new_message',
        'category' => 'support',
    ]))->handle($mock);

    // SLA breach bypasses quiet hours.
    $mockSla = Mockery::mock(WebPushService::class);
    $mockSla->shouldReceive('sendNotification')->once();

    (new SendWebPushNotification($user->id, 'SLA incumplido', 'Cuerpo', [
        'type' => 'sla_breach',
        'category' => 'support',
        'bypass_quiet_hours' => true,
    ]))->handle($mockSla);
});

test('signed snooze and complete task endpoints act idempotently and enforce assignee ownership', function (): void {
    $assignee = User::factory()->create(['account_type' => 'staff']);
    $assignee->assignRole('Support');
    $stranger = User::factory()->create(['account_type' => 'staff']);
    $stranger->assignRole('Support');

    $task = OperationalTask::create([
        'title' => 'Revisar radicado QA',
        'description' => 'Tarea sintética para prueba de acciones push firmadas.',
        'assigned_to' => $assignee->id,
        'created_by' => $assignee->id,
        'priority' => TaskPriority::High,
        'status' => TaskStatus::Pending,
        'reminder_at' => now()->subMinute(),
        'reminder_sent_at' => now()->subMinute(),
        'reminder_attempts' => 1,
    ]);

    // Unsigned request is rejected.
    $this->postJson("/api/push/reminders/{$task->id}/snooze?user={$assignee->id}")
        ->assertForbidden();

    // Signed URL for stranger is rejected.
    $strangerSnooze = URL::temporarySignedRoute('api.push.reminders.snooze', now()->addHour(), [
        'task' => $task->id,
        'user' => $stranger->id,
    ]);
    $this->postJson($strangerSnooze)->assertForbidden();

    // Signed URL for active assignee snoozes +15m and resets reminder markers.
    $validSnooze = URL::temporarySignedRoute('api.push.reminders.snooze', now()->addHour(), [
        'task' => $task->id,
        'user' => $assignee->id,
        'minutes' => 15,
    ]);
    $this->postJson($validSnooze)
        ->assertOk()
        ->assertJsonPath('snoozed', true)
        ->assertJsonPath('task_id', $task->id);

    $task->refresh();
    expect($task->reminder_sent_at)->toBeNull();
    expect($task->reminder_attempts)->toBe(0);
    expect($task->reminder_at->greaterThan(now()->addMinutes(10)))->toBeTrue();

    // Signed complete endpoint marks task done once and is idempotent on replay.
    $validComplete = URL::temporarySignedRoute('api.push.reminders.complete', now()->addHour(), [
        'task' => $task->id,
        'user' => $assignee->id,
    ]);
    $this->postJson($validComplete)
        ->assertOk()
        ->assertJsonPath('completed', true)
        ->assertJsonPath('already_done', false);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Done);

    $this->postJson($validComplete)
        ->assertOk()
        ->assertJsonPath('completed', true)
        ->assertJsonPath('already_done', true);
});

test('signed support mark-read endpoint updates read state for authorized staff and portal client only', function (): void {
    $client = Client::factory()->create();
    $portalUser = User::factory()->create([
        'account_type' => 'client',
        'client_id' => $client->id,
    ]);
    $agent = User::factory()->create(['account_type' => 'staff']);
    $agent->assignRole('Support');
    $otherStaff = User::factory()->create(['account_type' => 'staff']);
    $otherStaff->assignRole('Support');

    $queue = SupportQueue::create([
        'name' => 'Soporte QA',
        'slug' => 'soporte-qa',
        'is_active' => true,
        'first_response_sla_minutes' => 60,
        'next_response_sla_minutes' => 60,
        'resolution_sla_minutes' => 240,
    ]);

    $conversation = SupportConversation::create([
        'client_id' => $client->id,
        'queue_id' => $queue->id,
        'assigned_to_user_id' => $agent->id,
        'subject' => 'Consulta sintética',
        'status' => SupportConversationStatus::Open,
        'priority' => SupportConversationPriority::Normal,
        'origin_channel' => SupportMessageChannel::Portal,
    ]);

    $message = SupportMessage::create([
        'conversation_id' => $conversation->id,
        'sender_kind' => 'client',
        'message_kind' => 'message',
        'channel' => SupportMessageChannel::Portal,
        'author_user_id' => $portalUser->id,
        'body_text' => 'Hola soporte QA',
        'client_visible' => true,
    ]);

    // Unassigned staff without queue membership or support.view_all is rejected.
    $unauthorizedUrl = URL::temporarySignedRoute('api.push.support.read', now()->addHour(), [
        'conversation' => $conversation->id,
        'user' => $otherStaff->id,
    ]);
    $this->postJson($unauthorizedUrl)->assertForbidden();

    // Assigned agent succeeds and records read state.
    $agentUrl = URL::temporarySignedRoute('api.push.support.read', now()->addHour(), [
        'conversation' => $conversation->id,
        'user' => $agent->id,
    ]);
    $this->postJson($agentUrl)
        ->assertOk()
        ->assertJsonPath('marked', true)
        ->assertJsonPath('up_to_message_id', $message->id);

    expect(SupportReadState::where('conversation_id', $conversation->id)->where('user_id', $agent->id)->value('last_read_message_id'))
        ->toBe($message->id);

    // Client portal owner also succeeds.
    $clientUrl = URL::temporarySignedRoute('api.push.support.read', now()->addHour(), [
        'conversation' => $conversation->id,
        'user' => $portalUser->id,
    ]);
    $this->postJson($clientUrl)
        ->assertOk()
        ->assertJsonPath('marked', true)
        ->assertJsonPath('up_to_message_id', $message->id);
});

test('operational, support and portal events dispatch rich SendWebPushNotification jobs', function (): void {
    Queue::fake();

    $creator = User::factory()->create(['account_type' => 'staff']);
    $creator->assignRole('Super Admin');
    $assigneeA = User::factory()->create(['account_type' => 'staff']);
    $assigneeA->assignRole('Support');
    $assigneeB = User::factory()->create(['account_type' => 'staff']);
    $assigneeB->assignRole('Support');

    $client = Client::factory()->create();
    $portalUser = User::factory()->create([
        'account_type' => 'client',
        'client_id' => $client->id,
    ]);

    // 1. Creating a task assigned to another staff member dispatches push.
    $createRes = $this->actingAs($creator)->postJson('/api/tasks', [
        'title' => 'Verificar aportes QA',
        'description' => 'Verificación sintética para validar disparo Push.',
        'assigned_to' => $assigneeA->id,
        'priority' => 'high',
    ])->assertCreated();
    $taskId = $createRes->json('id');

    Queue::assertPushed(SendWebPushNotification::class, function (SendWebPushNotification $job) use ($assigneeA, $taskId): bool {
        return $job->userId === $assigneeA->id
            && ($job->data['type'] ?? null) === 'task_assigned'
            && ($job->data['category'] ?? null) === 'tasks'
            && ($job->data['tag'] ?? null) === 'task-'.$taskId;
    });

    // 2. Reassigning the task dispatches push to new assignee.
    $task = OperationalTask::findOrFail($taskId);
    app(ReassignTask::class)->handle($task, $assigneeB, $creator);

    Queue::assertPushed(SendWebPushNotification::class, function (SendWebPushNotification $job) use ($assigneeB, $taskId): bool {
        return $job->userId === $assigneeB->id
            && ($job->data['type'] ?? null) === 'task_reassigned'
            && ($job->data['tag'] ?? null) === 'task-'.$taskId;
    });

    // 3. Support client message notifies assigned staff, and staff reply notifies portal client.
    $queue = SupportQueue::create([
        'name' => 'Afiliaciones QA',
        'slug' => 'afiliaciones-qa',
        'is_active' => true,
        'first_response_sla_minutes' => 60,
        'next_response_sla_minutes' => 60,
        'resolution_sla_minutes' => 240,
    ]);
    $conversation = SupportConversation::create([
        'client_id' => $client->id,
        'queue_id' => $queue->id,
        'assigned_to_user_id' => $assigneeA->id,
        'subject' => 'Estado de afiliación QA',
        'status' => SupportConversationStatus::Open,
        'priority' => SupportConversationPriority::Normal,
        'origin_channel' => SupportMessageChannel::Portal,
    ]);

    app(AppendClientMessage::class)->execute($conversation, '¿Ya quedó lista mi afiliación?', $portalUser);

    Queue::assertPushed(SendWebPushNotification::class, function (SendWebPushNotification $job) use ($assigneeA, $conversation): bool {
        return $job->userId === $assigneeA->id
            && ($job->data['type'] ?? null) === 'support_message'
            && ($job->data['category'] ?? null) === 'support'
            && ($job->data['tag'] ?? null) === 'support-conv-'.$conversation->id;
    });

    app(AppendStaffReply::class)->execute($conversation, 'Sí, ya quedó radicada.', $assigneeA);

    Queue::assertPushed(SendWebPushNotification::class, function (SendWebPushNotification $job) use ($portalUser, $conversation): bool {
        return $job->userId === $portalUser->id
            && ($job->data['type'] ?? null) === 'portal_support_reply'
            && ($job->data['url'] ?? null) === '/portal/soporte/'.$conversation->id;
    });

    // 4. Profile update submission notifies staff reviewer without exposing PII, and approval notifies client.
    $profileHandler = app(ProfileUpdateHandler::class);
    $updateReq = $profileHandler->submit($client, [
        'phone' => '3001234567',
        'email' => 'qa.sintetico@example.test',
    ], $portalUser);

    Queue::assertPushed(SendWebPushNotification::class, function (SendWebPushNotification $job) use ($creator): bool {
        return $job->userId === $creator->id
            && ($job->data['type'] ?? null) === 'profile_update_request'
            && ! str_contains($job->body, '3001234567')
            && ! str_contains($job->body, 'qa.sintetico@example.test');
    });

    $profileHandler->approve($updateReq, $creator, 'Datos actualizados');

    Queue::assertPushed(SendWebPushNotification::class, function (SendWebPushNotification $job) use ($portalUser): bool {
        return $job->userId === $portalUser->id
            && ($job->data['type'] ?? null) === 'portal_profile_reviewed'
            && ($job->data['url'] ?? null) === '/portal/perfil';
    });
});
