<?php

declare(strict_types=1);

namespace Tests\Feature\Samuel;

use App\Domain\Affiliations\SocialSecurityEntityType;
use App\Domain\Clients\DocumentType;
use App\Domain\Periods\PeriodStatus;
use App\Domain\Planillas\ContributionSheetStatus;
use App\Domain\Planillas\PlanillaOperator;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientPilaProfile;
use App\Models\Company;
use App\Models\ContributionSheet;
use App\Models\DocumentType as LocalDocumentType;
use App\Models\MonthlyPeriod;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\SamuelCatalogItem;
use App\Models\SamuelEntityMapping;
use App\Models\SocialSecurityEntity;
use App\Services\Ai\AiToolRegistry;
use App\Services\Samuel\SamuelPayloadSanitizer;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

beforeEach(function (): void {
    seedPortfolioRoles();
    config([
        'services.samuel.base_url' => 'http://samuel.test/Samuel/',
        'services.samuel.username' => 'TEST_USER',
        'services.samuel.password' => 'TEST_PASS_SECRET',
    ]);
});

function samuelLoginOk(): PromiseInterface
{
    return Http::response(
        json_encode([
            'response' => true,
            'result' => [
                'lose_idseccion' => 'sess1',
                'lose_login_id' => 99,
                'lose_usuario' => 'TEST_USER',
                'lose_nombrecompleto' => 'QA',
                'lose_aliada_id' => 634,
                'empresa_alida' => 'ALIADA QA',
                'codigo_alida' => 'A634',
                'lose_tipousuario' => 'LS',
            ],
        ]),
        200,
        ['Content-Type' => 'text/html; charset=UTF-8', 'Set-Cookie' => 'PHPSESSID=testcookie; path=/'],
    );
}

test('SamuelAlignmentService aligns clients, enriches blank PILA profiles, and auto-maps companies and entities', function (): void {
    $operator = userWithPermissions(['samuel.view', 'samuel.operate']);

    $client = Client::factory()->create([
        'document_type' => DocumentType::CedulaDeCiudadania,
        'document_number' => '1000500600',
        'first_names' => 'ANA MARIA',
        'last_names' => 'LOPEZ SILVA',
    ]);

    $company = Company::factory()->create([
        'legal_name' => 'AGRUPADORA NORTE SAS',
        'tax_id' => '900888777',
    ]);

    $eps = SocialSecurityEntity::factory()->create([
        'type' => SocialSecurityEntityType::Eps,
        'name' => 'EPS SURA',
        'code' => 'EPS010',
    ]);

    SamuelCatalogItem::query()->create([
        'catalog' => 'planilla_companies',
        'external_id' => '401',
        'code' => '900888777',
        'label' => 'AGRUPADORA NORTE SAS',
        'active' => true,
        'synced_at' => now(),
    ]);

    SamuelCatalogItem::query()->create([
        'catalog' => 'eps',
        'external_id' => '105',
        'code' => 'EPS010',
        'label' => 'SURA EPS',
        'active' => true,
        'synced_at' => now(),
    ]);

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosxPlanillaAliadaEstado*' => function (HttpRequest $req) {
            if (($req->data()['estado'] ?? '') === '55') {
                return Http::response([
                    'response' => true,
                    'result' => [
                        [
                            'afda_id' => 77889,
                            'afda_numeroidentificacion' => '1000500600',
                            'afda_primernombre' => 'ANA',
                            'afda_segundonombre' => 'MARIA',
                            'afda_primerapellido' => 'LOPEZ',
                            'afda_segundoapellido' => 'SILVA',
                            'afda_id_sexo' => '14',
                            'afda_fechanacimiento' => '1992-05-10',
                            'afda_fechaexpedicion' => '2010-06-15',
                            'afad_id_plan' => 74,
                            'afad_id_empresa_planilla' => 401,
                            'afad_riesgo_arl' => 1,
                            'afad_id_ibc' => 1750905,
                            'afad_id_tipo_cotizante' => '03',
                            'afad_id_subtipo_cotizante' => '00',
                            'plan_nombre' => 'INTEGRAL',
                            'emus_nombre' => 'AGRUPADORA NORTE SAS',
                        ],
                    ],
                ]);
            }

            return Http::response(['response' => true, 'result' => []]);
        },
    ]);

    $this->actingAs($operator)
        ->postJson('/api/samuel/align', ['include_retired' => true])
        ->assertOk()
        ->assertJsonPath('alignment.clients_matched', 1)
        ->assertJsonPath('alignment.clients_profiles_enriched', 1)
        ->assertJsonPath('alignment.companies_matched', 1)
        ->assertJsonPath('alignment.entities_matched', 1);

    expect(SamuelEntityMapping::query()->where('local_type', 'client')->where('local_id', $client->id)->value('samuel_id'))->toBe('77889');
    expect(SamuelEntityMapping::query()->where('local_type', 'company')->where('local_id', $company->id)->value('samuel_id'))->toBe('401');
    expect(SamuelEntityMapping::query()->where('local_type', 'social_security_entity')->where('local_id', $eps->id)->value('samuel_id'))->toBe('105');
    expect($client->fresh()->pilaProfile?->pila_cotizante_type)->toBe('03');
});

