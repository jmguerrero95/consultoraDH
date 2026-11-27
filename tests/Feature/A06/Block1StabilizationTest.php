<?php

declare(strict_types=1);

use App\Domain\Support\Events\SupportConversationAssigned;
use App\Domain\Support\Events\SupportConversationClosed;
use App\Domain\Support\Events\SupportConversationCreated;
use App\Domain\Support\Events\SupportConversationQueueChanged;
use App\Domain\Support\Events\SupportConversationReopened;
use App\Domain\Support\Events\SupportConversationResolved;
use App\Domain\Support\Events\SupportConversationUpdated;
use App\Domain\Support\Events\SupportReadStateUpdated;
use App\Domain\Support\Events\SupportSlaEventEmitted;
use App\Domain\Support\Listeners\EscalateSupportSla;
use App\Domain\Users\UserStatus;
use App\Jobs\DispatchAutomations;
use App\Jobs\ExecuteAutomationRun;
use App\Jobs\SendTelegramMessage;
use App\Mail\SupportSlaEscalationEmail;
use App\Models\AuditEvent;
use App\Models\AutomationAction;
use App\Models\AutomationActionRun;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Client;
use App\Models\McpToken;
use App\Models\OperationalTask;
use App\Models\SupportConversation;
use App\Models\SupportInboundEmail;
use App\Models\SupportMessage;
use App\Models\SupportQueue;
use App\Models\SupportQueueMember;
use App\Models\SupportSlaEvent;
use App\Models\TelegramEndpoint;
use App\Models\User;
use App\Notifications\SupportSlaNotification;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

it('escalates SLA breaches and warnings without fatal errors and escapes Telegram HTML', function (): void {
    Notification::fake();
    Mail::fake();
    Bus::fake([SendTelegramMessage::class]);

    $escalationUser = User::factory()->create(['email' => 'escalate@consultora.test', 'status' => UserStatus::Active]);
    $assignee = User::factory()->create(['email' => 'agent@consultora.test', 'status' => UserStatus::Active]);
    $client = Client::factory()->create();

    $queue = SupportQueue::create([
        'name' => 'Soporte General',
        'slug' => 'general-sla',
        'active' => true,
        'is_default' => true,
        'escalation_user_id' => $escalationUser->id,
        'telegram_escalation_enabled' => true,
        'created_by' => $escalationUser->id,
    ]);

    $conversation = SupportConversation::create([
        'client_id' => $client->id,
        'queue_id' => $queue->id,
        'assigned_to_user_id' => $assignee->id,
        'subject' => 'Caso <urgente> & revisión',
        'status' => 'waiting_staff',
        'priority' => 'urgent',
        'origin_channel' => 'portal',
        'created_by_user_id' => $escalationUser->id,
    ]);

    TelegramEndpoint::create([
        'label' => 'Ops',
        'chat_id' => '999001',
        'enabled' => true,
        'event_preferences' => ['support_sla_breach'],
        'created_by' => $escalationUser->id,
    ]);

    $breachEvent = SupportSlaEvent::create([
        'conversation_id' => $conversation->id,
        'metric' => 'first_response',
        'due_at' => now()->subMinutes(10),
        'level' => 'breach',
        'emitted_at' => now(),
    ]);

    $warningEvent = SupportSlaEvent::create([
        'conversation_id' => $conversation->id,
        'metric' => 'resolution',
        'due_at' => now()->addMinutes(10),
        'level' => 'warning',
        'emitted_at' => now(),
    ]);

    $listener = new EscalateSupportSla;
    $listener->handle(new SupportSlaEventEmitted($breachEvent));
    $listener->handle(new SupportSlaEventEmitted($warningEvent));

    Notification::assertSentTo($escalationUser, SupportSlaNotification::class);
    Notification::assertSentTo($assignee, SupportSlaNotification::class);
    Mail::assertQueued(SupportSlaEscalationEmail::class);
    Bus::assertDispatched(SendTelegramMessage::class, function (SendTelegramMessage $job): bool {
        return str_contains($job->message, '&lt;urgente&gt; &amp; revisión')
            && str_contains($job->message, '<a href="')
            && ! str_contains($job->message, "href='");
    });
});

