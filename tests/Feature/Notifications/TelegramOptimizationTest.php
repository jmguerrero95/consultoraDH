<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Domain\Documents\DocumentReviewStatus;
use App\Domain\Documents\DocumentVisibility;
use App\Domain\Operations\TaskPriority;
use App\Domain\Operations\TaskStatus;
use App\Domain\Support\SupportConversationPriority;
use App\Domain\Support\SupportConversationStatus;
use App\Domain\Support\SupportMessageChannel;
use App\Jobs\SendTelegramMessage;
use App\Models\AiArtifact;
use App\Models\AiConversation;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\OperationalTask;
use App\Models\SupportConversation;
use App\Models\SupportDelivery;
use App\Models\SupportQueue;
use App\Models\TelegramEndpoint;
use App\Services\Integrations\IntegrationConfig;
use App\Services\Telegram\TelegramDocumentDeliveryService;
use App\Services\Telegram\TelegramIntent;
use App\Services\Telegram\TelegramIntentInterpreter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

beforeEach(function (): void {
    seedPortfolioRoles();
    config([
        'services.telegram.bot_token' => 'test-bot-token',
        'services.telegram.webhook_secret' => 'test-webhook-secret',
        'services.telegram.bot_username' => 'consultora_dh_qa_bot',
        'app.url' => 'https://jose.tail4dfd70.ts.net',
    ]);
});

test('TelegramDocumentDeliveryService uses DB-configured IntegrationConfig token when env token is null', function (): void {
    config(['services.telegram.bot_token' => null]);

    $admin = userWithPermissions(['documents.view', 'notification_channels.manage']);
    $admin->forceFill(['account_type' => 'staff'])->save();

    app(IntegrationConfig::class)->saveTelegramCredentials([
        'bot_token' => 'db-stored-bot-token-12345',
        'bot_username' => 'consultora_db_bot',
    ], $admin);

    Storage::fake('documents');
    Storage::disk('documents')->put('clients/qa/sample.pdf', '%PDF-1.4 QA');

    $client = Client::factory()->create();
    $type = DocumentType::factory()->create();
    $document = ClientDocument::factory()->create([
        'client_id' => $client->id,
        'document_type_id' => $type->id,
        'title' => 'Cédula QA',
        'original_name' => 'cedula.pdf',
        'stored_path' => 'clients/qa/sample.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 11,
        'visibility' => DocumentVisibility::Internal,
        'review_status' => DocumentReviewStatus::Received,
        'archived_at' => null,
    ]);

    Http::fake([
        'api.telegram.org/botdb-stored-bot-token-12345/sendDocument' => Http::response(['ok' => true], 200),
    ]);

    $result = app(TelegramDocumentDeliveryService::class)->deliver('chat-900', $admin, $document);

    expect($result->text)->toContain('Documento entregado');
    Http::assertSent(fn (ClientRequest $req): bool => str_contains($req->url(), 'botdb-stored-bot-token-12345/sendDocument'));
});

test('TelegramIntentInterpreter resolves upcoming future year for dates without an explicit year', function (): void {
    $interpreter = app(TelegramIntentInterpreter::class);

    Carbon::setTestNow(Carbon::create(2026, 3, 10, 10, 0, 0, 'America/Bogota'));
    try {
        $december = $interpreter->interpret('recuérdame llamar al cliente el 15 de diciembre a las 9 de la mañana');
        expect($december->intent)->toBe(TelegramIntent::CreateReminder);
        expect($december->dueOn?->toDateString())->toBe('2026-12-15');
        expect($december->reminderAt?->format('Y-m-d H:i'))->toBe('2026-12-15 09:00');
    } finally {
        Carbon::setTestNow();
    }

    Carbon::setTestNow(Carbon::create(2026, 11, 20, 10, 0, 0, 'America/Bogota'));
    try {
        $january = $interpreter->interpret('recuérdame renovar póliza el 10 de enero a las 8 de la mañana');
        expect($january->intent)->toBe(TelegramIntent::CreateReminder);
        expect($january->dueOn?->toDateString())->toBe('2027-01-10');
        expect($january->reminderAt?->format('Y-m-d H:i'))->toBe('2027-01-10 08:00');
    } finally {
        Carbon::setTestNow();
    }
});