test('Fase 2 affiliation enforces explicit confirmation, sanitizes payload, prevents duplicate idempotency, and handles PDF upload + ARL', function (): void {
    $operator = userWithPermissions(['samuel.view', 'samuel.operate']);

    $client = Client::factory()->create([
        'document_type' => DocumentType::CedulaDeCiudadania,
        'document_number' => '1011223344',
        'first_names' => 'PEDRO',
        'last_names' => 'CASTRO',
        'phone' => '3105551234',
        'address' => 'Calle 50 #10-20',
    ]);

    ClientPilaProfile::query()->create([
        'client_id' => $client->id,
        'first_name' => 'PEDRO',
        'first_last_name' => 'CASTRO',
        'birth_date' => '1990-01-15',
        'document_expedition_date' => '2008-03-20',
        'sex_code' => '15',
        'department_code' => '11',
        'city_code' => '11001',
        'samuel_plan_id' => 74,
        'samuel_planilla_company_id' => 401,
        'arl_risk_class' => 1,
        'eps_enabled' => false,
        'afp_enabled' => false,
        'ccf_enabled' => false,
        'pila_cotizante_type' => '03',
        'pila_subtipo_cotizante' => '99',
        'ibc_cop' => 1750905,
        'admin_fee_cop' => 50000,
    ]);

    // Refuses without explicit human confirmation
    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/affiliate", [])
        ->assertUnprocessable();

    Storage::fake('documents');
    Storage::disk('documents')->put('qa/cc.pdf', '%PDF-1.4 fake');
    $docType = LocalDocumentType::factory()->create(['name' => 'Cédula']);
    $doc = ClientDocument::factory()->create([
        'client_id' => $client->id,
        'document_type_id' => $docType->id,
        'title' => 'Cédula PDF',
        'original_name' => 'cc.pdf',
        'stored_path' => 'qa/cc.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 13,
        'uploaded_by_user_id' => $operator->id,
    ]);

    $capturedAffMultipart = null;
    $capturedDocMultipart = null;

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/GestionAfiliados' => function (HttpRequest $req) use (&$capturedAffMultipart) {
            $capturedAffMultipart = [
                'is_multipart' => $req->isMultipart(),
                'data' => $req->data(),
            ];

            return Http::response(['response' => true, 'result' => 99123]);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/subirDocumentos' => function (HttpRequest $req) use (&$capturedDocMultipart) {
            $capturedDocMultipart = [
                'is_multipart' => $req->isMultipart(),
                'data' => $req->data(),
            ];

            return Http::response(['response' => true, 'result' => 'OK']);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarUsuariosAfiliacionArl*' => Http::response([
            'response' => true,
            'result' => [['afda_id' => 99123, 'emus_id_arl' => '173']],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/ApisExternasV1/AfiliacionesSuraArl*' => Http::response(['response' => true, 'message' => 'Afiliado SURA']),
    ]);

    // Rejects day 31 start_date per Samuel's ValidaFecha()
    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/affiliate", [
            'confirmed' => true,
            'start_date' => '2026-10-31',
        ])
        ->assertUnprocessable();

    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/affiliate", [
            'confirmed' => true,
            'start_date' => '2026-11-15',
            'idempotency_key' => 'aff-key-1',
        ])
        ->assertCreated()
        ->assertJsonPath('data.samuel_result', 99123);

    // Must ALWAYS send real multipart/form-data even when 0 files are attached, with exact sentinel IDs 233/232/231
    expect($capturedAffMultipart['is_multipart'])->toBeTrue();
    $affFields = collect($capturedAffMultipart['data'])->pluck('contents', 'name')->all();
    expect($affFields['op'])->toBe('G')
        ->and($affFields['afad_id_eps'])->toBe('233')
        ->and($affFields['afad_id_pension'])->toBe('232')
        ->and($affFields['afad_id_ccf'])->toBe('231')
        ->and($affFields['afda_direccion'])->toBe('Calle 50 No 10 20');

    // Same idempotency key is rejected cleanly
    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/affiliate", [
            'confirmed' => true,
            'start_date' => '2026-11-15',
            'idempotency_key' => 'aff-key-1',
        ])
        ->assertUnprocessable();

    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/documents", [
            'confirmed' => true,
            'file_cc' => $doc->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.uploaded_slots.0', 'file_cc');

    // subirDocumentos MUST send binary file as `archivo` + slot filename as `file_cc`
    expect($capturedDocMultipart['is_multipart'])->toBeTrue();
    $docNames = collect($capturedDocMultipart['data'])->pluck('name')->all();
    expect($docNames)->toContain('archivo', 'file_cc', 'afda_id', 'identificacion', 'lose_aliada_id');

    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/arl/enroll", ['confirmed' => true])
        ->assertOk()
        ->assertJsonPath('data.method', 'AfiliacionesSuraArl');

    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$client->id}/arl/certificate")
        ->assertOk()
        ->assertJsonPath('data.provider', 'SURA')
        ->assertJsonPath('data.external_url', 'https://www.sura.co/arl/afiliacion/consulta');
});