it('declares explicit broadcastAs names on all 8 support conversation/read events', function (): void {
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $queue = SupportQueue::create([
        'name' => 'Cola Broadcast',
        'slug' => 'cola-broadcast',
        'active' => true,
        'is_default' => true,
        'created_by' => $user->id,
    ]);
    $conversation = SupportConversation::create([
        'client_id' => $client->id,
        'queue_id' => $queue->id,
        'subject' => 'Broadcast test',
        'status' => 'open',
        'priority' => 'normal',
        'origin_channel' => 'staff',
        'created_by_user_id' => $user->id,
    ]);

    expect((new SupportConversationAssigned($conversation, $user, $user))->broadcastAs())->toBe('conversation.assigned')
        ->and((new SupportConversationClosed($conversation, $user))->broadcastAs())->toBe('conversation.closed')
        ->and((new SupportConversationCreated($conversation, $user))->broadcastAs())->toBe('conversation.created')
        ->and((new SupportConversationQueueChanged($conversation, $user, null))->broadcastAs())->toBe('conversation.queue_changed')
        ->and((new SupportConversationReopened($conversation, $user))->broadcastAs())->toBe('conversation.reopened')
        ->and((new SupportConversationResolved($conversation, $user))->broadcastAs())->toBe('conversation.resolved')
        ->and((new SupportConversationUpdated($conversation, 'priority'))->broadcastAs())->toBe('conversation.updated')
        ->and((new SupportReadStateUpdated($conversation, $user, null))->broadcastAs())->toBe('read.updated');
});

it('allows Read Only users to mark readable conversations as read and returns 409/422 instead of 500 on domain conflicts', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');

    $readOnly = User::factory()->create();
    $readOnly->assignRole('Read Only');

    $inactive = User::factory()->create(['status' => UserStatus::Inactive]);
    $inactive->assignRole('Support');

    $client = Client::factory()->create();
    $queueA = SupportQueue::create(['name' => 'Cola A', 'slug' => 'cola-a', 'active' => true, 'is_default' => true, 'created_by' => $admin->id]);
    $queueB = SupportQueue::create(['name' => 'Cola B', 'slug' => 'cola-b', 'active' => true, 'created_by' => $admin->id]);
    SupportQueueMember::create(['queue_id' => $queueA->id, 'user_id' => $readOnly->id, 'created_by' => $admin->id]);

    $conversation = SupportConversation::create([
        'client_id' => $client->id,
        'queue_id' => $queueA->id,
        'subject' => 'Hilo prueba',
        'status' => 'open',
        'priority' => 'normal',
        'origin_channel' => 'staff',
        'created_by_user_id' => $admin->id,
    ]);

    $message = SupportMessage::create([
        'conversation_id' => $conversation->id,
        'author_user_id' => $admin->id,
        'sender_kind' => 'staff',
        'message_kind' => 'message',
        'channel' => 'staff',
        'body_text' => 'Hola',
        'client_visible' => true,
    ]);

    // Read Only holds support.view (not support.reply) and must be able to mark read
    $this->actingAs($readOnly)
        ->postJson("/api/support/conversations/{$conversation->id}/read", ['up_to_message_id' => $message->id])
        ->assertOk();

    // Changing queue with an inactive assignee must fail with 422, not succeed or 500
    $this->actingAs($admin)
        ->postJson("/api/support/conversations/{$conversation->id}/queue", [
            'queue_id' => $queueB->id,
            'assignee_user_id' => $inactive->id,
        ])
        ->assertStatus(422);

    // Reopening an already open conversation must return 409, not 500
    $this->actingAs($admin)
        ->postJson("/api/support/conversations/{$conversation->id}/reopen")
        ->assertStatus(409);

    // Non-numeric inbox filter must return 422, not PostgreSQL 500
    $this->actingAs($admin)
        ->getJson('/api/support/inbox?queue=abc')
        ->assertStatus(422);
});

