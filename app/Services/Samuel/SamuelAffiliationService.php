<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Affiliations\SocialSecurityEntityType;
use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Shared\RecordStatus;
use App\Models\Client;
use App\Models\ClientAffiliation;
use App\Models\ClientCompanyAssignment;
use App\Models\ClientDocument;
use App\Models\SamuelCatalogItem;
use App\Models\SamuelEntityMapping;
use App\Models\SamuelSyncLog;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Fase 2 operational service: Pre-Afiliación, Afiliación Completa (multipart),
 * 5 PDF document slots, ARL auto-enrollment/certificates (AXA/SURA), and deactivation.
 */
final class SamuelAffiliationService
{
    /** Samuel's domain_13 percentage labels indexed by ARL risk class 0..5. */
    private const ARL_RISK_PERCENTAGES = [
        '0' => '0.000',
        '1' => '0.522',
        '2' => '1.044',
        '3' => '2.436',
        '4' => '4.350',
        '5' => '6.960',
    ];

    /** Samuel sentinel IDs when a subsystem is disabled (`NO`) in `IngresoAfiliado.html`. */
    private const SENTINEL_NO_EPS = '233';

    private const SENTINEL_NO_AFP = '232';

    private const SENTINEL_NO_CCF = '231';

    private const SENTINEL_NO_ARL = '235';

    /** Maximum PDF size enforced by `IngresoAfiliado.html` (`size > 0.3` MB). */
    private const MAX_AFFILIATION_PDF_BYTES = 307_200;