test('SendTelegramMessage falls back to plain text on HTML parse error and records delivery metadata', function (): void {
    $user = userWithPermissions(['tasks.view']);
    $endpoint = TelegramEndpoint::query()->create([
        'label' => 'Chat QA',
        'chat_id' => '99887766',
        'user_id' => $user->id,
        'enabled' => true,
        'created_by' => $user->id,
    ]);

    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 1]], 200),
    ]);

    $dedupe = 'test-html-fallback-1';
    (new SendTelegramMessage(
        $endpoint->id,
        'Alerta con <etiqueta_rota> & texto',
        $dedupe,
        null,
        ['inline_keyboard' => [[['text' => 'Abrir', 'url' => 'https://jose.tail4dfd70.ts.net']]]],
        null,
        $user->id,
    ))->handle(app(IntegrationConfig::class));

    $delivery = SupportDelivery::where('dedupe_key', $dedupe)->firstOrFail();
    expect($delivery->status)->toBe('sent');
    expect($delivery->recipient_user_id)->toBe($user->id);

    $recorded = Http::recorded();
    expect($recorded)->toHaveCount(2);
    expect($recorded[0][0]['parse_mode'])->toBe('HTML');
    expect(isset($recorded[1][0]['parse_mode']))->toBeFalse();
});

test('Telegram bot handles /resumen, /soporte, /nuevo, ambiguity in documents and inline task callbacks', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $staff = userWithPermissions([
        'tasks.view', 'tasks.manage', 'clients.view',
        'documents.view', 'support.view', 'support.view_all',
        'receivables.view', 'planillas.view',
    ]);
    $staff->forceFill(['account_type' => 'staff'])->save();

    $chatId = '777111222';
    $aiConv = AiConversation::create(['user_id' => $staff->id, 'title' => 'Telegram · QA']);
    $endpoint = TelegramEndpoint::query()->create([
        'label' => 'Chat QA',
        'chat_id' => $chatId,
        'user_id' => $staff->id,
        'enabled' => true,
        'ai_conversation_id' => $aiConv->id,
        'context' => ['last_client_id' => 999],
        'created_by' => $staff->id,
    ]);

    $task = OperationalTask::create([
        'title' => 'Confirmar radicado QA',
        'description' => 'Tarea sintética para prueba Telegram.',
        'assigned_to' => $staff->id,
        'created_by' => $staff->id,
        'priority' => TaskPriority::High,
        'status' => TaskStatus::Pending,
        'due_on' => now()->toDateString(),
        'reminder_at' => now()->addHour(),
    ]);

    $clientA = Client::factory()->create(['first_names' => 'Juan', 'last_names' => 'Pérez']);
    $clientB = Client::factory()->create(['first_names' => 'Juan', 'last_names' => 'Gómez']);

    $queue = SupportQueue::create([
        'name' => 'Soporte QA',
        'slug' => 'soporte-qa-tg',
        'is_active' => true,
        'first_response_sla_minutes' => 60,
        'next_response_sla_minutes' => 60,
        'resolution_sla_minutes' => 240,
    ]);
    $conv = SupportConversation::create([
        'client_id' => $clientA->id,
        'queue_id' => $queue->id,
        'assigned_to_user_id' => $staff->id,
        'subject' => 'Consulta soporte Telegram QA',
        'status' => SupportConversationStatus::WaitingStaff,
        'priority' => SupportConversationPriority::High,
        'origin_channel' => SupportMessageChannel::Portal,
    ]);

    $post = fn (array $payload) => $this
        ->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-webhook-secret')
        ->postJson('/api/telegram/webhook', $payload)
        ->assertOk();

    // 1. /resumen
    $post([
        'update_id' => 91001,
        'message' => ['message_id' => 1, 'date' => now()->timestamp, 'chat' => ['id' => $chatId, 'type' => 'private'], 'text' => '/resumen'],
    ]);

    // 2. /soporte
    $post([
        'update_id' => 91002,
        'message' => ['message_id' => 2, 'date' => now()->timestamp, 'chat' => ['id' => $chatId, 'type' => 'private'], 'text' => '/soporte'],
    ]);

    // 3. Ambiguous client name in /documentos lists candidates instead of claiming not found.
    $post([
        'update_id' => 91003,
        'message' => ['message_id' => 3, 'date' => now()->timestamp, 'chat' => ['id' => $chatId, 'type' => 'private'], 'text' => 'documentos de Juan'],
    ]);

    // 4. Inline callback: snooze task +15m
    $post([
        'update_id' => 91004,
        'callback_query' => [
            'id' => 'cb-snooze-1',
            'data' => 'task_snooze:'.$task->id.':15',
            'message' => ['message_id' => 4, 'chat' => ['id' => $chatId, 'type' => 'private']],
        ],
    ]);

    // 5. Inline callback: complete task
    $post([
        'update_id' => 91005,
        'callback_query' => [
            'id' => 'cb-done-1',
            'data' => 'task_done:'.$task->id,
            'message' => ['message_id' => 5, 'chat' => ['id' => $chatId, 'type' => 'private']],
        ],
    ]);

    // 6. /nuevo resets AI conversation & context
    $post([
        'update_id' => 91006,
        'message' => ['message_id' => 6, 'date' => now()->timestamp, 'chat' => ['id' => $chatId, 'type' => 'private'], 'text' => '/nuevo'],
    ]);

    $allText = collect(Http::recorded())
        ->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''))
        ->implode("\n---\n");

    expect($allText)
        ->toContain('Resumen operativo')
        ->toContain('Consulta soporte Telegram QA')
        ->toContain('Varios clientes coinciden')
        ->toContain('pospuesto 15 min')
        ->toContain('marcada como completada')
        ->toContain('Conversación con el Asistente IA reiniciada');

    expect($task->fresh()->status)->toBe(TaskStatus::Done);
    expect($endpoint->fresh()->ai_conversation_id)->toBeNull();
    expect($endpoint->fresh()->context)->toBeNull();
});