it('shows assigned conversations outside agent queue and unopened unread conversations in support inbox', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');

    $agent = User::factory()->create();
    $agent->assignRole('Support');

    $client = Client::factory()->create(['first_names' => 'María', 'last_names' => 'González']);
    $queue = SupportQueue::create(['name' => 'Otra Cola', 'slug' => 'otra-cola', 'active' => true, 'is_default' => true, 'created_by' => $admin->id]);

    $conversation = SupportConversation::create([
        'client_id' => $client->id,
        'queue_id' => $queue->id,
        'assigned_to_user_id' => $agent->id,
        'subject' => 'Asignada fuera de cola',
        'status' => 'waiting_staff',
        'priority' => 'normal',
        'origin_channel' => 'portal',
        'created_by_user_id' => $admin->id,
    ]);

    SupportMessage::create([
        'conversation_id' => $conversation->id,
        'author_user_id' => $admin->id,
        'sender_kind' => 'client',
        'message_kind' => 'message',
        'channel' => 'portal',
        'body_text' => 'Mensaje sin leer',
        'client_visible' => true,
    ]);

    $this->actingAs($agent)
        ->getJson('/api/support/inbox?unread=1&client_search=maría')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $conversation->id);
});

it('links quarantined inbound email using the default queue when queue_id is omitted', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $client = Client::factory()->create();

    $defaultQueue = SupportQueue::create([
        'name' => 'Default',
        'slug' => 'default-email',
        'active' => true,
        'is_default' => true,
        'created_by' => $admin->id,
    ]);

    $inbound = SupportInboundEmail::create([
        'external_message_id' => '<msg-1@example.test>',
        'ingress_fingerprint' => hash('sha256', 'msg-1'),
        'from_address' => 'cliente@example.test',
        'to_address' => 'soporte@example.test',
        'subject' => 'Consulta por correo',
        'body_text' => 'Necesito ayuda',
        'status' => 'quarantined',
        'reason' => 'unmatched_token',
    ]);

    $response = $this->actingAs($admin)
        ->postJson("/api/support/unlinked-email/{$inbound->id}/link", [
            'client_id' => $client->id,
            'subject' => 'Consulta por correo',
        ])
        ->assertOk();

    expect($response->json('queue_id'))->toBe($defaultQueue->id)
        ->and($response->json('last_message_id'))->not->toBeNull();
});

