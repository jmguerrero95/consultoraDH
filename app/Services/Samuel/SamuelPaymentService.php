<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Models\SamuelEntityMapping;
use App\Models\SamuelSyncLog;
use App\Models\User;

/**
 * Fase 3 operational service: Recaudo / Pagos (live liquidation, receipt
 * generation, receipt confirmation, and voiding).
 */
final class SamuelPaymentService
{
    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Read-only lookup of pending payment lines for an affiliate in a period.
     *
     * @return array<string, mixed>
     */
    public function lookupPendingForPeriod(
        string $documentNumber,
        string $period,
        ?string $docTypeId,
        User $actor,
    ): array {
        $session = $this->client->authenticate(false, $actor);

        $resp = $this->client->getOperativo(
            'Recaudos/ConsultarAfiliadoSinPagoPeriodo',
            [
                'id_afiliado' => SamuelPayloadSanitizer::sanitizeDigits($documentNumber),
                'tipoid_afiliado' => (string) ($docTypeId ?? '3'),
                'aliada' => $session->aliadaId,
                'periodo_div' => trim($period),
            ],
            actor: $actor,
            operation: 'payment.lookup_pending',
        );

        $rawResult = $resp['result'] ?? null;
        $rows = [];
        if (is_array($rawResult) && $rawResult !== []) {
            if (array_is_list($rawResult)) {
                $rows = array_values(array_map(
                    static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r),
                    array_filter($rawResult, 'is_array'),
                ));
            } else {
                // `ConsultarAfiliadoSinPagoPeriodo` returns a single associative object for individual lookups (`Pagos.html` L954)
                $rows = [SamuelPayloadSanitizer::stripSensitiveKeys($rawResult)];
            }
        }

