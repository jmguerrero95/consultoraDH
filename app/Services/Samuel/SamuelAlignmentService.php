<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Affiliations\SocialSecurityEntityType;
use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Billing\ObligationSource;
use App\Domain\Clients\DocumentNumber;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Periods\PeriodStatus;
use App\Domain\Planillas\ContributionSheetStatus;
use App\Domain\Planillas\PlanillaOperator;
use App\Domain\Shared\RecordStatus;
use App\Models\Client;
use App\Models\ClientAffiliation;
use App\Models\ClientCompanyAssignment;
use App\Models\ClientPilaProfile;
use App\Models\Company;
use App\Models\ContributionSheet;
use App\Models\MonthlyObligation;
use App\Models\MonthlyPeriod;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\SamuelCatalogItem;
use App\Models\SamuelEntityMapping;
use App\Models\SocialSecurityEntity;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deep read-only operational alignment engine between Samuel Empresarial and Consultora DH.
 *
 * Guarantees:
 * - 100% READ-ONLY against Samuel Empresarial.
 * - NEVER deletes or deactivates historical/retired/non-affiliated clients in Consultora DH.
 * - 100% IDEMPOTENT: safe to run repeatedly while the team transitions from Samuel to Consultora DH.
 * - Aligns: Companies, Social Security Entities, Clients & PILA Profiles, Active Company Assignments,
 *   Active SS Affiliations (only for Samuel estado=55 active affiliates), Monthly Periods,
 *   Obligations (paid + pending current month), Payments & Allocations, and Paid Planillas.
 */
final class SamuelAlignmentService
{
    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function alignAll(
        ?User $actor = null,
        bool $includeRetired = true,
        bool $syncOperations = true,
        int $daysBack = 90,
    ): array {
        $started = microtime(true);
        $session = $this->client->authenticate(false, $actor);
        $actorId = $actor?->id ?? $this->resolveSystemActorId();
        $now = now();

        // 1. Align existing companies & social security entities against cached Samuel catalogs
        $companiesMatched = $this->alignCompanies($actor, $now);
        $entitiesMatched = $this->alignSocialSecurityEntities($actor, $now);

        // 2. Pull Samuel affiliates in priority order (55=AFILIADO > 54=PREAFILIADO > 56=RETIRADO)
        $statusMap = [55 => 'AFILIADO', 54 => 'PREAFILIADO'];
        if ($includeRetired) {
            $statusMap[56] = 'RETIRADO';
        }

        /** @var array<string, array{status: string, row: array<string, mixed>}> $remoteByDoc */
        $remoteByDoc = [];
        $scanned = ['active' => 0, 'pre' => 0, 'retired' => 0, 'unique_docs' => 0];

        foreach ($statusMap as $stateCode => $stateLabel) {
            $resp = $this->client->getOperativo(
                'Afiliaciones/ConsultarAfiliadosxPlanillaAliadaEstado',
                [
                    'id' => '',
                    'empresacliente' => '',
                    'asesor' => '',
                    'estado' => (string) $stateCode,
                    'aliado' => $session->aliadaId,
                ],
                actor: $actor,
                operation: 'alignment.fetch.estado_'.$stateCode,
                timeoutSeconds: 35,
            );

            $rows = is_array($resp['result'] ?? null)
                ? array_values(array_filter($resp['result'], 'is_array'))
                : [];

            if ($stateCode === 55) {
                $scanned['active'] = count($rows);
            } elseif ($stateCode === 54) {
                $scanned['pre'] = count($rows);
            } else {
                $scanned['retired'] = count($rows);
            }

            foreach ($rows as $row) {
                $docDigits = SamuelPayloadSanitizer::sanitizeDigits((string) ($row['afda_numeroidentificacion'] ?? ''));
                if ($docDigits === '') {
                    continue;
                }

                if (! isset($remoteByDoc[$docDigits])) {
                    $remoteByDoc[$docDigits] = [
                        'status' => $stateLabel,
                        'row' => SamuelPayloadSanitizer::stripSensitiveKeys($row),
                    ];
                }
            }
        }

        $scanned['unique_docs'] = count($remoteByDoc);

        // 3. Match existing DH clients + import active Samuel affiliates missing from DH
        $clientsTotal = 0;
        $clientsMatched = 0;
        $clientsCreated = 0;
        $profilesEnriched = 0;
        $assignmentsSynced = 0;
        $affiliationsSynced = 0;
        $companiesCreated = 0;
        $matchedRemoteDocs = [];

        // Index local clients by digits
        /** @var array<string, Client> $localByDigits */
        $localByDigits = [];
        Client::query()->with('pilaProfile')->orderBy('id')->chunkById(200, function ($chunk) use (&$localByDigits, &$clientsTotal): void {
            foreach ($chunk as $c) {
                $clientsTotal++;
                $digits = SamuelPayloadSanitizer::sanitizeDigits($c->document_number);
                if ($digits !== '') {
                    $localByDigits[$digits] = $c;
                }
            }
        });

        // Preload maps for fast operational alignment
        $companyMap = $this->loadMappingIndex('company', 'empresa_planilla');
        $entityMaps = [
            'EPS' => $this->loadMappingIndex('social_security_entity', 'eps'),
            'ARL' => $this->loadMappingIndex('social_security_entity', 'arl'),
            'CCF' => $this->loadMappingIndex('social_security_entity', 'ccf'),
            'AFP' => $this->loadMappingIndex('social_security_entity', 'afp'),
        ];

        // 3a. Align all matched clients (NEVER deactivate historical/retired clients!)
        foreach ($localByDigits as $docKey => $client) {
            $docDigits = (string) $docKey;
            if (! isset($remoteByDoc[$docDigits])) {
                continue;
            }

            $clientsMatched++;
            $matchedRemoteDocs[$docDigits] = true;
            $entry = $remoteByDoc[$docDigits];
            $row = $entry['row'];

            $this->upsertClientMapping($client, $docDigits, $entry['status'], $row, $actor, $now);

            $isActiveInSamuel = $entry['status'] === 'AFILIADO';
            if ($this->enrichProfileNonDestructively($client, $row, $actor, $isActiveInSamuel)) {
                $profilesEnriched++;
            }

            // Only synchronize live assignments & affiliations for ACTIVE Samuel affiliates (estado=55)
            if ($syncOperations && $isActiveInSamuel) {
                $companyId = $this->resolveOrCreateCompanyForRow($row, $companyMap, $companiesCreated, $actor, $now);
                $assignmentId = null;

                if ($companyId !== null) {
                    $resAssign = $this->syncActiveAssignment($client, $companyId, $row);
                    $assignmentId = $resAssign['assignment_id'];
                    if ($resAssign['changed']) {
                        $assignmentsSynced++;
                    }
                }

                $affiliationsSynced += $this->syncActiveAffiliations($client, $row, $assignmentId, $entityMaps, $actor, $now);
            }
        }

        // 3b. Import ACTIVE (estado=55) Samuel affiliates missing from Consultora DH
        if ($syncOperations) {
            foreach ($remoteByDoc as $docKey => $entry) {
                $docDigits = (string) $docKey;
                if ($entry['status'] !== 'AFILIADO' || isset($localByDigits[$docDigits])) {
                    continue;
                }

                $row = $entry['row'];
                $client = $this->createActiveClientFromSamuel($row, $docDigits);
                if ($client === null) {
                    continue;
                }

                $clientsCreated++;
                $clientsTotal++;
                $clientsMatched++;
                $matchedRemoteDocs[$docDigits] = true;
                $localByDigits[$docDigits] = $client;

                $this->upsertClientMapping($client, $docDigits, 'AFILIADO', $row, $actor, $now);
                if ($this->enrichProfileNonDestructively($client, $row, $actor, true)) {
                    $profilesEnriched++;
                }

                $companyId = $this->resolveOrCreateCompanyForRow($row, $companyMap, $companiesCreated, $actor, $now);
                $assignmentId = null;
                if ($companyId !== null) {
                    $resAssign = $this->syncActiveAssignment($client, $companyId, $row);
                    $assignmentId = $resAssign['assignment_id'];
                    if ($resAssign['changed']) {
                        $assignmentsSynced++;
                    }
                }
                $affiliationsSynced += $this->syncActiveAffiliations($client, $row, $assignmentId, $entityMaps, $actor, $now);
            }
        }

        // 4. Operational Sync: Periods, Obligations, Payments, Allocations & Paid Planillas
        $opsMetrics = [
            'periods_created' => 0,
            'obligations_created' => 0,
            'payments_synced' => 0,
            'payments_voided' => 0,
            'allocations_created' => 0,
            'pending_obligations_created' => 0,
            'planillas_synced' => 0,
            'receipts_scanned' => 0,
            'planillas_scanned' => 0,
        ];

        if ($syncOperations && $actorId !== null) {
            $opsMetrics = $this->syncPaymentsPeriodsAndPlanillas(
                session: $session,
                daysBack: max(7, min(365, $daysBack)),
                localByDigits: $localByDigits,
                remoteByDoc: $remoteByDoc,
                companyMap: $companyMap,
                companiesCreated: $companiesCreated,
                actor: $actor,
                actorId: $actorId,
                now: $now,
            );
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);

        $summary = [
            'duration_ms' => $durationMs,
            'samuel_affiliates_scanned' => $scanned,
            'clients_total' => $clientsTotal,
            'clients_matched' => $clientsMatched,
            'clients_created' => $clientsCreated,
            'clients_profiles_enriched' => $profilesEnriched,
            'dh_only_clients' => max(0, $clientsTotal - $clientsMatched),
            'samuel_only_docs' => max(0, count($remoteByDoc) - count($matchedRemoteDocs)),
            'companies_matched' => $companiesMatched + $companiesCreated,
            'companies_created' => $companiesCreated,
            'entities_matched' => $entitiesMatched,
            'assignments_synced' => $assignmentsSynced,
            'affiliations_synced' => $affiliationsSynced,
            'operations' => $opsMetrics,
        ];

        $this->audit->record(AuditAction::SamuelAlignmentExecuted, $actor, [
            'clients_matched' => $clientsMatched,
            'clients_created' => $clientsCreated,
            'assignments_synced' => $assignmentsSynced,
            'affiliations_synced' => $affiliationsSynced,
            'payments_synced' => $opsMetrics['payments_synced'],
            'planillas_synced' => $opsMetrics['planillas_synced'],
            'duration_ms' => $durationMs,
        ]);

        return $summary;
    }