it('creates, edits after runs, activates scheduled rules, and dispatches automations cleanly', function (): void {
    Bus::fake([ExecuteAutomationRun::class]);

    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');

    // 1. Create without description (must not 500)
    $createRes = $this->actingAs($admin)
        ->postJson('/api/automations', [
            'name' => 'Regla diaria',
            'trigger_type' => 'schedule',
            'trigger_config' => ['frequency' => 'daily', 'time' => '09:30'],
            'actions' => [
                [
                    'position' => 0,
                    'action_type' => 'internal_notification',
                    'config' => ['user_ids' => [$admin->id], 'title' => 'Aviso', 'message' => 'Hola'],
                ],
            ],
        ])
        ->assertCreated();

    $ruleId = (int) $createRes->json('id');
    $rule = AutomationRule::findOrFail($ruleId);
    $action = $rule->actions()->firstOrFail();

    // 2. Activate scheduled rule -> populates next_run_at
    $this->actingAs($admin)
        ->postJson("/api/automations/{$ruleId}/activate")
        ->assertOk();
    expect($rule->fresh()->next_run_at)->not->toBeNull();

    // 3. Simulate historical action run, deactivate, and edit actions (must not hit FK 500)
    $run = AutomationRun::create([
        'automation_rule_id' => $rule->id,
        'occurrence_key' => 'test:1',
        'status' => 'succeeded',
        'trigger_snapshot' => [],
        'started_at' => now(),
        'finished_at' => now(),
    ]);
    AutomationActionRun::create([
        'automation_run_id' => $run->id,
        'automation_action_id' => $action->id,
        'status' => 'succeeded',
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $this->actingAs($admin)->postJson("/api/automations/{$ruleId}/deactivate")->assertOk();

    $this->actingAs($admin)
        ->patchJson("/api/automations/{$ruleId}", [
            'actions' => [
                [
                    'position' => 0,
                    'action_type' => 'internal_notification',
                    'config' => ['user_ids' => [$admin->id], 'title' => 'Editado', 'message' => 'Actualizado'],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('actions.0.config.title', 'Editado');

    // 4. Audit action metadata array condition + task_due excludes 'done' + support_sla_breach includes conversation_id
    $auditRule = AutomationRule::create([
        'name' => 'Audit meta',
        'trigger_type' => 'audit_action',
        'trigger_config' => ['action_name' => 'client.created'],
        'condition_config' => [['field' => 'origin', 'operator' => 'eq', 'value' => 'portal']],
        'owner_user_id' => $admin->id,
        'active' => true,
    ]);
    AutomationAction::create([
        'automation_rule_id' => $auditRule->id,
        'position' => 0,
        'action_type' => 'internal_notification',
        'config' => ['user_ids' => [$admin->id], 'title' => 'A', 'message' => 'B'],
        'active' => true,
    ]);
    AuditEvent::create([
        'user_id' => $admin->id,
        'action' => 'client.created',
        'metadata' => ['origin' => 'portal'],
        'created_at' => now(),
    ]);

    $doneTask = OperationalTask::create([
        'title' => 'Ya terminada',
        'description' => 'Desc',
        'assigned_to' => $admin->id,
        'priority' => 'high',
        'status' => 'done',
        'due_on' => now()->toDateString(),
        'completed_at' => now(),
        'completed_by' => $admin->id,
        'created_by' => $admin->id,
    ]);
    $taskRule = AutomationRule::create([
        'name' => 'Task due',
        'trigger_type' => 'task_due',
        'trigger_config' => ['days_before' => 0],
        'condition_config' => [],
        'owner_user_id' => $admin->id,
        'active' => true,
    ]);
    AutomationAction::create([
        'automation_rule_id' => $taskRule->id,
        'position' => 0,
        'action_type' => 'internal_notification',
        'config' => ['user_ids' => [$admin->id], 'title' => 'T', 'message' => 'M'],
        'active' => true,
    ]);

    (new DispatchAutomations)->handle();

    expect(AutomationRun::where('automation_rule_id', $auditRule->id)->where('status', 'pending')->exists())->toBeTrue()
        ->and(AutomationRun::where('automation_rule_id', $taskRule->id)->where('occurrence_key', "task_due:{$doneTask->id}:".now()->toDateString())->exists())->toBeFalse();
});

it('shows and revokes MCP tokens cleanly without exposing token_hash and allows Bearer POST /api/mcp/rpc', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');

    $created = $this->actingAs($admin)
        ->postJson('/api/mcp-tokens', [
            'user_id' => $admin->id,
            'name' => 'Token CI',
        ])
        ->assertCreated();

    $tokenId = (int) $created->json('token.id');
    $rawToken = (string) $created->json('token.raw_token');

    // Index must not expose token_hash
    $index = $this->actingAs($admin)
        ->getJson('/api/mcp-tokens')
        ->assertOk();
    expect(json_encode($index->json()))->not->toContain('token_hash');

    // Show works with bound {mcp_token}
    $this->actingAs($admin)
        ->getJson("/api/mcp-tokens/{$tokenId}")
        ->assertOk()
        ->assertJsonPath('token.id', $tokenId)
        ->assertJsonPath('token.is_valid', true);

    // Bearer JSON-RPC works without browser CSRF token
    $this->withHeaders(['Authorization' => "Bearer {$rawToken}"])
        ->postJson('/api/mcp/rpc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [],
        ])
        ->assertOk()
        ->assertJsonPath('result.protocolVersion', '2024-11-05');

    // Destroy actually revokes the stored token
    $this->actingAs($admin)
        ->deleteJson("/api/mcp-tokens/{$tokenId}")
        ->assertOk()
        ->assertJsonPath('revoked', true)
        ->assertJsonPath('token_id', $tokenId);

    expect(McpToken::findOrFail($tokenId)->revoked_at)->not->toBeNull();
});
