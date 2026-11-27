<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Models\SamuelCatalogItem;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Synchronizes and serves cached reference catalogs from Samuel Empresarial.
 *
 * All sync operations are 100% read-only on Samuel and strip sensitive fields
 * (like EPS master passwords) before caching into `samuel_catalog_items`.
 */
final class SamuelCatalogService
{
    /** @var list<int> */
    public const DOMAIN_IDS = [2, 3, 6, 9, 11, 12, 13, 15, 16, 18, 19, 24, 25, 28];

    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Run a full read-only catalog synchronization from Samuel Empresarial.
     *
     * @return array{synced_at: string, total_items: int, catalogs: array<string, int>, errors: array<string, string>}
     */
    public function syncAll(?User $actor = null): array
    {
        $session = $this->client->authenticate(false, $actor);
        $now = now();
        $counts = [];
        $errors = [];

        // 1. Domain catalogs (`ConsultaDominoReferencia?id=N`)
        foreach (self::DOMAIN_IDS as $domainId) {
            $key = 'domain_'.$domainId;

            try {
                $resp = $this->client->getOperativo(
                    'Generales/ConsultaDominoReferencia',
                    ['id' => (string) $domainId],
                    actor: $actor,
                    operation: 'catalog.sync.'.$key,
                );
                $rows = $this->extractList($resp);
                $counts[$key] = $this->upsertItems($key, array_map(
                    static fn (array $r): array => [
                        'external_id' => (string) ($r['para_id'] ?? $r['para_referencianombrecorto'] ?? ''),
                        'code' => isset($r['para_referencianombrecorto']) ? (string) $r['para_referencianombrecorto'] : null,
                        'label' => (string) ($r['para_referencianombre'] ?? ''),
                        'parent_id' => (string) $domainId,
                        'active' => true,
                        'payload' => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                    ],
                    $rows,
                ), $now);
            } catch (\Throwable $e) {
                $errors[$key] = $e->getMessage();
            }
        }

        // 2. Colombian Departments (`ConsultaPaisDepartamento`)
        $this->runSyncBlock($counts, $errors, 'departments', function () use ($actor, $now): int {
            $resp = $this->client->getOperativo('Generales/ConsultaPaisDepartamento', [], $actor, 'catalog.sync.departments');
            $rows = $this->extractList($resp);

            return $this->upsertItems('departments', array_map(
                static fn (array $r): array => [
                    'external_id' => (string) ($r['pade_codigo'] ?? ''),
                    'code' => (string) ($r['pade_codigo'] ?? ''),
                    'label' => (string) ($r['pade_nombre'] ?? ''),
                    'parent_id' => null,
                    'active' => true,
                    'payload' => null,
                ],
                $rows,
            ), $now);
        });

        // 3. Plans (`Parametrizacion/ConsultarPlanes`)
        $this->runSyncBlock($counts, $errors, 'plans', function () use ($actor, $now): int {
            $resp = $this->client->getOperativo('Parametrizacion/ConsultarPlanes', [], $actor, 'catalog.sync.plans');
            $rows = $this->extractList($resp);

            return $this->upsertItems('plans', array_map(
                static fn (array $r): array => [
                    'external_id' => (string) ($r['plan_id'] ?? ''),
                    'code' => isset($r['plan_codigo']) ? (string) $r['plan_codigo'] : null,
                    'label' => (string) ($r['plan_nombre'] ?? ''),
                    'parent_id' => null,
                    'active' => ((int) ($r['plan_estado'] ?? 1)) === 1,
                    'payload' => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                ],
                $rows,
            ), $now);
        });

        // 4. Planilla Companies assigned to the allied company (`ConsultarEmpresaPlanillaAliada`)
        $this->runSyncBlock($counts, $errors, 'planilla_companies', function () use ($actor, $session, $now): int {
            $resp = $this->client->getOperativo(
                'Parametrizacion/ConsultarEmpresaPlanillaAliada',
                ['id' => $session->aliadaId],
                $actor,
                'catalog.sync.planilla_companies',
            );
            $rows = $this->extractList($resp);

            return $this->upsertItems('planilla_companies', array_map(
                static fn (array $r): array => [
                    'external_id' => (string) ($r['emus_id'] ?? ''),
                    'code' => isset($r['emus_nit']) ? (string) $r['emus_nit'] : null,
                    'label' => (string) ($r['emus_nombre'] ?? ''),
                    'parent_id' => isset($r['emus_id_plan']) ? (string) $r['emus_id_plan'] : null,
                    'active' => ((int) ($r['emus_estado'] ?? 1)) === 1,
                    'payload' => SamuelPayloadSanitizer::stripSensitiveKeys([
                        'emus_id' => $r['emus_id'] ?? null,
                        'emus_nit' => $r['emus_nit'] ?? null,
                        'emus_digito_verificacion' => $r['emus_digito_verificacion'] ?? null,
                        'emus_id_plan' => $r['emus_id_plan'] ?? null,
                        'emus_id_arl' => $r['emus_id_arl'] ?? null,
                        'emus_arl_riesgos' => $r['emus_arl_riesgos'] ?? null,
                        'emus_id_caja_compensacion' => $r['emus_id_caja_compensacion'] ?? null,
                        'emus_ciudad' => $r['emus_ciudad'] ?? null,
                        'emus_departamento' => $r['emus_departamento'] ?? null,
                    ]),
                ],
                $rows,
            ), $now);
        });

        // 5. Social Security Entities (`ConsultaTipoServicioDetalle?id=1..4`)
        $serviceMap = [
            1 => 'eps',
            2 => 'arl',
            3 => 'ccf',
            4 => 'afp',
        ];
        foreach ($serviceMap as $serviceId => $catalogKey) {
            $this->runSyncBlock($counts, $errors, $catalogKey, function () use ($actor, $serviceId, $catalogKey, $now): int {
                $resp = $this->client->getOperativo(
                    'Generales/ConsultaTipoServicioDetalle',
                    ['id' => (string) $serviceId],
                    $actor,
                    'catalog.sync.'.$catalogKey,
                );
                $rows = $this->extractList($resp);

                return $this->upsertItems($catalogKey, array_map(
                    static fn (array $r): array => [
                        'external_id' => (string) ($r['sede_id'] ?? ''),
                        'code' => isset($r['sede_codigo']) ? (string) $r['sede_codigo'] : null,
                        'label' => (string) ($r['sede_nombrecorto'] ?: ($r['sede_nombre'] ?? '')),
                        'parent_id' => (string) $serviceId,
                        'active' => ((int) ($r['sede_estado'] ?? 1)) === 1,
                        'payload' => SamuelPayloadSanitizer::stripSensitiveKeys([
                            'sede_id' => $r['sede_id'] ?? null,
                            'sede_codigo' => $r['sede_codigo'] ?? null,
                            'sede_nit' => $r['sede_nit'] ?? null,
                            'sede_nombre' => $r['sede_nombre'] ?? null,
                            'sede_nombrecorto' => $r['sede_nombrecorto'] ?? null,
                        ]),
                    ],
                    $rows,
                ), $now);
            });
        }

        // 6. Billing/Cotización Periods (`Recaudos/ConsultarPeriodos` — top-level JSON array!)
        $this->runSyncBlock($counts, $errors, 'periods', function () use ($actor, $now): int {
            $resp = $this->client->getOperativo('Recaudos/ConsultarPeriodos', [], $actor, 'catalog.sync.periods');
            $rows = array_is_list($resp) ? $resp : $this->extractList($resp);

            $items = [];
            foreach ($rows as $r) {
                if (! is_array($r)) {
                    continue;
                }
                $period = trim((string) ($r['fechas'] ?? $r['fechas_servicio'] ?? ''));
                if ($period === '') {
                    continue;
                }
                $items[] = [
                    'external_id' => $period,
                    'code' => $period,
                    'label' => $period,
                    'parent_id' => null,
                    'active' => true,
                    'payload' => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                ];
            }

            return $this->upsertItems('periods', $items, $now);
        });

        // 7. Banks (`Bancos/ConsultarBancosXEmpresaliada`)
        $this->runSyncBlock($counts, $errors, 'banks', function () use ($actor, $session, $now): int {
            $resp = $this->client->getOperativo(
                'Bancos/ConsultarBancosXEmpresaliada',
                ['id_aliado' => $session->aliadaId],
                $actor,
                'catalog.sync.banks',
            );
            $rows = $this->extractList($resp);

            return $this->upsertItems('banks', array_map(
                static fn (array $r): array => [
                    'external_id' => (string) ($r['id'] ?? $r['banc_id'] ?? ''),
                    'code' => isset($r['banc_cuenta']) ? (string) $r['banc_cuenta'] : null,
                    'label' => (string) ($r['ban_nombre'] ?? ''),
                    'parent_id' => isset($r['banc_tipo']) ? (string) $r['banc_tipo'] : null,
                    'active' => true,
                    'payload' => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                ],
                $rows,
            ), $now);
        });

        // 8. Third-party Advisors (52) & Client Companies (53)
        foreach ([52 => 'advisors', 53 => 'client_terceros'] as $tipo => $catalogKey) {
            $this->runSyncBlock($counts, $errors, $catalogKey, function () use ($actor, $session, $tipo, $catalogKey, $now): int {
                $resp = $this->client->getOperativo(
                    'Terceros/ConsultarTercerosTipos',
                    ['tipo' => (string) $tipo, 'aliada' => $session->aliadaId],
                    $actor,
                    'catalog.sync.'.$catalogKey,
                );
                $rows = $this->extractList($resp);

                return $this->upsertItems($catalogKey, array_map(
                    static function (array $r) use ($tipo): array {
                        $label = trim(implode(' ', array_filter([
                            $r['afte_primernombre'] ?? '',
                            $r['afte_segundonombre'] ?? '',
                            $r['afte_primerapellido'] ?? '',
                            $r['afte_segundoapellido'] ?? '',
                        ])));

                        return [
                            'external_id' => (string) ($r['afte_id'] ?? ''),
                            'code' => isset($r['afte_numeroidentificacion']) ? (string) $r['afte_numeroidentificacion'] : null,
                            'label' => $label !== '' ? $label : 'Tercero #'.($r['afte_id'] ?? ''),
                            'parent_id' => (string) $tipo,
                            'active' => true,
                            'payload' => null,
                        ];
                    },
                    $rows,
                ), $now);
            });
        }

        // 9. Void reasons (`Parametrizacion/ConsultarMotivoAnulacion?tipo=20`)
        $this->runSyncBlock($counts, $errors, 'void_reasons', function () use ($actor, $now): int {
            $resp = $this->client->getOperativo(
                'Parametrizacion/ConsultarMotivoAnulacion',
                ['tipo' => '20'],
                $actor,
                'catalog.sync.void_reasons',
            );
            $rows = $this->extractList($resp);

            return $this->upsertItems('void_reasons', array_map(
                static fn (array $r): array => [
                    'external_id' => (string) ($r['para_id'] ?? ''),
                    'code' => isset($r['para_referencianombrecorto']) ? (string) $r['para_referencianombrecorto'] : null,
                    'label' => (string) ($r['para_referencianombre'] ?? ''),
                    'parent_id' => '20',
                    'active' => true,
                    'payload' => null,
                ],
                $rows,
            ), $now);
        });

        $total = array_sum($counts);

        $this->audit->record(AuditAction::SamuelCatalogsSynced, $actor, [
            'total_items' => $total,
            'catalog_count' => count($counts),
            'error_count' => count($errors),
        ]);

        return [
            'synced_at' => $now->toIso8601String(),
            'total_items' => $total,
            'catalogs' => $counts,
            'errors' => $errors,
        ];
    }

