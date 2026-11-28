<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Affiliations\SocialSecurityEntityType;
use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Clients\DocumentNumber;
use App\Domain\Clients\DocumentType;
use App\Domain\Shared\RecordStatus;
use App\Models\Client;
use App\Models\ClientAffiliation;
use App\Models\ClientCompanyAssignment;
use App\Models\ClientPilaProfile;
use App\Models\SamuelEntityMapping;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dual 360-degree lookup & 1-click import across Consultora DH and Samuel Empresarial.
 *
 * Mirrors Samuel's document-first workflow while protecting Consultora DH from
 * duplicate records and surfacing exact field-by-field differences.
 */
final class SamuelLookupService
{
    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Perform a strictly read-only lookup by document number in Consultora DH
     * and (when configured) Samuel Empresarial + optional BDUA/RUAF.
     *
     * @return array<string, mixed>
     */
    public function lookupByDocument(
        string $rawDocumentNumber,
        ?string $documentTypeCode = null,
        bool $includeBdua = false,
        ?User $actor = null,
    ): array {
        $docType = DocumentType::tryFrom(strtoupper(trim((string) $documentTypeCode)))
            ?? DocumentType::CedulaDeCiudadania;
        $normalizedDoc = DocumentNumber::normalise($rawDocumentNumber, $docType);
        $digitsDoc = SamuelPayloadSanitizer::sanitizeDigits($rawDocumentNumber);

        // 1. Local lookup in Consultora DH
        $localClient = Client::query()
            ->with([
                'pilaProfile',
                'activeCompanyAssignments.company',
                'activeAffiliations.entity',
                'samuelMappings',
            ])
            ->where('document_number', $normalizedDoc)
            ->when($digitsDoc !== '' && $digitsDoc !== $normalizedDoc, fn ($q) => $q->orWhere('document_number', $digitsDoc))
            ->first();

        // 2. Remote lookup in Samuel Empresarial (read-only)
        $samuelConnected = $this->client->isConfigured();
        $samuelError = null;
        $samuelRecord = null;
        $samuelStatus = null;
        $samuelAliadaId = null;
        $samuelDocuments = [];
        $samuelReceiptsCount = 0;
        $samuelLatestReceipts = [];
        $bdua = null;
        $subtiposSugeridos = [];

        if ($samuelConnected && $digitsDoc !== '') {
            try {
                $session = $this->client->authenticate(false, $actor);
                $samuelAliadaId = $session->aliadaId;

                // Active affiliate
                $activeResp = $this->client->getOperativo(
                    'Afiliaciones/ConsultarAfiliadosxIdentificacionxAliada',
                    ['identificacion' => $digitsDoc, 'id_aliada' => $session->aliadaId],
                    $actor,
                    'lookup.affiliate.active',
                );
                $activeRow = $this->firstRow($activeResp);

                if ($activeRow !== null) {
                    $samuelRecord = SamuelPayloadSanitizer::stripSensitiveKeys($activeRow);
                    $samuelStatus = 'AFILIADO';
                } else {
                    // Check Pre-Afiliado
                    $preResp = $this->client->getOperativo(
                        'Afiliaciones/ConsultarAfiliadosxIdentificacionPreAfiliacion',
                        ['identificacion' => $digitsDoc],
                        $actor,
                        'lookup.affiliate.pre',
                    );
                    $preRow = $this->firstRow($preResp);

                    if ($preRow !== null) {
                        $samuelRecord = SamuelPayloadSanitizer::stripSensitiveKeys($preRow);
                        $samuelStatus = 'PREAFILIADO';
                    } else {
                        // Check Retirado
                        $retResp = $this->client->getOperativo(
                            'Afiliaciones/ConsultarAfiliadosxIdentificacionxAliadaRetirado',
                            ['identificacion' => $digitsDoc, 'id_aliada' => $session->aliadaId],
                            $actor,
                            'lookup.affiliate.retired',
                        );
                        $retRow = $this->firstRow($retResp);

                        if ($retRow !== null) {
                            $samuelRecord = SamuelPayloadSanitizer::stripSensitiveKeys($retRow);
                            $samuelStatus = 'RETIRADO';
                        }
                    }
                }

                // If found in Samuel, fetch documents and receipt history (read-only)
                if ($samuelRecord !== null) {
                    try {
                        $docsResp = $this->client->getOperativo(
                            'Afiliaciones/ConsultarDocumentosAfiliacion',
                            ['identificacion' => $digitsDoc, 'id_aliada' => $session->aliadaId],
                            $actor,
                            'lookup.affiliate.documents',
                        );
                        $samuelDocuments = $this->extractRows($docsResp);
                    } catch (\Throwable) {
                        // Non-blocking supplementary lookup
                    }

                    try {
                        $payResp = $this->client->getOperativo(
                            'Impresiones/ConsultarAfiliadosPagosXafiliado',
                            ['num_afiliado' => $digitsDoc, 'aliada' => $session->aliadaId],
                            $actor,
                            'lookup.affiliate.receipts',
                        );
                        $receiptRows = $this->extractRows($payResp);
                        $samuelReceiptsCount = count($receiptRows);
                        $samuelLatestReceipts = array_slice(
                            array_map(static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r), $receiptRows),
                            0,
                            5,
                        );
                    } catch (\Throwable) {
                        // Non-blocking supplementary lookup
                    }
                }

                // Optional BDUA/RUAF + Subtipo external check
                if ($includeBdua) {
                    $shortType = SamuelPayloadSanitizer::mapDocumentTypeToShortCode($localClient?->document_type ?? $docType);

                    try {
                        $bduaResp = $this->client->getOperativo(
                            'ApisExternas/ConsultaBDUARUAF',
                            ['id' => $digitsDoc, 'tipoid' => $shortType],
                            $actor,
                            'lookup.bdua_ruaf',
                            timeoutSeconds: 15,
                        );
                        $bdua = SamuelPayloadSanitizer::stripSensitiveKeys($bduaResp);
                    } catch (\Throwable $e) {
                        $bdua = ['error' => $e->getMessage()];
                    }

                    try {
                        $subResp = $this->client->getOperativo(
                            'ApisExternas/ConsultaSubtipo',
                            ['id' => $digitsDoc, 'tipoid' => $shortType],
                            $actor,
                            'lookup.subtipo',
                            timeoutSeconds: 12,
                        );
                        $subtiposSugeridos = array_is_list($subResp) ? $subResp : $this->extractRows($subResp);
                    } catch (\Throwable) {
                        $subtiposSugeridos = [];
                    }
                }
            } catch (SamuelException $e) {
                $samuelError = $e->getMessage();
            }
        }