test('Fase 3-5 audited contracts: single-object pending payment, confirmation, planilla report/validate/delete, CIE-10 and top-level incapacities', function (): void {
    $admin = userWithPermissions(['samuel.view', 'samuel.operate', 'samuel.manage']);

    $capturedReceiptBody = null;
    $capturedConfirmBody = null;
    $capturedPlanillaBody = null;
    $capturedReportBody = null;
    $capturedValidateBody = null;
    $capturedDeleteBody = null;
    $capturedIncapacityBody = null;

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/GestionPagos' => function (HttpRequest $req) use (&$capturedReceiptBody) {
            $capturedReceiptBody = $req->data();

            return Http::response(['response' => true, 'result' => '99887']);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/ConsultarAfiliadoSinPagoPeriodo*' => Http::response([
            'response' => true,
            'result' => [
                'afda_id' => 8801,
                'afda_numeroidentificacion' => '1000200300',
                'afda_primernombre' => 'JUAN',
                'afda_primerapellido' => 'PEREZ',
                'afad_id_plan' => 75,
                'afad_id_ibc' => 1750905,
                'afad_valor_administracion' => 50000,
                'afad_riesgo_arl' => 1,
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/ConfirmacionReciboPagos' => function (HttpRequest $req) use (&$capturedConfirmBody) {
            $capturedConfirmBody = $req->data();

            return Http::response(['response' => true, 'result' => 'OK']);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/AnulacionReciboPagos' => Http::response([
            'response' => false,
            'result' => 'ACTIVO',
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/PlanoPlanilla/PlanoPlanillaEps_PA' => function (HttpRequest $req) use (&$capturedPlanillaBody) {
            $capturedPlanillaBody = $req->data();

            return Http::response(['response' => true, 'result' => ['archivo' => 'plano_qa.txt']]);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/InformesGestion/TrasmitirUpdtPlanillasPlan2025' => function (HttpRequest $req) use (&$capturedReportBody) {
            $capturedReportBody = $req->data();

            return Http::response(['response' => true, 'result' => 'OK']);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/ApisExternasV1/ValidarPlanillaARUS' => function (HttpRequest $req) use (&$capturedValidateBody) {
            $capturedValidateBody = $req->data();

            return Http::response(['estadoValidacion' => 'OK', 'numeroPlanilla' => '76616512', 'pse' => 'https://pse.test/pay']);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Adm_Procesos/EliminarPlanilla' => function (HttpRequest $req) use (&$capturedDeleteBody) {
            $capturedDeleteBody = $req->data();

            return Http::response(['response' => true, 'result' => 'OK']);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Tramites/ConsultarAutoCompleteDiagnosticoxcodigo*' => Http::response([
            ['value' => 'J00X', 'disa_nombre_diagnostico' => 'RINOFARINGITIS AGUDA'],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Tramites/ConsultarIncapacidadxEstadoxAliada*' => Http::response([
            ['inen_id' => 501, 'afiliado' => 'JUAN PEREZ', 'inen_dias' => 3, 'estado_incapacidad' => 'RADICADO'],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Tramites/GestionIncapacidad' => function (HttpRequest $req) use (&$capturedIncapacityBody) {
            $capturedIncapacityBody = $req->data();

            return Http::response(['response' => true, 'result' => 502]);
        },
    ]);

    // 1. Pending payment single associative object is wrapped into a 1-row list
    $this->actingAs($admin)
        ->postJson('/api/samuel/payments/pending', [
            'document_number' => '1000200300',
            'period' => '2026-11',
        ])
        ->assertOk()
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.afda_id', 8801);

    // 1b. Emit receipt sends array-shaped row inputs (`identificacion[0]`, `nombre[0]`, `id_afiliado[0]`, `op=G`, `tiporecibo=IN`)
    $this->actingAs($admin)
        ->postJson('/api/samuel/payments/receipt', [
            'confirmed' => true,
            'identificacion' => '1000200300',
            'periodo' => '2026-11',
            'recaudo' => 250000,
            'fecha_pago' => now()->format('Y-m-d'),
            'afad_id_forma_pago' => '66',
            'referencia_pago_1' => 'NA',
            'payload' => [
                'id_afiliadoDato' => '8801',
                'nombre' => 'JUAN PEREZ',
                'id_afiliado' => ['8801'],
                'v_eps' => ['70000'],
                'total_cta' => '250000',
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.receipt_ref', '99887');

    expect($capturedReceiptBody['op'])->toBe('G')
        ->and($capturedReceiptBody['tiporecibo'])->toBe('IN')
        ->and($capturedReceiptBody['identificacion'])->toBe(['1000200300'])
        ->and($capturedReceiptBody['nombre'])->toBe(['JUAN PEREZ'])
        ->and($capturedReceiptBody['id_afiliado'])->toBe(['8801'])
        ->and($capturedReceiptBody['referencia_pago_2'])->toBe('NA');

    // 2. Confirm receipt sends op=G, id_sesion, recibo, aliada, login
    $this->actingAs($admin)
        ->postJson('/api/samuel/payments/confirm', [
            'confirmed' => true,
            'receipt_number' => '99887',
            'observation' => 'Verificado QA',
        ])
        ->assertOk();

    expect($capturedConfirmBody)->toMatchArray([
        'op' => 'G',
        'peticion' => '',
        'recibo' => '99887',
        'id_sesion' => 99,
        'aliada' => 634,
        'login' => 99,
    ]);

    // 3. Void ACTIVO rejection
    $this->actingAs($admin)
        ->postJson('/api/samuel/payments/void', [
            'confirmed' => true,
            'id_recibo' => '1001',
            'numero_recibo' => 'RC-1001',
            'motivo_anulacion' => '138',
            'motivo_observacion' => 'Error de prueba',
        ])
        ->assertUnprocessable()
        ->assertJsonFragment(['message' => 'No se puede anular un recibo de retiro porque el afiliado ya fue creado nuevamente en esta empresa aliada.']);

    // 4. Planilla generate, report, validate, delete
    $this->actingAs($admin)
        ->postJson('/api/samuel/planillas/generate', [
            'confirmed' => true,
            'variant' => 'PlanoPlanillaEps_PA',
            'payload' => ['nombreplano' => 'PLANO_QA_01', 'id_pg' => ['12345']],
        ])
        ->assertCreated();

    expect($capturedPlanillaBody)->toHaveKey('alida', 634)
        ->and($capturedPlanillaBody)->toHaveKey('aliada', 634)
        ->and($capturedPlanillaBody['id_pg'])->toBe(['12345']);

    $this->actingAs($admin)
        ->postJson('/api/samuel/planillas/report', [
            'confirmed' => true,
            'payload' => ['plpa_id' => '7001'],
        ])
        ->assertOk();
    expect($capturedReportBody['idplanilla'])->toBe(['7001']);

    $this->actingAs($admin)
        ->postJson('/api/samuel/planillas/validate', [
            'confirmed' => true,
            'operator' => 'arus',
            'payload' => ['plpa_id_empresa_planilla' => '401', 'plpa_nombre_archivo_planilla' => 'PLANO_QA'],
        ])
        ->assertOk()
        ->assertJsonPath('data.estadoValidacion', 'OK');
    expect($capturedValidateBody)->toBe(['idempresaplanilla' => '401', 'nombreArchivo' => 'PLANO_QA']);

    $this->actingAs($admin)
        ->deleteJson('/api/samuel/planillas', [
            'confirmed' => true,
            'file_name' => 'PLANO_QA',
            'rpded_ids' => ['9001', '9002'],
        ])
        ->assertOk();
    expect($capturedDeleteBody['rpded_id'])->toBe(['9001', '9002']);

    // 5. CIE-10 code search, top-level incapacity list, and SI/NO prorroga normalization
    $this->actingAs($admin)
        ->getJson('/api/samuel/operations/cie10?term=J00')
        ->assertOk()
        ->assertJsonPath('items.0.codigo', 'J00X')
        ->assertJsonPath('items.0.nombre', 'RINOFARINGITIS AGUDA');

    $this->actingAs($admin)
        ->getJson('/api/samuel/operations/incapacities?status=172')
        ->assertOk()
        ->assertJsonCount(1, 'incapacities')
        ->assertJsonPath('incapacities.0.inen_id', 501);

    $this->actingAs($admin)
        ->postJson('/api/samuel/operations/incapacities', [
            'confirmed' => true,
            'afda_numeroidentificacion' => '1000200300',
            'afda_id_afiliado' => '8801',
            'inen_fecha_inicio' => '2026-11-10',
            'inen_fecha_final' => '2026-11-12',
            'inen_fecha_expedicion' => '2026-11-10',
            'inen_dias' => 3,
            'inen_id_incapacidad_tipo' => '29',
            'inen_incapacidad_prorroga' => 'NO',
            'inen_codigo_diagnostico' => 'J00X',
            'inen_causa' => '169',
        ])
        ->assertCreated();
    expect($capturedIncapacityBody['inen_incapacidad_prorroga'])->toBe('NO')
        ->and($capturedIncapacityBody['op'])->toBe('G');
});

test('Samuel AI read tools are registered in AiToolRegistry and enforce samuel.view permission', function (): void {
    $registry = app(AiToolRegistry::class);

    expect($registry->has('samuel_lookup'))->toBeTrue()
        ->and($registry->has('samuel_readiness'))->toBeTrue()
        ->and($registry->get('samuel_lookup')->isWrite())->toBeFalse()
        ->and($registry->get('samuel_readiness')->isWrite())->toBeFalse();

    $client = Client::factory()->create();
    $allowedUser = userWithPermissions(['samuel.view', 'clients.view']);

    $out = $registry->executeRead('samuel_readiness', ['client_id' => $client->id], $allowedUser);
    expect($out['found'])->toBeTrue()
        ->and($out['client_id'])->toBe($client->id)
        ->and($out['readiness']['ready'])->toBeFalse();
});

test('Round 2 forensic contracts: RETIRADO re-entry clears afda_id, PPT uses PT short code, liquidation allows empty dias, confirmations filter 77/planilla, document slots & incapacity payment fields', function (): void {
    $operator = userWithPermissions(['samuel.view', 'samuel.operate']);

    // 1. PPT short code is PT (matching Samuel domain_2 para_id=62)
    expect(SamuelPayloadSanitizer::mapDocumentTypeToShortCode(DocumentType::PermisoProteccionTemporal))->toBe('PT')
        ->and(SamuelPayloadSanitizer::mapSamuelDocTypeToLocal('PT'))->toBe(DocumentType::PermisoProteccionTemporal)
        ->and(SamuelPayloadSanitizer::mapSamuelDocTypeToLocal('62'))->toBe(DocumentType::PermisoProteccionTemporal);

    // 2. RETIRADO client with existing mapping must default to op=G and afda_id=''
    $retiredClient = Client::factory()->create([
        'document_type' => DocumentType::CedulaDeCiudadania,
        'document_number' => '1099887766',
        'first_names' => 'LUISA',
        'last_names' => 'MARIN',
        'phone' => '3125550099',
        'address' => 'Calle 20 No 10 15',
    ]);

    ClientPilaProfile::query()->create([
        'client_id' => $retiredClient->id,
        'first_name' => 'LUISA',
        'first_last_name' => 'MARIN',
        'birth_date' => '1991-04-12',
        'document_expedition_date' => '2009-05-10',
        'sex_code' => '14',
        'department_code' => '11',
        'city_code' => '11001',
        'samuel_plan_id' => 74,
        'samuel_planilla_company_id' => 401,
        'arl_risk_class' => 1,
        'eps_enabled' => false,
        'afp_enabled' => false,
        'ccf_enabled' => false,
        'pila_cotizante_type' => '03',
        'pila_subtipo_cotizante' => '99',
        'ibc_cop' => 1750905,
        'admin_fee_cop' => 0,
    ]);

    SamuelEntityMapping::query()->create([
        'local_type' => 'client',
        'local_id' => $retiredClient->id,
        'samuel_entity' => 'afiliado',
        'samuel_id' => '44112',
        'samuel_code' => '1099887766',
        'metadata' => ['samuel_status' => 'RETIRADO'],
        'last_synced_at' => now(),
    ]);

    $capturedAffFields = null;
    $capturedLiquidateQuery = null;
    $capturedIncapacityStatusBody = null;

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/GestionAfiliados' => function (HttpRequest $req) use (&$capturedAffFields) {
            $capturedAffFields = collect($req->data())->pluck('contents', 'name')->all();

            return Http::response(['response' => true, 'result' => 99555]);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/CalcularValorPago*' => function (HttpRequest $req) use (&$capturedLiquidateQuery) {
            $capturedLiquidateQuery = $req->data();

            return Http::response(['v_ibc' => 1750905, 'v_cuenta' => 79400, 'v_diascotizados' => 30]);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Impresiones/ConsultarAfiliadosPagosConfirmacion*' => Http::response([
            'response' => true,
            'result' => [
                ['rpen_id' => 1, 'rpen_id_estado_recibo_pago' => '76', 'rpded_id_planilla_datos' => null],
                ['rpen_id' => 2, 'rpen_id_estado_recibo_pago' => '77', 'rpded_id_planilla_datos' => null],
                ['rpen_id' => 3, 'rpen_id_estado_recibo_pago' => '76', 'rpded_id_planilla_datos' => 881234],
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosxIdentificacionxAliada*' => Http::response([
            'response' => true,
            'result' => [['afda_id' => 99555, 'afda_numeroidentificacion' => '1099887766', 'afda_primernombre' => 'LUISA', 'afda_primerapellido' => 'MARIN']],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarDocumentosAfiliacion*' => Http::response([
            'response' => true,
            'result' => [[
                'afda_docu_identificacion' => 'cc_1099887766.pdf',
                'afda_docu_eps' => 'eps_1099887766.pdf',
                'afda_docu_arl' => null,
                'afda_docu_ccf' => '',
                'afda_docu_afp' => null,
                'afad_enviado_arl' => 'SI',
            ]],
        ]),
        'samuel.test/Samuel/PrySamuelOperativo/Public/DocuAfi/634/1099887766/CC1099887766.pdf' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        'samuel.test/Samuel/PrySamuelOperativo/Public/DocuAfi/634/1099887766/EPS1099887766.pdf' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Impresiones/ConsultarAfiliadosPagosXafiliado*' => Http::response(['response' => true, 'result' => []]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Tramites/ActualizacionCambioEstado' => function (HttpRequest $req) use (&$capturedIncapacityStatusBody) {
            $capturedIncapacityStatusBody = $req->data();

            return Http::response(['response' => true, 'result' => 'OK']);
        },
    ]);

    $this->actingAs($operator)
        ->postJson("/api/samuel/clients/{$retiredClient->id}/affiliate", [
            'confirmed' => true,
            'start_date' => '2026-11-10',
        ])
        ->assertCreated();

    expect($capturedAffFields['op'])->toBe('G')
        ->and($capturedAffFields['afda_id'])->toBe('');

    // 3. Full-month liquidation accepts null dias and passes empty string to Samuel
    $this->actingAs($operator)
        ->postJson('/api/samuel/payments/liquidate', [
            'plan' => '74',
            'ibc' => 1750905,
            'admon' => 0,
            'dias' => null,
            'fechaingreso' => '2026-01-01',
            'id' => '99555',
            'periodo' => '2026-11',
            'riesgo' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('liquidation.v_ibc', 1750905);

    expect($capturedLiquidateQuery['dias'])->toBe('');

    // 4. Confirmations filter out voided (77) and already-in-planilla rows
    $this->actingAs($operator)
        ->getJson('/api/samuel/payments/confirmations?fecha_inicial=2026-11-01&fecha_final=2026-11-27')
        ->assertOk()
        ->assertJsonCount(1, 'receipts')
        ->assertJsonPath('receipts.0.rpen_id', 1);

    // 5. Lookup summarizes the 5 PDF support slots accurately
    $this->actingAs($operator)
        ->postJson('/api/samuel/lookup', ['document_number' => '1099887766', 'document_type' => 'CC'])
        ->assertOk()
        ->assertJsonPath('samuel.document_slots.uploaded_count', 2)
        ->assertJsonPath('samuel.document_slots.slots.cc', true)
        ->assertJsonPath('samuel.document_slots.slots.eps', true)
        ->assertJsonPath('samuel.document_slots.slots.arl', false)
        ->assertJsonPath('samuel.document_slots.arl_sent', true);

    // 6. Incapacity status update forwards optional payment fields without stripping
    $this->actingAs($operator)
        ->postJson('/api/samuel/operations/incapacities/status', [
            'confirmed' => true,
            'id_inca_encabezado' => '501',
            'inca_estado' => '177',
            'inca_fecha_estado' => '2026-11-27',
            'inca_valor_pagado' => 250000,
            'inca_forma_pago' => 'TRANSFERENCIA',
            'inca_banco_destino' => 'BANCOLOMBIA',
        ])
        ->assertOk();

    expect($capturedIncapacityStatusBody['inca_valor_pagado'])->toBe('250000')
        ->and($capturedIncapacityStatusBody['inca_forma_pago'])->toBe('TRANSFERENCIA')
        ->and($capturedIncapacityStatusBody['inca_banco_destino'])->toBe('BANCOLOMBIA');
});