    public function __construct(
        private readonly SamuelClient $client,
        private readonly SamuelLookupService $lookup,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Live read-only quote via `GET Afiliaciones/CalcularAfiliacion`.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function calculateAffiliation(Client $localClient, array $overrides, User $actor): array
    {
        $localClient->loadMissing('pilaProfile');
        $profile = $localClient->pilaProfile;
        $plan = trim((string) ($overrides['plan'] ?? $profile?->samuel_plan_id ?? ''));
        if ($plan === '') {
            throw new SamuelException(
                'Asigna y guarda primero el Plan comercial en la pestaña Datos PILA antes de cotizar.',
                isConfigurationError: true,
            );
        }

        $ibc = (int) ($overrides['ibc'] ?? $profile?->ibc_cop ?? SamuelPayloadSanitizer::DEFAULT_MIN_IBC_COP);
        if ($ibc <= 0) {
            throw new SamuelException(
                'El valor del IBC debe ser mayor a cero para cotizar en Samuel.',
                isConfigurationError: true,
            );
        }

        $session = $this->client->authenticate(false, $actor);
        $rawArl = trim((string) ($overrides['porcearl'] ?? $profile?->arl_risk_class ?? '1'));
        $porceArl = self::ARL_RISK_PERCENTAGES[$rawArl] ?? $rawArl;

        $query = [
            'ibc' => (string) $ibc,
            'plan' => $plan,
            'aliada' => $session->aliadaId,
            'porcearl' => $porceArl,
            'tercerocliente' => (string) ($overrides['tercerocliente'] ?? $profile?->samuel_client_tercero_id ?? ''),
            'terceroasesor' => (string) ($overrides['terceroasesor'] ?? $profile?->samuel_advisor_tercero_id ?? ''),
        ];

        $raw = $this->client->getOperativo(
            'Afiliaciones/CalcularAfiliacion',
            $query,
            actor: $actor,
            operation: 'affiliation.calculate',
        );

        $epsOn = (bool) ($profile?->eps_enabled ?? true);
        $afpOn = (bool) ($profile?->afp_enabled ?? true);
        $ccfOn = (bool) ($profile?->ccf_enabled ?? true);

        $applicableTotal = (int) ($raw['v_arl'] ?? 0)
            + (int) ($raw['v_cuenta'] ?? 0)
            + ($epsOn ? (int) ($raw['v_eps'] ?? 0) : 0)
            + ($afpOn ? (int) ($raw['v_pension'] ?? 0) : 0)
            + ($ccfOn ? (int) ($raw['v_ccf'] ?? 0) : 0);

        return array_merge($raw, [
            'subsystems' => ['eps' => $epsOn, 'afp' => $afpOn, 'ccf' => $ccfOn],
            'applicable_total' => $applicableTotal,
        ]);
    }

    /**
     * Submit Pre-Afiliación to `POST Afiliaciones/GestionPreAfiliados`.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submitPreAffiliation(
        Client $localClient,
        array $input,
        User $actor,
        string $idempotencyKey,
    ): array {
        $this->assertNotAlreadyExecuted($idempotencyKey);

        $localClient->loadMissing(['pilaProfile', 'activeAffiliations.entity']);
        $readiness = SamuelPayloadSanitizer::validateAffiliationReadiness(
            $localClient,
            $localClient->pilaProfile,
            $localClient->activeAffiliations,
            'pre_affiliation',
        );

        if (! $readiness['ready']) {
            $missingLabels = implode(', ', array_column($readiness['missing'], 'label'));
            throw new SamuelException('Faltan campos obligatorios para Pre-Afiliación en Samuel: '.$missingLabels.'.');
        }

        $startDate = (string) ($input['start_date'] ?? now()->format('Y-m-d'));
        $this->assertValidSamuelStartDate($startDate);

        $session = $this->client->authenticate(false, $actor);
        $profile = $localClient->pilaProfile;
        $preview = $readiness['sanitized_preview'];
        $planillaCoCatalog = $this->findPlanillaCompanyCatalog($profile?->samuel_planilla_company_id);
        $arlInsurerId = (string) ($planillaCoCatalog?->payload['emus_id_arl'] ?? $profile?->arl_insurer_code ?? '');
        $hasArl = $arlInsurerId !== self::SENTINEL_NO_ARL;

        $paymentMethodId = (string) ($input['payment_method_id'] ?? '66');
        $paymentRef = trim((string) ($input['payment_reference'] ?? ''));
        if ($paymentMethodId === '66' && $paymentRef === '') {
            $paymentRef = 'NA';
        }

        $payload = [
            'op' => (string) ($input['op'] ?? 'G'),
            'afda_estado_afiliacion' => '54',
            'afad_id_plan' => (string) ($profile?->samuel_plan_id ?? ''),
            'afad_id_empresa_planilla' => (string) ($profile?->samuel_planilla_company_id ?? ''),
            'afad_id_empresa_cliente' => (string) ($profile?->samuel_client_tercero_id ?? ''),
            'afad_id_asesor' => (string) ($profile?->samuel_advisor_tercero_id ?? ''),
            'afda_id_tipo_identificacion' => (string) $preview['afda_id_tipo_identificacion'],
            'afda_numeroidentificacion' => (string) $preview['afda_numeroidentificacion'],
            'afda_primerapellido' => (string) $preview['afda_primerapellido'],
            'afda_segundoapellido' => (string) $preview['afda_segundoapellido'],
            'afda_primernombre' => (string) $preview['afda_primernombre'],
            'afda_segundonombre' => (string) $preview['afda_segundonombre'],
            'afda_direccion' => (string) $preview['afda_direccion'],
            'afda_telefono' => SamuelPayloadSanitizer::sanitizeDigits($profile?->landline_phone),
            'afda_celular' => (string) $preview['afda_celular'],
            'afda_email' => trim((string) ($localClient->email ?? '')),
            'afda_id_sexo' => (string) ($profile?->sex_code ?? ''),
            'afad_fechainicioafiliacion' => $startDate,
            'riesgo_arl' => $arlInsurerId,
            'afad_riesgo_arl' => $hasArl ? (string) ($profile?->arl_risk_class ?? 1) : '0',
            'afad_eps' => ($profile?->eps_enabled ?? true) ? 'SI' : 'NO',
            'afad_afp' => ($profile?->afp_enabled ?? true) ? 'SI' : 'NO',
            'afad_ccf' => ($profile?->ccf_enabled ?? true) ? 'SI' : 'NO',
            'afad_arl' => $hasArl ? 'SI' : 'NO',
            'afad_id_ibc' => (string) ($profile?->ibc_cop ?? SamuelPayloadSanitizer::DEFAULT_MIN_IBC_COP),
            'afad_valor_afiliacion' => (string) ($input['affiliation_fee_cop'] ?? 0),
            'afad_id_forma_pago' => $paymentMethodId,
            'afad_descripcion_forma_pago' => $paymentRef,
            'afda_dias_transitorio' => (string) ($input['transitory_days'] ?? '0'),
            'afda_contacto_nombre' => trim((string) ($profile?->emergency_contact_name ?? '')),
            'afda_contacto_telefono' => SamuelPayloadSanitizer::sanitizeDigits($profile?->emergency_contact_phone),
            'afda_contacto_celular' => SamuelPayloadSanitizer::sanitizeDigits($profile?->emergency_contact_cell),
            'afda_observacion' => (string) $preview['afda_observacion'],
            'afad_id_empresa_aliada' => $session->aliadaId,
            'id_login' => $session->loginId,
        ];

        $response = $this->client->postOperativo(
            'Afiliaciones/GestionPreAfiliados',
            $payload,
            actor: $actor,
            operation: 'affiliation.pre_submit',
            idempotencyKey: $idempotencyKey,
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel rechazó la Pre-Afiliación.'));
        }

        $samuelResult = (string) ($response['result'] ?? '');
        $samuelId = $samuelResult !== '' ? $samuelResult : (string) $preview['afda_numeroidentificacion'];
        $this->linkClient($localClient, $samuelId, 'PREAFILIADO', $actor);

        $this->audit->record(AuditAction::SamuelAffiliationSubmitted, $actor, [
            'client_id' => $localClient->id,
            'mode' => 'pre_affiliation',
            'samuel_result' => $samuelId,
        ]);

        return [
            'ok' => true,
            'mode' => 'pre_affiliation',
            'samuel_result' => $response['result'] ?? null,
            'print_url' => $samuelResult !== ''
                ? $this->client->baseUrl().'PrySamuelOperativo/Public/Pages/ModuloReportes/Reportes.php?rp=ImpReci&id='.rawurlencode($samuelResult).'&alida='.$session->aliadaId
                : null,
        ];
    }

    /**
     * Submit full Afiliación to `POST Afiliaciones/GestionAfiliados` (multipart `FormData`).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submitAffiliation(
        Client $localClient,
        array $input,
        User $actor,
        string $idempotencyKey,
    ): array {
        $this->assertNotAlreadyExecuted($idempotencyKey);

        $localClient->loadMissing(['pilaProfile', 'activeAffiliations.entity', 'samuelMappings']);
        $readiness = SamuelPayloadSanitizer::validateAffiliationReadiness(
            $localClient,
            $localClient->pilaProfile,
            $localClient->activeAffiliations,
            'affiliation',
        );

        if (! $readiness['ready']) {
            $missingLabels = implode(', ', array_column($readiness['missing'], 'label'));
            throw new SamuelException('Faltan campos obligatorios para Afiliación Completa en Samuel: '.$missingLabels.'.');
        }

        $startDate = (string) ($input['start_date'] ?? now()->format('Y-m-d'));
        $this->assertValidSamuelStartDate($startDate);

        $session = $this->client->authenticate(false, $actor);
        $profile = $localClient->pilaProfile;
        $preview = $readiness['sanitized_preview'];
        $existingMapping = $localClient->samuelMappings->firstWhere('samuel_entity', 'afiliado');
        $planillaCoCatalog = $this->findPlanillaCompanyCatalog($profile?->samuel_planilla_company_id);

        $epsEnabled = $profile?->eps_enabled ?? true;
        $afpEnabled = $profile?->afp_enabled ?? true;
        $ccfEnabled = $profile?->ccf_enabled ?? true;

        $resolvedEntities = $this->resolveSocialSecurityIds($localClient, $input, $planillaCoCatalog);

        // Enforce Samuel's exact sentinel IDs when a subsystem is disabled (`NO`)
        $epsId = $epsEnabled ? $resolvedEntities['eps'] : self::SENTINEL_NO_EPS;
        $afpId = $afpEnabled ? $resolvedEntities['afp'] : self::SENTINEL_NO_AFP;
        $ccfId = $ccfEnabled ? $resolvedEntities['ccf'] : self::SENTINEL_NO_CCF;

        $missingEntities = [];
        if ($epsEnabled && $epsId === '') {
            $missingEntities[] = 'EPS (sin equivalencia en Samuel)';
        }
        if ($afpEnabled && $afpId === '') {
            $missingEntities[] = 'AFP / Pensión (sin equivalencia en Samuel)';
        }
        if ($ccfEnabled && $ccfId === '') {
            $missingEntities[] = 'Caja de Compensación CCF (sin equivalencia en Samuel)';
        }
        if ($missingEntities !== []) {
            throw new SamuelException(
                'Falta mapear en Samuel las siguientes entidades activas del cliente: '.implode(', ', $missingEntities).'. Revisa "Equivalencias" o desactiva el subsistema en el Perfil PILA.',
            );
        }

        // Resolve ARL insurer from planilla company catalog (if 235 "Sin ARL", Samuel sends afad_arl=NO and riesgo=0)
        $arlInsurerId = (string) ($planillaCoCatalog?->payload['emus_id_arl'] ?? $profile?->arl_insurer_code ?? '');
        $hasArl = $arlInsurerId !== self::SENTINEL_NO_ARL;

        $paymentMethodId = (string) ($input['payment_method_id'] ?? '66');
        $paymentRef = trim((string) ($input['payment_reference'] ?? ''));
        if ($paymentMethodId === '66' && $paymentRef === '') {
            $paymentRef = 'NA';
        }

        $isActiveInSamuel = $existingMapping !== null
            && strtoupper((string) ($existingMapping->metadata['samuel_status'] ?? '')) === 'AFILIADO';
        $op = (string) ($input['op'] ?? ($isActiveInSamuel ? 'M' : 'G'));

        if ($op === 'G') {
            // `IngresoAfiliado.html` L1571/L1984 explicitly clears `#afda_id` on new / re-entry (`op=G`)
            $afdaId = '';
        } else {
            $afdaId = trim((string) ($input['afda_id'] ?? $existingMapping?->samuel_id ?? ''));
            if ($afdaId === '') {
                throw new SamuelException('No se puede actualizar (op=M) un afiliado sin su identificador `afda_id` en Samuel. Usa op=G para crear o re-ingresar.');
            }
        }

        $fields = [
            'op' => $op,
            'afda_id' => $afdaId,
            'afda_estado_afiliacion' => '55',
            'afda_consecutivo_afiliacion' => '',
            'afad_id_plan' => (string) ($profile?->samuel_plan_id ?? ''),
            'afad_id_empresa_planilla' => (string) ($profile?->samuel_planilla_company_id ?? ''),
            'afad_id_empresa_cliente' => (string) ($profile?->samuel_client_tercero_id ?? ''),
            'afad_id_asesor' => (string) ($profile?->samuel_advisor_tercero_id ?? ''),
            'afda_id_tipo_identificacion' => (string) $preview['afda_id_tipo_identificacion'],
            'afda_numeroidentificacion' => (string) $preview['afda_numeroidentificacion'],
            'afda_primerapellido' => (string) $preview['afda_primerapellido'],
            'afda_segundoapellido' => (string) $preview['afda_segundoapellido'],
            'afda_primernombre' => (string) $preview['afda_primernombre'],
            'afda_segundonombre' => (string) $preview['afda_segundonombre'],
            'afda_id_departamento' => (string) ($profile?->department_code ?? ''),
            'afda_id_ciudad' => (string) ($profile?->city_code ?? ''),
            'afda_direccion' => (string) $preview['afda_direccion'],
            'afda_barrio' => trim((string) ($profile?->neighborhood ?? '')),
            'afda_id_sexo' => (string) ($profile?->sex_code ?? ''),
            'afda_telefono' => SamuelPayloadSanitizer::sanitizeDigits($profile?->landline_phone),
            'afda_celular' => (string) $preview['afda_celular'],
            'afda_email' => trim((string) ($localClient->email ?? '')),
            'afad_fechainicioafiliacion' => $startDate,
            'afda_fechaexpedicion' => $profile?->document_expedition_date?->format('Y-m-d') ?? '',
            'afda_fechanacimiento' => $profile?->birth_date?->format('Y-m-d') ?? '',
            'afad_eps' => $epsEnabled ? 'SI' : 'NO',
            'afad_id_eps' => $epsId,
            'riesgo_arl' => $arlInsurerId,
            'afad_riesgo_arl' => $hasArl ? (string) ($profile?->arl_risk_class ?? 1) : '0',
            'afad_arl' => $hasArl ? 'SI' : 'NO',
            'afad_ccf' => $ccfEnabled ? 'SI' : 'NO',
            'afad_id_ccf' => $ccfId,
            'afad_afp' => $afpEnabled ? 'SI' : 'NO',
            'afad_id_pension' => $afpId,
            'afda_numero_dias_caja' => (string) ($input['ccf_days'] ?? '0'),
            'afad_id_tipo_cotizante' => (string) ($profile?->pila_cotizante_type ?? '03'),
            'afad_id_subtipo_cotizante' => (string) ($profile?->pila_subtipo_cotizante ?? '00'),
            'afda_cargo' => trim((string) ($profile?->job_title ?? '')),
            'afda_idcargo' => trim((string) ($profile?->job_cargo_id ?? '')),
            'afad_id_ibc' => (string) ($profile?->ibc_cop ?? SamuelPayloadSanitizer::DEFAULT_MIN_IBC_COP),
            'afad_valor_administracion' => (string) ($profile?->admin_fee_cop ?? 0),
            'afad_tipoingreso' => (string) ($input['entry_type'] ?? ''),
            'afad_valor_afiliacion' => (string) ($input['affiliation_fee_cop'] ?? '0'),
            'afad_id_forma_pago' => $paymentMethodId,
            'afad_descripcion_forma_pago' => $paymentRef,
            'afda_dias_transitorio' => (string) ($input['transitory_days'] ?? '0'),
            'afda_tipoperiodo' => (string) ($profile?->billing_period_type ?? '100'),
            'afda_contacto_nombre' => trim((string) ($profile?->emergency_contact_name ?? '')),
            'afda_contacto_telefono' => SamuelPayloadSanitizer::sanitizeDigits($profile?->emergency_contact_phone),
            'afda_contacto_celular' => SamuelPayloadSanitizer::sanitizeDigits($profile?->emergency_contact_cell),
            'afda_observacion' => (string) $preview['afda_observacion'],
            'afad_id_empresa_aliada' => $session->aliadaId,
            'id_login' => $session->loginId,
        ];

        if (is_array($profile?->beneficiaries) && $profile->beneficiaries !== []) {
            $bTipo = [];
            $bDoc = [];
            $bName = [];
            $bRel = [];
            foreach ($profile->beneficiaries as $b) {
                if (! is_array($b) || empty($b['document_number']) || empty($b['name'])) {
                    continue;
                }
                $bTipo[] = (string) ($b['document_type_id'] ?? '3');
                $bDoc[] = SamuelPayloadSanitizer::sanitizeDigits((string) $b['document_number']);
                $bName[] = SamuelPayloadSanitizer::sanitizeName((string) $b['name']);
                $bRel[] = (string) ($b['relationship_id'] ?? '72');
            }
            if ($bDoc !== []) {
                $fields['tipoid_beneficiario[]'] = $bTipo;
                $fields['id_beneficiario[]'] = $bDoc;
                $fields['nombre_beneficiario[]'] = $bName;
                $fields['parentezco_beneficiario[]'] = $bRel;
            }
        }

        if (is_array($profile?->additional_services) && $profile->additional_services !== []) {
            $svcIds = [];
            $svcVals = [];
            foreach ($profile->additional_services as $svc) {
                if (! is_array($svc) || empty($svc['service_id'])) {
                    continue;
                }
                $svcIds[] = (string) $svc['service_id'];
                $svcVals[] = (string) ($svc['monthly_value_cop'] ?? 0);
            }
            if ($svcIds !== []) {
                $fields['idservicio[]'] = $svcIds;
                $fields['valormesser[]'] = $svcVals;
            }
        }

        $files = [];
        if (! empty($input['id_document_id'])) {
            $doc = $this->findOwnedDocument($localClient, (int) $input['id_document_id']);
            $filePayload = $this->readDocumentContents($doc);
            if (strlen($filePayload['contents']) > self::MAX_AFFILIATION_PDF_BYTES) {
                throw new SamuelException('Samuel exige que el PDF adjunto en la afiliación no supere 300 KB. Súbelo por "Subir 5 PDFs" o comprímelo antes de enviar.');
            }
            $files['file_pdf'] = $filePayload;
        }

        $response = $this->client->postMultipartOperativo(
            'Afiliaciones/GestionAfiliados',
            $fields,
            $files,
            actor: $actor,
            operation: 'affiliation.submit',
            idempotencyKey: $idempotencyKey,
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel rechazó el registro de afiliación.'));
        }

        $samuelId = (string) ($response['result'] ?? $existingMapping?->samuel_id ?? $preview['afda_numeroidentificacion']);
        $this->linkClient($localClient, $samuelId, 'AFILIADO', $actor);

        // Real-time bidirectional sync into Consultora DH (Client active status, Company assignment, SS affiliations)
        $this->syncLocalPortfolioAfterAffiliation(
            localClient: $localClient,
            planillaCompanySamuelId: (string) ($profile?->samuel_planilla_company_id ?? ''),
            startDate: $startDate,
            epsSamuelId: $epsEnabled ? $epsId : '',
            afpSamuelId: $afpEnabled ? $afpId : '',
            ccfSamuelId: $ccfEnabled ? $ccfId : '',
            arlSamuelId: $hasArl ? $arlInsurerId : '',
            arlRiskClass: $hasArl ? (int) ($profile?->arl_risk_class ?? 1) : null,
        );

        $this->audit->record(AuditAction::SamuelAffiliationSubmitted, $actor, [
            'client_id' => $localClient->id,
            'mode' => 'affiliation',
            'op' => $fields['op'],
            'samuel_result' => $samuelId,
        ]);

        return [
            'ok' => true,
            'mode' => 'affiliation',
            'samuel_result' => $response['result'] ?? null,
            'print_url' => $samuelId !== ''
                ? $this->client->baseUrl().'PrySamuelOperativo/Public/Pages/ModuloReportes/FormatoAfiliacion.html?rp=ImpAfiliacion&id='.rawurlencode($samuelId).'&aliada='.$session->aliadaId
                : null,
        ];
    }

    /**
     * Upload up to 5 support PDFs (`file_cc`, `file_eps`, `file_arl`, `file_ccf`, `file_afp`)
     * directly from Consultora DH's `client_documents` to `POST Afiliaciones/subirDocumentos`.
     *
     * Matches `FrmDocumentosAfiliacion.html` L275-379: Samuel expects ONE file per
     * POST with binary field name `archivo` plus the slot text field (e.g. `file_cc`).
     *
     * @param  array<string, int|null>  $slotDocumentIds
     * @return array<string, mixed>
     */
    public function uploadDocuments(Client $localClient, array $slotDocumentIds, User $actor): array
    {
        $allowedSlots = ['file_cc', 'file_eps', 'file_arl', 'file_ccf', 'file_afp'];
        $filesToUpload = [];

        foreach ($allowedSlots as $slot) {
            $docId = $slotDocumentIds[$slot] ?? null;
            if ($docId === null || (int) $docId <= 0) {
                continue;
            }
            $doc = $this->findOwnedDocument($localClient, (int) $docId);
            $filesToUpload[$slot] = $this->readDocumentContents($doc);
        }

        if ($filesToUpload === []) {
            throw new SamuelException('Debes seleccionar al menos un documento del cliente para subir a Samuel.');
        }

        $session = $this->client->authenticate(false, $actor);
        $samuelId = $this->resolveClientSamuelId($localClient, $actor);
        $docDigits = SamuelPayloadSanitizer::sanitizeDigits($localClient->document_number);

        $uploadedSlots = [];
        $results = [];

        foreach ($filesToUpload as $slot => $fileData) {
            $response = $this->client->postMultipartOperativo(
                'Afiliaciones/subirDocumentos',
                [
                    'afda_id' => $samuelId,
                    'identificacion' => $docDigits,
                    'lose_aliada_id' => $session->aliadaId,
                    $slot => $fileData['filename'],
                ],
                [
                    'archivo' => $fileData,
                ],
                actor: $actor,
                operation: 'affiliation.upload_documents.'.$slot,
            );

            if (($response['response'] ?? false) !== true) {
                throw new SamuelException((string) ($response['message'] ?? 'Samuel no aceptó la carga del documento '.$slot.'.'));
            }

            $uploadedSlots[] = $slot;
            $results[$slot] = $response['result'] ?? true;
        }

        $this->audit->record(AuditAction::SamuelDocumentsUploaded, $actor, [
            'client_id' => $localClient->id,
            'slots' => $uploadedSlots,
        ]);

        return [
            'ok' => true,
            'uploaded_slots' => $uploadedSlots,
            'result' => $results,
        ];
    }

    /**
     * Trigger automatic ARL enrollment (`AfiliacionesAxaArl` for 166/174, `AfiliacionesSuraArl` for 173).
     *
     * @return array<string, mixed>
     */
    public function enrollArl(Client $localClient, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);
        $docDigits = SamuelPayloadSanitizer::sanitizeDigits($localClient->document_number);

        $arlInfo = $this->client->getOperativo(
            'Afiliaciones/ConsultarUsuariosAfiliacionArl',
            ['identificacion' => $docDigits, 'id_aliada' => $session->aliadaId],
            actor: $actor,
            operation: 'arl.check_user',
        );

        $row = is_array($arlInfo['result'] ?? null)
            ? (array_is_list($arlInfo['result']) ? ($arlInfo['result'][0] ?? null) : $arlInfo['result'])
            : null;

        if (! is_array($row)) {
            throw new SamuelException('El afiliado no se encuentra habilitado en ConsultarUsuariosAfiliacionArl de Samuel.');
        }

        $arlId = (string) ($row['emus_id_arl'] ?? '');
        $method = match ($arlId) {
            '166', '174' => 'AfiliacionesAxaArl',
            '173' => 'AfiliacionesSuraArl',
            default => throw new SamuelException('La ARL asignada a la empresa planilla (#'.$arlId.') no soporta afiliación automática en Samuel (solo AXA/Equidad 166/174 y SURA 173).'),
        };

        $response = $this->client->getOperativo(
            'ApisExternasV1/'.$method,
            [
                'numeroidentificacion' => $docDigits,
                'idempresaaliada' => $session->aliadaId,
            ],
            actor: $actor,
            operation: 'arl.enroll.'.$method,
            timeoutSeconds: 35,
        );

        if (($response['error'] ?? null) === 'afiliado') {
            throw new SamuelException((string) ($response['message'] ?? 'La ARL reportó una novedad con el afiliado.'));
        }

        $this->audit->record(AuditAction::SamuelArlRequested, $actor, [
            'client_id' => $localClient->id,
            'action' => 'enroll',
            'method' => $method,
        ]);

        return [
            'ok' => ($response['response'] ?? true) !== false,
            'arl_id' => $arlId,
            'method' => $method,
            'response' => SamuelPayloadSanitizer::stripSensitiveKeys($response),
        ];
    }