        return [
            'response' => ($resp['response'] ?? false) === true,
            'rows' => $rows,
        ];
    }

    /**
     * Live read-only liquidation via `GET Afiliaciones/CalcularValorPago`.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function liquidate(array $params, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        // Match `Pagos.html` L563: pass empty `dias` for full-month liquidation (passing '30' introduces a 15 COP IBC rounding drift in Samuel)
        $diasParam = isset($params['dias']) && trim((string) $params['dias']) !== ''
            ? trim((string) $params['dias'])
            : '';

        return $this->client->getOperativo(
            'Afiliaciones/CalcularValorPago',
            [
                'plan' => (string) ($params['plan'] ?? ''),
                'aliada' => $session->aliadaId,
                'ibc' => (string) ($params['ibc'] ?? SamuelPayloadSanitizer::DEFAULT_MIN_IBC_COP),
                'admon' => (string) ($params['admon'] ?? 0),
                'dias' => $diasParam,
                'fechaingreso' => (string) ($params['fechaingreso'] ?? now()->format('Y-m-d')),
                'id' => (string) ($params['id'] ?? ''),
                'periodo' => (string) ($params['periodo'] ?? ''),
                'riesgo' => (string) ($params['riesgo'] ?? 1),
                'planespecial' => (string) ($params['planespecial'] ?? '0'),
            ],
            actor: $actor,
            operation: 'payment.liquidate',
        );
    }

    /**
     * Emit an individual payment receipt via `POST Recaudos/GestionPagos`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function generateReceipt(array $payload, User $actor, string $idempotencyKey): array
    {
        $already = SamuelSyncLog::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'success')
            ->exists();

        if ($already) {
            throw new SamuelException('Este recibo de recaudo ya fue emitido con la misma clave de idempotencia.');
        }

        $fechaPago = trim((string) ($payload['fecha_pago'] ?? now()->format('Y-m-d')));
        if ($fechaPago > now()->format('Y-m-d')) {
            throw new SamuelException('Samuel no permite registrar una fecha de pago posterior a hoy ('.$fechaPago.').');
        }

        $session = $this->client->authenticate(false, $actor);
        $localPaymentId = isset($payload['local_payment_id']) ? (int) $payload['local_payment_id'] : null;
        unset($payload['local_payment_id']);

        $formaPago = (string) ($payload['afad_id_forma_pago'] ?? '66');
        $ref1 = trim((string) ($payload['referencia_pago_1'] ?? ''));
        $ref2 = trim((string) ($payload['referencia_pago_2'] ?? ''));
        $descForma = trim((string) ($payload['afad_descripcion_forma_pago'] ?? ''));

        if ($formaPago === '66') {
            $ref1 = $ref1 !== '' ? $ref1 : 'NA';
            $ref2 = $ref2 !== '' ? $ref2 : 'NA';
            $descForma = $descForma !== '' ? $descForma : 'NA';
        } elseif ($ref2 === '' && $formaPago !== '184') {
            $ref2 = 'NA';
        }

        $totalCta = (string) ($payload['total_cta'] ?? $payload['valor_total_cta'] ?? $payload['recaudo'] ?? '0');

        $defaults = [
            'cant_afiliado' => '1',
            'id_modificar' => '',
            'planespecial' => '0',
            'valor_fsfsp' => '0',
            'valor_parafiscales' => '0',
            'valor_vacaciones' => '0',
            'total_cta_sin_mensajeria' => $totalCta,
            'total_cta_otros' => '0',
            'total_cta' => $totalCta,
            'valor_total_cta' => $totalCta,
        ];

        $docDigits = SamuelPayloadSanitizer::sanitizeDigits(
            is_array($payload['identificacion'] ?? null)
                ? (string) ($payload['identificacion'][0] ?? '')
                : (string) ($payload['identificacion'] ?? ''),
        );
        $rowName = is_array($payload['nombre'] ?? null)
            ? (string) ($payload['nombre'][0] ?? '')
            : (string) ($payload['nombre'] ?? '');

        $body = array_merge($defaults, $payload, [
            'op' => (string) ($payload['op'] ?? 'G'),
            // In `Pagos.html` L1002-1003, `identificacion[0]` and `nombre[0]` inside `#tablaliquidacion`
            // overwrite the top-level scalar inputs in PHP `$_POST`, so Samuel reads arrays indexed by row.
            'identificacion' => [$docDigits],
            'nombre' => [$rowName],
            'fecha_pago' => $fechaPago,
            'afad_id_forma_pago' => $formaPago,
            'referencia_pago_1' => $ref1,
            'referencia_pago_2' => $ref2,
            'afad_descripcion_forma_pago' => $descForma,
            'afda_observacion' => SamuelPayloadSanitizer::truncateObservation((string) ($payload['afda_observacion'] ?? '')),
            'id_aliada' => $session->aliadaId,
            'id_login' => $session->loginId,
            'tiporecibo' => (string) ($payload['tiporecibo'] ?? 'IN'),
        ]);

        $response = $this->client->postOperativo(
            'Recaudos/GestionPagos',
            $body,
            actor: $actor,
            operation: 'payment.generate_receipt',
            idempotencyKey: $idempotencyKey,
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel rechazó la generación del recibo de pago.'));
        }

        $receiptRef = (string) ($response['result'] ?? '');

        if ($localPaymentId !== null && $localPaymentId > 0 && $receiptRef !== '') {
            SamuelEntityMapping::query()->updateOrCreate(
                [
                    'local_type' => 'payment',
                    'local_id' => $localPaymentId,
                    'samuel_entity' => 'recibo',
                ],
                [
                    'samuel_id' => $receiptRef,
                    'samuel_code' => $receiptRef,
                    'samuel_label' => 'Recibo Samuel #'.$receiptRef,
                    'last_synced_at' => now(),
                    'synced_by' => $actor->id,
                ],
            );
        }

        $this->audit->record(AuditAction::SamuelPaymentSubmitted, $actor, [
            'receipt_ref' => $receiptRef,
            'local_payment_id' => $localPaymentId,
        ]);

        return [
            'ok' => true,
            'receipt_ref' => $receiptRef,
            'print_url' => $receiptRef !== ''
                ? $this->client->baseUrl().'PrySamuelOperativo/Public/Pages/ModuloReportes/Reportes.php?rp=ImpReci&id='.rawurlencode($receiptRef).'&alida='.$session->aliadaId
                : null,
            'result' => $response['result'] ?? null,
        ];
    }

    /**
     * List receipts awaiting confirmation (today or within a date range).
     *
     * @return list<array<string, mixed>>
     */
    public function listPendingConfirmations(?string $startDate, ?string $endDate, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        if ($startDate && $endDate) {
            $resp = $this->client->getOperativo(
                'Impresiones/ConsultarAfiliadosPagosConfirmacion',
                [
                    'fecha_inicial' => $startDate,
                    'fecha_final' => $endDate,
                    'aliada' => $session->aliadaId,
                ],
                actor: $actor,
                operation: 'payment.list_confirmations',
            );
        } else {
            $resp = $this->client->getOperativo(
                'Impresiones/ConsultarAfiliadosPagosHoyConfirmacion',
                ['aliada' => $session->aliadaId],
                actor: $actor,
                operation: 'payment.list_confirmations_today',
            );
        }

        if (! is_array($resp['result'] ?? null)) {
            return [];
        }

        // Match `ConfirmacionReciboPago.html` L548-550: exclude voided receipts (`77`) and receipts already linked to a planilla
        $eligible = array_filter($resp['result'], static function (mixed $row): bool {
            if (! is_array($row)) {
                return false;
            }
            $estado = trim((string) ($row['rpen_id_estado_recibo_pago'] ?? ''));
            $planillaId = $row['rpded_id_planilla_datos'] ?? null;

            return $estado !== '77' && ($planillaId === null || $planillaId === '');
        });

        return array_values(array_map(
            static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r),
            $eligible,
        ));
    }

    /**
     * Confirm one or more receipts (`rpen_id`) via `POST Recaudos/ConfirmacionReciboPagos`.
     * Matches `ConfirmacionReciboPago.html` L381-426 (`id_sesion`, `id_recibo`, `op=G`, `peticion=""`, `recibo`, `rpded_observacion_confirmacion`, `aliada`, `login`).
     *
     * @return array<string, mixed>
     */
    public function confirmReceipt(string $receiptNumber, string $observation, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);
        $cleanId = trim($receiptNumber);

        $response = $this->client->postOperativo(
            'Recaudos/ConfirmacionReciboPagos',
            [
                'id_sesion' => $session->loginId,
                'id_recibo' => $cleanId,
                'recibo' => $cleanId,
                'rpded_observacion_confirmacion' => SamuelPayloadSanitizer::truncateObservation($observation),
                'op' => 'G',
                'peticion' => '',
                'aliada' => $session->aliadaId,
                'login' => $session->loginId,
            ],
            actor: $actor,
            operation: 'payment.confirm_receipt',
        );

        $result = $response['result'] ?? null;

        if ($result === 'ACTIVO') {
            throw new SamuelException('No se puede confirmar un documento de pago de retiro porque el afiliado fue creado nuevamente en esta empresa aliada.');
        }

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no pudo confirmar el recibo.'));
        }

        $this->audit->record(AuditAction::SamuelPaymentConfirmed, $actor, [
            'receipt_number' => $cleanId,
        ]);

        return [
            'ok' => true,
            'result' => $result,
        ];
    }

    /**
     * Void a receipt via `POST Recaudos/AnulacionReciboPagos`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function voidReceipt(array $payload, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        $response = $this->client->postOperativo(
            'Recaudos/AnulacionReciboPagos',
            [
                'id_sesion' => $session->loginId,
                'id_recibo' => (string) ($payload['id_recibo'] ?? ''),
                'numero_recibo' => (string) ($payload['numero_recibo'] ?? ''),
                'motivo_anulacion' => (string) ($payload['motivo_anulacion'] ?? ''),
                'motivo_observacion' => SamuelPayloadSanitizer::truncateObservation((string) ($payload['motivo_observacion'] ?? '')),
                'op' => (string) ($payload['op'] ?? 'G'),
                'peticion' => (string) ($payload['peticion'] ?? ''),
            ],
            actor: $actor,
            operation: 'payment.void_receipt',
        );

        $result = $response['result'] ?? null;

        if ($result === 'ACTIVO') {
            throw new SamuelException('No se puede anular un recibo de retiro porque el afiliado ya fue creado nuevamente en esta empresa aliada.');
        }

        if ($result !== 'TRUE' && ($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no realizó la anulación del recibo.'));
        }

        $this->audit->record(AuditAction::SamuelPaymentVoided, $actor, [
            'id_recibo' => $payload['id_recibo'] ?? null,
            'numero_recibo' => $payload['numero_recibo'] ?? null,
        ]);

        return [
            'ok' => true,
            'result' => $result,
        ];
    }
}