test('registerWebhook syncs setMyCommands and personal test endpoint enforces linked active staff', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
    ]);
    Queue::fake();

    $admin = userWithPermissions(['notification_channels.manage']);
    $admin->forceFill(['account_type' => 'staff'])->save();

    $this->actingAs($admin)
        ->postJson('/api/telegram/webhook/register')
        ->assertOk()
        ->assertJsonPath('commands_synced', true);

    Http::assertSent(fn (ClientRequest $req): bool => str_contains($req->url(), '/setMyCommands')
        && is_array($req['commands'] ?? null)
        && count($req['commands']) >= 10);

    // Personal test refuses when not linked
    $this->actingAs($admin)
        ->postJson('/api/telegram/personal/test')
        ->assertStatus(422);

    // Link personal chat -> personal test queues SendTelegramMessage
    $ep = TelegramEndpoint::query()->create([
        'label' => 'Personal Admin',
        'chat_id' => '555444333',
        'user_id' => $admin->id,
        'enabled' => true,
        'created_by' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->postJson('/api/telegram/personal/test')
        ->assertStatus(202);

    Queue::assertPushed(SendTelegramMessage::class, fn (SendTelegramMessage $job): bool => $job->endpointId === $ep->id
        && $job->recipientUserId === $admin->id);
});

test('AI reply in Telegram sends typing indicator, formats HTML and deliverArtifact enforces ownership', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('ai_artifacts/reporte-qa.pdf', '%PDF-1.4 AI QA');

    $staff = userWithPermissions(['ai.use']);
    $staff->forceFill(['account_type' => 'staff'])->save();
    $otherStaff = userWithPermissions(['ai.use']);
    $otherStaff->forceFill(['account_type' => 'staff'])->save();

    $chatId = '666222333';
    TelegramEndpoint::query()->create([
        'label' => 'Chat IA QA',
        'chat_id' => $chatId,
        'user_id' => $staff->id,
        'enabled' => true,
        'created_by' => $staff->id,
    ]);

    config([
        'ai.enabled' => true,
        'ai.primary.base_url' => 'https://provider.test/v1',
        'ai.primary.api_key' => 'test-key',
        'ai.primary.model' => 'test-model',
    ]);

    Http::fake([
        'https://provider.test/v1/chat/completions' => Http::response([
            'id' => 'resp_tg_1',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => "### Análisis\n**Resultado clave**: todo en orden con `PILA`.",
                ],
            ]],
        ], 200),
        'api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'test-webhook-secret')
        ->postJson('/api/telegram/webhook', [
            'update_id' => 92001,
            'message' => [
                'message_id' => 10,
                'date' => now()->timestamp,
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'text' => 'Explícame el impacto normativo del decreto 1990 en la empresa',
            ],
        ])
        ->assertOk();

    Http::assertSent(fn (ClientRequest $req): bool => str_contains($req->url(), '/sendChatAction') && ($req['action'] ?? null) === 'typing');
    Http::assertSent(fn (ClientRequest $req): bool => str_contains($req->url(), '/sendMessage')
        && ($req['parse_mode'] ?? null) === 'HTML'
        && str_contains((string) ($req['text'] ?? ''), '<b>Análisis</b>')
        && str_contains((string) ($req['text'] ?? ''), '<b>Resultado clave</b>')
        && str_contains((string) ($req['text'] ?? ''), '<code>PILA</code>'));

    $artifact = AiArtifact::create([
        'user_id' => $staff->id,
        'display_filename' => 'resumen-qa.pdf',
        'mime_type' => 'application/pdf',
        'format' => 'pdf',
        'storage_path' => 'ai_artifacts/reporte-qa.pdf',
        'size_bytes' => 14,
        'expires_at' => now()->addDay(),
    ]);

    $deliveryService = app(TelegramDocumentDeliveryService::class);
    expect($deliveryService->deliverArtifact($chatId, $otherStaff, $artifact))->toBeFalse();
    expect($deliveryService->deliverArtifact($chatId, $staff, $artifact))->toBeTrue();

    Http::assertSent(fn (ClientRequest $req): bool => str_contains($req->url(), '/sendDocument'));
});