        $matchState = match (true) {
            $localClient !== null && $samuelRecord !== null => 'both',
            $localClient !== null && $samuelRecord === null => 'dh_only',
            $localClient === null && $samuelRecord !== null => 'samuel_only',
            default => 'none',
        };

        $readiness = $localClient !== null
            ? SamuelPayloadSanitizer::validateAffiliationReadiness(
                $localClient,
                $localClient->pilaProfile,
                $localClient->activeAffiliations,
                'affiliation',
            )
            : null;

        $normalizedSamuel = $samuelRecord !== null
            ? $this->normalizeSamuelAffiliate($samuelRecord, $samuelStatus ?? 'AFILIADO')
            : null;

        return [
            'query' => [
                'document_number' => $normalizedDoc,
                'document_type' => $docType->value,
                'include_bdua' => $includeBdua,
            ],
            'match_state' => $matchState,
            'samuel_connected' => $samuelConnected,
            'samuel_error' => $samuelError,
            'local' => $localClient !== null ? $this->serializeLocalClient($localClient) : null,
            'samuel' => $normalizedSamuel !== null ? [
                'status' => $samuelStatus,
                'summary' => $normalizedSamuel,
                'documents' => $samuelDocuments,
                'document_slots' => $this->summarizeDocumentSlots($samuelDocuments, $digitsDoc, $samuelAliadaId, $actor),
                'receipts_count' => $samuelReceiptsCount,
                'latest_receipts' => $samuelLatestReceipts,
            ] : null,
            'diff' => ($localClient !== null && $normalizedSamuel !== null)
                ? $this->computeDiff($localClient, $normalizedSamuel)
                : [],
            'readiness' => $readiness,
            'bdua' => $bdua,
            'subtipos_sugeridos' => $subtiposSugeridos,
        ];
    }

    /**
     * Import or enrich a Consultora DH client from a Samuel Empresarial affiliate
     * record in a single transactional step (1-click import).
     *
     * @param  array<string, mixed>  $samuelSummary
     */
    public function importFromSamuel(array $samuelSummary, User $actor): Client
    {
        $docType = SamuelPayloadSanitizer::mapSamuelDocTypeToLocal($samuelSummary['document_type_id'] ?? $samuelSummary['document_type'] ?? 'CC');
        $docNumber = DocumentNumber::normalise((string) ($samuelSummary['document_number'] ?? ''), $docType);

        if ($docNumber === '') {
            throw new SamuelException('El registro de Samuel no contiene un número de documento válido.');
        }

        $firstNames = trim(implode(' ', array_filter([
            SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['first_name'] ?? '')),
            SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['second_name'] ?? '')),
        ])));
        $lastNames = trim(implode(' ', array_filter([
            SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['first_last_name'] ?? '')),
            SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['second_last_name'] ?? '')),
        ])));

        if ($firstNames === '' || $lastNames === '') {
            throw new SamuelException('El registro de Samuel debe contener al menos primer nombre y primer apellido.');
        }

        return DB::transaction(function () use ($samuelSummary, $docType, $docNumber, $firstNames, $lastNames, $actor): Client {
            $existing = Client::query()->where('document_number', $docNumber)->first();
            $created = $existing === null;

            if ($existing === null) {
                $client = Client::query()->create([
                    'document_type' => $docType,
                    'document_number' => $docNumber,
                    'first_names' => $firstNames,
                    'last_names' => $lastNames,
                    'email' => $this->nullableString($samuelSummary['email'] ?? null),
                    'phone' => $this->nullableDigits($samuelSummary['cell_phone'] ?? $samuelSummary['phone'] ?? null),
                    'address' => $this->nullableString($samuelSummary['address'] ?? null),
                    'status' => ($samuelSummary['status'] ?? 'AFILIADO') === 'RETIRADO'
                        ? RecordStatus::Inactive
                        : RecordStatus::Active,
                ]);
            } else {
                $client = $existing;
                $updates = [];
                $incomingEmail = $this->nullableString($samuelSummary['email'] ?? null);
                if ($incomingEmail !== null && filter_var($incomingEmail, FILTER_VALIDATE_EMAIL)) {
                    $updates['email'] = $incomingEmail;
                }
                $incomingPhone = $this->nullableDigits($samuelSummary['cell_phone'] ?? $samuelSummary['phone'] ?? null);
                if ($incomingPhone !== null) {
                    $updates['phone'] = $incomingPhone;
                }
                $incomingAddress = $this->nullableString($samuelSummary['address'] ?? null);
                if ($incomingAddress !== null) {
                    $updates['address'] = $incomingAddress;
                }
                if ($updates !== []) {
                    $client->update($updates);
                }
            }

            $profileData = [
                'first_name' => SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['first_name'] ?? '')) ?: null,
                'second_name' => SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['second_name'] ?? '')) ?: null,
                'first_last_name' => SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['first_last_name'] ?? '')) ?: null,
                'second_last_name' => SamuelPayloadSanitizer::sanitizeName((string) ($samuelSummary['second_last_name'] ?? '')) ?: null,
                'birth_date' => $this->parseDate($samuelSummary['birth_date'] ?? null),
                'document_expedition_date' => $this->parseDate($samuelSummary['document_expedition_date'] ?? null),
                'sex_code' => $this->nullableString($samuelSummary['sex_code'] ?? null),
                'neighborhood' => $this->nullableString($samuelSummary['neighborhood'] ?? null),
                'landline_phone' => $this->nullableDigits($samuelSummary['landline_phone'] ?? null),
                'department_code' => $this->nullableString($samuelSummary['department_code'] ?? null),
                'city_code' => $this->nullableString($samuelSummary['city_code'] ?? null),
                'pila_cotizante_type' => $this->nullableString($samuelSummary['pila_cotizante_type'] ?? null),
                'pila_subtipo_cotizante' => $this->nullableString($samuelSummary['pila_subtipo_cotizante'] ?? null),
                'ibc_cop' => $this->nullableInt($samuelSummary['ibc_cop'] ?? null),
                'admin_fee_cop' => $this->nullableInt($samuelSummary['admin_fee_cop'] ?? null),
                'billing_period_type' => $this->nullableString($samuelSummary['billing_period_type'] ?? null),
                'samuel_plan_id' => $this->nullableInt($samuelSummary['samuel_plan_id'] ?? null),
                'samuel_planilla_company_id' => $this->nullableInt($samuelSummary['samuel_planilla_company_id'] ?? null),
                'samuel_client_tercero_id' => $this->nullableInt($samuelSummary['samuel_client_tercero_id'] ?? null),
                'samuel_advisor_tercero_id' => $this->nullableInt($samuelSummary['samuel_advisor_tercero_id'] ?? null),
                'arl_risk_class' => $this->nullableInt($samuelSummary['arl_risk_class'] ?? null),
                'job_title' => $this->nullableString($samuelSummary['job_title'] ?? null),
                'eps_enabled' => isset($samuelSummary['eps_enabled']) ? (bool) $samuelSummary['eps_enabled'] : null,
                'afp_enabled' => isset($samuelSummary['afp_enabled']) ? (bool) $samuelSummary['afp_enabled'] : null,
                'ccf_enabled' => isset($samuelSummary['ccf_enabled']) ? (bool) $samuelSummary['ccf_enabled'] : null,
                'emergency_contact_name' => $this->nullableString($samuelSummary['emergency_contact_name'] ?? null),
                'emergency_contact_phone' => $this->nullableDigits($samuelSummary['emergency_contact_phone'] ?? null),
                'emergency_contact_cell' => $this->nullableDigits($samuelSummary['emergency_contact_cell'] ?? null),
                'notes' => $this->nullableString(SamuelPayloadSanitizer::truncateObservation((string) ($samuelSummary['notes'] ?? ''))),
            ];

            // Never wipe out existing non-null local PILA fields when Samuel has blank/null values
            $nonNullProfileData = array_filter($profileData, static fn ($v): bool => $v !== null);
            $nonNullProfileData['updated_by'] = $actor->id;

            $existingProfile = ClientPilaProfile::query()->where('client_id', $client->id)->first();
            if ($existingProfile === null) {
                ClientPilaProfile::query()->create(array_merge([
                    'client_id' => $client->id,
                    'eps_enabled' => true,
                    'afp_enabled' => true,
                    'ccf_enabled' => true,
                ], $nonNullProfileData));
            } else {
                $existingProfile->update($nonNullProfileData);
            }

            $samuelId = trim((string) ($samuelSummary['samuel_afda_id'] ?? ''));
            $samuelStatus = strtoupper(trim((string) ($samuelSummary['status'] ?? 'AFILIADO'))) ?: 'AFILIADO';
            if ($samuelId !== '') {
                SamuelEntityMapping::query()->updateOrCreate(
                    [
                        'local_type' => 'client',
                        'local_id' => $client->id,
                        'samuel_entity' => 'afiliado',
                    ],
                    [
                        'samuel_id' => $samuelId,
                        'samuel_code' => $docNumber,
                        'samuel_label' => $client->fullName(),
                        'metadata' => ['samuel_status' => $samuelStatus],
                        'last_synced_at' => now(),
                        'synced_by' => $actor->id,
                    ],
                );
            }

            if ($samuelStatus === 'AFILIADO') {
                $this->syncImportedRelationships($client, $samuelSummary);
            }

            $this->audit->record(AuditAction::SamuelClientImported, $actor, [
                'client_id' => $client->id,
                'created' => $created,
                'has_samuel_id' => $samuelId !== '',
            ]);

            return $client->fresh(['pilaProfile', 'samuelMappings', 'activeCompanyAssignments', 'activeAffiliations']);
        });
    }

    /**
     * Unified single-step client registration from the Samuel hub (when the person
     * exists in neither Consultora DH nor Samuel yet): creates Client + ClientPilaProfile
     * + Company Assignment + Social Security Affiliations atomically.
     *
     * @param  array<string, mixed>  $input
     */
    public function registerCompleteClient(array $input, User $actor): Client
    {
        $docType = DocumentType::tryFrom(strtoupper(trim((string) ($input['document_type'] ?? 'CC'))))
            ?? DocumentType::CedulaDeCiudadania;
        $docNumber = DocumentNumber::normalise((string) ($input['document_number'] ?? ''), $docType);

        if ($docNumber === '') {
            throw new SamuelException('Debes indicar un número de documento válido.');
        }

        $firstName = SamuelPayloadSanitizer::sanitizeName((string) ($input['first_name'] ?? ''));
        $secondName = SamuelPayloadSanitizer::sanitizeName((string) ($input['second_name'] ?? ''));
        $firstLastName = SamuelPayloadSanitizer::sanitizeName((string) ($input['first_last_name'] ?? ''));
        $secondLastName = SamuelPayloadSanitizer::sanitizeName((string) ($input['second_last_name'] ?? ''));

        $firstNames = trim($firstName.' '.$secondName);
        $lastNames = trim($firstLastName.' '.$secondLastName);

        if ($firstName === '' || $firstLastName === '') {
            throw new SamuelException('Debes indicar al menos el primer nombre y primer apellido.');
        }

        return DB::transaction(function () use (
            $input,
            $docType,
            $docNumber,
            $firstName,
            $secondName,
            $firstLastName,
            $secondLastName,
            $firstNames,
            $lastNames,
            $actor,
        ): Client {
            $existing = Client::query()->where('document_number', $docNumber)->first();
            if ($existing !== null) {
                throw new SamuelException('Ya existe un cliente registrado en Consultora DH con ese documento.');
            }

            $client = Client::query()->create([
                'document_type' => $docType,
                'document_number' => $docNumber,
                'first_names' => $firstNames,
                'last_names' => $lastNames,
                'email' => $this->nullableString($input['email'] ?? null),
                'phone' => $this->nullableDigits($input['phone'] ?? null),
                'address' => $this->nullableString($input['address'] ?? null),
                'status' => RecordStatus::Active,
            ]);

            $epsEnabled = (bool) ($input['eps_enabled'] ?? true);
            $afpEnabled = (bool) ($input['afp_enabled'] ?? true);
            $ccfEnabled = (bool) ($input['ccf_enabled'] ?? true);

            ClientPilaProfile::query()->create([
                'client_id' => $client->id,
                'first_name' => $firstName,
                'second_name' => $secondName !== '' ? $secondName : null,
                'first_last_name' => $firstLastName,
                'second_last_name' => $secondLastName !== '' ? $secondLastName : null,
                'birth_date' => $this->parseDate($input['birth_date'] ?? null),
                'document_expedition_date' => $this->parseDate($input['document_expedition_date'] ?? null),
                'sex_code' => $this->nullableString($input['sex_code'] ?? null),
                'neighborhood' => $this->nullableString($input['neighborhood'] ?? null),
                'landline_phone' => $this->nullableDigits($input['landline_phone'] ?? null),
                'department_code' => $this->nullableString($input['department_code'] ?? null),
                'city_code' => $this->nullableString($input['city_code'] ?? null),
                'emergency_contact_name' => $this->nullableString($input['emergency_contact_name'] ?? null),
                'emergency_contact_phone' => $this->nullableDigits($input['emergency_contact_phone'] ?? null),
                'emergency_contact_cell' => $this->nullableDigits($input['emergency_contact_cell'] ?? null),
                'pila_cotizante_type' => $this->nullableString($input['pila_cotizante_type'] ?? null),
                'pila_subtipo_cotizante' => $this->nullableString($input['pila_subtipo_cotizante'] ?? null),
                'ibc_cop' => $this->nullableInt($input['ibc_cop'] ?? null) ?? SamuelPayloadSanitizer::DEFAULT_MIN_IBC_COP,
                'admin_fee_cop' => $this->nullableInt($input['admin_fee_cop'] ?? null) ?? 0,
                'billing_period_type' => $this->nullableString($input['billing_period_type'] ?? '101'),
                'samuel_plan_id' => $this->nullableInt($input['samuel_plan_id'] ?? null),
                'samuel_planilla_company_id' => $this->nullableInt($input['samuel_planilla_company_id'] ?? null),
                'samuel_client_tercero_id' => $this->nullableInt($input['samuel_client_tercero_id'] ?? null),
                'samuel_advisor_tercero_id' => $this->nullableInt($input['samuel_advisor_tercero_id'] ?? null),
                'arl_risk_class' => $this->nullableInt($input['arl_risk_class'] ?? null) ?? 1,
                'eps_enabled' => $epsEnabled,
                'afp_enabled' => $afpEnabled,
                'ccf_enabled' => $ccfEnabled,
                'job_title' => $this->nullableString($input['job_title'] ?? null),
                'notes' => $this->nullableString(SamuelPayloadSanitizer::truncateObservation((string) ($input['notes'] ?? ''))),
                'updated_by' => $actor->id,
            ]);

            $this->syncImportedRelationships($client, [
                'affiliation_start_date' => $input['start_date'] ?? now()->format('Y-m-d'),
                'samuel_planilla_company_id' => $input['samuel_planilla_company_id'] ?? null,
                'eps_enabled' => $epsEnabled,
                'eps_id' => $input['samuel_eps_id'] ?? null,
                'afp_enabled' => $afpEnabled,
                'afp_id' => $input['samuel_afp_id'] ?? null,
                'ccf_enabled' => $ccfEnabled,
                'ccf_id' => $input['samuel_ccf_id'] ?? null,
                'arl_risk_class' => $input['arl_risk_class'] ?? 1,
            ]);

            $this->audit->record(AuditAction::SamuelPilaProfileUpdated, $actor, [
                'client_id' => $client->id,
                'unified_registration' => true,
            ]);

            return $client->fresh(['pilaProfile', 'activeCompanyAssignments.company', 'activeAffiliations.entity', 'samuelMappings']);
        });
    }

    /**
     * Populate local `ClientCompanyAssignment` and `ClientAffiliation` rows during
     * 1-click import from Samuel so the client's Empresas and Afiliaciones tabs are immediately synced.
     *
     * @param  array<string, mixed>  $samuelSummary
     */
    private function syncImportedRelationships(Client $client, array $samuelSummary): void
    {
        $startDate = $this->parseDate($samuelSummary['affiliation_start_date'] ?? null) ?? now()->format('Y-m-d');
        $assignmentId = null;

        $planillaCoId = trim((string) ($samuelSummary['samuel_planilla_company_id'] ?? ''));
        if ($planillaCoId !== '') {
            $localCompanyId = SamuelEntityMapping::query()
                ->where('local_type', 'company')
                ->where('samuel_entity', 'empresa_planilla')
                ->where('samuel_id', $planillaCoId)
                ->value('local_id');

            if ($localCompanyId !== null) {
                $companyId = (int) $localCompanyId;
                $existingAssign = ClientCompanyAssignment::query()
                    ->where('client_id', $client->id)
                    ->where('company_id', $companyId)
                    ->whereNull('ended_on')
                    ->first();

                if ($existingAssign !== null) {
                    $assignmentId = $existingAssign->id;
                } else {
                    $assignmentId = ClientCompanyAssignment::query()->create([
                        'client_id' => $client->id,
                        'company_id' => $companyId,
                        'started_on' => $startDate,
                        'started_on_precision' => 'day',
                        'notes' => 'Importado desde Samuel Empresarial',
                    ])->id;
                }
            }
        }

        $sentinels = ['', '0', '231', '232', '233', '235'];
        $risk = $this->nullableInt($samuelSummary['arl_risk_class'] ?? null);
        $targets = [
            ['type' => SocialSecurityEntityType::Eps, 'key' => 'eps', 'enabled' => (bool) ($samuelSummary['eps_enabled'] ?? true), 'samuel_id' => trim((string) ($samuelSummary['eps_id'] ?? '')), 'risk' => null],
            ['type' => SocialSecurityEntityType::Afp, 'key' => 'afp', 'enabled' => (bool) ($samuelSummary['afp_enabled'] ?? true), 'samuel_id' => trim((string) ($samuelSummary['afp_id'] ?? '')), 'risk' => null],
            ['type' => SocialSecurityEntityType::Ccf, 'key' => 'ccf', 'enabled' => (bool) ($samuelSummary['ccf_enabled'] ?? true), 'samuel_id' => trim((string) ($samuelSummary['ccf_id'] ?? '')), 'risk' => null],
            ['type' => SocialSecurityEntityType::Arl, 'key' => 'arl', 'enabled' => true, 'samuel_id' => trim((string) ($samuelSummary['arl_id'] ?? '')), 'risk' => ($risk !== null && $risk >= 1 && $risk <= 5) ? $risk : null],
        ];

        foreach ($targets as $t) {
            if (! $t['enabled'] || in_array($t['samuel_id'], $sentinels, true)) {
                continue;
            }

            $localEntityId = SamuelEntityMapping::query()
                ->where('local_type', 'social_security_entity')
                ->where('samuel_entity', $t['key'])
                ->where('samuel_id', $t['samuel_id'])
                ->value('local_id');

            if ($localEntityId === null) {
                continue;
            }

            $alreadyOpen = ClientAffiliation::query()
                ->where('client_id', $client->id)
                ->where('type', $t['type'])
                ->where('social_security_entity_id', (int) $localEntityId)
                ->whereNull('ended_on')
                ->exists();

            if (! $alreadyOpen) {
                ClientAffiliation::query()->create([
                    'client_id' => $client->id,
                    'social_security_entity_id' => (int) $localEntityId,
                    'client_company_assignment_id' => $assignmentId,
                    'type' => $t['type'],
                    'started_on' => $startDate,
                    'started_on_precision' => 'day',
                    'arl_risk_class' => $t['type'] === SocialSecurityEntityType::Arl ? $t['risk'] : null,
                    'notes' => 'Importado desde Samuel Empresarial',
                ]);
            }
        }
    }

    /**
     * Summarize the 5 PDF support columns returned by `Afiliaciones/ConsultarDocumentosAfiliacion`.
     *
     * Verified against `ConsultaTodoAfiliado.html` L647-671 & LIVE Samuel: each column holds
     * `'SI'` / `'NO'` (not a filename), and files live under `DocuAfi/{aliada}/{doc}/{PREFIX}{doc}.pdf`.
     * Because Samuel's database can hold `'SI'` even when the physical PDF is missing (HTTP 404),
     * we verify physical availability via cached HEAD checks so the UI never displays dead preview buttons.
     *
     * @param  list<array<string, mixed>>  $documentRows
     * @return array{
     *     uploaded_count: int,
     *     total_slots: int,
     *     missing_files_count: int,
     *     slots: array{cc: bool, eps: bool, arl: bool, ccf: bool, afp: bool},
     *     declared_slots: array{cc: bool, eps: bool, arl: bool, ccf: bool, afp: bool},
     *     preview_urls: array<string, string|null>,
     *     arl_sent: bool
     * }
     */
    private function summarizeDocumentSlots(
        array $documentRows,
        string $digitsDoc = '',
        ?int $aliadaId = null,
        ?User $actor = null,
    ): array {
        $row = $documentRows[0] ?? [];
        $hasFlag = static function (mixed $v): bool {
            $s = strtoupper(trim((string) ($v ?? '')));
            if ($s === '' || $s === 'NO' || $s === 'N' || $s === 'NULL' || $s === '0' || $s === 'FALSE') {
                return false;
            }

            return in_array($s, ['SI', 'S', '1', 'TRUE'], true) || str_ends_with($s, '.PDF');
        };

        $declared = [
            'cc' => $hasFlag($row['afda_docu_identificacion'] ?? null),
            'eps' => $hasFlag($row['afda_docu_eps'] ?? null),
            'arl' => $hasFlag($row['afda_docu_arl'] ?? null),
            'ccf' => $hasFlag($row['afda_docu_ccf'] ?? null),
            'afp' => $hasFlag($row['afda_docu_afp'] ?? null),
        ];

        $effectiveAliada = (int) ($row['afda_id_empresa_aliada'] ?? $aliadaId ?? 0);
        $prefixMap = ['cc' => 'CC', 'eps' => 'EPS', 'arl' => 'ARL', 'ccf' => 'CCF', 'afp' => 'AFP'];

        $slots = [];
        $previewUrls = [];
        $missingFilesCount = 0;

        foreach ($declared as $key => $isDeclared) {
            $physicallyPresent = false;

            if ($isDeclared && $digitsDoc !== '' && $effectiveAliada > 0) {
                $prefix = $prefixMap[$key];
                $path = sprintf('PrySamuelOperativo/Public/DocuAfi/%d/%s/%s%s.pdf', $effectiveAliada, $digitsDoc, $prefix, $digitsDoc);
                $physicallyPresent = $this->client->binaryExists($path, $actor);

                if (! $physicallyPresent && $key === 'cc') {
                    $fallback = sprintf('PrySamuelOperativo/Public/DocuAfi/%d/%s/Docu_%s.pdf', $effectiveAliada, $digitsDoc, $digitsDoc);
                    $physicallyPresent = $this->client->binaryExists($fallback, $actor);
                }

                if (! $physicallyPresent) {
                    $missingFilesCount++;
                }
            }

            $slots[$key] = $physicallyPresent;
            $previewUrls[$key] = ($physicallyPresent && $digitsDoc !== '')
                ? '/api/samuel/documents/'.rawurlencode($digitsDoc).'/'.$key.'/preview'
                : null;
        }

        return [
            'uploaded_count' => count(array_filter($slots)),
            'total_slots' => 5,
            'missing_files_count' => $missingFilesCount,
            'slots' => $slots,
            'declared_slots' => $declared,
            'preview_urls' => $previewUrls,
            'arl_sent' => in_array(strtoupper(trim((string) ($row['afad_enviado_arl'] ?? ''))), ['SI', 'S', '1', 'TRUE'], true),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeSamuelAffiliate(array $row, string $status): array
    {
        return [
            'samuel_afda_id' => isset($row['afda_id']) ? (string) $row['afda_id'] : null,
            'status' => $status,
            'document_type_id' => $row['afda_id_tipo_identificacion'] ?? null,
            'document_number' => (string) ($row['afda_numeroidentificacion'] ?? ''),
            'first_name' => (string) ($row['afda_primernombre'] ?? ''),
            'second_name' => (string) ($row['afda_segundonombre'] ?? ''),
            'first_last_name' => (string) ($row['afda_primerapellido'] ?? ''),
            'second_last_name' => (string) ($row['afda_segundoapellido'] ?? ''),
            'full_name' => trim(implode(' ', array_filter([
                $row['afda_primernombre'] ?? '',
                $row['afda_segundonombre'] ?? '',
                $row['afda_primerapellido'] ?? '',
                $row['afda_segundoapellido'] ?? '',
            ]))),
            'email' => $row['afda_email'] ?? null,
            'cell_phone' => $row['afda_celular'] ?? null,
            'landline_phone' => $row['afda_telefono'] ?? null,
            'address' => $row['afda_direccion'] ?? null,
            'neighborhood' => $row['afda_barrio'] ?? null,
            'department_code' => $row['afda_id_departamento'] ?? null,
            'city_code' => $row['afda_id_ciudad'] ?? null,
            'sex_code' => $row['afda_id_sexo'] ?? null,
            'birth_date' => $row['afda_fechanacimiento'] ?? null,
            'document_expedition_date' => $row['afda_fechaexpedicion'] ?? null,
            'affiliation_start_date' => $row['afad_fechainicioafiliacion'] ?? null,
            'samuel_plan_id' => $this->nullableInt($row['afad_id_plan'] ?? null),
            'samuel_planilla_company_id' => $this->nullableInt($row['afad_id_empresa_planilla'] ?? null),
            'samuel_client_tercero_id' => $this->nullableInt($row['afad_id_empresa_cliente'] ?? null),
            'samuel_advisor_tercero_id' => $this->nullableInt($row['afad_id_asesor'] ?? null),
            'eps_id' => $row['afad_id_eps'] ?? null,
            'afp_id' => $row['afad_id_pension'] ?? null,
            'ccf_id' => $row['afad_id_ccf'] ?? null,
            'arl_id' => $row['afad_arl'] ?? null,
            'eps_enabled' => strtoupper(trim((string) ($row['afad_eps'] ?? 'SI'))) !== 'NO',
            'afp_enabled' => strtoupper(trim((string) ($row['afad_afp'] ?? 'SI'))) !== 'NO',
            'ccf_enabled' => strtoupper(trim((string) ($row['afad_ccf'] ?? 'SI'))) !== 'NO',
            'arl_risk_class' => $this->nullableInt($row['afad_riesgo_arl'] ?? null),
            'pila_cotizante_type' => $row['afad_id_tipo_cotizante'] ?? null,
            'pila_subtipo_cotizante' => $row['afad_id_subtipo_cotizante'] ?? null,
            'ibc_cop' => $this->nullableInt($row['afad_id_ibc'] ?? null),
            'admin_fee_cop' => $this->nullableInt($row['afad_valor_administracion'] ?? null),
            'billing_period_type' => $row['afda_tipoperiodo'] ?? null,
            'emergency_contact_name' => $row['afda_contacto_nombre'] ?? null,
            'emergency_contact_phone' => $row['afda_contacto_telefono'] ?? null,
            'emergency_contact_cell' => $row['afda_contacto_celular'] ?? null,
            'job_title' => $row['afda_cargo'] ?? null,
            'notes' => $row['afda_observacion'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeLocalClient(Client $client): array
    {
        $mapping = $client->samuelMappings->firstWhere('samuel_entity', 'afiliado');

        return [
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
            'status' => $client->status->value,
            'samuel_mapping' => $mapping !== null ? [
                'id' => $mapping->id,
                'samuel_id' => $mapping->samuel_id,
                'last_synced_at' => $mapping->last_synced_at?->toIso8601String(),
            ] : null,
            'pila_profile' => $client->pilaProfile?->toArray(),
            'active_companies' => $client->activeCompanyAssignments->map(static fn ($a): array => [
                'assignment_id' => $a->id,
                'company_id' => $a->company_id,
                'company_name' => $a->company?->displayName(),
                'started_on' => $a->started_on?->format('Y-m-d'),
                'job_title' => $a->job_title,
            ])->values()->all(),
            'active_affiliations' => $client->activeAffiliations->map(static fn ($a): array => [
                'id' => $a->id,
                'type' => $a->type->value,
                'entity_id' => $a->social_security_entity_id,
                'entity_name' => $a->entity?->name,
                'arl_risk_class' => $a->arl_risk_class,
                'started_on' => $a->started_on?->format('Y-m-d'),
            ])->values()->all(),
        ];
    }

    /**
     * Compare key attributes between Consultora DH and Samuel Empresarial.
     *
     * @param  array<string, mixed>  $samuel
     * @return list<array{field: string, label: string, local: string|null, samuel: string|null}>
     */
    private function computeDiff(Client $client, array $samuel): array
    {
        $pairs = [
            ['field' => 'full_name', 'label' => 'Nombre completo', 'local' => mb_strtoupper($client->fullName()), 'samuel' => mb_strtoupper((string) ($samuel['full_name'] ?? ''))],
            ['field' => 'phone', 'label' => 'Celular', 'local' => SamuelPayloadSanitizer::sanitizeDigits($client->phone), 'samuel' => SamuelPayloadSanitizer::sanitizeDigits((string) ($samuel['cell_phone'] ?? ''))],
            ['field' => 'email', 'label' => 'Correo electrónico', 'local' => mb_strtolower(trim((string) $client->email)), 'samuel' => mb_strtolower(trim((string) ($samuel['email'] ?? '')))],
            ['field' => 'address', 'label' => 'Dirección', 'local' => mb_strtoupper(SamuelPayloadSanitizer::sanitizeAddress($client->address)), 'samuel' => mb_strtoupper(SamuelPayloadSanitizer::sanitizeAddress((string) ($samuel['address'] ?? '')))],
            ['field' => 'ibc_cop', 'label' => 'IBC', 'local' => $client->pilaProfile?->ibc_cop !== null ? (string) $client->pilaProfile->ibc_cop : '', 'samuel' => isset($samuel['ibc_cop']) ? (string) $samuel['ibc_cop'] : ''],
            ['field' => 'pila_subtipo_cotizante', 'label' => 'Subtipo PILA', 'local' => (string) ($client->pilaProfile?->pila_subtipo_cotizante ?? ''), 'samuel' => (string) ($samuel['pila_subtipo_cotizante'] ?? '')],
        ];

        $diffs = [];
        foreach ($pairs as $pair) {
            if ($pair['local'] !== $pair['samuel']) {
                $diffs[] = [
                    'field' => $pair['field'],
                    'label' => $pair['label'],
                    'local' => $pair['local'] !== '' ? $pair['local'] : null,
                    'samuel' => $pair['samuel'] !== '' ? $pair['samuel'] : null,
                ];
            }
        }

        return $diffs;
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $response
     * @return array<string, mixed>|null
     */
    private function firstRow(array $response): ?array
    {
        if (($response['response'] ?? false) !== true) {
            return null;
        }

        $result = $response['result'] ?? null;
        if (! is_array($result) || $result === []) {
            return null;
        }

        if (array_is_list($result)) {
            return is_array($result[0] ?? null) ? $result[0] : null;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $response
     * @return list<array<string, mixed>>
     */
    private function extractRows(array $response): array
    {
        $result = $response['result'] ?? null;
        if (! is_array($result)) {
            return [];
        }

        return array_values(array_filter($result, 'is_array'));
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function nullableDigits(mixed $value): ?string
    {
        $digits = SamuelPayloadSanitizer::sanitizeDigits($value !== null ? (string) $value : null);

        return $digits === '' ? null : $digits;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    private function parseDate(mixed $value): ?string
    {
        $str = $this->nullableString($value);
        if ($str === null || str_starts_with($str, '0000-00-00')) {
            return null;
        }

        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
