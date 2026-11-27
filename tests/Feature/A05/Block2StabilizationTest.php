<?php

declare(strict_types=1);

use App\Domain\Affiliations\SocialSecurityEntityType;
use App\Domain\Operations\ReminderDispatcher;
use App\Domain\Operations\TaskStatus;
use App\Models\Client;
use App\Models\ClientAffiliation;
use App\Models\ClientAffiliationObservation;
use App\Models\ContributionSheet;
use App\Models\MonthlyPeriod;
use App\Models\OperationalTask;
use App\Services\WebPushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    seedPortfolioRoles();
});

it('returns 409 when resolving an affiliation observation for a type that already has an open affiliation', function (): void {
    $user = userWithPermissions(['clients.view', 'affiliations.view', 'affiliations.manage']);
    $client = Client::factory()->create();
    $existingEntity = entityOf(SocialSecurityEntityType::Afp, 'Porvenir');
    $newEntity = entityOf(SocialSecurityEntityType::Afp, 'Proteccion');

    ClientAffiliation::factory()->create([
        'client_id' => $client->id,
        'social_security_entity_id' => $existingEntity->id,
        'type' => SocialSecurityEntityType::Afp->value,
        'started_on' => '2026-01-01',
        'ended_on' => null,
    ]);

    $observation = ClientAffiliationObservation::query()->create([
        'client_id' => $client->id,
        'type' => SocialSecurityEntityType::Afp,
        'started_on' => '2026-02-01',
        'months' => ['2026-02'],
        'reason' => 'SI sin fondo',
        'dedupe_key' => 'obs-dup-'.uniqid(),
    ]);

    $response = $this->actingAs($user)
        ->postJson("/api/clients/{$client->id}/affiliation-observations/{$observation->id}/resolve", [
            'type' => SocialSecurityEntityType::Afp->value,
            'social_security_entity_id' => $newEntity->id,
        ]);

    $response->assertStatus(409);
});

it('rejects libro_operativo in on-screen report index and non-xlsx libro_operativo schedules with 422', function (): void {
    $user = userWithPermissions(['reports.view', 'reports.export', 'reports.schedule', 'clients.view']);

    $this->actingAs($user)
        ->getJson('/api/reports?type=libro_operativo')
        ->assertStatus(422)
        ->assertJsonPath('code', 'report_download_only');

    $this->actingAs($user)
        ->postJson('/api/report-schedules', [
            'name' => 'Libro PDF invalido',
            'report_type' => 'libro_operativo',
            'format' => 'pdf',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'delivery_hour' => 8,
            'filters' => [],
        ])
        ->assertStatus(422);

    $this->actingAs($user)
        ->postJson('/api/report-schedules', [
            'name' => 'Cartera filtro invalido',
            'report_type' => 'cartera',
            'format' => 'xlsx',
            'frequency' => 'weekly',
            'day_of_week' => 1,
            'delivery_hour' => 8,
            'filters' => ['from' => 'not-a-date'],
        ])
        ->assertStatus(422);
});

it('validates dates on planilla submit and markPaid and clamps per_page=0 safely', function (): void {
    $user = userWithPermissions([
        'planillas.view', 'planillas.submit', 'planillas.mark_paid',
        'tasks.view', 'documents.view', 'novelties.view',
        'reports.view', 'reports.export', 'client_update_requests.view',
    ]);

    $employer = a03_employer();
    $period = MonthlyPeriod::factory()->create([
        'period_month' => '2026-08-01',
        'status' => 'open',
    ]);

    $sheet = ContributionSheet::factory()->create([
        'monthly_period_id' => $period->id,
        'company_id' => $employer['company']->id,
        'status' => 'draft',
        'created_by' => $user->id,
    ]);

    $this->actingAs($user)
        ->postJson("/api/planillas/{$sheet->id}/submit", [
            'operator_name' => 'Aportes en Linea',
            'submitted_on' => 'not-a-date',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['submitted_on']);

    $this->actingAs($user)
        ->postJson("/api/planillas/{$sheet->id}/mark-paid", [
            'paid_on' => 'fecha-mala',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['paid_on']);

    foreach ([
        '/api/planillas?per_page=0',
        '/api/tasks?per_page=0',
        '/api/documents?per_page=0',
        '/api/novelties?per_page=0',
        '/api/reports/generated?per_page=0',
        '/api/client-profile-update-requests?per_page=0',
    ] as $uri) {
        $this->actingAs($user)->getJson($uri)->assertOk();
    }
});

it('returns 404 instead of 500 for non-numeric resource ids and non-uuid notifications', function (): void {
    $user = userWithPermissions([
        'imports.view', 'clients.view', 'affiliations.manage',
    ]);

    $this->actingAs($user)->getJson('/api/imports/not-a-number')->assertNotFound();
    $this->actingAs($user)->postJson('/api/notifications/not-a-uuid/read')->assertNotFound();
});

it('stops retrying task reminders once MAX_RETRY_ATTEMPTS is reached', function (): void {
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-10-24 09:00:00', 'UTC'));

    $operator = userWithPermissions(['tasks.view', 'tasks.manage']);
    $this->mock(WebPushService::class, function ($mock): void {
        $mock->shouldNotReceive('sendNotification');
    });

    OperationalTask::factory()->create([
        'assigned_to' => $operator->id,
        'status' => TaskStatus::Pending,
        'reminder_at' => now()->subHours(2),
        'reminder_sent_at' => now()->subMinutes(10),
        'reminder_received_at' => null,
        'reminder_dismissed_at' => null,
        'reminder_second_sent_at' => null,
        'reminder_attempts' => ReminderDispatcher::MAX_RETRY_ATTEMPTS,
    ]);

    expect(app(ReminderDispatcher::class)->dispatchDue())->toBe(0);
    Notification::assertNothingSent();
});
