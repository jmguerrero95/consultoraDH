<?php

declare(strict_types=1);

namespace Tests\Feature\Samuel;

use App\Domain\Clients\DocumentType;
use App\Models\Client;
use App\Models\ClientPilaProfile;
use App\Models\SamuelCatalogItem;
use App\Models\SamuelEntityMapping;
use App\Models\User;
use App\Services\Integrations\IntegrationConfig;
use App\Services\Samuel\SamuelClient;
use App\Services\Samuel\SamuelPayloadSanitizer;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');

beforeEach(function (): void {
    seedPortfolioRoles();
    config([
        'services.samuel.base_url' => 'http://samuel.test/Samuel/',
        'services.samuel.username' => 'TEST_USER',
        'services.samuel.password' => 'TEST_PASS_SECRET',
        'services.samuel.aliada_id' => null,
    ]);
});

function fakeSamuelLoginResponse(int $aliadaId = 42, int $loginId = 77): PromiseInterface
{
    return Http::response(
        json_encode([
            'response' => true,
            'result' => [
                'lose_idseccion' => 'abc123',
                'lose_login_id' => $loginId,
                'lose_usuario' => 'TEST_USER',
                'lose_nombrecompleto' => 'OPERADOR QA',
                'lose_aliada_id' => $aliadaId,
                'empresa_alida' => 'ALIADA QA SAS',
                'codigo_alida' => 'ALI01',
                'lose_tipousuario' => 'LS',
            ],
        ]),
        200,
        [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Set-Cookie' => 'PHPSESSID=fake-session-cookie-123; path=/',
        ],
    );
}

test('Samuel RBAC enforces view, operate and manage permissions and blocks portal clients', function (): void {
    $portalClientRecord = Client::factory()->create();
    $portalClient = User::factory()->create([
        'account_type' => 'client',
        'client_id' => $portalClientRecord->id,
    ]);
    $viewer = userWithPermissions(['samuel.view']);
    $operator = userWithPermissions(['samuel.view', 'samuel.operate']);

    $this->actingAs($portalClient)
        ->getJson('/api/samuel/overview')
        ->assertForbidden();

    $this->actingAs($viewer)
        ->getJson('/api/samuel/overview')
        ->assertOk()
        ->assertJsonMissing(['TEST_PASS_SECRET']);

    $this->actingAs($viewer)
        ->putJson('/api/samuel/settings', ['username' => 'NEW_USER'])
        ->assertForbidden();

    $this->actingAs($operator)
        ->postJson('/api/samuel/connection/test')
        ->assertForbidden();
});

test('Samuel settings save encrypted credentials and never expose raw password', function (): void {
    $admin = userWithPermissions(['samuel.view', 'samuel.manage']);

    $this->actingAs($admin)
        ->putJson('/api/samuel/settings', [
            'base_url' => 'http://samuel.test/Samuel',
            'username' => 'OPERADOR_ALIADO',
            'password' => 'SuperSecret999!',
            'aliada_id' => 55,
        ])
        ->assertOk()
        ->assertJsonPath('connection.configured', true)
        ->assertJsonPath('connection.source', 'database')
        ->assertJsonPath('connection.base_url', 'http://samuel.test/Samuel/')
        ->assertJsonPath('connection.aliada_id', 55)
        ->assertJsonMissing(['SuperSecret999!']);

    expect(app(IntegrationConfig::class)->samuelPassword())->toBe('SuperSecret999!');
});

test('SamuelClient recovers valid JSON even when Samuel appends PHP Notice HTML', function (): void {
    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => fakeSamuelLoginResponse(),
        'samuel.test/Samuel/ApiOperativo/public/index.php/ApisExternas/ConsultaBDUARUAF*' => Http::response(
            '{"primerNombre":"LAURA","primerApellido":"GOMEZ","NombreEps":"SURA"}<br /><b>Notice</b>: Undefined index: x in /var/www/router.php on line 143<br />',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        ),
    ]);

    $client = app(SamuelClient::class);
    $decoded = $client->getOperativo('ApisExternas/ConsultaBDUARUAF', ['id' => '1000000001', 'tipoid' => 'CC']);

    expect($decoded)->toBe([
        'primerNombre' => 'LAURA',
        'primerApellido' => 'GOMEZ',
        'NombreEps' => 'SURA',
    ]);
});