    /**
     * Return cached cities for a Samuel department code, fetching on-demand from
     * Samuel if not yet cached locally.
     *
     * @return list<array{external_id: string, code: string|null, label: string}>
     */
    public function citiesForDepartment(string $departmentCode, ?User $actor = null): array
    {
        $departmentCode = trim($departmentCode);
        if ($departmentCode === '') {
            return [];
        }

        $cached = SamuelCatalogItem::query()
            ->where('catalog', 'cities')
            ->where('parent_id', $departmentCode)
            ->orderBy('label')
            ->get();

        if ($cached->isNotEmpty()) {
            return $cached->map(fn (SamuelCatalogItem $i): array => [
                'external_id' => $i->external_id,
                'code' => $i->code,
                'label' => $i->label,
            ])->all();
        }

        if (! $this->client->isConfigured()) {
            return [];
        }

        $resp = $this->client->getOperativo(
            'Generales/ConsultaPaisCiudadDepartamento',
            ['codigo' => $departmentCode],
            $actor,
            'catalog.sync.cities',
        );
        $rows = $this->extractList($resp);
        $now = now();

        $this->upsertItems('cities', array_map(
            static fn (array $r): array => [
                'external_id' => (string) ($r['paci_codigo'] ?? ''),
                'code' => (string) ($r['paci_codigo'] ?? ''),
                'label' => (string) ($r['paci_nombre'] ?? ''),
                'parent_id' => $departmentCode,
                'active' => true,
                'payload' => null,
            ],
            $rows,
        ), $now, replaceMissing: false);

        return SamuelCatalogItem::query()
            ->where('catalog', 'cities')
            ->where('parent_id', $departmentCode)
            ->orderBy('label')
            ->get()
            ->map(fn (SamuelCatalogItem $i): array => [
                'external_id' => $i->external_id,
                'code' => $i->code,
                'label' => $i->label,
            ])->all();
    }

