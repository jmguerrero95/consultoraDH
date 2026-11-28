<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Planillas\ContributionSheetStatus;
use App\Models\ContributionSheet;
use App\Models\SamuelEntityMapping;
use App\Models\SamuelSyncLog;
use App\Models\User;

/**
 * Fase 4 operational service: Planillas PILA (eligible affiliates, flat-file
 * generation, ARUS/SIMPLE validation, reporting, PSE transfer sync, deletion).
 */
final class SamuelPlanillaService
{
    /** @var array<string, string> */
    public const PLANILLA_OPTIONS = [
        '1' => 'OPCION A Y C',
        '32' => 'PLANILLA INTEGRAL (EPS - ARL - CCF)',
        '25' => 'PLAN 5',
        '26' => 'PLANILLA (Opción Nueva)',
        '33' => 'PLANILLA PLAN 10 (EPS - ARL - CCF)',
        '22' => 'PLANILLA CCF Y ARL',
        '8' => 'ASOINTEGRAL',
        '5' => 'TIPO K (ARL Riesgo 1–3)',
        '6' => 'TIPO Y (ARL Riesgo 4–5)',
        '7' => 'TIPO J (Mora)',
    ];

    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Read-only list of affiliates who have paid receipts and are ready to be
     * included in a PILA planilla.
     *
     * @return list<array<string, mixed>>
     */
    public function listEligibleAffiliates(
        int $empresaPlanillaId,
        string $period,
        string $opcion,
        User $actor,
    ): array {
        $session = $this->client->authenticate(false, $actor);

        $resp = $this->client->getOperativo(
            'Recaudos/ConsultarAfiliadoConPagoPeriodoOpciones',
            [
                'empresaplanilla' => $empresaPlanillaId,
                'aliada' => $session->aliadaId,
                'periodo' => trim($period),
                'novedad' => 'N',
                'opcion' => trim($opcion),
            ],
            actor: $actor,
            operation: 'planilla.list_eligible',
            timeoutSeconds: 25,
        );

        return is_array($resp['result'] ?? null)
            ? array_values(array_map(
                static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                array_filter($resp['result'], 'is_array'),
            ))
            : [];
    }

    /**
     * Read-only list of Samuel planillas (`P` = pending report, `A` = pending payment).
     *
     * @return list<array<string, mixed>>
     */
    public function listPlanillas(string $estado, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);
        $cleanEstado = strtoupper(trim($estado)) === 'A' ? 'A' : 'P';

        $resp = $this->client->getOperativo(
            'InformesGestion/ConsultarPlanillasPlan2025',
            [
                'id_aliada' => $session->aliadaId,
                'estadoplanilla' => $cleanEstado,
            ],
            actor: $actor,
            operation: 'planilla.list_'.$cleanEstado,
        );

