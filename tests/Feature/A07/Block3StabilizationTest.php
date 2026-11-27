<?php

declare(strict_types=1);

use App\Domain\Ai\AiToolRejected;
use App\Domain\Assistant\AiTaskService;
use App\Domain\Documents\StructuredTable;
use App\Models\AiActionProposal;
use App\Models\AiConversation;
use App\Models\Client;
use App\Services\Ai\AiAvailability;
use App\Services\Ai\AiModelHealth;
use App\Services\Ai\AiProviderResolver;
use App\Services\Ai\ModelCandidate;
use App\Services\Ai\ModelPool;
use App\Services\Ai\Tools\ClientSearchTool;
use App\Services\Ai\Tools\CreateAutomationRuleTool;
use App\Services\Ai\Tools\CreateOperationalTaskTool;
use App\Services\Ai\Tools\CreateReportTool;
use App\Services\Ai\Tools\ReportPreviewTool;
use App\Services\Ai\Tools\TeamDirectoryTool;
use App\Services\Ai\Xlsx\FormulaValidator;
use Illuminate\Http\UploadedFile;

beforeEach(function (): void {
    seedPortfolioRoles();
});

it('validates SUMIF 3-argument range syntax properly in FormulaValidator', function (): void {
    $validator = new FormulaValidator;
    $sheets = ['Cartera'];
    $bounds = ['Cartera' => ['rows' => 20, 'cols' => 5]];

    // Valid 3-arg SUMIF: range, scalar criteria, sum_range
    expect(fn () => $validator->validate('=SUMIF(A2:A10, "Pagado", C2:C10)', 'Cartera', $bounds, $sheets))
        ->not->toThrow(InvalidArgumentException::class);

    // Invalid: range in criteria position (2nd arg)
    expect(fn () => $validator->validate('=SUMIF(A2:A10, B2:B10, C2:C10)', 'Cartera', $bounds, $sheets))
        ->toThrow(InvalidArgumentException::class);

    // Invalid: scalar in sum_range position (3rd arg)
    expect(fn () => $validator->validate('=SUMIF(A2:A10, "Pagado", C2)', 'Cartera', $bounds, $sheets))
        ->toThrow(InvalidArgumentException::class);
});

it('preserves column 0 and negative Colombian thousands in StructuredTable', function (): void {
    $table = StructuredTable::fromRawRows([
        ['Pagado', 'Obligacion', 'Cliente'],
        ['100.000', '250.000', 'Ana Perez'],
    ]);

    expect($table->paidColumn)->toBe(0)
        ->and($table->obligationColumn)->toBe(1)
        ->and($table->clientColumn)->toBe(2);

    expect(StructuredTable::parseNumber('-1.250.000'))->toBe(-1250000)
        ->and(StructuredTable::parseNumber('-50.000'))->toBe(-50000);
});

it('skips Cloudflare candidates when account_id placeholder is unresolved', function (): void {
    config()->set('ai.providers', [
        'cloudflare' => [
            'enabled' => true,
            'base_url' => 'https://api.cloudflare.com/client/v4/accounts/{account_id}/ai/v1',
            'account_id' => '',
            'api_key' => 'cf-test-key',
            'models' => ['@cf/meta/llama-3.1-8b-instruct'],
            'data_policy' => 'standard',
        ],
    ]);

    $candidates = app(ModelPool::class)->all();
    $cf = array_filter($candidates, static fn (ModelCandidate $c): bool => str_contains($c->baseUrl, 'cloudflare.com'));

    expect($cf)->toBeEmpty();
});