test('Round 3 security & reliability hardening: SSRF block, incapacity idempotency, retry after transient failure, mapping existence and PDF-only document guard', function (): void {
    $admin = userWithPermissions(['samuel.view', 'samuel.operate', 'samuel.manage']);

    // 1. SSRF protection rejects loopback, private IP, metadata IP, internal Docker names, and embedded creds
    foreach ([
        'http://127.0.0.1/Samuel/',
        'http://169.254.169.254/latest/meta-data/',
        'http://10.0.0.5/Samuel/',
        'http://localhost/Samuel/',
        'http://redis:6379/',
        'http://user:pass@64.79.71.234/Samuel/',
    ] as $ssrfUrl) {
        $this->actingAs($admin)
            ->putJson('/api/samuel/settings', ['base_url' => $ssrfUrl])
            ->assertUnprocessable();
    }

    // Public IP is allowed
    $this->actingAs($admin)
        ->putJson('/api/samuel/settings', ['base_url' => 'http://64.79.71.234/Samuel'])
        ->assertOk()
        ->assertJsonPath('connection.base_url', 'http://64.79.71.234/Samuel/');

    // Restore test base_url for Http::fake below
    $this->actingAs($admin)
        ->putJson('/api/samuel/settings', ['base_url' => 'http://samuel.test/Samuel'])
        ->assertOk();

    // 2. upsertMapping rejects non-existent local_id
    $this->actingAs($admin)
        ->putJson('/api/samuel/mappings', [
            'local_type' => 'company',
            'local_id' => 999999,
            'samuel_entity' => 'empresa_planilla',
            'samuel_id' => '401',
        ])
        ->assertUnprocessable();

    // 3. Non-PDF and archived documents are rejected on uploadDocuments
    $client = Client::factory()->create();
    $docType = LocalDocumentType::factory()->create(['name' => 'Soporte']);
    $txtDoc = ClientDocument::factory()->create([
        'client_id' => $client->id,
        'document_type_id' => $docType->id,
        'title' => 'Notas',
        'original_name' => 'notas.txt',
        'stored_path' => 'qa/notas.txt',
        'mime_type' => 'text/plain',
        'size_bytes' => 10,
        'uploaded_by_user_id' => $admin->id,
    ]);
    $archivedPdf = ClientDocument::factory()->create([
        'client_id' => $client->id,
        'document_type_id' => $docType->id,
        'title' => 'Vieja',
        'original_name' => 'vieja.pdf',
        'stored_path' => 'qa/vieja.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 10,
        'archived_at' => now(),
        'uploaded_by_user_id' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->postJson("/api/samuel/clients/{$client->id}/documents", ['confirmed' => true, 'file_cc' => $txtDoc->id])
        ->assertUnprocessable();

    $this->actingAs($admin)
        ->postJson("/api/samuel/clients/{$client->id}/documents", ['confirmed' => true, 'file_cc' => $archivedPdf->id])
        ->assertUnprocessable();

    // 4. Failed attempt does NOT poison idempotency key on retry; successful execution DOES block replay
    $attempt = 0;
    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Tramites/GestionIncapacidad' => function () use (&$attempt) {
            $attempt++;
            if ($attempt === 1) {
                return Http::response('Server Error', 500);
            }

            return Http::response(['response' => true, 'result' => 881]);
        },
    ]);

    $incPayload = [
        'confirmed' => true,
        'idempotency_key' => 'inc-retry-test-1',
        'afda_numeroidentificacion' => '1000200300',
        'afda_id_afiliado' => '8801',
        'inen_fecha_inicio' => '2026-11-10',
        'inen_fecha_final' => '2026-11-12',
        'inen_fecha_expedicion' => '2026-11-10',
        'inen_dias' => 3,
        'inen_id_incapacidad_tipo' => '29',
        'inen_incapacidad_prorroga' => 'NO',
        'inen_codigo_diagnostico' => 'J00X',
        'inen_causa' => '169',
    ];

    // First attempt fails transiently (500 from Samuel)
    $this->actingAs($admin)->postJson('/api/samuel/operations/incapacities', $incPayload)->assertUnprocessable();
    // Retry with SAME key succeeds cleanly without unique constraint collision
    $this->actingAs($admin)->postJson('/api/samuel/operations/incapacities', $incPayload)->assertCreated();
    // Third replay with SAME key is blocked by idempotency guard
    $this->actingAs($admin)->postJson('/api/samuel/operations/incapacities', $incPayload)->assertUnprocessable();
});

