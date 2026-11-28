<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientPilaProfile;
use App\Models\Company;
use App\Models\SamuelEntityMapping;
use App\Models\SamuelSyncLog;
use App\Models\SocialSecurityEntity;
use App\Services\Integrations\IntegrationConfig;
use App\Services\Samuel\SamuelAffiliationService;
use App\Services\Samuel\SamuelAlignmentService;
use App\Services\Samuel\SamuelCatalogService;
use App\Services\Samuel\SamuelClient;
use App\Services\Samuel\SamuelException;
use App\Services\Samuel\SamuelLookupService;
use App\Services\Samuel\SamuelOperationsService;
use App\Services\Samuel\SamuelPayloadSanitizer;
use App\Services\Samuel\SamuelPaymentService;
use App\Services\Samuel\SamuelPlanillaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST endpoints for the Samuel Empresarial integration module.
 *
 * Security invariants:
 * - Every route requires an active staff account with the matching `samuel.*` permission.
 * - Samuel credentials are stored encrypted via `IntegrationConfig` and NEVER returned.
 * - All Phase 1 remote calls against Samuel are strictly read-only.
 */
final class SamuelController extends Controller
{
    public function __construct(
        private readonly IntegrationConfig $integrations,
        private readonly SamuelClient $client,
        private readonly SamuelCatalogService $catalogs,
        private readonly SamuelLookupService $lookup,
        private readonly SamuelAlignmentService $alignment,
        private readonly SamuelAffiliationService $affiliations,
        private readonly SamuelPaymentService $payments,
        private readonly SamuelPlanillaService $planillas,
        private readonly SamuelOperationsService $operations,
        private readonly AuditRecorder $audit,
    ) {}

    public function overview(): JsonResponse
    {
        $username = $this->integrations->samuelUsername();
        $catalogSummary = $this->catalogs->summary();

        $mappingCounts = SamuelEntityMapping::query()
            ->selectRaw('local_type, COUNT(*) as total')
            ->groupBy('local_type')
            ->pluck('total', 'local_type')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $clientsTotal = Client::query()->where('status', 'active')->count();
        $clientsWithProfile = ClientPilaProfile::query()->count();
        $clientsLinked = (int) ($mappingCounts['client'] ?? 0);

        $recentLogs = SamuelSyncLog::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(static fn (SamuelSyncLog $log): array => [
                'id' => $log->id,
                'operation' => $log->operation,
                'endpoint' => $log->endpoint,
                'http_method' => $log->http_method,
                'status' => $log->status,
                'http_status' => $log->http_status,
                'latency_ms' => $log->latency_ms,
                'error_message' => $log->error_message,
                'user_name' => $log->user?->name,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'connection' => [
                'configured' => $this->integrations->samuelConfigured(),
                'source' => $this->integrations->samuelSource(),
                'base_url' => $this->integrations->samuelBaseUrl(),
                'username_masked' => $this->maskUsername($username),
                'aliada_id' => $this->integrations->samuelAliadaId(),
            ],
            'catalogs' => $catalogSummary,
            'mappings' => [
                'by_type' => $mappingCounts,
                'total' => array_sum($mappingCounts),
            ],
            'portfolio' => [
                'active_clients' => $clientsTotal,
                'clients_with_pila_profile' => $clientsWithProfile,
                'clients_linked_to_samuel' => $clientsLinked,
            ],
            'recent_logs' => $recentLogs,
        ]);
    }