    /**
     * Return grouped catalog items for frontend dropdowns.
     *
     * @param  list<string>  $catalogNames
     * @return array<string, list<array<string, mixed>>>
     */
    public function getCatalogs(array $catalogNames): array
    {
        $query = SamuelCatalogItem::query()
            ->where('active', true)
            ->orderBy('label');

        if ($catalogNames !== []) {
            $query->whereIn('catalog', $catalogNames);
        } else {
            $query->where('catalog', '!=', 'cities');
        }

        /** @var Collection<string, Collection<int, SamuelCatalogItem>> $grouped */
        $grouped = $query->get()->groupBy('catalog');

        $result = [];
        foreach ($grouped as $catalog => $items) {
            $result[$catalog] = $items->map(static fn (SamuelCatalogItem $item): array => [
                'id' => $item->external_id,
                'code' => $item->code,
                'label' => $item->label,
                'parent_id' => $item->parent_id,
                'payload' => $item->payload,
            ])->values()->all();
        }

        return $result;
    }

    /**
     * Summary counts and latest sync timestamp across cached catalogs.
     *
     * @return array{total_items: int, last_synced_at: string|null, counts: array<string, int>}
     */
    public function summary(): array
    {
        $rows = SamuelCatalogItem::query()
            ->selectRaw('catalog, COUNT(*) as total, MAX(synced_at) as last_synced')
            ->groupBy('catalog')
            ->get();

        $counts = [];
        $total = 0;
        $latest = null;

        foreach ($rows as $row) {
            $count = (int) $row->total;
            $counts[(string) $row->catalog] = $count;
            $total += $count;

            if ($row->last_synced !== null) {
                $ts = Carbon::parse((string) $row->last_synced);
                if ($latest === null || $ts->gt($latest)) {
                    $latest = $ts;
                }
            }
        }

        ksort($counts);

        return [
            'total_items' => $total,
            'last_synced_at' => $latest?->toIso8601String(),
            'counts' => $counts,
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, string>  $errors
     * @param  callable(): int  $callback
     */
    private function runSyncBlock(array &$counts, array &$errors, string $key, callable $callback): void
    {
        try {
            $counts[$key] = $callback();
        } catch (\Throwable $e) {
            $errors[$key] = $e->getMessage();
        }
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $response
     * @return list<array<string, mixed>>
     */
    private function extractList(array $response): array
    {
        $result = $response['result'] ?? null;

        if (! is_array($result)) {
            return [];
        }

        return array_values(array_filter($result, 'is_array'));
    }

    /**
     * @param  list<array{external_id: string, code: string|null, label: string, parent_id: string|null, active: bool, payload: array<string, mixed>|null}>  $items
     */
    private function upsertItems(string $catalog, array $items, Carbon $syncedAt, bool $replaceMissing = true): int
    {
        $filtered = [];
        foreach ($items as $item) {
            $extId = trim($item['external_id']);
            if ($extId === '') {
                continue;
            }
            $filtered[$extId] = [
                'catalog' => $catalog,
                'external_id' => $extId,
                'code' => $item['code'] !== null ? (trim($item['code']) !== '' ? trim($item['code']) : null) : null,
                'label' => mb_substr(trim($item['label']) !== '' ? trim($item['label']) : $extId, 0, 200),
                'parent_id' => $item['parent_id'] !== null ? (trim($item['parent_id']) !== '' ? trim($item['parent_id']) : null) : null,
                'active' => $item['active'],
                'payload' => $item['payload'] !== null ? json_encode($item['payload'], JSON_UNESCAPED_UNICODE) : null,
                'synced_at' => $syncedAt,
                'created_at' => $syncedAt,
                'updated_at' => $syncedAt,
            ];
        }

        DB::transaction(function () use ($catalog, $filtered, $replaceMissing): void {
            if ($filtered !== []) {
                SamuelCatalogItem::query()->upsert(
                    array_values($filtered),
                    ['catalog', 'external_id'],
                    ['code', 'label', 'parent_id', 'active', 'payload', 'synced_at', 'updated_at'],
                );
            }

            if ($replaceMissing && $filtered !== []) {
                SamuelCatalogItem::query()
                    ->where('catalog', $catalog)
                    ->whereNotIn('external_id', array_keys($filtered))
                    ->update(['active' => false]);
            }
        });

        return count($filtered);
    }
}