    /**
     * Synchronize recent Samuel receipts (`Afiliaciones/ConsultarAfiliadosPagos`),
     * pending current-month obligations for active affiliates, and recent paid
     * planillas (`InformesGestion/ConsultarPlanillas`) into Consultora DH.
     *
     * @param  array<string, Client>  $localByDigits
     * @param  array<string, array{status: string, row: array<string, mixed>}>  $remoteByDoc
     * @param  array<string, int>  $companyMap
     * @return array<string, int>
     */
    private function syncPaymentsPeriodsAndPlanillas(
        SamuelSession $session,
        int $daysBack,
        array $localByDigits,
        array $remoteByDoc,
        array &$companyMap,
        int &$companiesCreated,
        ?User $actor,
        int $actorId,
        Carbon $now,
    ): array {
        $metrics = [
            'periods_created' => 0,
            'obligations_created' => 0,
            'payments_synced' => 0,
            'payments_voided' => 0,
            'allocations_created' => 0,
            'pending_obligations_created' => 0,
            'planillas_synced' => 0,
            'receipts_scanned' => 0,
            'planillas_scanned' => 0,
        ];

        $fromDate = $now->copy()->subDays($daysBack)->format('Y-m-d');
        $toDate = $now->format('Y-m-d');

        /** @var array<string, MonthlyPeriod> $periodCache */
        $periodCache = [];
        foreach (MonthlyPeriod::query()->get() as $p) {
            $periodCache[$p->period_month->format('Y-m')] = $p;
        }

        $ensurePeriod = function (string $ym) use (&$periodCache, &$metrics, $actorId, $now): ?MonthlyPeriod {
            if (preg_match('/^(\d{4})-(\d{2})$/', trim($ym), $m) !== 1) {
                return null;
            }
            $key = $m[1].'-'.$m[2];
            if (isset($periodCache[$key])) {
                return $periodCache[$key];
            }

            $period = MonthlyPeriod::query()->firstOrCreate(
                ['period_month' => $key.'-01'],
                [
                    'status' => PeriodStatus::Open,
                    'opened_at' => $now,
                    'opened_by' => $actorId,
                ],
            );
            if ($period->wasRecentlyCreated) {
                $metrics['periods_created']++;
            }
            $periodCache[$key] = $period;

            return $period;
        };

        // --- A. Sync Payments & Obligations from Samuel Receipts ---
        try {
            $payResp = $this->client->getOperativo(
                'Afiliaciones/ConsultarAfiliadosPagos',
                [
                    'fecha_inicial' => $fromDate,
                    'fecha_final' => $toDate,
                    'id' => $session->aliadaId,
                ],
                actor: $actor,
                operation: 'alignment.fetch.payments',
                timeoutSeconds: 35,
            );
            $payRows = is_array($payResp['result'] ?? null)
                ? array_values(array_filter($payResp['result'], 'is_array'))
                : [];
            $metrics['receipts_scanned'] = count($payRows);

            foreach ($payRows as $row) {
                $detailId = trim((string) ($row['rpded_id'] ?? $row['rpen_id'] ?? ''));
                if ($detailId === '' || $detailId === '0') {
                    continue;
                }

                $docDigits = SamuelPayloadSanitizer::sanitizeDigits((string) ($row['rpded_numeroidentificacion_afiliado'] ?? ''));
                if ($docDigits === '' || ! isset($localByDigits[$docDigits])) {
                    continue;
                }

                $client = $localByDigits[$docDigits];
                $idemKey = 'samuel:rcpt:'.$detailId;
                $rpenId = trim((string) ($row['rpen_id'] ?? ''));
                $consec = trim((string) ($row['rpen_consecutivo_recibo'] ?? $detailId));
                $estado = strtoupper(trim((string) ($row['rpen_estado_nombre'] ?? 'ACTIVO')));

                // Handle voided receipts idempotently (matches both synced and live-emitted DH receipts!)
                if ($estado !== 'ACTIVO') {
                    $existingPayment = $this->findLocalPaymentForSamuelRow($client, $idemKey, $detailId, $rpenId, $consec);
                    if ($existingPayment !== null && ! $existingPayment->isVoided()) {
                        $existingPayment->update([
                            'voided_at' => $now,
                            'voided_by' => $actorId,
                            'void_reason' => 'Anulado en Samuel Empresarial',
                        ]);
                        $metrics['payments_voided']++;
                    }

                    continue;
                }

                $amountCop = (int) round((float) ($row['rpded_valor_total'] ?? $row['rpen_valortotal_recibo'] ?? 0));
                if ($amountCop <= 0) {
                    continue;
                }

                $periodStr = trim((string) ($row['rpen_periodo_pago'] ?? ''));
                $period = $ensurePeriod($periodStr);
                if ($period === null) {
                    continue;
                }

                $companyId = $this->resolveOrCreateCompanyForPaymentRow($row, $companyMap, $companiesCreated, $actor, $now);
                if ($companyId === null) {
                    continue;
                }

                DB::transaction(function () use (
                    $row,
                    $detailId,
                    $rpenId,
                    $consec,
                    $idemKey,
                    $client,
                    $period,
                    $companyId,
                    $amountCop,
                    $actorId,
                    $now,
                    &$metrics,
                ): void {
                    // 1. Ensure obligation exists for (period, client, company)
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
                            'generated_by' => $actorId,
                            'source' => ObligationSource::ManualCorrection,
                        ]);
                        $metrics['obligations_created']++;
                    }

                    // 2. Create or reuse idempotent Payment (matches both synced and live-emitted DH receipts!)
                    $payment = $this->findLocalPaymentForSamuelRow($client, $idemKey, $detailId, $rpenId, $consec);

                    if ($payment === null) {
                        $receivedOn = $this->parseDate($row['rpen_fechahora_recibo'] ?? null) ?? $now->format('Y-m-d');
                        $dias = trim((string) ($row['rpded_dias_cotizados'] ?? '30'));

                        $payment = Payment::query()->create([
                            'client_id' => $client->id,
                            'amount_cop' => $amountCop,
                            'received_on' => $receivedOn,
                            'method' => $this->mapSamuelPaymentMethod($row['rpen_id_forma_pago'] ?? null),
                            'reference' => 'SAMUEL-RC-'.$consec,
                            'notes' => mb_substr("Sincronizado desde Samuel (Periodo {$period->period_month->format('Y-m')}, días: {$dias})", 0, 250),
                            'created_by' => $actorId,
                            'idempotency_key' => $idemKey,
                        ]);
                        $metrics['payments_synced']++;
                    }

                    SamuelEntityMapping::query()->updateOrCreate(
                        [
                            'local_type' => 'payment',
                            'local_id' => $payment->id,
                            'samuel_entity' => 'recibo',
                        ],
                        [
                            'samuel_id' => $detailId,
                            'samuel_code' => $consec,
                            'samuel_label' => 'Recibo Samuel #'.$consec,
                            'metadata' => array_filter([
                                'rpen_id' => $rpenId !== '' ? $rpenId : null,
                                'rpded_id' => $detailId,
                            ]),
                            'last_synced_at' => $now,
                            'synced_by' => $actorId,
                        ],
                    );

                    // 3. Allocate payment to obligation if still unpaid (idempotent)
                    $allocKey = 'samuel:alloc:'.$detailId;
                    if (! PaymentAllocation::query()->where('idempotency_key', $allocKey)->exists()) {
                        $remainingObligation = $obligation->balance();
                        $unallocatedPayment = $payment->unallocatedAmount();
                        $toAllocate = min($remainingObligation, $unallocatedPayment);

                        if ($toAllocate > 0) {
                            PaymentAllocation::query()->create([
                                'payment_id' => $payment->id,
                                'obligation_id' => $obligation->id,
                                'amount_cop' => $toAllocate,
                                'created_by' => $actorId,
                                'idempotency_key' => $allocKey,
                            ]);
                            $metrics['allocations_created']++;
                        }
                    }
                });
            }
        } catch (\Throwable) {
            // Non-fatal: keep partial alignment progress
        }

        // --- B. Generate Pending Current-Month Obligations for Active Samuel Affiliates ---
        $currentYm = $now->format('Y-m');
        $currentPeriod = $ensurePeriod($currentYm);
        if ($currentPeriod !== null) {
            foreach ($remoteByDoc as $docKey => $entry) {
                $docDigits = (string) $docKey;
                if ($entry['status'] !== 'AFILIADO' || ! isset($localByDigits[$docDigits])) {
                    continue;
                }

                $row = $entry['row'];
                $expectedAmount = (int) round((float) ($row['v_cuenta'] ?? 0));
                if ($expectedAmount <= 0) {
                    continue;
                }

                $client = $localByDigits[$docDigits];
                $companyId = $this->resolveOrCreateCompanyForRow($row, $companyMap, $companiesCreated, $actor, $now);
                if ($companyId === null) {
                    continue;
                }

                $exists = MonthlyObligation::query()
                    ->where('period_id', $currentPeriod->id)
                    ->where('client_id', $client->id)
                    ->where('company_id', $companyId)
                    ->exists();

                if (! $exists) {
                    $assignment = ClientCompanyAssignment::query()
                        ->where('client_id', $client->id)
                        ->where('company_id', $companyId)
                        ->whereNull('ended_on')
                        ->first();

                    MonthlyObligation::query()->create([
                        'period_id' => $currentPeriod->id,
                        'client_id' => $client->id,
                        'company_id' => $companyId,
                        'client_company_assignment_id' => $assignment?->id,
                        'base_amount_cop' => $expectedAmount,
                        'due_on' => $currentPeriod->period_month->copy()->endOfMonth(),
                        'generated_at' => $now,
                        'generated_by' => $actorId,
                        'source' => ObligationSource::ManualCorrection,
                    ]);
                    $metrics['pending_obligations_created']++;
                }
            }
        }

        // --- C. Sync Paid Planillas from Samuel (`InformesGestion/ConsultarPlanillas`) ---
        try {
            $plResp = $this->client->getOperativo(
                'InformesGestion/ConsultarPlanillas',
                [
                    'lapso' => '',
                    'fechainicial' => $fromDate,
                    'fechafinal' => $toDate,
                    'id_aliada' => $session->aliadaId,
                    'empresaplanilla' => '',
                ],
                actor: $actor,
                operation: 'alignment.fetch.planillas',
                timeoutSeconds: 30,
            );

            $plRows = is_array($plResp['result'] ?? null)
                ? array_values(array_filter($plResp['result'], 'is_array'))
                : [];
            $metrics['planillas_scanned'] = count($plRows);

            foreach ($plRows as $row) {
                $plpaId = trim((string) ($row['plpa_id'] ?? ''));
                if ($plpaId === '') {
                    continue;
                }

                $alreadyMapped = SamuelEntityMapping::query()
                    ->where('local_type', 'contribution_sheet')
                    ->where('samuel_entity', 'planilla')
                    ->where('samuel_id', $plpaId)
                    ->exists();

                if ($alreadyMapped) {
                    continue;
                }

                $period = $ensurePeriod((string) ($row['plpa_periodo_cotizacion'] ?? ''));
                if ($period === null) {
                    continue;
                }

                $companyId = $this->resolveOrCreateCompanyForPlanillaRow($row, $companyMap, $companiesCreated, $actor, $now);
                if ($companyId === null) {
                    continue;
                }

                $sheetDate = $this->parseDate($row['plpa_fecha_hora_planilla'] ?? null) ?? $now->format('Y-m-d');
                $sheetNumber = trim((string) ($row['plpa_nombre_archivo_planilla'] ?? $plpaId));
                $consec = trim((string) ($row['plpa_consecutivo_pago'] ?? $plpaId));
                $count = (int) ($row['cantidad'] ?? 0);
                $valor = (int) round((float) ($row['plpa_valor_planilla'] ?? 0));

                $sheet = ContributionSheet::query()->create([
                    'monthly_period_id' => $period->id,
                    'company_id' => $companyId,
                    'operator' => PlanillaOperator::Other,
                    'operator_other_name' => 'Samuel PILA',
                    'sheet_number' => $sheetNumber,
                    'reference' => 'SAMUEL-PL-'.$plpaId,
                    'status' => ContributionSheetStatus::Paid,
                    'submitted_on' => $sheetDate,
                    'paid_on' => $sheetDate,
                    'submitted_by' => $actorId,
                    'paid_by' => $actorId,
                    'source_digest' => hash('sha256', 'samuel:planilla:'.$plpaId),
                    'revision' => 1,
                    'notes' => sprintf('Sincronizada desde Samuel (Consec. %s · %d afiliado(s) · valor $%s COP)', $consec, $count, number_format($valor, 0, ',', '.')),
                    'created_by' => $actorId,
                ]);

                SamuelEntityMapping::query()->create([
                    'local_type' => 'contribution_sheet',
                    'local_id' => $sheet->id,
                    'samuel_entity' => 'planilla',
                    'samuel_id' => $plpaId,
                    'samuel_code' => $sheetNumber,
                    'samuel_label' => 'Planilla '.$sheetNumber,
                    'last_synced_at' => $now,
                    'synced_by' => $actorId,
                ]);
                $metrics['planillas_synced']++;
            }
        } catch (\Throwable) {
            // Non-fatal
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{assignment_id: int, changed: bool}
     */
    private function syncActiveAssignment(Client $client, int $companyId, array $row): array
    {
        $openAssignments = ClientCompanyAssignment::query()
            ->where('client_id', $client->id)
            ->whereNull('ended_on')
            ->get();

        $matching = $openAssignments->firstWhere('company_id', $companyId);
        if ($matching !== null) {
            return ['assignment_id' => $matching->id, 'changed' => false];
        }

        $startDate = $this->parseDate($row['afad_fechainicioafiliacion'] ?? null) ?? now()->format('Y-m-d');

        // Close superseded open assignments cleanly respecting `ended_on >= started_on`
        foreach ($openAssignments as $old) {
            $closeDate = $old->started_on !== null && $old->started_on->gt($startDate)
                ? $old->started_on->format('Y-m-d')
                : $startDate;
            $old->update([
                'ended_on' => $closeDate,
                'ended_on_precision' => 'day',
            ]);
        }

        $created = ClientCompanyAssignment::query()->create([
            'client_id' => $client->id,
            'company_id' => $companyId,
            'started_on' => $startDate,
            'started_on_precision' => 'day',
            'notes' => 'Sincronizado desde Samuel Empresarial',
        ]);

        return ['assignment_id' => $created->id, 'changed' => true];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, int>>  $entityMaps
     */
    private function syncActiveAffiliations(
        Client $client,
        array $row,
        ?int $assignmentId,
        array &$entityMaps,
        ?User $actor = null,
        ?Carbon $now = null,
    ): int {
        $changed = 0;
        $startDate = $this->parseDate($row['afad_fechainicioafiliacion'] ?? null) ?? now()->format('Y-m-d');
        $sentinels = ['', '0', '231', '232', '233', '235'];

        $targets = [
            ['type' => SocialSecurityEntityType::Eps, 'enabled' => $this->parseSiNo($row['afad_eps'] ?? null) ?? true, 'samuel_id' => trim((string) ($row['afad_id_eps'] ?? '')), 'risk' => null],
            ['type' => SocialSecurityEntityType::Afp, 'enabled' => $this->parseSiNo($row['afad_afp'] ?? null) ?? true, 'samuel_id' => trim((string) ($row['afad_id_pension'] ?? '')), 'risk' => null],
            ['type' => SocialSecurityEntityType::Ccf, 'enabled' => $this->parseSiNo($row['afad_ccf'] ?? null) ?? true, 'samuel_id' => trim((string) ($row['afad_id_ccf'] ?? '')), 'risk' => null],
        ];

        // Resolve ARL from the planilla company catalog payload + client's risk class (1..5)
        $planillaCoId = (string) ($row['afad_id_empresa_planilla'] ?? '');
        $riskClass = $this->nullableInt($row['afad_riesgo_arl'] ?? null);
        if ($planillaCoId !== '') {
            $coCatalog = SamuelCatalogItem::query()
                ->where('catalog', 'planilla_companies')
                ->where('external_id', $planillaCoId)
                ->first();
            $arlSamuelId = trim((string) ($coCatalog?->payload['emus_id_arl'] ?? $row['afad_arl'] ?? ''));
            if (! in_array($arlSamuelId, $sentinels, true)) {
                $targets[] = [
                    'type' => SocialSecurityEntityType::Arl,
                    'enabled' => true,
                    'samuel_id' => $arlSamuelId,
                    'risk' => ($riskClass !== null && $riskClass >= 1 && $riskClass <= 5) ? $riskClass : null,
                ];
            }
        }

        foreach ($targets as $t) {
            $typeVal = $t['type']->value;
            if (! $t['enabled']) {
                // Samuel is source of truth for active affiliates: close stale local open affiliations for disabled subsystems
                $staleOpen = ClientAffiliation::query()
                    ->where('client_id', $client->id)
                    ->where('type', $t['type'])
                    ->whereNull('ended_on')
                    ->get();
                foreach ($staleOpen as $old) {
                    $closeDate = $old->started_on !== null && $old->started_on->gt($startDate)
                        ? $old->started_on->format('Y-m-d')
                        : $startDate;
                    $old->update(['ended_on' => $closeDate, 'ended_on_precision' => 'day']);
                    $changed++;
                }

                continue;
            }

            if (in_array($t['samuel_id'], $sentinels, true)) {
                continue;
            }

            $localEntityId = $entityMaps[$typeVal][$t['samuel_id']] ?? null;
            if ($localEntityId === null) {
                $localEntityId = $this->resolveOrCreateSocialSecurityEntity(
                    $t['type'],
                    $t['samuel_id'],
                    $entityMaps,
                    $actor,
                    $now ?? now(),
                );
            }

            if ($localEntityId === null) {
                continue;
            }

            $openRows = ClientAffiliation::query()
                ->where('client_id', $client->id)
                ->where('type', $t['type'])
                ->whereNull('ended_on')
                ->get();

            $alreadyMatches = $openRows->first(function (ClientAffiliation $af) use ($localEntityId, $t): bool {
                if ($af->social_security_entity_id !== $localEntityId) {
                    return false;
                }
                if ($t['type'] === SocialSecurityEntityType::Arl && $t['risk'] !== null) {
                    return $af->arl_risk_class === $t['risk'];
                }

                return true;
            });

            if ($alreadyMatches !== null) {
                continue;
            }

            foreach ($openRows as $old) {
                $closeDate = $old->started_on !== null && $old->started_on->gt($startDate)
                    ? $old->started_on->format('Y-m-d')
                    : $startDate;
                $old->update([
                    'ended_on' => $closeDate,
                    'ended_on_precision' => 'day',
                ]);
            }

            ClientAffiliation::query()->create([
                'client_id' => $client->id,
                'social_security_entity_id' => $localEntityId,
                'client_company_assignment_id' => $assignmentId,
                'type' => $t['type'],
                'started_on' => $startDate,
                'started_on_precision' => 'day',
                'arl_risk_class' => $t['type'] === SocialSecurityEntityType::Arl ? $t['risk'] : null,
                'notes' => 'Sincronizado desde Samuel Empresarial',
            ]);
            $changed++;
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function createActiveClientFromSamuel(array $row, string $docDigits): ?Client
    {
        $docType = SamuelPayloadSanitizer::mapSamuelDocTypeToLocal($row['afda_id_tipo_identificacion'] ?? '3');
        $docNumber = DocumentNumber::normalise($docDigits, $docType);

        $firstNames = trim(implode(' ', array_filter([
            SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_primernombre'] ?? '')),
            SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_segundonombre'] ?? '')),
        ])));
        $lastNames = trim(implode(' ', array_filter([
            SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_primerapellido'] ?? '')),
            SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_segundoapellido'] ?? '')),
        ])));

        if ($docNumber === '' || $firstNames === '' || $lastNames === '') {
            return null;
        }

        return Client::query()->create([
            'document_type' => $docType,
            'document_number' => $docNumber,
            'first_names' => $firstNames,
            'last_names' => $lastNames,
            'email' => $this->nonEmptyString($row['afda_email'] ?? null),
            'phone' => $this->nonEmptyDigits($row['afda_celular'] ?? $row['afda_telefono'] ?? null),
            'address' => $this->nonEmptyString($row['afda_direccion'] ?? null),
            'city' => $this->nonEmptyString($row['ciudad'] ?? null),
            'status' => RecordStatus::Active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $companyMap
     */
    private function resolveOrCreateCompanyForRow(
        array $row,
        array &$companyMap,
        int &$companiesCreated,
        ?User $actor,
        Carbon $now,
    ): ?int {
        $samuelCoId = trim((string) ($row['afad_id_empresa_planilla'] ?? ''));
        $name = trim((string) ($row['emus_nombre'] ?? ''));

        return $this->resolveOrCreateCompany($samuelCoId, null, $name, $companyMap, $companiesCreated, $actor, $now);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $companyMap
     */
    private function resolveOrCreateCompanyForPaymentRow(
        array $row,
        array &$companyMap,
        int &$companiesCreated,
        ?User $actor,
        Carbon $now,
    ): ?int {
        $samuelCoId = trim((string) ($row['rpded_id_empresa_usuaria'] ?? ''));
        $nit = SamuelPayloadSanitizer::sanitizeDigits((string) ($row['rpded_identificacion_empresa_usuaria'] ?? ''));
        $name = trim((string) ($row['rpded_nombre_empresa_usuaria'] ?? ''));

        return $this->resolveOrCreateCompany($samuelCoId, $nit !== '' ? $nit : null, $name, $companyMap, $companiesCreated, $actor, $now);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $companyMap
     */
    private function resolveOrCreateCompanyForPlanillaRow(
        array $row,
        array &$companyMap,
        int &$companiesCreated,
        ?User $actor,
        Carbon $now,
    ): ?int {
        $samuelCoId = trim((string) ($row['plpa_id_empresa_planilla'] ?? ''));
        $name = trim((string) ($row['emus_nombre'] ?? ''));

        return $this->resolveOrCreateCompany($samuelCoId, null, $name, $companyMap, $companiesCreated, $actor, $now);
    }

    /**
     * @param  array<string, int>  $companyMap
     */
    private function resolveOrCreateCompany(
        string $samuelCoId,
        ?string $nit,
        string $name,
        array &$companyMap,
        int &$companiesCreated,
        ?User $actor,
        Carbon $now,
    ): ?int {
        if ($samuelCoId !== '' && isset($companyMap[$samuelCoId])) {
            return $companyMap[$samuelCoId];
        }

        // Check catalog metadata for NIT/name if available
        $catalog = $samuelCoId !== ''
            ? SamuelCatalogItem::query()->where('catalog', 'planilla_companies')->where('external_id', $samuelCoId)->first()
            : null;

        $effectiveNit = $nit ?: SamuelPayloadSanitizer::sanitizeDigits($catalog?->code);
        $effectiveName = $name !== '' ? $name : (string) ($catalog?->label ?? '');
        if ($effectiveName === '' && $effectiveNit === '') {
            return null;
        }

        $company = null;
        if ($effectiveNit !== '') {
            $company = Company::query()->where('tax_id', $effectiveNit)->first();
        }
        if ($company === null && $effectiveName !== '') {
            $norm = $this->normalizeLabel($effectiveName);
            $company = Company::query()->get()->first(fn (Company $c): bool => $this->normalizeLabel($c->legal_name) === $norm);
        }

        if ($company === null) {
            $company = Company::query()->create([
                'legal_name' => $effectiveName !== '' ? $effectiveName : 'Empresa Samuel #'.$samuelCoId,
                'tax_id' => $effectiveNit !== '' ? $effectiveNit : null,
                'verification_digit' => isset($catalog?->payload['emus_digito_verificacion'])
                    ? substr(SamuelPayloadSanitizer::sanitizeDigits((string) $catalog->payload['emus_digito_verificacion']), 0, 1) ?: null
                    : null,
                'status' => RecordStatus::Active,
            ]);
            $companiesCreated++;
        }

        if ($samuelCoId !== '') {
            SamuelEntityMapping::query()->updateOrCreate(
                [
                    'local_type' => 'company',
                    'local_id' => $company->id,
                    'samuel_entity' => 'empresa_planilla',
                ],
                [
                    'samuel_id' => $samuelCoId,
                    'samuel_code' => $effectiveNit !== '' ? $effectiveNit : null,
                    'samuel_label' => $company->displayName(),
                    'last_synced_at' => $now,
                    'synced_by' => $actor?->id,
                ],
            );
            $companyMap[$samuelCoId] = $company->id;
        }

        return $company->id;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertClientMapping(
        Client $client,
        string $docDigits,
        string $status,
        array $row,
        ?User $actor,
        Carbon $now,
    ): void {
        $samuelId = trim((string) ($row['afda_id'] ?? $docDigits));

        SamuelEntityMapping::query()->updateOrCreate(
            [
                'local_type' => 'client',
                'local_id' => $client->id,
                'samuel_entity' => 'afiliado',
            ],
            [
                'samuel_id' => $samuelId,
                'samuel_code' => $docDigits,
                'samuel_label' => $client->fullName(),
                'metadata' => [
                    'samuel_status' => $status,
                    'plan_nombre' => $row['plan_nombre'] ?? null,
                    'empresa_planilla' => $row['emus_nombre'] ?? null,
                ],
                'last_synced_at' => $now,
                'synced_by' => $actor?->id,
            ],
        );
    }

    /**
     * @return array<string, int>
     */
    private function loadMappingIndex(string $localType, string $samuelEntity): array
    {
        return SamuelEntityMapping::query()
            ->where('local_type', $localType)
            ->where('samuel_entity', $samuelEntity)
            ->pluck('local_id', 'samuel_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    private function findLocalPaymentForSamuelRow(
        Client $client,
        string $idemKey,
        string $detailId,
        string $rpenId,
        string $consec,
    ): ?Payment {
        $payment = Payment::query()->where('idempotency_key', $idemKey)->first();

        if ($payment === null && $consec !== '') {
            $payment = Payment::query()
                ->where('client_id', $client->id)
                ->where('reference', 'SAMUEL-RC-'.$consec)
                ->first();
        }

        if ($payment === null) {
            $candidateIds = array_values(array_filter(array_unique([$detailId, $rpenId, $consec])));
            $mappedPaymentId = SamuelEntityMapping::query()
                ->where('local_type', 'payment')
                ->where('samuel_entity', 'recibo')
                ->where(function ($q) use ($candidateIds, $consec): void {
                    $q->whereIn('samuel_id', $candidateIds);
                    if ($consec !== '') {
                        $q->orWhere('samuel_code', $consec);
                    }
                })
                ->value('local_id');

            if ($mappedPaymentId !== null) {
                $payment = Payment::query()->find((int) $mappedPaymentId);
            }
        }

        return $payment;
    }

    private function mapSamuelPaymentMethod(mixed $formaPagoId): PaymentMethod
    {
        return match (trim((string) $formaPagoId)) {
            '66' => PaymentMethod::Cash,
            '67' => PaymentMethod::Deposit,
            '183', '184', '185', '7089', '7092' => PaymentMethod::BankTransfer,
            default => PaymentMethod::Other,
        };
    }

    private function resolveSystemActorId(): ?int
    {
        $id = User::query()->where('account_type', 'staff')->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Synchronize Client & ClientPilaProfile from Samuel.
     *
     * When `$authoritative` is true (`AFILIADO`, estado=55), Samuel's non-empty values act as
     * source of truth so stale legacy DH data (old addresses, phones, emails, IBC, flags) never
     * drifts. For retired/pre-affiliated records, existing DH values are preserved except subsystem
     * enabled flags (`eps_enabled`/`afp_enabled`/`ccf_enabled`) which always reflect reality.
     *
     * @param  array<string, mixed>  $row
     */
    private function enrichProfileNonDestructively(Client $client, array $row, ?User $actor, bool $authoritative = false): bool
    {
        $baseUpdates = [];
        $cell = $this->nonEmptyDigits($row['afda_celular'] ?? $row['afda_telefono'] ?? null);
        if ($cell !== null && ($authoritative || blank($client->phone)) && SamuelPayloadSanitizer::sanitizeDigits($client->phone) !== $cell) {
            $baseUpdates['phone'] = $cell;
        }
        $addr = $this->nonEmptyString($row['afda_direccion'] ?? null);
        if ($addr !== null && ($authoritative || blank($client->address))
            && mb_strtoupper(SamuelPayloadSanitizer::sanitizeAddress($client->address)) !== mb_strtoupper(SamuelPayloadSanitizer::sanitizeAddress($addr))) {
            $baseUpdates['address'] = $addr;
        }
        $mail = $this->nonEmptyString($row['afda_email'] ?? $row['afda_correo'] ?? null);
        if ($mail !== null && filter_var($mail, FILTER_VALIDATE_EMAIL)
            && ($authoritative || blank($client->email))
            && mb_strtolower(trim((string) $client->email)) !== mb_strtolower($mail)) {
            $baseUpdates['email'] = $mail;
        }
        if ($baseUpdates !== []) {
            $client->update($baseUpdates);
        }

        $existing = $client->pilaProfile;
        $incoming = [
            'first_name' => $this->nonEmptyString(SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_primernombre'] ?? ''))),
            'second_name' => $this->nonEmptyString(SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_segundonombre'] ?? ''))),
            'first_last_name' => $this->nonEmptyString(SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_primerapellido'] ?? ''))),
            'second_last_name' => $this->nonEmptyString(SamuelPayloadSanitizer::sanitizeName((string) ($row['afda_segundoapellido'] ?? ''))),
            'birth_date' => $this->parseDate($row['afda_fechanacimiento'] ?? null),
            'document_expedition_date' => $this->parseDate($row['afda_fechaexpedicion'] ?? null),
            'sex_code' => $this->nonEmptyString($row['afda_id_sexo'] ?? null),
            'neighborhood' => $this->nonEmptyString($row['afda_barrio'] ?? null),
            'landline_phone' => $this->nonEmptyDigits($row['afda_telefono'] ?? null),
            'department_code' => $this->nonEmptyString($row['afda_id_departamento'] ?? null),
            'city_code' => $this->nonEmptyString($row['afda_id_ciudad'] ?? null),
            'emergency_contact_name' => $this->nonEmptyString($row['afda_contacto_nombre'] ?? null),
            'emergency_contact_phone' => $this->nonEmptyDigits($row['afda_contacto_telefono'] ?? null),
            'emergency_contact_cell' => $this->nonEmptyDigits($row['afda_contacto_celular'] ?? null),
            'pila_cotizante_type' => $this->nonEmptyString($row['afad_id_tipo_cotizante'] ?? null),
            'pila_subtipo_cotizante' => $this->nonEmptyString($row['afad_id_subtipo_cotizante'] ?? null),
            'ibc_cop' => $this->nullableInt($row['afad_id_ibc'] ?? null),
            'admin_fee_cop' => $this->nullableInt($row['afad_valor_administracion'] ?? null),
            'billing_period_type' => $this->nonEmptyString($row['afda_tipoperiodo'] ?? null),
            'samuel_plan_id' => $this->nullableInt($row['afad_id_plan'] ?? null),
            'samuel_planilla_company_id' => $this->nullableInt($row['afad_id_empresa_planilla'] ?? null),
            'samuel_client_tercero_id' => $this->nullableInt($row['afad_id_empresa_cliente'] ?? null),
            'samuel_advisor_tercero_id' => $this->nullableInt($row['afad_id_asesor'] ?? null),
            'arl_risk_class' => $this->nullableInt($row['afad_riesgo_arl'] ?? null),
            'job_title' => $this->nonEmptyString($row['afda_cargo'] ?? null),
            'notes' => $this->nonEmptyString(SamuelPayloadSanitizer::truncateObservation((string) ($row['afda_observacion'] ?? ''))),
        ];

        $epsFlag = $this->parseSiNo($row['afad_eps'] ?? null);
        $afpFlag = $this->parseSiNo($row['afad_afp'] ?? null);
        $ccfFlag = $this->parseSiNo($row['afad_ccf'] ?? null);

        if ($existing === null) {
            $data = array_filter($incoming, static fn ($v): bool => $v !== null);
            if ($epsFlag !== null) {
                $data['eps_enabled'] = $epsFlag;
            }
            if ($afpFlag !== null) {
                $data['afp_enabled'] = $afpFlag;
            }
            if ($ccfFlag !== null) {
                $data['ccf_enabled'] = $ccfFlag;
            }
            $data['updated_by'] = $actor?->id;

            ClientPilaProfile::query()->create(array_merge(['client_id' => $client->id], $data));

            return true;
        }

        $updates = [];
        foreach ($incoming as $field => $value) {
            if ($value === null) {
                continue;
            }
            $current = $existing->getAttribute($field);
            $currentComparable = $current instanceof Carbon ? $current->format('Y-m-d') : $current;
            if ($authoritative) {
                if ((string) $currentComparable !== (string) $value) {
                    $updates[$field] = $value;
                }
            } elseif ($current === null || $current === '') {
                $updates[$field] = $value;
            }
        }

        // Always keep subsystem enabled flags aligned with Samuel so disabled AFP/EPS/CCF never trigger false warnings
        if ($epsFlag !== null && $existing->eps_enabled !== $epsFlag) {
            $updates['eps_enabled'] = $epsFlag;
        }
        if ($afpFlag !== null && $existing->afp_enabled !== $afpFlag) {
            $updates['afp_enabled'] = $afpFlag;
        }
        if ($ccfFlag !== null && $existing->ccf_enabled !== $ccfFlag) {
            $updates['ccf_enabled'] = $ccfFlag;
        }

        if ($updates === []) {
            return $baseUpdates !== [];
        }

        $updates['updated_by'] = $actor?->id;
        $existing->update($updates);

        return true;
    }

    private function alignCompanies(?User $actor, Carbon $now): int
    {
        $remoteCompanies = SamuelCatalogItem::query()
            ->where('catalog', 'planilla_companies')
            ->where('active', true)
            ->get();

        if ($remoteCompanies->isEmpty()) {
            return 0;
        }

        $byNit = [];
        $byName = [];
        foreach ($remoteCompanies as $item) {
            $nit = SamuelPayloadSanitizer::sanitizeDigits($item->code);
            if ($nit !== '') {
                $byNit[$nit] = $item;
            }
            $norm = $this->normalizeLabel($item->label);
            if ($norm !== '') {
                $byName[$norm] = $item;
            }
        }

        $matched = 0;
        foreach (Company::query()->get() as $company) {
            $hit = null;
            $localNit = SamuelPayloadSanitizer::sanitizeDigits($company->tax_id);

            if ($localNit !== '' && isset($byNit[$localNit])) {
                $hit = $byNit[$localNit];
            } else {
                foreach ([$company->legal_name, $company->trade_name] as $candidate) {
                    $norm = $this->normalizeLabel((string) $candidate);
                    if ($norm !== '' && isset($byName[$norm])) {
                        $hit = $byName[$norm];
                        break;
                    }
                }
            }

            if ($hit === null) {
                continue;
            }

            SamuelEntityMapping::query()->updateOrCreate(
                [
                    'local_type' => 'company',
                    'local_id' => $company->id,
                    'samuel_entity' => 'empresa_planilla',
                ],
                [
                    'samuel_id' => $hit->external_id,
                    'samuel_code' => $hit->code,
                    'samuel_label' => $hit->label,
                    'last_synced_at' => $now,
                    'synced_by' => $actor?->id,
                ],
            );
            $matched++;
        }

        return $matched;
    }

    /**
     * Auto-resolve or create a missing local `SocialSecurityEntity` used by an active Samuel
     * affiliate (e.g. COLPENSIONES, NUEVA EPS MOVILIDAD, COOSALUD MOVILIDAD, CAJASAN) so
     * Consultora DH and Samuel maintain 100% entity coverage with zero unmapped active affiliates.
     *
     * @param  array<string, array<string, int>>  $entityMaps
     */
    private function resolveOrCreateSocialSecurityEntity(
        SocialSecurityEntityType $type,
        string $samuelEntityId,
        array &$entityMaps,
        ?User $actor,
        Carbon $now,
    ): ?int {
        $typeVal = $type->value;
        $catalogKey = strtolower($typeVal);

        $catalogItem = SamuelCatalogItem::query()
            ->where('catalog', $catalogKey)
            ->where('external_id', $samuelEntityId)
            ->first();

        if ($catalogItem === null) {
            return null;
        }

        $remoteCode = strtoupper(trim((string) ($catalogItem->code ?? '')));
        $remoteLabel = trim($catalogItem->label);
        $remoteNorm = $this->normalizeEntityName($remoteLabel);

        // 1. Try matching an existing unmapped local entity of the same type
        $alreadyMappedLocalIds = SamuelEntityMapping::query()
            ->where('local_type', 'social_security_entity')
            ->where('samuel_entity', $catalogKey)
            ->pluck('local_id')
            ->all();

        $unmappedLocals = SocialSecurityEntity::query()
            ->where('type', $type)
            ->where('status', RecordStatus::Active)
            ->whereNotIn('id', $alreadyMappedLocalIds)
            ->get();

        $entity = null;
        foreach ($unmappedLocals as $candidate) {
            $localCode = strtoupper(trim((string) ($candidate->code ?? '')));
            if ($remoteCode !== '' && $localCode !== '' && $localCode === $remoteCode) {
                $entity = $candidate;
                break;
            }
            $localNorm = $this->normalizeEntityName($candidate->name);
            if ($this->entityNamesMatch($localNorm, $remoteNorm)) {
                $entity = $candidate;
                break;
            }
        }

        // 2. If still absent locally (e.g. Movilidad EPS or regional CCF like CAJASAN), create cleanly
        if ($entity === null && $remoteLabel !== '') {
            $entity = SocialSecurityEntity::query()->create([
                'type' => $type,
                'name' => mb_substr($remoteLabel, 0, 150),
                'code' => $remoteCode !== '' ? mb_substr($remoteCode, 0, 40) : null,
                'status' => RecordStatus::Active,
            ]);
        }

        if ($entity === null) {
            return null;
        }

        SamuelEntityMapping::query()->updateOrCreate(
            [
                'local_type' => 'social_security_entity',
                'local_id' => $entity->id,
                'samuel_entity' => $catalogKey,
            ],
            [
                'samuel_id' => $samuelEntityId,
                'samuel_code' => $catalogItem->code,
                'samuel_label' => $catalogItem->label,
                'last_synced_at' => $now,
                'synced_by' => $actor?->id,
            ],
        );

        $entityMaps[$typeVal][$samuelEntityId] = $entity->id;

        return $entity->id;
    }

    private function entityNamesMatch(string $localNorm, string $remoteNorm): bool
    {
        if ($localNorm === '' || $remoteNorm === '') {
            return false;
        }

        if ($localNorm === $remoteNorm) {
            return true;
        }

        // Known Colombian PILA legal vs trade name equivalence
        $colpensionesAliases = ['COLPENSIONES', 'ADMINISTRADORA COLOMBIANA PENSIONES', 'ADMINISTRADORA COLOMBIANA DE PENSIONES'];
        if (in_array($localNorm, $colpensionesAliases, true) && in_array($remoteNorm, $colpensionesAliases, true)) {
            return true;
        }

        return (strlen($localNorm) >= 4 && str_contains($remoteNorm, $localNorm))
            || (strlen($remoteNorm) >= 4 && str_contains($localNorm, $remoteNorm));
    }

    private function alignSocialSecurityEntities(?User $actor, Carbon $now): int
    {
        $catalogMap = ['EPS' => 'eps', 'ARL' => 'arl', 'CCF' => 'ccf', 'AFP' => 'afp'];
        $remoteByType = [];

        foreach ($catalogMap as $localType => $catalogKey) {
            $remoteByType[$localType] = SamuelCatalogItem::query()
                ->where('catalog', $catalogKey)
                ->where('active', true)
                ->get();
        }

        $matched = 0;
        foreach (SocialSecurityEntity::query()->where('status', 'active')->get() as $entity) {
            $typeKey = $entity->type->value;
            $catalogKey = $catalogMap[$typeKey] ?? null;
            $candidates = $remoteByType[$typeKey] ?? collect();

            if ($catalogKey === null || $candidates->isEmpty()) {
                continue;
            }

            $localCode = strtoupper(trim((string) $entity->code));
            $localNorm = $this->normalizeEntityName($entity->name);
            $hit = null;

            foreach ($candidates as $item) {
                $remoteCode = strtoupper(trim((string) $item->code));
                if ($localCode !== '' && $remoteCode !== '' && $localCode === $remoteCode) {
                    $hit = $item;
                    break;
                }
            }

            if ($hit === null && $localNorm !== '') {
                foreach ($candidates as $item) {
                    $remoteNorm = $this->normalizeEntityName($item->label);
                    if ($this->entityNamesMatch($localNorm, $remoteNorm)) {
                        $hit = $item;
                        break;
                    }
                }
            }

            if ($hit === null) {
                continue;
            }

            SamuelEntityMapping::query()->updateOrCreate(
                [
                    'local_type' => 'social_security_entity',
                    'local_id' => $entity->id,
                    'samuel_entity' => $catalogKey,
                ],
                [
                    'samuel_id' => $hit->external_id,
                    'samuel_code' => $hit->code,
                    'samuel_label' => $hit->label,
                    'last_synced_at' => $now,
                    'synced_by' => $actor?->id,
                ],
            );
            $matched++;
        }

        return $matched;
    }

    private function normalizeLabel(string $value): string
    {
        $upper = mb_strtoupper(trim($value));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $upper) ?: $upper;
        $clean = preg_replace('/[^A-Z0-9]+/', ' ', $ascii) ?? $ascii;

        return trim($clean);
    }

    private function normalizeEntityName(string $value): string
    {
        $norm = $this->normalizeLabel($value);
        $stripped = preg_replace('/\b(EPS|ARL|ARP|AFP|CCF|S A S|SAS|S A|SA|LTDA|COMPENSACION|FAMILIAR|SEGUROS|DE|VIDA|CAJA)\b/', ' ', $norm) ?? $norm;
        $stripped = preg_replace('/\s+/', ' ', $stripped) ?? $stripped;

        return trim($stripped);
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }

    private function nonEmptyDigits(mixed $value): ?string
    {
        $d = SamuelPayloadSanitizer::sanitizeDigits($value !== null ? (string) $value : null);

        return $d === '' ? null : $d;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    private function parseSiNo(mixed $value): ?bool
    {
        $v = strtoupper(trim((string) $value));

        return match ($v) {
            'SI', 'S', '46', '1', 'TRUE' => true,
            'NO', 'N', '47', '0', 'FALSE' => false,
            default => null,
        };
    }

    private function parseDate(mixed $value): ?string
    {
        $s = $this->nonEmptyString($value);
        if ($s === null || str_starts_with($s, '0000-00-00') || strtoupper($s) === 'NULL') {
            return null;
        }

        try {
            return Carbon::parse($s)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