    public function catalogs(Request $request): JsonResponse
    {
        $raw = trim((string) $request->query('names', ''));
        $names = $raw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $raw))));

        return response()->json([
            'catalogs' => $this->catalogs->getCatalogs($names),
            'summary' => $this->catalogs->summary(),
        ]);
    }

    public function cities(Request $request, string $departmentCode): JsonResponse
    {
        try {
            $cities = $this->catalogs->citiesForDepartment($departmentCode, $request->user());

            return response()->json([
                'department_code' => $departmentCode,
                'cities' => $cities,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'document_number' => ['required', 'string', 'min:4', 'max:32'],
            'document_type' => ['nullable', 'string', 'max:16'],
            'include_bdua' => ['nullable', 'boolean'],
        ]);

        $result = $this->lookup->lookupByDocument(
            rawDocumentNumber: (string) $validated['document_number'],
            documentTypeCode: $validated['document_type'] ?? null,
            includeBdua: (bool) ($validated['include_bdua'] ?? false),
            actor: $request->user(),
        );

        return response()->json($result);
    }

    /**
     * List Consultora DH active clients along with their Samuel link & readiness status.
     */
    public function clientQueue(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $filter = trim((string) $request->query('filter', 'all'));

        $query = Client::query()
            ->with(['pilaProfile', 'activeAffiliations.entity', 'activeCompanyAssignments.company', 'samuelMappings'])
            ->where('status', 'active')
            ->orderByDesc('updated_at');

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function ($q) use ($like): void {
                $q->where('document_number', 'ilike', $like)
                    ->orWhere('first_names', 'ilike', $like)
                    ->orWhere('last_names', 'ilike', $like);
            });
        }

        if ($filter === 'linked') {
            $query->whereHas('samuelMappings', static fn ($q) => $q->where('samuel_entity', 'afiliado'));
        } elseif ($filter === 'unlinked') {
            $query->whereDoesntHave('samuelMappings', static fn ($q) => $q->where('samuel_entity', 'afiliado'));
        }

        // Apply readiness filters across the full matched set BEFORE capping to 100 rows so no
        // incomplete or unlinked client is hidden behind an arbitrary pre-filter `limit(50)`.
        $allMapped = $query->get()->map(static function (Client $client): array {
            $readiness = SamuelPayloadSanitizer::validateAffiliationReadiness(
                $client,
                $client->pilaProfile,
                $client->activeAffiliations,
                'affiliation',
            );
            $mapping = $client->samuelMappings->firstWhere('samuel_entity', 'afiliado');

            return [
                'id' => $client->id,
                'document_type' => $client->document_type->value,
                'document_number' => $client->document_number,
                'full_name' => $client->fullName(),
                'phone' => $client->phone,
                'company_name' => $client->activeCompanyAssignments->first()?->company?->displayName(),
                'linked' => $mapping !== null,
                'samuel_id' => $mapping?->samuel_id,
                'samuel_status' => $mapping?->metadata['samuel_status'] ?? null,
                'last_synced_at' => $mapping?->last_synced_at?->toIso8601String(),
                'ready' => $readiness['ready'],
                'completion_pct' => $readiness['completion_pct'],
                'missing_count' => count($readiness['missing']),
                'warnings_count' => count($readiness['warnings']),
            ];
        });

        if ($filter === 'ready') {
            $allMapped = $allMapped->where('ready', true)->values();
        } elseif ($filter === 'incomplete') {
            $allMapped = $allMapped->where('ready', false)->values();
        }

        $totalMatching = $allMapped->count();
        $limit = max(1, min(100, (int) $request->integer('limit', 100)));

        return response()->json([
            'clients' => $allMapped->take($limit)->values()->all(),
            'total_matching' => $totalMatching,
        ]);
    }

    public function showClientProfile(Client $client): JsonResponse
    {
        $client->load(['pilaProfile', 'activeAffiliations.entity', 'activeCompanyAssignments.company', 'samuelMappings']);

        $split = SamuelPayloadSanitizer::splitFullNames($client->first_names, $client->last_names);

        return response()->json([
            'client' => [
                'id' => $client->id,
                'document_type' => $client->document_type->value,
                'document_number' => $client->document_number,
                'full_name' => $client->fullName(),
                'first_names' => $client->first_names,
                'last_names' => $client->last_names,
                'email' => $client->email,
                'phone' => $client->phone,
                'address' => $client->address,
                'city' => $client->city,
                'department' => $client->department,
                'suggested_names' => $split,
            ],
            'profile' => $client->pilaProfile?->toArray(),
            'mapping' => $client->samuelMappings->firstWhere('samuel_entity', 'afiliado')?->toArray(),
            'readiness' => [
                'affiliation' => SamuelPayloadSanitizer::validateAffiliationReadiness(
                    $client,
                    $client->pilaProfile,
                    $client->activeAffiliations,
                    'affiliation',
                ),
                'pre_affiliation' => SamuelPayloadSanitizer::validateAffiliationReadiness(
                    $client,
                    $client->pilaProfile,
                    $client->activeAffiliations,
                    'pre_affiliation',
                ),
            ],
        ]);
    }

    public function updateClientProfile(Request $request, Client $client): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['nullable', 'string', 'max:80'],
            'second_name' => ['nullable', 'string', 'max:80'],
            'first_last_name' => ['nullable', 'string', 'max:80'],
            'second_last_name' => ['nullable', 'string', 'max:80'],
            'birth_date' => ['nullable', 'date'],
            'document_expedition_date' => ['nullable', 'date'],
            'sex_code' => ['nullable', 'string', 'max:16'],
            'neighborhood' => ['nullable', 'string', 'max:120'],
            'landline_phone' => ['nullable', 'string', 'max:30'],
            'department_code' => ['nullable', 'string', 'max:20'],
            'city_code' => ['nullable', 'string', 'max:20'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'emergency_contact_cell' => ['nullable', 'string', 'max:30'],
            'pila_cotizante_type' => ['nullable', 'string', 'max:10'],
            'pila_subtipo_cotizante' => ['nullable', 'string', 'max:10'],
            'ibc_cop' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'admin_fee_cop' => ['nullable', 'integer', 'min:0', 'max:50000000'],
            'billing_period_type' => ['nullable', 'string', 'max:16'],
            'samuel_plan_id' => ['nullable', 'integer', 'min:1'],
            'samuel_planilla_company_id' => ['nullable', 'integer', 'min:1'],
            'samuel_client_tercero_id' => ['nullable', 'integer', 'min:1'],
            'samuel_advisor_tercero_id' => ['nullable', 'integer', 'min:1'],
            'arl_insurer_code' => ['nullable', 'string', 'max:20'],
            'arl_risk_class' => ['nullable', 'integer', 'min:0', 'max:5'],
            'eps_enabled' => ['nullable', 'boolean'],
            'afp_enabled' => ['nullable', 'boolean'],
            'ccf_enabled' => ['nullable', 'boolean'],
            'job_title' => ['nullable', 'string', 'max:150'],
            'job_cargo_id' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:200'],
            'beneficiaries' => ['nullable', 'array', 'max:15'],
            'additional_services' => ['nullable', 'array', 'max:15'],
            // Allow updating base contact fields right from the Samuel drawer if empty/corrected
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $clientUpdates = [];
        foreach (['address', 'phone', 'email'] as $baseField) {
            if (array_key_exists($baseField, $validated)) {
                $clientUpdates[$baseField] = $validated[$baseField];
                unset($validated[$baseField]);
            }
        }

        if ($clientUpdates !== []) {
            $client->update($clientUpdates);
        }

        if (isset($validated['notes'])) {
            $validated['notes'] = SamuelPayloadSanitizer::truncateObservation((string) $validated['notes']);
        }

        $validated['updated_by'] = $request->user()?->id;

        $profile = ClientPilaProfile::query()->updateOrCreate(
            ['client_id' => $client->id],
            $validated,
        );

        $this->audit->record(AuditAction::SamuelPilaProfileUpdated, $request->user(), [
            'client_id' => $client->id,
            'updated_fields' => array_keys($validated),
        ]);

        $client->load(['pilaProfile', 'activeAffiliations.entity']);

        return response()->json([
            'message' => 'Perfil PILA / Samuel actualizado correctamente.',
            'profile' => $profile->fresh()->toArray(),
            'readiness' => [
                'affiliation' => SamuelPayloadSanitizer::validateAffiliationReadiness(
                    $client,
                    $profile,
                    $client->activeAffiliations,
                    'affiliation',
                ),
                'pre_affiliation' => SamuelPayloadSanitizer::validateAffiliationReadiness(
                    $client,
                    $profile,
                    $client->activeAffiliations,
                    'pre_affiliation',
                ),
            ],
        ]);
    }

    public function importClient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'summary' => ['required', 'array'],
            'summary.samuel_afda_id' => ['nullable', 'string', 'max:64'],
            'summary.status' => ['nullable', 'string', 'max:32'],
            'summary.document_type_id' => ['nullable', 'max:16'],
            'summary.document_type' => ['nullable', 'string', 'max:16'],
            'summary.document_number' => ['required', 'string', 'min:4', 'max:32'],
            'summary.first_name' => ['required', 'string', 'max:80'],
            'summary.second_name' => ['nullable', 'string', 'max:80'],
            'summary.first_last_name' => ['required', 'string', 'max:80'],
            'summary.second_last_name' => ['nullable', 'string', 'max:80'],
            'summary.email' => ['nullable', 'string', 'max:255'],
            'summary.cell_phone' => ['nullable', 'string', 'max:30'],
            'summary.phone' => ['nullable', 'string', 'max:30'],
            'summary.landline_phone' => ['nullable', 'string', 'max:30'],
            'summary.address' => ['nullable', 'string', 'max:255'],
            'summary.neighborhood' => ['nullable', 'string', 'max:120'],
            'summary.department_code' => ['nullable', 'string', 'max:20'],
            'summary.city_code' => ['nullable', 'string', 'max:20'],
            'summary.sex_code' => ['nullable', 'max:16'],
            'summary.birth_date' => ['nullable', 'string', 'max:30'],
            'summary.document_expedition_date' => ['nullable', 'string', 'max:30'],
            'summary.affiliation_start_date' => ['nullable', 'string', 'max:30'],
            'summary.samuel_plan_id' => ['nullable', 'integer'],
            'summary.samuel_planilla_company_id' => ['nullable', 'integer'],
            'summary.samuel_client_tercero_id' => ['nullable', 'integer'],
            'summary.samuel_advisor_tercero_id' => ['nullable', 'integer'],
            'summary.eps_id' => ['nullable', 'max:32'],
            'summary.afp_id' => ['nullable', 'max:32'],
            'summary.ccf_id' => ['nullable', 'max:32'],
            'summary.arl_id' => ['nullable', 'max:32'],
            'summary.arl_risk_class' => ['nullable', 'integer', 'min:0', 'max:5'],
            'summary.pila_cotizante_type' => ['nullable', 'string', 'max:10'],
            'summary.pila_subtipo_cotizante' => ['nullable', 'string', 'max:10'],
            'summary.ibc_cop' => ['nullable', 'integer', 'min:0'],
            'summary.admin_fee_cop' => ['nullable', 'integer', 'min:0'],
            'summary.billing_period_type' => ['nullable', 'max:16'],
            'summary.job_title' => ['nullable', 'string', 'max:150'],
            'summary.eps_enabled' => ['nullable', 'boolean'],
            'summary.afp_enabled' => ['nullable', 'boolean'],
            'summary.ccf_enabled' => ['nullable', 'boolean'],
            'summary.emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'summary.emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'summary.emergency_contact_cell' => ['nullable', 'string', 'max:30'],
            'summary.notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $client = $this->lookup->importFromSamuel($validated['summary'], $request->user());

            return response()->json([
                'message' => 'Cliente importado y vinculado con Samuel Empresarial.',
                'client' => [
                    'id' => $client->id,
                    'document_type' => $client->document_type->value,
                    'document_number' => $client->document_number,
                    'full_name' => $client->fullName(),
                ],
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'base_url' => ['sometimes', 'string', 'url', 'max:255'],
            'username' => ['sometimes', 'string', 'min:2', 'max:120'],
            'password' => ['sometimes', 'string', 'min:2', 'max:200'],
            'aliada_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $this->integrations->saveSamuelCredentials($validated, $request->user());
            $this->client->forgetSession();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Credenciales de Samuel Empresarial guardadas de forma cifrada.',
            'connection' => [
                'configured' => $this->integrations->samuelConfigured(),
                'source' => $this->integrations->samuelSource(),
                'base_url' => $this->integrations->samuelBaseUrl(),
                'username_masked' => $this->maskUsername($this->integrations->samuelUsername()),
                'aliada_id' => $this->integrations->samuelAliadaId(),
            ],
        ]);
    }

    public function testConnection(Request $request): JsonResponse
    {
        try {
            $result = $this->client->testConnection($request->user());

            $this->audit->record(AuditAction::SamuelConnectionTested, $request->user(), [
                'ok' => true,
                'aliada_id' => $result['session']['aliada_id'] ?? null,
                'latency_ms' => $result['latency_ms'] ?? null,
            ]);

            return response()->json($result);
        } catch (SamuelException $e) {
            $status = $e->isConfigurationError ? 422 : ($e->isAuthError ? 401 : 502);

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    public function syncCatalogs(Request $request): JsonResponse
    {
        try {
            $summary = $this->catalogs->syncAll($request->user());

            return response()->json([
                'message' => sprintf('Sincronización completada: %d registros en caché.', $summary['total_items']),
                'sync' => $summary,
            ]);
        } catch (SamuelException $e) {
            $status = $e->isConfigurationError ? 422 : 502;

            return response()->json(['message' => $e->getMessage()], $status);
        }
    }

    public function mappings(): JsonResponse
    {
        $mappings = SamuelEntityMapping::query()
            ->orderBy('local_type')
            ->orderBy('samuel_entity')
            ->orderBy('samuel_label')
            ->get()
            ->map(static fn (SamuelEntityMapping $m): array => [
                'id' => $m->id,
                'local_type' => $m->local_type,
                'local_id' => $m->local_id,
                'samuel_entity' => $m->samuel_entity,
                'samuel_id' => $m->samuel_id,
                'samuel_code' => $m->samuel_code,
                'samuel_label' => $m->samuel_label,
                'last_synced_at' => $m->last_synced_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $companies = Company::query()
            ->where('status', 'active')
            ->orderBy('legal_name')
            ->get(['id', 'legal_name', 'trade_name', 'tax_id'])
            ->map(static fn (Company $c): array => [
                'id' => $c->id,
                'name' => $c->displayName(),
                'tax_id' => $c->tax_id,
            ])
            ->values()
            ->all();

        $entities = SocialSecurityEntity::query()
            ->where('status', 'active')
            ->orderBy('type')
            ->orderBy('name')
            ->get(['id', 'type', 'name', 'code'])
            ->map(static fn (SocialSecurityEntity $e): array => [
                'id' => $e->id,
                'type' => $e->type->value,
                'name' => $e->name,
                'code' => $e->code,
            ])
            ->values()
            ->all();

        return response()->json([
            'mappings' => $mappings,
            'local_companies' => $companies,
            'local_entities' => $entities,
        ]);
    }

    public function upsertMapping(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'local_type' => ['required', Rule::in(['client', 'company', 'social_security_entity'])],
            'local_id' => ['required', 'integer', 'min:1'],
            'samuel_entity' => ['required', Rule::in(['afiliado', 'empresa_planilla', 'tercero_cliente', 'tercero_asesor', 'eps', 'arl', 'ccf', 'afp'])],
            'samuel_id' => ['required', 'string', 'max:64'],
            'samuel_code' => ['nullable', 'string', 'max:64'],
            'samuel_label' => ['nullable', 'string', 'max:180'],
        ]);

        $localId = (int) $validated['local_id'];
        $existsLocally = match ($validated['local_type']) {
            'client' => Client::query()->whereKey($localId)->exists(),
            'company' => Company::query()->whereKey($localId)->exists(),
            'social_security_entity' => SocialSecurityEntity::query()->whereKey($localId)->exists(),
            default => false,
        };

        if (! $existsLocally) {
            return response()->json(['message' => 'El registro local seleccionado no existe en Consultora DH.'], 422);
        }

        $mapping = SamuelEntityMapping::query()->updateOrCreate(
            [
                'local_type' => $validated['local_type'],
                'local_id' => $localId,
                'samuel_entity' => $validated['samuel_entity'],
            ],
            [
                'samuel_id' => trim((string) $validated['samuel_id']),
                'samuel_code' => $validated['samuel_code'] ?? null,
                'samuel_label' => $validated['samuel_label'] ?? null,
                'last_synced_at' => now(),
                'synced_by' => $request->user()?->id,
            ],
        );

        $this->audit->record(AuditAction::SamuelMappingUpdated, $request->user(), [
            'mapping_id' => $mapping->id,
            'local_type' => $mapping->local_type,
            'samuel_entity' => $mapping->samuel_entity,
        ]);

        return response()->json([
            'message' => 'Equivalencia guardada correctamente.',
            'mapping' => $mapping->toArray(),
        ]);
    }

    public function deleteMapping(Request $request, SamuelEntityMapping $mapping): JsonResponse
    {
        $meta = [
            'mapping_id' => $mapping->id,
            'local_type' => $mapping->local_type,
            'samuel_entity' => $mapping->samuel_entity,
            'deleted' => true,
        ];

        $mapping->delete();

        $this->audit->record(AuditAction::SamuelMappingUpdated, $request->user(), $meta);

        return response()->json(['message' => 'Equivalencia eliminada.']);
    }

    public function logs(): JsonResponse
    {
        $logs = SamuelSyncLog::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(static fn (SamuelSyncLog $log): array => [
                'id' => $log->id,
                'operation' => $log->operation,
                'endpoint' => $log->endpoint,
                'http_method' => $log->http_method,
                'status' => $log->status,
                'http_status' => $log->http_status,
                'latency_ms' => $log->latency_ms,
                'error_message' => $log->error_message,
                'user_name' => $log->user?->name,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json(['logs' => $logs]);
    }

    /* ---------------------------------------------------------------------
     | Bulk Read-Only Alignment (Consultora DH <-> Samuel)
     | ------------------------------------------------------------------ */

    public function align(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'include_retired' => ['nullable', 'boolean'],
            'sync_operations' => ['nullable', 'boolean'],
            'days_back' => ['nullable', 'integer', 'min:7', 'max:365'],
        ]);

        try {
            $summary = $this->alignment->alignAll(
                actor: $request->user(),
                includeRetired: (bool) ($validated['include_retired'] ?? true),
                syncOperations: (bool) ($validated['sync_operations'] ?? true),
                daysBack: (int) ($validated['days_back'] ?? 90),
            );

            $ops = $summary['operations'] ?? [];

            return response()->json([
                'message' => sprintf(
                    'Alineación total lista: %d/%d clientes vinculados, %d pagos, %d planillas y %d obligaciones pendientes.',
                    $summary['clients_matched'],
                    $summary['clients_total'],
                    (int) ($ops['payments_synced'] ?? 0),
                    (int) ($ops['planillas_synced'] ?? 0),
                    (int) ($ops['pending_obligations_created'] ?? 0),
                ),
                'alignment' => $summary,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], $e->isConfigurationError ? 422 : 502);
        }
    }

    /* ---------------------------------------------------------------------
     | Fase 2: Afiliaciones, Documentos PDF, ARL AXA/SURA e Inactivación
     | ------------------------------------------------------------------ */

    public function calculateAffiliation(Request $request, Client $client): JsonResponse
    {
        $validated = $request->validate([
            'ibc' => ['nullable', 'integer', 'min:0'],
            'plan' => ['nullable', 'integer', 'min:1'],
            'porcearl' => ['nullable', 'string', 'max:20'],
            'tercerocliente' => ['nullable', 'integer', 'min:1'],
            'terceroasesor' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $quote = $this->affiliations->calculateAffiliation($client, $validated, $request->user());

            return response()->json(['quote' => $quote]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], $e->isConfigurationError ? 422 : 502);
        }
    }

    public function submitPreAffiliation(Request $request, Client $client): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'start_date' => ['nullable', 'date'],
            'affiliation_fee_cop' => ['required', 'integer', 'min:0'],
            'payment_method_id' => ['required', 'string', 'max:16'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'transitory_days' => ['nullable', 'integer', 'min:0', 'max:30'],
        ]);

        try {
            $result = $this->affiliations->submitPreAffiliation(
                localClient: $client,
                input: $validated,
                actor: $request->user(),
                idempotencyKey: (string) ($validated['idempotency_key'] ?? ('pre-'.$client->id.'-'.Str::uuid())),
            );

            return response()->json([
                'message' => 'Pre-Afiliación enviada correctamente a Samuel Empresarial.',
                'data' => $result,
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function submitAffiliation(Request $request, Client $client): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'op' => ['nullable', Rule::in(['G', 'M'])],
            'start_date' => ['nullable', 'date'],
            'affiliation_fee_cop' => ['nullable', 'integer', 'min:0'],
            'payment_method_id' => ['nullable', 'string', 'max:16'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'entry_type' => ['nullable', 'string', 'max:32'],
            'ccf_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'transitory_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'samuel_eps_id' => ['nullable', 'string', 'max:32'],
            'samuel_afp_id' => ['nullable', 'string', 'max:32'],
            'samuel_ccf_id' => ['nullable', 'string', 'max:32'],
            'id_document_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->affiliations->submitAffiliation(
                localClient: $client,
                input: $validated,
                actor: $request->user(),
                idempotencyKey: (string) ($validated['idempotency_key'] ?? ('aff-'.$client->id.'-'.Str::uuid())),
            );

            return response()->json([
                'message' => 'Afiliación registrada correctamente en Samuel Empresarial.',
                'data' => $result,
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function clientDocuments(Client $client): JsonResponse
    {
        $docs = ClientDocument::query()
            ->with('documentType:id,name')
            ->where('client_id', $client->id)
            ->whereNull('archived_at')
            ->latest('id')
            ->limit(40)
            ->get()
            ->map(static fn (ClientDocument $d): array => [
                'id' => $d->id,
                'title' => $d->title ?: $d->original_name,
                'original_name' => $d->original_name,
                'type_name' => $d->documentType?->name,
                'mime_type' => $d->mime_type,
                'size_bytes' => $d->size_bytes,
                'created_at' => $d->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json(['documents' => $docs]);
    }

    /**
     * Inline PDF/image preview for a local Consultora DH client document (strictly scoped to the client).
     */
    public function previewLocalDocument(Client $client, ClientDocument $document): StreamedResponse
    {
        if ($document->client_id !== $client->id || $document->archived_at !== null) {
            abort(404);
        }

        $disk = Storage::disk('documents');
        if (! $disk->exists($document->stored_path)) {
            abort(404);
        }

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($document->original_name ?: 'documento.pdf')) ?: 'documento.pdf';
        $mime = (string) ($document->mime_type ?: 'application/pdf');

        return response()->stream(function () use ($disk, $document): void {
            $stream = $disk->readStream($document->stored_path);
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$safeName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Secure HTTPS inline PDF preview proxy for Samuel's remote support PDFs
     * (`PrySamuelOperativo/Public/DocuAfi/{aliada}/{doc}/{PREFIX}{doc}.pdf`).
     */
    public function previewSamuelDocument(Request $request, string $documentNumber, string $slot): Response|JsonResponse
    {
        $digits = SamuelPayloadSanitizer::sanitizeDigits($documentNumber);
        $slotKey = strtolower(trim($slot));
        $prefixMap = [
            'cc' => 'CC',
            'eps' => 'EPS',
            'arl' => 'ARL',
            'ccf' => 'CCF',
            'afp' => 'AFP',
            'docu' => 'Docu_',
        ];

        if ($digits === '' || ! isset($prefixMap[$slotKey])) {
            return response()->json(['message' => 'Parámetros de soporte inválidos.'], 422);
        }

        try {
            $session = $this->client->authenticate(false, $request->user());
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $prefix = $prefixMap[$slotKey];
        $relativePath = sprintf(
            'PrySamuelOperativo/Public/DocuAfi/%d/%s/%s%s.pdf',
            $session->aliadaId,
            $digits,
            $prefix,
            $digits,
        );

        $file = $this->client->fetchBinary($relativePath, $request->user(), 'documents.preview.'.$slotKey);
        if ($file === null && $slotKey === 'cc') {
            $fallbackPath = sprintf(
                'PrySamuelOperativo/Public/DocuAfi/%d/%s/Docu_%s.pdf',
                $session->aliadaId,
                $digits,
                $digits,
            );
            $file = $this->client->fetchBinary($fallbackPath, $request->user(), 'documents.preview.cc_fallback');
        }

        if ($file === null) {
            return response()->json([
                'message' => 'El soporte PDF no se encuentra disponible en Samuel para este afiliado. Puedes subirlo desde Consultora DH.',
            ], 404);
        }

        return response($file['contents'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s%s.pdf"', $prefix, $digits),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Unified new-client registration from Samuel Hub (creates Client + PILA Profile +
     * Company Assignment + SS Affiliations in one transaction, and optionally submits to Samuel).
     */
    public function registerClient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'document_type' => ['required', 'string', 'max:16'],
            'document_number' => ['required', 'string', 'min:4', 'max:32'],
            'first_name' => ['required', 'string', 'max:80'],
            'second_name' => ['nullable', 'string', 'max:80'],
            'first_last_name' => ['required', 'string', 'max:80'],
            'second_last_name' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['required', 'string', 'min:7', 'max:30'],
            'landline_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:255'],
            'neighborhood' => ['nullable', 'string', 'max:120'],
            'birth_date' => ['required', 'date'],
            'document_expedition_date' => ['required', 'date'],
            'sex_code' => ['required', 'string', 'max:16'],
            'department_code' => ['required', 'string', 'max:20'],
            'city_code' => ['required', 'string', 'max:20'],
            'samuel_plan_id' => ['required', 'integer', 'min:1'],
            'samuel_planilla_company_id' => ['required', 'integer', 'min:1'],
            'samuel_client_tercero_id' => ['nullable', 'integer', 'min:1'],
            'samuel_advisor_tercero_id' => ['nullable', 'integer', 'min:1'],
            'arl_risk_class' => ['required', 'integer', 'min:0', 'max:5'],
            'pila_cotizante_type' => ['required', 'string', 'max:10'],
            'pila_subtipo_cotizante' => ['required', 'string', 'max:10'],
            'ibc_cop' => ['required', 'integer', 'min:0', 'max:100000000'],
            'admin_fee_cop' => ['required', 'integer', 'min:0', 'max:50000000'],
            'billing_period_type' => ['nullable', 'string', 'max:16'],
            'eps_enabled' => ['nullable', 'boolean'],
            'afp_enabled' => ['nullable', 'boolean'],
            'ccf_enabled' => ['nullable', 'boolean'],
            'samuel_eps_id' => ['nullable', 'string', 'max:32'],
            'samuel_afp_id' => ['nullable', 'string', 'max:32'],
            'samuel_ccf_id' => ['nullable', 'string', 'max:32'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'emergency_contact_cell' => ['nullable', 'string', 'max:30'],
            'job_title' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:200'],
            'start_date' => ['nullable', 'date'],
            'affiliate_in_samuel' => ['nullable', 'boolean'],
            'confirmed' => ['nullable', 'boolean'],
            'affiliation_fee_cop' => ['nullable', 'integer', 'min:0'],
            'payment_method_id' => ['nullable', 'string', 'max:16'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
        ]);

        $wantsSamuel = (bool) ($validated['affiliate_in_samuel'] ?? false);
        if ($wantsSamuel && ! ((bool) ($validated['confirmed'] ?? false))) {
            return response()->json(['message' => 'Debes confirmar explícitamente el envío a Samuel producción.'], 422);
        }

        try {
            $client = $this->lookup->registerCompleteClient($validated, $request->user());
            $affiliationResult = null;

            if ($wantsSamuel) {
                $affiliationResult = $this->affiliations->submitAffiliation(
                    localClient: $client,
                    input: [
                        'op' => 'G',
                        'start_date' => $validated['start_date'] ?? now()->format('Y-m-d'),
                        'affiliation_fee_cop' => $validated['affiliation_fee_cop'] ?? 0,
                        'payment_method_id' => $validated['payment_method_id'] ?? '66',
                        'payment_reference' => $validated['payment_reference'] ?? null,
                        'samuel_eps_id' => $validated['samuel_eps_id'] ?? null,
                        'samuel_afp_id' => $validated['samuel_afp_id'] ?? null,
                        'samuel_ccf_id' => $validated['samuel_ccf_id'] ?? null,
                    ],
                    actor: $request->user(),
                    idempotencyKey: 'reg-aff-'.$client->id.'-'.Str::uuid(),
                );
            }

            return response()->json([
                'message' => $wantsSamuel
                    ? 'Cliente registrado en Consultora DH y afiliado en Samuel Empresarial.'
                    : 'Cliente y perfil PILA registrados en Consultora DH.',
                'client' => [
                    'id' => $client->id,
                    'document_type' => $client->document_type->value,
                    'document_number' => $client->document_number,
                    'full_name' => $client->fullName(),
                ],
                'affiliation' => $affiliationResult,
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function uploadDocuments(Request $request, Client $client): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'file_cc' => ['nullable', 'integer', 'min:1'],
            'file_eps' => ['nullable', 'integer', 'min:1'],
            'file_arl' => ['nullable', 'integer', 'min:1'],
            'file_ccf' => ['nullable', 'integer', 'min:1'],
            'file_afp' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->affiliations->uploadDocuments($client, $validated, $request->user());

            return response()->json([
                'message' => 'Documentos enviados correctamente a Samuel Empresarial.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function enrollArl(Request $request, Client $client): JsonResponse
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);

        try {
            $result = $this->affiliations->enrollArl($client, $request->user());

            return response()->json([
                'message' => 'Solicitud de afiliación ARL procesada en Samuel.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function arlCertificate(Request $request, Client $client): JsonResponse
    {
        try {
            $result = $this->affiliations->requestArlCertificate($client, $request->user());

            return response()->json(['data' => $result]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function deactivateAffiliate(Request $request, Client $client): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'observation' => ['required', 'string', 'min:4', 'max:200'],
        ]);

        try {
            $result = $this->affiliations->deactivateAffiliate(
                $client,
                (string) $validated['observation'],
                $request->user(),
            );

            return response()->json([
                'message' => 'Afiliado inactivado en Samuel Empresarial.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /* ---------------------------------------------------------------------
     | Fase 3: Recaudo, Liquidación en Vivo, Confirmación y Anulación
     | ------------------------------------------------------------------ */

    public function pendingPayments(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'document_number' => ['required', 'string', 'min:4', 'max:32'],
            'period' => ['required', 'string', 'max:20'],
            'document_type_id' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $data = $this->payments->lookupPendingForPeriod(
                (string) $validated['document_number'],
                (string) $validated['period'],
                $validated['document_type_id'] ?? null,
                $request->user(),
            );

            return response()->json($data);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function liquidatePayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan' => ['required', 'string', 'max:20'],
            'ibc' => ['required', 'integer', 'min:0'],
            'admon' => ['required', 'integer', 'min:0'],
            'dias' => ['nullable', 'integer', 'min:1', 'max:30'],
            'fechaingreso' => ['required', 'string', 'max:20'],
            'id' => ['required', 'string', 'max:32'],
            'periodo' => ['required', 'string', 'max:20'],
            'riesgo' => ['required', 'integer', 'min:0', 'max:5'],
            'planespecial' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $quote = $this->payments->liquidate($validated, $request->user());

            return response()->json(['liquidation' => $quote]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function generateReceipt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'identificacion' => ['required', 'string', 'min:4', 'max:32'],
            'periodo' => ['required', 'string', 'max:20'],
            'recaudo' => ['required', 'numeric', 'min:0'],
            'fecha_pago' => ['required', 'date'],
            'afad_id_forma_pago' => ['required', 'string', 'max:16'],
            'referencia_pago_1' => ['required', 'string', 'max:120'],
            'referencia_pago_2' => ['nullable', 'string', 'max:120'],
            'afad_descripcion_forma_pago' => ['nullable', 'string', 'max:200'],
            'afda_observacion' => ['nullable', 'string', 'max:200'],
            'local_payment_id' => ['nullable', 'integer', 'min:1'],
            'payload' => ['nullable', 'array'],
        ]);

        $merged = array_merge($validated['payload'] ?? [], $validated);
        unset($merged['confirmed'], $merged['idempotency_key'], $merged['payload']);

        try {
            $result = $this->payments->generateReceipt(
                $merged,
                $request->user(),
                (string) ($validated['idempotency_key'] ?? ('rcpt-'.Str::uuid())),
            );

            return response()->json([
                'message' => 'Recibo de recaudo emitido en Samuel Empresarial.',
                'data' => $result,
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function pendingConfirmations(Request $request): JsonResponse
    {
        $startDate = $request->query('fecha_inicial');
        $endDate = $request->query('fecha_final');

        try {
            $rows = $this->payments->listPendingConfirmations(
                is_string($startDate) && $startDate !== '' ? $startDate : null,
                is_string($endDate) && $endDate !== '' ? $endDate : null,
                $request->user(),
            );

            return response()->json(['receipts' => $rows]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function confirmReceipt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'receipt_number' => ['required', 'string', 'max:64'],
            'observation' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $result = $this->payments->confirmReceipt(
                (string) $validated['receipt_number'],
                (string) ($validated['observation'] ?? ''),
                $request->user(),
            );

            return response()->json([
                'message' => 'Recibo confirmado correctamente en Samuel.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function voidReceipt(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'id_recibo' => ['required', 'string', 'max:64'],
            'numero_recibo' => ['required', 'string', 'max:64'],
            'motivo_anulacion' => ['required', 'string', 'max:32'],
            'motivo_observacion' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        try {
            $result = $this->payments->voidReceipt($validated, $request->user());

            return response()->json([
                'message' => 'Recibo anulado correctamente en Samuel.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /* ---------------------------------------------------------------------
     | Fase 4: Planillas PILA (Consulta, Planos, ARUS/SIMPLE, Reporte, PSE)
     | ------------------------------------------------------------------ */

    public function eligiblePlanillaAffiliates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'empresa_planilla_id' => ['required', 'integer', 'min:1'],
            'period' => ['required', 'string', 'max:20'],
            'opcion' => ['required', 'string', 'max:16'],
        ]);

        try {
            $rows = $this->planillas->listEligibleAffiliates(
                (int) $validated['empresa_planilla_id'],
                (string) $validated['period'],
                (string) $validated['opcion'],
                $request->user(),
            );

            return response()->json([
                'affiliates' => $rows,
                'options' => SamuelPlanillaService::PLANILLA_OPTIONS,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function listPlanillas(Request $request): JsonResponse
    {
        $estado = (string) $request->query('estado', 'P');

        try {
            $rows = $this->planillas->listPlanillas($estado, $request->user());

            return response()->json([
                'estado' => strtoupper($estado) === 'A' ? 'A' : 'P',
                'planillas' => $rows,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function generatePlanilla(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'variant' => ['nullable', Rule::in(['PlanoPlanillaEps', 'PlanoPlanillaEps_A', 'PlanoPlanillaEps_C', 'PlanoPlanillaEps_PA', 'PlanoPlanillaEps_X'])],
            'payload' => ['required', 'array'],
        ]);

        $body = array_merge($validated['payload'], [
            'variant' => $validated['variant'] ?? 'PlanoPlanillaEps',
        ]);

        try {
            $result = $this->planillas->generateFlatFile(
                $body,
                $request->user(),
                (string) ($validated['idempotency_key'] ?? ('pln-'.Str::uuid())),
            );

            return response()->json([
                'message' => 'Solicitud de plano PILA procesada en Samuel.',
                'data' => $result,
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function validatePlanillaOperator(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'operator' => ['required', Rule::in(['arus', 'simple'])],
            'payload' => ['required', 'array'],
        ]);

        try {
            $result = $this->planillas->validateWithOperator(
                (string) $validated['operator'],
                $validated['payload'],
                $request->user(),
            );

            return response()->json(['data' => $result]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reportPlanilla(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'payload' => ['required', 'array'],
        ]);

        try {
            $result = $this->planillas->reportPlanilla($validated['payload'], $request->user());

            return response()->json([
                'message' => 'Planilla reportada en Samuel.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function recordPlanillaTransfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'idplanilla' => ['required', 'string', 'max:64'],
            'idtranferencia' => ['required', 'string', 'max:120'],
            'numeroplanilla' => ['nullable', 'string', 'max:64'],
            'nit' => ['nullable', 'string', 'max:32'],
            'totales' => ['nullable', 'numeric', 'min:0'],
            'pse' => ['nullable', 'string', 'max:2000'],
            'local_sheet_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->planillas->recordTransferAndSync(
                $validated,
                isset($validated['local_sheet_id']) ? (int) $validated['local_sheet_id'] : null,
                $request->user(),
            );

            return response()->json([
                'message' => 'Referencia de pago registrada y sincronizada.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function planillaItems(Request $request): JsonResponse
    {
        $fileName = trim((string) $request->query('file_name', ''));
        if ($fileName === '') {
            return response()->json(['message' => 'Indica el nombre de archivo de la planilla.'], 422);
        }

        try {
            return response()->json([
                'file_name' => $fileName,
                'items' => $this->planillas->listPlanillaItems($fileName, $request->user()),
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function deletePlanilla(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'file_name' => ['required', 'string', 'max:180'],
            'rpded_ids' => ['nullable', 'array'],
            'rpded_ids.*' => ['string', 'max:64'],
        ]);

        try {
            $result = $this->planillas->deletePlanilla(
                (string) $validated['file_name'],
                $request->user(),
                $validated['rpded_ids'] ?? [],
            );

            return response()->json([
                'message' => 'Planilla desvinculada/eliminada en Samuel.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /* ---------------------------------------------------------------------
     | Fase 5: Morosos Sin Recaudo e Incapacidades CIE-10
     | ------------------------------------------------------------------ */

    public function delinquentAffiliates(Request $request): JsonResponse
    {
        $period = trim((string) $request->query('period', ''));
        if ($period === '') {
            return response()->json(['message' => 'Debes seleccionar un periodo para consultar morosos.'], 422);
        }

        try {
            $rows = $this->operations->listDelinquentAffiliates($period, $request->user());

            return response()->json(['period' => $period, 'affiliates' => $rows]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function searchCie10(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('term', ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['items' => []]);
        }

        try {
            return response()->json(['items' => $this->operations->searchCie10($term, $request->user())]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function listIncapacities(Request $request): JsonResponse
    {
        try {
            $rows = $this->operations->listIncapacities(
                is_string($request->query('status')) ? (string) $request->query('status') : null,
                is_string($request->query('document_number')) ? (string) $request->query('document_number') : null,
                $request->user(),
            );

            return response()->json(['incapacities' => $rows]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function submitIncapacity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'client_document_id' => ['nullable', 'integer', 'min:1'],
            'inen_fecha_inicio' => ['required', 'date'],
            'inen_fecha_final' => ['required', 'date', 'after_or_equal:inen_fecha_inicio'],
            'inen_fecha_expedicion' => ['required', 'date'],
            'inen_dias' => ['required', 'integer', 'min:1', 'max:365'],
            'inen_id_incapacidad_tipo' => ['required', 'string', 'max:16'],
            'inen_incapacidad_prorroga' => ['required', 'string', 'max:16'],
            'inen_codigo_diagnostico' => ['required', 'string', 'max:20'],
            'inen_nombre_diagnostico' => ['nullable', 'string', 'max:200'],
            'inen_causa' => ['required', 'string', 'max:16'],
            'inen_incapacidad_observacion' => ['nullable', 'string', 'max:200'],
            'afda_id_afiliado' => ['required', 'string', 'max:32'],
            'afda_id_tipo_identificacion' => ['nullable', 'string', 'max:16'],
            'afda_numeroidentificacion' => ['required', 'string', 'max:32'],
            'afad_id_empresa_planilla' => ['nullable', 'string', 'max:32'],
            'afad_id_eps_inc' => ['nullable', 'string', 'max:32'],
            'afad_arl_inc' => ['nullable', 'string', 'max:32'],
            'afiliado' => ['nullable', 'string', 'max:200'],
        ]);

        $localClient = ! empty($validated['client_id']) ? Client::query()->find((int) $validated['client_id']) : null;
        $docId = ! empty($validated['client_document_id']) ? (int) $validated['client_document_id'] : null;

        try {
            $result = $this->operations->submitIncapacity(
                $validated,
                $localClient,
                $docId,
                $request->user(),
                (string) ($validated['idempotency_key'] ?? ('inc-'.Str::uuid())),
            );

            return response()->json([
                'message' => 'Incapacidad radicada en Samuel Empresarial.',
                'data' => $result,
            ], 201);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateIncapacityStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirmed' => ['required', 'accepted'],
            'id_inca_encabezado' => ['required', 'string', 'max:32'],
            'id_estado' => ['nullable', 'string', 'max:16'],
            'inmo_estado' => ['nullable', 'string', 'max:80'],
            'afiliado' => ['nullable', 'string', 'max:200'],
            'inca_estado' => ['required', 'string', 'max:16'],
            'inca_nota' => ['nullable', 'string', 'max:200'],
            'inca_fecha_estado' => ['required', 'date'],
            'inca_valor_pagado' => ['nullable', 'numeric', 'min:0'],
            'inca_forma_pago' => ['nullable', 'string', 'max:32'],
            'inca_banco_origen' => ['nullable', 'string', 'max:64'],
            'inca_cta_destino' => ['nullable', 'string', 'max:64'],
            'inca_banco_destino' => ['nullable', 'string', 'max:64'],
            'inca_banco_pagado' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $this->operations->updateIncapacityStatus($validated, $request->user());

            return response()->json([
                'message' => 'Estado de incapacidad actualizado en Samuel.',
                'data' => $result,
            ]);
        } catch (SamuelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function maskUsername(?string $username): ?string
    {
        if ($username === null || $username === '') {
            return null;
        }

        $len = mb_strlen($username);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return mb_substr($username, 0, 2).str_repeat('*', max(2, $len - 4)).mb_substr($username, -2);
    }
}