it('excludes toolsUnsupported candidates from tool-requiring AiAvailability operations', function (): void {
    config()->set('ai.primary', [
        'base_url' => 'https://provider-a.test/v1',
        'api_key' => 'key-a',
        'model' => 'model-a',
        'data_policy' => 'standard',
    ]);
    config()->set('ai.fallback', []);
    config()->set('ai.pool', []);
    config()->set('ai.providers', []);

    $resolver = app(AiProviderResolver::class);
    $health = app(AiModelHealth::class);
    $candidate = $resolver->pool()[0];
    $health->reset($candidate);
    $health->markToolsUnsupported($candidate);

    $report = app(AiAvailability::class)->report();

    expect($report['internal_data']['ready'])->toBe(0)
        ->and($report['general_chat']['ready'])->toBe(1);

    $health->reset($candidate);
});

it('enforces reports.export in CreateReportTool, rejects libro_operativo, and searches full names case-insensitively', function (): void {
    $viewerOnly = userWithPermissions(['reports.view', 'clients.view', 'tasks.view', 'ai.use']);

    $createReport = app(CreateReportTool::class);
    $preview = app(ReportPreviewTool::class);

    expect(fn () => $createReport->validate(['report_type' => 'libro_operativo', 'format' => 'xlsx']))
        ->toThrow(AiToolRejected::class);

    expect(fn () => $preview->validate(['report_type' => 'libro_operativo']))
        ->toThrow(AiToolRejected::class);

    expect(fn () => $createReport->authorizeProposal($viewerOnly, ['report_type' => 'cartera', 'format' => 'xlsx']))
        ->toThrow(AiToolRejected::class);

    $client = Client::factory()->create([
        'first_names' => 'Camila Andrea',
        'last_names' => 'Quintero Ruiz',
    ]);

    $searchResult = app(ClientSearchTool::class)->execute(['query' => 'camila andrea quintero', 'limit' => 5], $viewerOnly);
    expect($searchResult['found'])->toBeGreaterThanOrEqual(1);

    $staff = userWithPermissions(['tasks.view']);
    $staff->forceFill(['name' => 'María Fernanda López'])->save();
    $teamResult = app(TeamDirectoryTool::class)->execute(['query' => 'maría fernanda'], $viewerOnly);
    expect($teamResult['count'])->toBeGreaterThanOrEqual(1);
});

it('validates calendar dates, HH:MM times, and spoofed async uploads', function (): void {
    $taskTool = app(CreateOperationalTaskTool::class);
    expect(fn () => $taskTool->validate([
        'title' => 'Llamar cliente',
        'assigned_to' => 1,
        'due_on' => '2026-02-31',
    ]))->toThrow(AiToolRejected::class);

    $autoTool = app(CreateAutomationRuleTool::class);
    expect(fn () => $autoTool->validate([
        'name' => 'Regla hora mala',
        'trigger_type' => 'schedule',
        'trigger_config' => ['frequency' => 'daily', 'time' => '99:99'],
        'actions' => [
            ['action_type' => 'internal_notification', 'config' => ['user_ids' => [1], 'title' => 't', 'message' => 'm'], 'position' => 0],
        ],
    ]))->toThrow(AiToolRejected::class);

    $user = userWithPermissions(['ai.use']);
    $spoofed = UploadedFile::fake()->createWithContent('fake.pdf', 'NOT A REAL PDF FILE');

    expect(fn () => app(AiTaskService::class)->queueDocumentUpload($spoofed, $user))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects already confirmed proposals instead of overwriting them to rejected', function (): void {
    $user = userWithPermissions(['ai.use']);
    $conversation = AiConversation::query()->create(['user_id' => $user->id, 'title' => 'Test']);
    $proposal = AiActionProposal::query()->create([
        'user_id' => $user->id,
        'ai_conversation_id' => $conversation->id,
        'tool' => 'create_operational_task',
        'arguments' => ['title' => 'Test', 'assigned_to' => $user->id],
        'status' => AiActionProposal::CONFIRMED,
        'expires_at' => now()->addMinutes(15),
    ]);

    $this->actingAs($user)
        ->postJson("/api/ai/action-proposals/{$proposal->id}/reject")
        ->assertStatus(400);

    expect($proposal->fresh()->status)->toBe(AiActionProposal::CONFIRMED);
});