        return is_array($resp['result'] ?? null)
            ? array_values(array_map(
                static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                array_filter($resp['result'], 'is_array'),
            ))
            : [];
    }

    /**
     * Generate a PILA flat file via `POST PlanoPlanilla/PlanoPlanillaEps*`.
     *
     * Note: `PlanoPlanillaEps_PA` in Samuel's backend expects the misspelled
     * parameter `alida` (verified directly in `GenerarPlanillaCompleta1.html`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function generateFlatFile(array $payload, User $actor, string $idempotencyKey): array
    {
        $already = SamuelSyncLog::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'success')
            ->exists();

        if ($already) {
            throw new SamuelException('Esta generación de planilla ya fue ejecutada con la misma clave de idempotencia.');
        }

        $session = $this->client->authenticate(false, $actor);
        $variant = (string) ($payload['variant'] ?? 'PlanoPlanillaEps');
        $allowed = ['PlanoPlanillaEps', 'PlanoPlanillaEps_A', 'PlanoPlanillaEps_C', 'PlanoPlanillaEps_PA', 'PlanoPlanillaEps_X'];

        if (! in_array($variant, $allowed, true)) {
            throw new SamuelException('Variante de plano PILA no permitida: '.$variant);
        }

        unset($payload['variant']);

        $body = array_merge($payload, [
            'aliada' => $session->aliadaId,
            'alida' => $session->aliadaId, // Samuel backend typo on PlanoPlanillaEps* (`GenerarPlanillaCompleta1.html` L2803)
            'tipoplanilla' => (string) ($payload['tipoplanilla'] ?? 'E'),
        ]);

        if ($variant === 'PlanoPlanillaEps_X') {
            $body['nombrealiado'] = (string) ($payload['nombrealiado'] ?? $session->empresaAliada);
            $body['sucursal'] = (string) ($payload['sucursal'] ?? $session->codigoAliada);
            $body['numeroplanilla'] = (string) ($payload['numeroplanilla'] ?? '');
        } elseif ($variant === 'PlanoPlanillaEps_C') {
            $body['numeroplanilla'] = (string) ($payload['numeroplanilla'] ?? '');
        }

        $response = $this->client->postOperativo(
            'PlanoPlanilla/'.$variant,
            $body,
            actor: $actor,
            operation: 'planilla.generate.'.$variant,
            idempotencyKey: $idempotencyKey,
            timeoutSeconds: 40,
        );

        $this->audit->record(AuditAction::SamuelPlanillaGenerated, $actor, [
            'variant' => $variant,
            'response_flag' => $response['response'] ?? null,
        ]);

        return SamuelPayloadSanitizer::stripSensitiveKeys($response);
    }

    /**
     * Validate/transmit planilla with ARUS or SIMPLE operator endpoint.
     * Matches `ConsultarPagarPlanilla2025.html` L267-286: expects `idempresaplanilla` + `nombreArchivo`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function validateWithOperator(string $operator, array $payload, User $actor): array
    {
        $action = match (strtolower(trim($operator))) {
            'arus' => 'ApisExternasV1/ValidarPlanillaARUS',
            'simple' => 'ApisExternasV1/ValidarPlanillaSimpleEmpresa',
            default => throw new SamuelException('Operador PILA no soportado: usa "arus" o "simple".'),
        };

        $empresaPlanillaId = (string) ($payload['idempresaplanilla'] ?? $payload['plpa_id_empresa_planilla'] ?? '');
        $nombreArchivo = trim((string) ($payload['nombreArchivo'] ?? $payload['plpa_nombre_archivo_planilla'] ?? ''));

        if ($empresaPlanillaId === '' || $nombreArchivo === '') {
            throw new SamuelException('Faltan `idempresaplanilla` o `nombreArchivo` para validar la planilla ante el operador.');
        }

        $response = $this->client->postOperativo(
            $action,
            [
                'idempresaplanilla' => $empresaPlanillaId,
                'nombreArchivo' => $nombreArchivo,
            ],
            actor: $actor,
            operation: 'planilla.validate.'.$operator,
            timeoutSeconds: 40,
        );

        return SamuelPayloadSanitizer::stripSensitiveKeys($response);
    }

    /**
     * Report one or more generated planillas (`InformesGestion/TrasmitirUpdtPlanillasPlan2025`).
     * Matches `ConsultarPlanilla2025.html` L88-90 & L163: sends `idplanilla[]`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function reportPlanilla(array $payload, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        $ids = [];
        if (isset($payload['idplanilla']) && is_array($payload['idplanilla'])) {
            $ids = array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $payload['idplanilla'])));
        } elseif (! empty($payload['plpa_id'])) {
            $ids = [trim((string) $payload['plpa_id'])];
        } elseif (! empty($payload['idplanilla'])) {
            $ids = [trim((string) $payload['idplanilla'])];
        }

        if ($ids === []) {
            throw new SamuelException('Debes indicar al menos un `plpa_id` para reportar la planilla en Samuel.');
        }

        $response = $this->client->postOperativo(
            'InformesGestion/TrasmitirUpdtPlanillasPlan2025',
            [
                'idplanilla' => $ids,
                'id_aliada' => $session->aliadaId,
            ],
            actor: $actor,
            operation: 'planilla.report',
            timeoutSeconds: 35,
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no pudo reportar la planilla seleccionada.'));
        }

        $this->audit->record(AuditAction::SamuelPlanillaReported, $actor, [
            'idplanilla' => $ids,
            'response_flag' => $response['response'] ?? null,
        ]);

        return SamuelPayloadSanitizer::stripSensitiveKeys($response);
    }

    /**
     * Record PSE/transfer payment reference on Samuel and optionally link a
     * local `ContributionSheet` in Consultora DH.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function recordTransferAndSync(array $payload, ?int $localSheetId, User $actor): array
    {
        // Match `ConsultarPagarPlanilla2025.html` L310-324: when operator metadata (`nit`, `totales`, `pse`) is present, update admin payment record first
        if (! empty($payload['nit']) && ! empty($payload['numeroplanilla'])) {
            $this->client->postAdministrativo(
                'Adm_Procesos/ActualizarPlanillaPago',
                [
                    'idplanilla' => (string) ($payload['idplanilla'] ?? ''),
                    'numeroplanilla' => (string) $payload['numeroplanilla'],
                    'nit' => (string) $payload['nit'],
                    'totales' => (string) ($payload['totales'] ?? '0'),
                    'pse' => (string) ($payload['pse'] ?? ''),
                ],
                actor: $actor,
                operation: 'planilla.update_admin_payment',
            );
        }

        $response = $this->client->postOperativo(
            'PlanoPlanilla/GestionPagosPlanillaTranferenicaFinal',
            [
                'idplanilla' => (string) ($payload['idplanilla'] ?? ''),
                'idtranferencia' => (string) ($payload['idtranferencia'] ?? ''),
            ],
            actor: $actor,
            operation: 'planilla.record_transfer',
        );

        $samuelPlanillaId = trim((string) ($payload['idplanilla'] ?? ''));
        $transferRef = trim((string) ($payload['idtranferencia'] ?? ''));

        $sheet = null;
        if ($localSheetId !== null && $localSheetId > 0) {
            $sheet = ContributionSheet::query()->find($localSheetId);
        } elseif ($samuelPlanillaId !== '') {
            $mappedSheetId = SamuelEntityMapping::query()
                ->where('local_type', 'contribution_sheet')
                ->where('samuel_entity', 'planilla')
                ->where('samuel_id', $samuelPlanillaId)
                ->value('local_id');
            if ($mappedSheetId !== null) {
                $sheet = ContributionSheet::query()->find((int) $mappedSheetId);
            }
        }

        if ($sheet !== null) {
            $sheetUpdates = [];
            if ($sheet->status !== ContributionSheetStatus::Paid) {
                $sheetUpdates['status'] = ContributionSheetStatus::Paid;
                $sheetUpdates['paid_on'] = now()->format('Y-m-d');
                $sheetUpdates['paid_by'] = $actor->id;
                if ($sheet->submitted_on === null) {
                    $sheetUpdates['submitted_on'] = now()->format('Y-m-d');
                    $sheetUpdates['submitted_by'] = $actor->id;
                }
            }
            if ($transferRef !== '' && blank($sheet->reference)) {
                $sheetUpdates['reference'] = $transferRef;
            }
            if ($sheetUpdates !== []) {
                $sheet->update($sheetUpdates);
            }

            SamuelEntityMapping::query()->updateOrCreate(
                [
                    'local_type' => 'contribution_sheet',
                    'local_id' => $sheet->id,
                    'samuel_entity' => 'planilla',
                ],
                [
                    'samuel_id' => $samuelPlanillaId,
                    'samuel_code' => isset($payload['numeroplanilla']) ? (string) $payload['numeroplanilla'] : null,
                    'samuel_label' => 'Planilla Samuel #'.($payload['numeroplanilla'] ?? $samuelPlanillaId),
                    'last_synced_at' => now(),
                    'synced_by' => $actor->id,
                ],
            );
        }

        return SamuelPayloadSanitizer::stripSensitiveKeys($response);
    }

    /**
     * Read-only list of receipt rows (`rpded_id`) inside a planilla file before unlinking/deleting.
     * Matches `Frm_EliminarPlanilla.html` L98-123.
     *
     * @return list<array<string, mixed>>
     */
    public function listPlanillaItems(string $fileName, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        $resp = $this->client->getOperativo(
            'Adm_Procesos/ConsultarAfiliadoConPlanilla',
            [
                'plpa_nombre_archivo_planilla' => trim($fileName),
                'aliada' => $session->aliadaId,
            ],
            actor: $actor,
            operation: 'planilla.list_items',
        );

        return is_array($resp['result'] ?? null)
            ? array_values(array_map(
                static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                array_filter($resp['result'], 'is_array'),
            ))
            : [];
    }

    /**
     * Unlink selected receipt rows (`rpded_id[]`) / delete a planilla (`POST Adm_Procesos/EliminarPlanilla`).
     * Matches `Frm_EliminarPlanilla.html` L157-160.
     *
     * @param  list<string>  $rpdedIds
     * @return array<string, mixed>
     */
    public function deletePlanilla(string $fileName, User $actor, array $rpdedIds = []): array
    {
        $session = $this->client->authenticate(false, $actor);

        $body = [
            'plpa_nombre_archivo_planilla' => trim($fileName),
            'aliada' => $session->aliadaId,
        ];

        $cleanIds = array_values(array_filter(array_map(static fn ($id): string => trim((string) $id), $rpdedIds)));
        if ($cleanIds !== []) {
            $body['rpded_id'] = $cleanIds;
        }

        $response = $this->client->postOperativo(
            'Adm_Procesos/EliminarPlanilla',
            $body,
            actor: $actor,
            operation: 'planilla.delete',
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no pudo desvincular/eliminar la planilla.'));
        }

        $this->audit->record(AuditAction::SamuelPlanillaDeleted, $actor, [
            'file_name' => $fileName,
            'rpded_ids' => $cleanIds,
        ]);

        return SamuelPayloadSanitizer::stripSensitiveKeys($response);
    }
}
