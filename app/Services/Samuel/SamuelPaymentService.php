<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Billing\ObligationSource;
use App\Domain\Payments\Actions\ManagePayments;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Periods\PeriodStatus;
use App\Models\Client;
use App\Models\ClientCompanyAssignment;
use App\Models\MonthlyObligation;
use App\Models\MonthlyPeriod;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\SamuelEntityMapping;
use App\Models\SamuelSyncLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Fase 3 operational service: Recaudo / Pagos (live liquidation, receipt
 * generation, receipt confirmation, and voiding).
 */
final class SamuelPaymentService
{
    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
        private readonly ManagePayments $managePayments,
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

        $receiptRef = trim((string) ($response['result'] ?? ''));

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
        } elseif ($receiptRef !== '') {
            // Real-time bidirectional sync into Consultora DH ledger (idempotent with SamuelAlignmentService)
            $localPaymentId = $this->syncEmittedReceiptLocally(
                docDigits: $docDigits,
                periodStr: trim((string) ($payload['periodo'] ?? '')),
                amountCop: (int) round((float) ($payload['recaudo'] ?? $totalCta)),
                receivedOn: $fechaPago,
                formaPago: $formaPago,
                receiptRef: $receiptRef,
                actor: $actor,
            );
        }

        $this->audit->record(AuditAction::SamuelPaymentSubmitted, $actor, [
            'receipt_ref' => $receiptRef,
            'local_payment_id' => $localPaymentId,
        ]);

        return [
            'ok' => true,
            'receipt_ref' => $receiptRef,
            'local_payment_id' => $localPaymentId,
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

        $voidedLocalPaymentId = $this->syncVoidedReceiptLocally(
            idRecibo: trim((string) ($payload['id_recibo'] ?? '')),
            numeroRecibo: trim((string) ($payload['numero_recibo'] ?? '')),
            observation: trim((string) ($payload['motivo_observacion'] ?? '')),
            actor: $actor,
        );

        $this->audit->record(AuditAction::SamuelPaymentVoided, $actor, [
            'id_recibo' => $payload['id_recibo'] ?? null,
            'numero_recibo' => $payload['numero_recibo'] ?? null,
            'local_payment_voided' => $voidedLocalPaymentId,
        ]);

        return [
            'ok' => true,
            'result' => $result,
            'local_payment_voided' => $voidedLocalPaymentId,
        ];
    }

    /**
     * Immediately mirror a live Samuel payment receipt into Consultora DH's
     * `payments`, `monthly_periods`, `monthly_obligations`, and `payment_allocations`.
     */
    private function syncEmittedReceiptLocally(
        string $docDigits,
        string $periodStr,
        int $amountCop,
        string $receivedOn,
        string $formaPago,
        string $receiptRef,
        User $actor,
    ): ?int {
        if ($docDigits === '' || $amountCop <= 0) {
            return null;
        }

        $client = Client::query()
            ->with(['pilaProfile', 'activeCompanyAssignments'])
            ->where('document_number', $docDigits)
            ->first();

        if ($client === null) {
            return null;
        }

        $now = now();
        $reference = 'SAMUEL-RC-'.$receiptRef;
        $idemKey = 'samuel:rcpt:live:'.$receiptRef;

        return DB::transaction(function () use ($client, $periodStr, $amountCop, $receivedOn, $formaPago, $receiptRef, $reference, $idemKey, $actor, $now): int {
            $payment = Payment::query()
                ->where('idempotency_key', $idemKey)
                ->orWhere(function ($q) use ($client, $reference): void {
                    $q->where('client_id', $client->id)->where('reference', $reference);
                })
                ->first();

            if ($payment === null) {
                $payment = Payment::query()->create([
                    'client_id' => $client->id,
                    'amount_cop' => $amountCop,
                    'received_on' => $receivedOn,
                    'method' => $this->mapSamuelPaymentMethod($formaPago),
                    'reference' => $reference,
                    'notes' => mb_substr("Recibo emitido en Samuel desde Consultora DH (Periodo {$periodStr})", 0, 250),
                    'created_by' => $actor->id,
                    'idempotency_key' => $idemKey,
                ]);
            }

            SamuelEntityMapping::query()->updateOrCreate(
                [
                    'local_type' => 'payment',
                    'local_id' => $payment->id,
                    'samuel_entity' => 'recibo',
                ],
                [
                    'samuel_id' => $receiptRef,
                    'samuel_code' => $receiptRef,
                    'samuel_label' => 'Recibo Samuel #'.$receiptRef,
                    'last_synced_at' => $now,
                    'synced_by' => $actor->id,
                ],
            );

            // Allocate against the client's period obligation when period & company are resolvable
            if (preg_match('/^(\d{4})-(\d{2})$/', $periodStr, $m) === 1) {
                $period = MonthlyPeriod::query()->firstOrCreate(
                    ['period_month' => $m[1].'-'.$m[2].'-01'],
                    [
                        'status' => PeriodStatus::Open,
                        'opened_at' => $now,
                        'opened_by' => $actor->id,
                    ],
                );

                $companyId = null;
                $planillaCoId = $client->pilaProfile?->samuel_planilla_company_id;
                if ($planillaCoId !== null) {
                    $mappedCo = SamuelEntityMapping::query()
                        ->where('local_type', 'company')
                        ->where('samuel_entity', 'empresa_planilla')
                        ->where('samuel_id', (string) $planillaCoId)
                        ->value('local_id');
                    $companyId = $mappedCo !== null ? (int) $mappedCo : null;
                }
                if ($companyId === null) {
                    $companyId = $client->activeCompanyAssignments->first()?->company_id;
                }

                if ($companyId !== null) {
                    $obligation = MonthlyObligation::query()
                        ->where('period_id', $period->id)
                        ->where('client_id', $client->id)
                        ->where('company_id', $companyId)
                        ->first();

                    if ($obligation === null) {
                        $assignment = ClientCompanyAssignment::query()
                            ->where('client_id', $client->id)
                            ->where('company_id', $companyId)
                            ->latest('started_on')
                            ->first();

                        $obligation = MonthlyObligation::query()->create([
                            'period_id' => $period->id,
                            'client_id' => $client->id,
                            'company_id' => $companyId,
                            'client_company_assignment_id' => $assignment?->id,
                            'base_amount_cop' => $amountCop,
                            'due_on' => $period->period_month->copy()->endOfMonth(),
                            'generated_at' => $now,
                            'generated_by' => $actor->id,
                            'source' => ObligationSource::ManualCorrection,
                        ]);
                    }

                    $allocKey = 'samuel:alloc:live:'.$receiptRef;
                    if (! PaymentAllocation::query()->where('idempotency_key', $allocKey)->exists()) {
                        $toAllocate = min($obligation->balance(), $payment->unallocatedAmount());
                        if ($toAllocate > 0) {
                            PaymentAllocation::query()->create([
                                'payment_id' => $payment->id,
                                'obligation_id' => $obligation->id,
                                'amount_cop' => $toAllocate,
                                'created_by' => $actor->id,
                                'idempotency_key' => $allocKey,
                            ]);
                        }
                    }
                }
            }

            return $payment->id;
        });
    }

    /**
     * Immediately void the corresponding local Consultora DH payment when a Samuel receipt is voided.
     */
    private function syncVoidedReceiptLocally(
        string $idRecibo,
        string $numeroRecibo,
        string $observation,
        User $actor,
    ): ?int {
        $payment = null;
        $candidates = array_values(array_filter(array_unique([$idRecibo, $numeroRecibo])));

        if ($candidates !== []) {
            $mappedId = SamuelEntityMapping::query()
                ->where('local_type', 'payment')
                ->where('samuel_entity', 'recibo')
                ->where(function ($q) use ($candidates): void {
                    $q->whereIn('samuel_id', $candidates)
                        ->orWhereIn('samuel_code', $candidates);
                })
                ->value('local_id');

            if ($mappedId !== null) {
                $payment = Payment::query()->find((int) $mappedId);
            }
        }

        if ($payment === null && $numeroRecibo !== '') {
            $payment = Payment::query()->where('reference', 'SAMUEL-RC-'.$numeroRecibo)->first();
        }

        if ($payment === null || $payment->isVoided()) {
            return null;
        }

        $reason = mb_substr('Anulado en Samuel Empresarial'.($observation !== '' ? ': '.$observation : ''), 0, 250);
        $this->managePayments->void($payment, $reason, $actor);

        return $payment->id;
    }

    private function mapSamuelPaymentMethod(string $formaPagoId): PaymentMethod
    {
        return match (trim($formaPagoId)) {
            '66' => PaymentMethod::Cash,
            '67' => PaymentMethod::Deposit,
            '183', '184', '185', '7089', '7092' => PaymentMethod::BankTransfer,
            default => PaymentMethod::Other,
        };
    }
}