test('SamuelCatalogService syncs top-level ConsultarPeriodos array and strips sensitive EPS credentials', function (): void {
    $admin = userWithPermissions(['samuel.view', 'samuel.manage']);

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => fakeSamuelLoginResponse(42, 77),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Generales/ConsultaDominoReferencia*' => Http::response([
            'response' => true,
            'result' => [
                ['para_id' => 3, 'para_referencianombre' => 'CEDULA CIUDADANIA', 'para_referencianombrecorto' => 'CC'],
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Generales/ConsultaPaisDepartamento*' => Http::response([
            'response' => true,
            'result' => [
                ['pade_codigo' => '11', 'pade_nombre' => 'BOGOTA D.C.'],
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Parametrizacion/ConsultarPlanes*' => Http::response([
            'response' => true,
            'result' => [
                ['plan_id' => 74, 'plan_codigo' => 'P74', 'plan_nombre' => 'PLAN INTEGRAL', 'plan_estado' => 1],
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Parametrizacion/ConsultarEmpresaPlanillaAliada*' => Http::response([
            'response' => true,
            'result' => [
                [
                    'emus_id' => 901,
                    'emus_nit' => '900123456',
                    'emus_digito_verificacion' => '1',
                    'emus_nombre' => 'AGRUPADORA QA SAS',
                    'emus_id_plan' => 74,
                    'emus_id_arl' => 173,
                    'emus_estado' => 1,
                    'emus_usuario_maestro' => 'SECRET_EPS_USER',
                    'emus_clave_maestro' => 'SECRET_EPS_PASS',
                ],
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Generales/ConsultaTipoServicioDetalle*' => Http::response([
            'response' => true,
            'result' => [
                ['sede_id' => 105, 'sede_codigo' => 'EPS001', 'sede_nombre' => 'EPS SURA', 'sede_nombrecorto' => 'SURA', 'sede_estado' => 1],
            ],
        ]),
        // Samuel returns top-level array for ConsultarPeriodos!
        'samuel.test/Samuel/ApiOperativo/public/index.php/Recaudos/ConsultarPeriodos*' => Http::response([
            ['fechas' => '2026-11'],
            ['fechas' => '2026-12'],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Bancos/ConsultarBancosXEmpresaliada*' => Http::response(['response' => false, 'result' => null]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Terceros/ConsultarTercerosTipos*' => Http::response(['response' => false, 'result' => null]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Parametrizacion/ConsultarMotivoAnulacion*' => Http::response([
            'response' => true,
            'result' => [
                ['para_id' => 201, 'para_referencianombre' => 'ERROR DIGITACION', 'para_referencianombrecorto' => 'ERR'],
            ],
        ]),
    ]);

    $this->actingAs($admin)
        ->postJson('/api/samuel/catalogs/sync')
        ->assertOk()
        ->assertJsonPath('sync.catalogs.periods', 2)
        ->assertJsonPath('sync.catalogs.planilla_companies', 1);

    $companyRow = SamuelCatalogItem::query()
        ->where('catalog', 'planilla_companies')
        ->where('external_id', '901')
        ->firstOrFail();

    expect($companyRow->payload)->not->toHaveKey('emus_usuario_maestro')
        ->and($companyRow->payload)->not->toHaveKey('emus_clave_maestro');
});

test('SamuelPayloadSanitizer enforces address, digits, PILA subtipo and readiness checks', function (): void {
    expect(SamuelPayloadSanitizer::sanitizeAddress('Calle 45 #12-23'))->toBe('Calle 45 No 12 23');
    expect(SamuelPayloadSanitizer::sanitizeDigits('1.020.304-5'))->toBe('10203045');

    $client = Client::factory()->create([
        'document_type' => DocumentType::CedulaDeCiudadania,
        'document_number' => '1098765432',
        'first_names' => 'MARIA CAMILA',
        'last_names' => 'PEREZ GOMEZ',
        'phone' => '310 555 1234',
        'address' => 'Cra 10 #20-30',
    ]);

    $profile = ClientPilaProfile::query()->create([
        'client_id' => $client->id,
        'sex_code' => '14',
        'samuel_plan_id' => 74,
        'samuel_planilla_company_id' => 901,
        'arl_risk_class' => 1,
        'ibc_cop' => 1750905,
        'afp_enabled' => false,
        'pila_cotizante_type' => '03',
        'pila_subtipo_cotizante' => '00', // Mismatch with afp_enabled=false!
    ]);

    $result = SamuelPayloadSanitizer::validateAffiliationReadiness($client, $profile, [], 'affiliation');

    expect($result['ready'])->toBeFalse()
        ->and($result['sanitized_preview']['afda_direccion'])->toBe('Cra 10 No 20 30')
        ->and(collect($result['warnings'])->pluck('field')->all())->toContain('address', 'pila_subtipo_cotizante');
});

test('Dual lookup detects samuel_only affiliate and 1-click import creates Client, PILA profile and mapping', function (): void {
    $operator = userWithPermissions(['samuel.view', 'samuel.operate']);

    Http::fake([
        'samuel.test/Samuel/ApiOperativo/public/index.php/userLogin/LoginUsuario' => fakeSamuelLoginResponse(42, 77),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarAfiliadosxIdentificacionxAliada*' => Http::response([
            'response' => true,
            'result' => [
                [
                    'afda_id' => 55501,
                    'afda_id_tipo_identificacion' => 3,
                    'afda_numeroidentificacion' => '1000200300',
                    'afda_primernombre' => 'CARLOS',
                    'afda_segundonombre' => 'ANDRES',
                    'afda_primerapellido' => 'RUIZ',
                    'afda_segundoapellido' => 'DIAZ',
                    'afda_celular' => '3112223344',
                    'afda_email' => 'carlos.qa@example.test',
                    'afda_direccion' => 'Calle 10 No 20 30',
                    'afda_id_sexo' => '15',
                    'afad_id_plan' => 74,
                    'afad_id_empresa_planilla' => 901,
                    'afad_riesgo_arl' => 1,
                    'afad_id_ibc' => 1750905,
                    'afad_valor_administracion' => 55000,
                ],
            ],
        ]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Afiliaciones/ConsultarDocumentosAfiliacion*' => Http::response(['response' => true, 'result' => []]),
        'samuel.test/Samuel/ApiOperativo/public/index.php/Impresiones/ConsultarAfiliadosPagosXafiliado*' => Http::response(['response' => true, 'result' => []]),
    ]);

    $lookup = $this->actingAs($operator)
        ->postJson('/api/samuel/lookup', [
            'document_number' => '1.000.200.300',
            'document_type' => 'CC',
        ])
        ->assertOk()
        ->assertJsonPath('match_state', 'samuel_only')
        ->assertJsonPath('samuel.status', 'AFILIADO')
        ->json();

    $this->actingAs($operator)
        ->postJson('/api/samuel/clients/import', [
            'summary' => $lookup['samuel']['summary'],
        ])
        ->assertCreated()
        ->assertJsonPath('client.document_number', '1000200300');

    $imported = Client::query()->where('document_number', '1000200300')->with('pilaProfile')->firstOrFail();
    expect($imported->fullName())->toBe('CARLOS ANDRES RUIZ DIAZ')
        ->and($imported->pilaProfile?->ibc_cop)->toBe(1750905);

    expect(SamuelEntityMapping::query()
        ->where('local_type', 'client')
        ->where('local_id', $imported->id)
        ->where('samuel_id', '55501')
        ->exists())->toBeTrue();
});