test('Union bidirectional sync: live receipts/voids update DH ledger without duplicates, affiliation/import sync relationships, PSE marks sheet paid, and COLPENSIONES/CAJASAN auto-map', function (): void {
    $admin = userWithPermissions(['samuel.view', 'samuel.operate', 'samuel.manage', 'clients.view']);

    // Setup company + EPS + AFP (COLPENSIONES legal name) + catalog items
    $company = Company::factory()->create(['legal_name' => 'AGRUPADORA UNION SAS', 'tax_id' => '900111222']);
    SamuelEntityMapping::query()->create([
        'local_type' => 'company',
        'local_id' => $company->id,
        'samuel_entity' => 'empresa_planilla',
        'samuel_id' => '401',
        'samuel_code' => '900111222',
        'samuel_label' => 'AGRUPADORA UNION SAS',
        'last_synced_at' => now(),
    ]);

    $eps = SocialSecurityEntity::factory()->create(['type' => SocialSecurityEntityType::Eps, 'name' => 'EPS SURA', 'code' => 'EPS010']);
    SamuelEntityMapping::query()->create([
        'local_type' => 'social_security_entity',
        'local_id' => $eps->id,
        'samuel_entity' => 'eps',
        'samuel_id' => '108',
        'samuel_code' => 'EPS010',
        'samuel_label' => 'SURA',
        'last_synced_at' => now(),
    ]);

    $colpensionesLocal = SocialSecurityEntity::factory()->create([
        'type' => SocialSecurityEntityType::Afp,
        'name' => 'Administradora Colombiana de Pensiones',
        'code' => null,
    ]);
    SamuelCatalogItem::query()->create([
        'catalog' => 'afp',
        'external_id' => '165',
        'code' => '25-14',
        'label' => 'COLPENSIONES',
        'active' => true,
        'synced_at' => now(),
    ]);
    SamuelCatalogItem::query()->create([
        'catalog' => 'ccf',
        'external_id' => '203',
        'code' => 'CCF39',
        'label' => 'CAJASAN',
        'active' => true,
        'synced_at' => now(),
    ]);

    // 1. 1-click import creates client, PILA profile, metadata.samuel_status, company assignment & EPS affiliation
    $this->actingAs($admin)
        ->postJson('/api/samuel/clients/import', [
            'summary' => [
                'samuel_afda_id' => '70001',
                'status' => 'AFILIADO',
                'document_type_id' => '3',
                'document_number' => '1055667788',
                'first_name' => 'SOFIA',
                'first_last_name' => 'ROJAS',
                'affiliation_start_date' => '2026-11-01',
                'samuel_plan_id' => 74,
                'samuel_planilla_company_id' => 401,
                'eps_enabled' => true,
                'eps_id' => '108',
                'afp_enabled' => false,
                'ccf_enabled' => false,
                'ibc_cop' => 1750905,
            ],
        ])
        ->assertCreated();

    $imported = Client::query()->where('document_number', '1055667788')->with(['activeCompanyAssignments', 'activeAffiliations', 'samuelMappings'])->firstOrFail();
    expect($imported->activeCompanyAssignments)->toHaveCount(1)
        ->and($imported->activeCompanyAssignments->first()->company_id)->toBe($company->id)
        ->and($imported->activeAffiliations)->toHaveCount(1)
        ->and($imported->activeAffiliations->first()->social_security_entity_id)->toBe($eps->id)
        ->and($imported->samuelMappings->first()->metadata['samuel_status'])->toBe('AFILIADO');

    // Client detail endpoint exposes Samuel link badge when user has samuel.view
    $this->actingAs($admin)
        ->getJson("/api/clients/{$imported->id}")
        ->assertOk()
        ->assertJsonPath('samuel.linked', true)
        ->assertJsonPath('samuel.status', 'AFILIADO');

    // 2. Live receipt emission mirrors into DH ledger AND subsequent alignment creates 0 duplicates; void voids local payment
    $period = MonthlyPeriod::query()->create([
        'period_month' => '2026-11-01',
        'status' => PeriodStatus::Open,
        'opened_at' => now(),
        'opened_by' => $admin->id,
    ]);
    $sheet = ContributionSheet::query()->create([
        'monthly_period_id' => $period->id,
        'company_id' => $company->id,
        'operator' => PlanillaOperator::Other,
        'operator_other_name' => 'ARUS',
        'sheet_number' => 'PL-7788',
        'status' => ContributionSheetStatus::Submitted,
        'submitted_on' => now()->format('Y-m-d'),
        'submitted_by' => $admin->id,
        'source_digest' => hash('sha256', 'union-test-sheet'),
        'revision' => 1,
        'created_by' => $admin->id,
    ]);

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/GestionPagos' => Http::response(['response' => true, 'result' => 'RC8810']),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/AnulacionReciboPagos' => Http::response(['response' => true, 'result' => 'TRUE']),
        'samuel.test/Samuel/ApiOperativo/public/index.php/PlanoPlanilla/GestionPagosPlanillaTranferenicaFinal' => Http::response(['response' => true, 'result' => 'OK']),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosxPlanillaAliadaEstado*' => function (HttpRequest $req) {
            if (($req->data()['estado'] ?? '') === '55') {
                return Http::response([
                    'response' => true,
                    'result' => [[
                        'afda_id' => 70001,
                        'afda_numeroidentificacion' => '1055667788',
                        'afda_primernombre' => 'SOFIA',
                        'afda_primerapellido' => 'ROJAS',
                        'afad_id_empresa_planilla' => 401,
                        'afad_eps' => 'SI',
                        'afad_id_eps' => 108,
                        'afad_afp' => 'SI',
                        'afad_id_pension' => 165,
                        'afad_ccf' => 'SI',
                        'afad_id_ccf' => 203,
                        'afad_riesgo_arl' => 1,
                        'afad_id_ibc' => 1750905,
                    ]],
                ]);
            }

            return Http::response(['response' => true, 'result' => []]);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosPagos*' => Http::response([
            'response' => true,
            'result' => [[
                'rpen_id' => 9901,
                'rpded_id' => 9902,
                'rpen_consecutivo_recibo' => 'RC8810',
                'rpen_estado_nombre' => 'ACTIVO',
                'rpen_periodo_pago' => '2026-11',
                'rpded_numeroidentificacion_afiliado' => '1055667788',
                'rpded_valor_total' => 250000,
                'rpded_id_empresa_usuaria' => 401,
                'rpen_id_forma_pago' => 66,
                'rpen_fechahora_recibo' => now()->format('Y-m-d H:i:s'),
            ]],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/InformesGestion/ConsultarPlanillas*' => Http::response(['response' => true, 'result' => []]),
    ]);

    $receiptRes = $this->actingAs($admin)
        ->postJson('/api/samuel/payments/receipt', [
            'confirmed' => true,
            'identificacion' => '1055667788',
            'periodo' => '2026-11',
            'recaudo' => 250000,
            'fecha_pago' => now()->format('Y-m-d'),
            'afad_id_forma_pago' => '66',
            'referencia_pago_1' => 'NA',
        ])
        ->assertCreated();

    $localPaymentId = $receiptRes->json('data.local_payment_id');
    expect($localPaymentId)->toBeInt()->toBeGreaterThan(0);
    expect(Payment::query()->where('client_id', $imported->id)->count())->toBe(1);
    expect((int) PaymentAllocation::query()->where('payment_id', $localPaymentId)->sum('amount_cop'))->toBe(250000);

    // Running bulk alignment MUST NOT duplicate that receipt, AND MUST auto-map COLPENSIONES + auto-create CAJASAN!
    $this->actingAs($admin)
        ->postJson('/api/samuel/align', ['include_retired' => false, 'sync_operations' => true])
        ->assertOk();

    expect(Payment::query()->where('client_id', $imported->id)->count())->toBe(1);
    expect(SamuelEntityMapping::query()->where('local_id', $colpensionesLocal->id)->where('samuel_id', '165')->exists())->toBeTrue();
    expect(SamuelEntityMapping::query()->where('samuel_entity', 'ccf')->where('samuel_id', '203')->exists())->toBeTrue();

    // Voiding the receipt in Samuel MUST immediately void the local Consultora DH payment!
    $this->actingAs($admin)
        ->postJson('/api/samuel/payments/void', [
            'confirmed' => true,
            'id_recibo' => '9901',
            'numero_recibo' => 'RC8810',
            'motivo_anulacion' => '138',
            'motivo_observacion' => 'Error de digitacion QA',
        ])
        ->assertOk()
        ->assertJsonPath('data.local_payment_voided', $localPaymentId);

    expect(Payment::query()->find($localPaymentId)?->isVoided())->toBeTrue();

    // Recording PSE transfer marks the linked local ContributionSheet as Paid!
    $this->actingAs($admin)
        ->postJson('/api/samuel/planillas/transfer', [
            'confirmed' => true,
            'idplanilla' => '554433',
            'idtranferencia' => 'PSE-998877',
            'numeroplanilla' => 'PL-7788',
            'local_sheet_id' => $sheet->id,
        ])
        ->assertOk();

    expect($sheet->fresh()->status)->toBe(ContributionSheetStatus::Paid);

    // 3. Re-importing an existing client with blank fields from Samuel MUST NOT wipe out locally filled PILA fields
    $imported->pilaProfile()->update(['pila_cotizante_type' => '03', 'notes' => 'Nota local valiosa']);
    $this->actingAs($admin)
        ->postJson('/api/samuel/clients/import', [
            'summary' => [
                'samuel_afda_id' => '70001',
                'status' => 'AFILIADO',
                'document_type_id' => '3',
                'document_number' => '1055667788',
                'first_name' => 'SOFIA',
                'first_last_name' => 'ROJAS',
                'pila_cotizante_type' => '',
                'notes' => '',
            ],
        ])
        ->assertCreated();

    expect($imported->fresh()->pilaProfile?->pila_cotizante_type)->toBe('03')
        ->and($imported->fresh()->pilaProfile?->notes)->toBe('Nota local valiosa');
});