    /**
     * Request ARL certificate (`CertificadoAxaArl` for 166/174, or public SURA URL for 173).
     *
     * @return array<string, mixed>
     */
    public function requestArlCertificate(Client $localClient, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);
        $docDigits = SamuelPayloadSanitizer::sanitizeDigits($localClient->document_number);

        $arlInfo = $this->client->getOperativo(
            'Afiliaciones/ConsultarUsuariosAfiliacionArl',
            ['identificacion' => $docDigits, 'id_aliada' => $session->aliadaId],
            actor: $actor,
            operation: 'arl.certificate_check',
        );

        $row = is_array($arlInfo['result'] ?? null)
            ? (array_is_list($arlInfo['result']) ? ($arlInfo['result'][0] ?? null) : $arlInfo['result'])
            : null;

        if (! is_array($row)) {
            throw new SamuelException('No se encontró información de ARL para este afiliado en Samuel.');
        }

        $arlId = (string) ($row['emus_id_arl'] ?? '');

        if ($arlId === '173') {
            return [
                'ok' => true,
                'arl_id' => '173',
                'provider' => 'SURA',
                'external_url' => 'https://www.sura.co/arl/afiliacion/consulta',
                'message' => 'SURA requiere descarga directa desde su portal oficial.',
            ];
        }