test('UX & Source-of-Truth overhaul: SI/NO document slots, HTTPS PDF preview proxy, unified registration wizard, and authoritative alignment', function (): void {
    $admin = userWithPermissions(['samuel.view', 'samuel.operate', 'samuel.manage']);
    Storage::fake('documents');

    $company = Company::factory()->create(['legal_name' => 'AGRUPADORA QA SAS', 'tax_id' => '900888777']);
    SamuelEntityMapping::query()->create([
        'local_type' => 'company',
        'local_id' => $company->id,
        'samuel_entity' => 'empresa_planilla',
        'samuel_id' => '401',
        'samuel_code' => '900888777',
        'samuel_label' => 'AGRUPADORA QA SAS',
        'last_synced_at' => now(),
    ]);

    $eps = SocialSecurityEntity::factory()->create(['type' => SocialSecurityEntityType::Eps, 'name' => 'EPS SURA QA']);
    SamuelEntityMapping::query()->create([
        'local_type' => 'social_security_entity',
        'local_id' => $eps->id,
        'samuel_entity' => 'eps',
        'samuel_id' => '30',
        'samuel_label' => 'EPS SURA QA',
        'last_synced_at' => now(),
    ]);

    // Existing client with stale address/phone/email and stale afp_enabled=true (causing false AFP warning)
    $staleClient = Client::factory()->create([
        'document_type' => DocumentType::CedulaDeCiudadania,
        'document_number' => '1088776655',
        'first_names' => 'PEDRO',
        'last_names' => 'PEREZ',
        'phone' => '3000000000',
        'email' => 'old@example.test',
        'address' => 'Direccion Vieja 123',
    ]);
    ClientPilaProfile::query()->create([
        'client_id' => $staleClient->id,
        'first_name' => 'PEDRO',
        'first_last_name' => 'PEREZ',
        'eps_enabled' => true,
        'afp_enabled' => true,
        'ccf_enabled' => true,
    ]);

    // Store a synthetic local PDF for inline preview test
    $docType = LocalDocumentType::factory()->create(['name' => 'Cedula']);
    Storage::disk('documents')->put('qa/cc_pedro.pdf', "%PDF-1.4\n%synthetic\n");
    $localPdf = ClientDocument::factory()->create([
        'client_id' => $staleClient->id,
        'document_type_id' => $docType->id,
        'title' => 'Cedula Pedro',
        'original_name' => 'cc_pedro.pdf',
        'stored_path' => 'qa/cc_pedro.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 20,
        'uploaded_by_user_id' => $admin->id,
    ]);

    $capturedRegisterAff = null;
    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => samuelLoginOk(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosxIdentificacionxAliada*' => Http::response([
            'response' => true,
            'result' => [[
                'afda_id' => 60123,
                'afda_numeroidentificacion' => '1088776655',
                'afda_primernombre' => 'PEDRO',
                'afda_primerapellido' => 'PEREZ',
                'afda_celular' => '3159998877',
                'afda_correo' => 'pedro.real@example.test',
                'afda_direccion' => 'Calle 50 No 20 10',
                'afad_afp' => 'NO',
                'afad_eps' => 'SI',
                'afad_ccf' => 'NO',
            ]],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarDocumentosAfiliacion*' => Http::response([
            'response' => true,
            'result' => [[
                'afda_docu_identificacion' => 'SI',
                'afda_docu_eps' => 'NO',
                'afda_docu_arl' => 'SI',
                'afda_docu_ccf' => 'NO',
                'afda_docu_afp' => 'NO',
                'afad_enviado_arl' => 'SI',
            ]],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Impresiones/ConsultarAfiliadosPagosXafiliado*' => Http::response([
            'response' => true,
            'result' => [],
        ]),
        'samuel.test/Samuel/PrySamuelOperativo/Public/DocuAfi/634/1088776655/CC1088776655.pdf' => Http::response(
            "%PDF-1.4\n%remote-cc-pdf\n",
            200,
            ['Content-Type' => 'application/pdf'],
        ),
        'samuel.test/Samuel/PrySamuelOperativo/Public/DocuAfi/634/1088776655/ARL1088776655.pdf' => Http::response('', 404),
        'samuel.test/Samuel/PrySamuelOperativo/Public/DocuAfi/634/1088776655/EPS1088776655.pdf' => Http::response('', 404),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosxPlanillaAliadaEstado*' => function (HttpRequest $req) {
            if (($req->data()['estado'] ?? '') === '55') {
                return Http::response([
                    'response' => true,
                    'result' => [[
                        'afda_id' => 60123,
                        'afda_numeroidentificacion' => '1088776655',
                        'afda_primernombre' => 'PEDRO',
                        'afda_primerapellido' => 'PEREZ',
                        'afda_celular' => '3159998877',
                        'afda_correo' => 'pedro.real@example.test',
                        'afda_direccion' => 'Calle 50 No 20 10',
                        'afad_id_empresa_planilla' => '401',
                        'afad_id_eps' => '30',
                        'afad_eps' => 'SI',
                        'afad_afp' => 'NO',
                        'afad_ccf' => 'NO',
                        'afad_subtipo_cotizante' => '99',
                    ]],
                ]);
            }

            return Http::response(['response' => true, 'result' => []]);
        },
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/GestionAfiliados' => function (HttpRequest $req) use (&$capturedRegisterAff) {
            $capturedRegisterAff = collect($req->data())->pluck('contents', 'name')->all();

            return Http::response(['response' => true, 'result' => 77889]);
        },
    ]);

    // 1. Lookup strictly verifies physical PDF existence (CC exists=true, ARL declared SI but 404=false)
    $this->actingAs($admin)
        ->postJson('/api/samuel/lookup', ['document_number' => '1088776655', 'document_type' => 'CC'])
        ->assertOk()
        ->assertJsonPath('samuel.document_slots.uploaded_count', 1)
        ->assertJsonPath('samuel.document_slots.missing_files_count', 1)
        ->assertJsonPath('samuel.document_slots.slots.cc', true)
        ->assertJsonPath('samuel.document_slots.slots.eps', false)
        ->assertJsonPath('samuel.document_slots.slots.arl', false)
        ->assertJsonPath('samuel.document_slots.declared_slots.arl', true)
        ->assertJsonPath('samuel.document_slots.slots.ccf', false)
        ->assertJsonPath('samuel.document_slots.slots.afp', false)
        ->assertJsonPath('samuel.document_slots.preview_urls.cc', '/api/samuel/documents/1088776655/cc/preview')
        ->assertJsonPath('samuel.document_slots.preview_urls.arl', null)
        ->assertJsonPath('samuel.document_slots.preview_urls.eps', null);

    // 2. Samuel PDF preview proxy returns inline application/pdf (and 404 when missing)
    $this->actingAs($admin)
        ->get('/api/samuel/documents/1088776655/cc/preview')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $this->actingAs($admin)
        ->get('/api/samuel/documents/1088776655/eps/preview')
        ->assertNotFound();

    // 3. Local DH PDF preview streams inline application/pdf
    $this->actingAs($admin)
        ->get("/api/samuel/clients/{$staleClient->id}/documents/{$localPdf->id}/preview")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    // 4. Authoritative alignment overwrites stale DH address/phone/email & afp_enabled=false from active Samuel row
    $this->actingAs($admin)
        ->postJson('/api/samuel/align', ['include_retired' => false, 'sync_operations' => false])
        ->assertOk();

    $staleClient->refresh();
    expect($staleClient->phone)->toBe('3159998877')
        ->and($staleClient->email)->toBe('pedro.real@example.test')
        ->and($staleClient->address)->toBe('Calle 50 No 20 10')
        ->and($staleClient->pilaProfile?->afp_enabled)->toBeFalse()
        ->and($staleClient->pilaProfile?->ccf_enabled)->toBeFalse()
        ->and($staleClient->pilaProfile?->eps_enabled)->toBeTrue();

    // 5. Unified registration endpoint creates DH + PILA + Company + SS + submits Samuel affiliation in one step
    $regResponse = $this->actingAs($admin)
        ->postJson('/api/samuel/clients/register', [
            'document_type' => 'CC',
            'document_number' => '1099112233',
            'first_name' => 'ANDREA',
            'first_last_name' => 'GOMEZ',
            'birth_date' => '1994-06-15',
            'document_expedition_date' => '2012-07-01',
            'sex_code' => '14',
            'phone' => '3104445566',
            'email' => 'andrea.qa@example.test',
            'address' => 'Carrera 10 No 20 30',
            'department_code' => '11',
            'city_code' => '11001',
            'samuel_plan_id' => 74,
            'samuel_planilla_company_id' => 401,
            'eps_enabled' => true,
            'samuel_eps_id' => '30',
            'afp_enabled' => false,
            'ccf_enabled' => false,
            'arl_risk_class' => 1,
            'pila_cotizante_type' => '03',
            'pila_subtipo_cotizante' => '99',
            'ibc_cop' => 1750905,
            'admin_fee_cop' => 15000,
            'billing_period_type' => '101',
            'start_date' => '2026-11-10',
            'affiliate_in_samuel' => true,
            'confirmed' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('client.document_number', '1099112233');

    $registered = Client::query()->where('document_number', '1099112233')->firstOrFail();
    expect($regResponse->json('affiliation'))->not->toBeNull()
        ->and($registered->pilaProfile?->samuel_plan_id)->toBe(74)
        ->and($registered->pilaProfile?->afp_enabled)->toBeFalse()
        ->and($registered->affiliations()->count())->toBe(1)
        ->and($capturedRegisterAff['afda_numeroidentificacion'])->toBe('1099112233')
        ->and($capturedRegisterAff['afad_afp'])->toBe('NO');

    // 6. CalculateAffiliation rejects missing plan cleanly with 422 (prevents Samuel HTTP 500)
    $this->actingAs($admin)
        ->postJson("/api/samuel/clients/{$staleClient->id}/calculate")
        ->assertUnprocessable();
});