        if (! in_array($arlId, ['166', '174'], true)) {
            throw new SamuelException('La ARL asignada (#'.$arlId.') no soporta descarga automática de certificado en Samuel.');
        }

        $response = $this->client->getOperativo(
            'ApisExternasV1/CertificadoAxaArl',
            [
                'numeroidentificacion' => $docDigits,
                'idempresaaliada' => $session->aliadaId,
            ],
            actor: $actor,
            operation: 'arl.certificate.axa',
            timeoutSeconds: 35,
        );

        if (($response['error'] ?? null) === 'afiliado') {
            throw new SamuelException((string) ($response['message'] ?? 'No fue posible emitir el certificado ARL.'));
        }

        $pdfBase64 = null;
        if (is_array($response['data'] ?? null) && ($response['data']['response'] ?? false) === true && is_string($response['data']['data'] ?? null)) {
            $pdfBase64 = $response['data']['data'];
        }

        $this->audit->record(AuditAction::SamuelArlRequested, $actor, [
            'client_id' => $localClient->id,
            'action' => 'certificate',
            'arl_id' => $arlId,
        ]);

        return [
            'ok' => true,
            'arl_id' => $arlId,
            'provider' => $arlId === '166' ? 'AXA COLPATRIA' : 'LA EQUIDAD',
            'pdf_base64' => $pdfBase64,
            'response' => $pdfBase64 !== null
                ? ['response' => true, 'pdf_ready' => true]
                : SamuelPayloadSanitizer::stripSensitiveKeys($response),
        ];
    }

    /**
     * Deactivate an affiliate in Samuel via `GET Afiliaciones/Activa_inactivarAfiliadosxIdentificacionxAliada`.
     *
     * @return array<string, mixed>
     */
    public function deactivateAffiliate(Client $localClient, string $observation, User $actor): array
    {
        $cleanObs = SamuelPayloadSanitizer::truncateObservation($observation);
        if ($cleanObs === '') {
            throw new SamuelException('Debes indicar una observación para inactivar al afiliado en Samuel.');
        }

        $session = $this->client->authenticate(false, $actor);
        $samuelId = $this->resolveClientSamuelId($localClient, $actor);
        $docDigits = SamuelPayloadSanitizer::sanitizeDigits($localClient->document_number);

        $response = $this->client->getOperativo(
            'Afiliaciones/Activa_inactivarAfiliadosxIdentificacionxAliada',
            [
                'afda_id' => $samuelId,
                'id_aliada' => $session->aliadaId,
                'id_login' => $session->loginId,
                'afda_observacion' => $cleanObs,
                'afda_numeroidentificacion' => $docDigits,
            ],
            actor: $actor,
            operation: 'affiliation.deactivate',
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no completó la inactivación del afiliado.'));
        }

        $this->linkClient($localClient, $samuelId, 'RETIRADO', $actor);

        $this->audit->record(AuditAction::SamuelAffiliateDeactivated, $actor, [
            'client_id' => $localClient->id,
            'samuel_id' => $samuelId,
        ]);

        return [
            'ok' => true,
            'samuel_id' => $samuelId,
            'result' => $response['result'] ?? null,
        ];
    }

    private function assertNotAlreadyExecuted(string $idempotencyKey): void
    {
        $exists = SamuelSyncLog::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'success')
            ->exists();

        if ($exists) {
            throw new SamuelException('Esta operación ya fue ejecutada anteriormente con la misma clave de idempotencia.');
        }
    }

    private function assertValidSamuelStartDate(string $startDate): void
    {
        if (preg_match('/^\d{4}-\d{2}-(\d{2})$/', trim($startDate), $m) === 1 && ((int) $m[1]) > 30) {
            throw new SamuelException('Samuel Empresarial no admite el día 31 como fecha de inicio de afiliación (solo días 1 al 30).');
        }
    }

    private function findPlanillaCompanyCatalog(?int $planillaCompanyId): ?SamuelCatalogItem
    {
        if ($planillaCompanyId === null || $planillaCompanyId <= 0) {
            return null;
        }

        return SamuelCatalogItem::query()
            ->where('catalog', 'planilla_companies')
            ->where('external_id', (string) $planillaCompanyId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{eps: string, afp: string, ccf: string}
     */
    private function resolveSocialSecurityIds(
        Client $localClient,
        array $input,
        ?SamuelCatalogItem $planillaCoCatalog = null,
    ): array {
        $resolved = [
            'eps' => trim((string) ($input['samuel_eps_id'] ?? '')),
            'afp' => trim((string) ($input['samuel_afp_id'] ?? '')),
            'ccf' => trim((string) ($input['samuel_ccf_id'] ?? '')),
        ];

        $typeMap = ['EPS' => 'eps', 'AFP' => 'afp', 'CCF' => 'ccf'];
        foreach ($localClient->activeAffiliations as $affiliation) {
            $key = $typeMap[$affiliation->type->value] ?? null;
            if ($key === null || $resolved[$key] !== '') {
                continue;
            }
            $mapping = SamuelEntityMapping::query()
                ->where('local_type', 'social_security_entity')
                ->where('local_id', $affiliation->social_security_entity_id)
                ->where('samuel_entity', $key)
                ->first();
            if ($mapping !== null) {
                $resolved[$key] = $mapping->samuel_id;
            }
        }

        // Match `IngresoAfiliado.html` L1111: default CCF from planilla company when unmapped on client
        if ($resolved['ccf'] === '' && ! empty($planillaCoCatalog?->payload['emus_id_caja_compensacion'])) {
            $resolved['ccf'] = (string) $planillaCoCatalog->payload['emus_id_caja_compensacion'];
        }

        return $resolved;
    }

    private function resolveClientSamuelId(Client $localClient, User $actor): string
    {
        $mapping = SamuelEntityMapping::query()
            ->where('local_type', 'client')
            ->where('local_id', $localClient->id)
            ->where('samuel_entity', 'afiliado')
            ->first();

        if ($mapping !== null && $mapping->samuel_id !== '') {
            return $mapping->samuel_id;
        }

        $lookup = $this->lookup->lookupByDocument($localClient->document_number, $localClient->document_type->value, false, $actor);
        $afdaId = trim((string) ($lookup['samuel']['summary']['samuel_afda_id'] ?? ''));

        if ($afdaId === '') {
            throw new SamuelException('El cliente no tiene un identificador `afda_id` vinculado en Samuel Empresarial.');
        }

        $this->linkClient($localClient, $afdaId, (string) ($lookup['samuel']['status'] ?? 'AFILIADO'), $actor);

        return $afdaId;
    }

    private function linkClient(Client $localClient, string $samuelId, string $status, User $actor): void
    {
        SamuelEntityMapping::query()->updateOrCreate(
            [
                'local_type' => 'client',
                'local_id' => $localClient->id,
                'samuel_entity' => 'afiliado',
            ],
            [
                'samuel_id' => $samuelId,
                'samuel_code' => SamuelPayloadSanitizer::sanitizeDigits($localClient->document_number),
                'samuel_label' => $localClient->fullName(),
                'metadata' => ['samuel_status' => $status],
                'last_synced_at' => now(),
                'synced_by' => $actor->id,
            ],
        );
    }

    /**
     * Keep Consultora DH's local client status, company assignment, and social security
     * affiliations aligned immediately after a successful Samuel `GestionAfiliados` submission.
     */
    private function syncLocalPortfolioAfterAffiliation(
        Client $localClient,
        string $planillaCompanySamuelId,
        string $startDate,
        string $epsSamuelId,
        string $afpSamuelId,
        string $ccfSamuelId,
        string $arlSamuelId,
        ?int $arlRiskClass,
    ): void {
        if ($localClient->status !== RecordStatus::Active) {
            $localClient->update(['status' => RecordStatus::Active]);
        }

        $assignmentId = null;
        if ($planillaCompanySamuelId !== '') {
            $localCompanyId = SamuelEntityMapping::query()
                ->where('local_type', 'company')
                ->where('samuel_entity', 'empresa_planilla')
                ->where('samuel_id', $planillaCompanySamuelId)
                ->value('local_id');

            if ($localCompanyId !== null) {
                $companyId = (int) $localCompanyId;
                $openAssignments = ClientCompanyAssignment::query()
                    ->where('client_id', $localClient->id)
                    ->whereNull('ended_on')
                    ->get();

                $matching = $openAssignments->firstWhere('company_id', $companyId);
                if ($matching !== null) {
                    $assignmentId = $matching->id;
                } else {
                    foreach ($openAssignments as $old) {
                        $closeDate = $old->started_on !== null && $old->started_on->gt($startDate)
                            ? $old->started_on->format('Y-m-d')
                            : $startDate;
                        $old->update(['ended_on' => $closeDate, 'ended_on_precision' => 'day']);
                    }

                    $assignmentId = ClientCompanyAssignment::query()->create([
                        'client_id' => $localClient->id,
                        'company_id' => $companyId,
                        'started_on' => $startDate,
                        'started_on_precision' => 'day',
                        'notes' => 'Sincronizado tras afiliación en Samuel Empresarial',
                    ])->id;
                }
            }
        }

        $sentinels = ['', '0', self::SENTINEL_NO_EPS, self::SENTINEL_NO_AFP, self::SENTINEL_NO_CCF, self::SENTINEL_NO_ARL];
        $targets = [
            ['type' => SocialSecurityEntityType::Eps, 'key' => 'eps', 'samuel_id' => $epsSamuelId, 'risk' => null],
            ['type' => SocialSecurityEntityType::Afp, 'key' => 'afp', 'samuel_id' => $afpSamuelId, 'risk' => null],
            ['type' => SocialSecurityEntityType::Ccf, 'key' => 'ccf', 'samuel_id' => $ccfSamuelId, 'risk' => null],
            ['type' => SocialSecurityEntityType::Arl, 'key' => 'arl', 'samuel_id' => $arlSamuelId, 'risk' => $arlRiskClass],
        ];

        foreach ($targets as $t) {
            if (in_array($t['samuel_id'], $sentinels, true)) {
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

            $entityId = (int) $localEntityId;
            $openRows = ClientAffiliation::query()
                ->where('client_id', $localClient->id)
                ->where('type', $t['type'])
                ->whereNull('ended_on')
                ->get();

            $alreadyMatches = $openRows->first(function (ClientAffiliation $af) use ($entityId, $t): bool {
                if ($af->social_security_entity_id !== $entityId) {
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
                $old->update(['ended_on' => $closeDate, 'ended_on_precision' => 'day']);
            }

            ClientAffiliation::query()->create([
                'client_id' => $localClient->id,
                'social_security_entity_id' => $entityId,
                'client_company_assignment_id' => $assignmentId,
                'type' => $t['type'],
                'started_on' => $startDate,
                'started_on_precision' => 'day',
                'arl_risk_class' => $t['type'] === SocialSecurityEntityType::Arl && $t['risk'] !== null && $t['risk'] >= 1 && $t['risk'] <= 5 ? $t['risk'] : null,
                'notes' => 'Sincronizado tras afiliación en Samuel Empresarial',
            ]);
        }
    }

    private function findOwnedDocument(Client $localClient, int $documentId): ClientDocument
    {
        $doc = ClientDocument::query()
            ->where('id', $documentId)
            ->where('client_id', $localClient->id)
            ->whereNull('archived_at')
            ->first();

        if ($doc === null) {
            throw new SamuelException('El documento #'.$documentId.' no existe, está archivado o no pertenece a este cliente.');
        }

        $mime = strtolower(trim((string) ($doc->mime_type ?? '')));
        $ext = strtolower(pathinfo((string) ($doc->original_name ?? ''), PATHINFO_EXTENSION));
        if ($mime !== 'application/pdf' && $ext !== 'pdf') {
            throw new SamuelException('Samuel Empresarial solo admite archivos PDF para los soportes de afiliación.');
        }

        return $doc;
    }

    /**
     * @return array{contents: string, filename: string}
     */
    private function readDocumentContents(ClientDocument $doc): array
    {
        $disk = Storage::disk('documents');
        if (! $disk->exists($doc->stored_path)) {
            throw new SamuelException('El archivo físico del documento "'.$doc->original_name.'" no existe en almacenamiento.');
        }

        return [
            'contents' => (string) $disk->get($doc->stored_path),
            'filename' => $doc->original_name ?: ('documento-'.$doc->id.'.pdf'),
        ];
    }
}
