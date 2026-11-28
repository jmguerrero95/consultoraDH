<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Models\SamuelSyncLog;
use App\Models\User;
use App\Services\Integrations\IntegrationConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Low-level resilient HTTP client for Samuel Empresarial's PHP APIs.
 *
 * Key engineering safeguards derived from LIVE contract verification:
 * - Samuel returns JSON with `Content-Type: text/html; charset=UTF-8` and
 *   occasionally appends raw PHP `<br /><b>Notice</b>:` HTML after JSON.
 *   `decodeBody()` cleanly recovers the balanced JSON payload.
 * - Session state (`PHPSESSID`, `lose_aliada_id`, `lose_login_id`) is cached
 *   in Redis for 25 minutes and refreshed automatically once on expiration.
 * - Credentials are always read from encrypted `IntegrationConfig` and never
 *   written to logs or error messages.
 */
final class SamuelClient
{
    private const SESSION_CACHE_KEY = 'samuel:session:v1';

    private const SESSION_TTL_SECONDS = 1500;

    public function __construct(
        private readonly IntegrationConfig $integrations,
    ) {}

    public function isConfigured(): bool
    {
        return $this->integrations->samuelConfigured();
    }

    public function baseUrl(): string
    {
        return $this->integrations->samuelBaseUrl();
    }

    public function forgetSession(): void
    {
        Cache::forget(self::SESSION_CACHE_KEY);
    }

    /**
     * Authenticate against `ApiOperativo/public/index.php/userLogin/LoginUsuario`
     * and return cached or freshly negotiated session metadata.
     */
    public function authenticate(bool $forceRefresh = false, ?User $actor = null): SamuelSession
    {
        $username = $this->integrations->samuelUsername();
        $password = $this->integrations->samuelPassword();

        if ($username === null || $password === null) {
            throw new SamuelException(
                'Las credenciales de Samuel Empresarial no están configuradas.',
                endpoint: 'ApiOperativo/public/index.php/userLogin/LoginUsuario',
                isConfigurationError: true,
            );
        }

        $cacheKey = self::SESSION_CACHE_KEY.':'.hash('sha256', $this->baseUrl().'|'.$username);

        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && ((int) ($cached['aliada_id'] ?? 0)) > 0) {
                return SamuelSession::fromArray($cached);
            }
        }

        $endpoint = 'ApiOperativo/public/index.php/userLogin/LoginUsuario';
        $started = microtime(true);

        try {
            $response = Http::asForm()
                ->timeout($this->defaultTimeout())
                ->connectTimeout(8)
                ->post($this->baseUrl().$endpoint, [
                    'usuario' => $username,
                    'clave' => $password,
                    'nom' => '',
                ]);
        } catch (ConnectionException $e) {
            $this->logCall($actor, 'auth.login', $endpoint, 'POST', 'failed', null, $started, 'No se pudo conectar con el servidor de Samuel.');

            throw new SamuelException(
                'No se pudo establecer conexión con el servidor de Samuel Empresarial.',
                endpoint: $endpoint,
                previous: $e,
            );
        }

        $decoded = $this->decodeBody($response, $endpoint);
        $ok = ($decoded['response'] ?? false) === true;
        $result = $decoded['result'] ?? null;

        if (! $response->successful() || ! $ok || ! is_array($result)) {
            $this->logCall($actor, 'auth.login', $endpoint, 'POST', 'failed', $response->status(), $started, 'Credenciales rechazadas por Samuel.');

            throw new SamuelException(
                'Samuel Empresarial rechazó las credenciales configuradas.',
                endpoint: $endpoint,
                httpStatus: $response->status(),
                isAuthError: true,
            );
        }

        // Some Samuel installs return a single-element list for result
        if (array_is_list($result) && isset($result[0]) && is_array($result[0])) {
            $result = $result[0];
        }

        $aliadaId = (int) ($result['lose_aliada_id'] ?? $this->integrations->samuelAliadaId() ?? 0);
        $loginId = (int) ($result['lose_login_id'] ?? 0);

        if ($aliadaId <= 0) {
            throw new SamuelException(
                'Samuel autenticó al usuario pero no devolvió un identificador de empresa aliada válido.',
                endpoint: $endpoint,
                httpStatus: $response->status(),
                isAuthError: true,
            );
        }

        $phpSessionId = $this->extractPhpSessionCookie($response);

        $session = new SamuelSession(
            aliadaId: $aliadaId,
            loginId: $loginId,
            usuario: (string) ($result['lose_usuario'] ?? $username),
            nombreCompleto: (string) ($result['lose_nombrecompleto'] ?? ''),
            empresaAliada: (string) ($result['empresa_alida'] ?? ''),
            codigoAliada: (string) ($result['codigo_alida'] ?? ''),
            tipoUsuario: (string) ($result['lose_tipousuario'] ?? ''),
            phpSessionId: $phpSessionId,
        );

        Cache::put($cacheKey, $session->toArray(), self::SESSION_TTL_SECONDS);

        $this->logCall($actor, 'auth.login', $endpoint, 'POST', 'success', $response->status(), $started, null, [
            'aliada_id' => $aliadaId,
            'has_cookie' => $phpSessionId !== null,
        ]);

        return $session;
    }

    /**
     * Execute a read-only GET request against `ApiOperativo/public/index.php/<actionPath>`.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|list<mixed>
     */
    public function getOperativo(
        string $actionPath,
        array $query = [],
        ?User $actor = null,
        string $operation = 'api.get',
        ?int $timeoutSeconds = null,
        bool $allowPhpNotices = true,
    ): array {
        return $this->requestJson(
            method: 'GET',
            endpoint: 'ApiOperativo/public/index.php/'.ltrim($actionPath, '/'),
            payload: $query,
            actor: $actor,
            operation: $operation,
            timeoutSeconds: $timeoutSeconds ?? $this->defaultTimeout(),
            allowPhpNotices: $allowPhpNotices,
        );
    }

    /**
     * Execute a read-only GET request against `ApiAdministrativo/public/index.php/<actionPath>`.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|list<mixed>
     */
    public function getAdministrativo(
        string $actionPath,
        array $query = [],
        ?User $actor = null,
        string $operation = 'api.get_admin',
        ?int $timeoutSeconds = null,
    ): array {
        return $this->requestJson(
            method: 'GET',
            endpoint: 'ApiAdministrativo/public/index.php/'.ltrim($actionPath, '/'),
            payload: $query,
            actor: $actor,
            operation: $operation,
            timeoutSeconds: $timeoutSeconds ?? $this->defaultTimeout(),
        );
    }

    /**
     * Execute a form-encoded POST request against `ApiOperativo/public/index.php/<actionPath>`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|list<mixed>
     */
    public function postOperativo(
        string $actionPath,
        array $payload = [],
        ?User $actor = null,
        string $operation = 'api.post',
        ?string $idempotencyKey = null,
        ?int $timeoutSeconds = null,
    ): array {
        return $this->requestJson(
            method: 'POST',
            endpoint: 'ApiOperativo/public/index.php/'.ltrim($actionPath, '/'),
            payload: $payload,
            actor: $actor,
            operation: $operation,
            timeoutSeconds: $timeoutSeconds ?? max($this->defaultTimeout(), 20),
            idempotencyKey: $idempotencyKey,
        );
    }

    /**
     * Execute a form-encoded POST request against `ApiAdministrativo/public/index.php/<actionPath>`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|list<mixed>
     */
    public function postAdministrativo(
        string $actionPath,
        array $payload = [],
        ?User $actor = null,
        string $operation = 'api.post_admin',
        ?string $idempotencyKey = null,
        ?int $timeoutSeconds = null,
    ): array {
        return $this->requestJson(
            method: 'POST',
            endpoint: 'ApiAdministrativo/public/index.php/'.ltrim($actionPath, '/'),
            payload: $payload,
            actor: $actor,
            operation: $operation,
            timeoutSeconds: $timeoutSeconds ?? max($this->defaultTimeout(), 20),
            idempotencyKey: $idempotencyKey,
        );
    }

    /**
     * Execute a `multipart/form-data` POST request against `ApiOperativo/public/index.php/<actionPath>`.
     *
     * Used by `Afiliaciones/GestionAfiliados`, `Afiliaciones/subirDocumentos`,
     * `Afiliaciones/subirPdf`, and `Tramites/CargarDocumentoIncapacidad`.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, array{contents: string, filename: string}>  $files
     * @return array<string, mixed>|list<mixed>
     */
    public function postMultipartOperativo(
        string $actionPath,
        array $fields = [],
        array $files = [],
        ?User $actor = null,
        string $operation = 'api.post_multipart',
        ?string $idempotencyKey = null,
        int $timeoutSeconds = 35,
    ): array {
        $endpoint = 'ApiOperativo/public/index.php/'.ltrim($actionPath, '/');
        $session = $this->authenticate(false, $actor);
        $started = microtime(true);

        $send = function (SamuelSession $sess) use ($endpoint, $fields, $files, $timeoutSeconds): Response {
            $req = $this->buildPendingRequest($sess, $timeoutSeconds)->asMultipart();

            foreach ($files as $fieldName => $file) {
                $req = $req->attach($fieldName, $file['contents'], $file['filename']);
            }

            $multipart = [];
            foreach ($fields as $key => $value) {
                if (is_array($value)) {
                    foreach ($value as $item) {
                        $multipart[] = ['name' => $key, 'contents' => (string) $item];
                    }
                } elseif ($value !== null) {
                    $multipart[] = ['name' => (string) $key, 'contents' => (string) $value];
                }
            }

            return $req->post($this->baseUrl().$endpoint, $multipart);
        };

        try {
            $response = $send($session);
            if (in_array($response->status(), [401, 403], true)) {
                $session = $this->authenticate(true, $actor);
                $response = $send($session);
            }
        } catch (ConnectionException $e) {
            $this->logCall($actor, $operation, $endpoint, 'POST', 'failed', null, $started, 'Timeout o fallo de red al enviar archivos a Samuel.', null, $idempotencyKey);

            throw new SamuelException(
                'Tiempo de espera agotado o error de red enviando documentos a Samuel Empresarial.',
                endpoint: $endpoint,
                previous: $e,
            );
        }

        if (! $response->successful()) {
            $this->logCall($actor, $operation, $endpoint, 'POST', 'failed', $response->status(), $started, 'HTTP '.$response->status(), null, $idempotencyKey);

            throw new SamuelException(
                sprintf('Samuel Empresarial respondió con HTTP %d en %s.', $response->status(), $endpoint),
                endpoint: $endpoint,
                httpStatus: $response->status(),
            );
        }

        $decoded = $this->decodeBody($response, $endpoint, true);

        $this->logCall($actor, $operation, $endpoint, 'POST', 'success', $response->status(), $started, null, [
            'response_flag' => $decoded['response'] ?? null,
            'file_count' => count($files),
        ], $idempotencyKey);

        return $decoded;
    }

    /**
     * Fetch a binary file (such as an affiliate support PDF under `PrySamuelOperativo/Public/DocuAfi/...`)
     * using the authenticated Samuel session. Never exposes credentials or raw HTTP endpoints to the browser.
     *
     * @return array{contents: string, content_type: string}|null
     */
    public function fetchBinary(string $relativePath, ?User $actor = null, string $operation = 'file.preview'): ?array
    {
        $session = $this->authenticate(false, $actor);
        $endpoint = ltrim($relativePath, '/');
        $url = $this->baseUrl().$endpoint;
        $started = microtime(true);

        try {
            $response = $this->buildPendingRequest($session, 20)->get($url);
            if (in_array($response->status(), [401, 403], true)) {
                $session = $this->authenticate(true, $actor);
                $response = $this->buildPendingRequest($session, 20)->get($url);
            }
        } catch (ConnectionException) {
            $this->logCall($actor, $operation, $endpoint, 'GET', 'failed', null, $started, 'No se pudo descargar el soporte desde Samuel.');

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        if ($body === '') {
            return null;
        }

        $this->logCall($actor, $operation, $endpoint, 'GET', 'success', $response->status(), $started);

        return [
            'contents' => $body,
            'content_type' => (string) ($response->header('Content-Type') ?: 'application/pdf'),
        ];
    }

    /**
     * Lightweight cached HEAD check to verify whether a physical PDF actually exists on Samuel's
     * HTTP server before advertising it as previewable/downloadable in the UI.
     */
    public function binaryExists(string $relativePath, ?User $actor = null): bool
    {
        $endpoint = ltrim($relativePath, '/');
        $cacheKey = 'samuel:pdf_exists:'.sha1($this->baseUrl().$endpoint);

        return (bool) Cache::remember($cacheKey, now()->addMinutes(5), function () use ($endpoint, $actor): bool {
            try {
                $session = $this->authenticate(false, $actor);
                $response = $this->buildPendingRequest($session, 4)->head($this->baseUrl().$endpoint);

                return $response->successful();
            } catch (\Throwable) {
                return false;
            }
        });
    }

    /**
     * Verify LIVE connectivity, credentials and allied company configuration
     * in strictly read-only mode.
     *
     * @return array<string, mixed>
     */
    public function testConnection(?User $actor = null): array
    {
        $started = microtime(true);
        $session = $this->authenticate(forceRefresh: true, actor: $actor);

        $aliadoResp = $this->getOperativo(
            'Aliados/ConsultarAliadosId',
            ['id' => $session->aliadaId],
            actor: $actor,
            operation: 'connection.test',
        );

        $paramResp = $this->getOperativo(
            'Aliados/ConsultarAliadoParametrizacion',
            ['aliada' => $session->aliadaId],
            actor: $actor,
            operation: 'connection.test_params',
        );

        $aliado = is_array($aliadoResp['result'] ?? null)
            ? SamuelPayloadSanitizer::stripSensitiveKeys($aliadoResp['result'])
            : [];
        $params = is_array($paramResp['result'] ?? null)
            ? SamuelPayloadSanitizer::stripSensitiveKeys($paramResp['result'])
            : [];

        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        return [
            'ok' => true,
            'latency_ms' => $latencyMs,
            'session' => [
                'aliada_id' => $session->aliadaId,
                'login_id' => $session->loginId,
                'usuario' => $session->usuario,
                'nombre_completo' => $session->nombreCompleto,
                'empresa_aliada' => $session->empresaAliada,
                'codigo_aliada' => $session->codigoAliada,
                'tipo_usuario' => $session->tipoUsuario,
            ],
            'aliado' => [
                'razon_social' => $aliado['emal_razonsocial'] ?? $session->empresaAliada,
                'nombre_comercial' => $aliado['emal_nombre_comercial'] ?? null,
                'codigo' => $aliado['emal_codigo'] ?? $session->codigoAliada,
                'requiere_confirmacion_pago' => ((int) ($aliado['email_confirmacion_pago'] ?? 0)) === 46,
                'imprime_periodo' => $aliado['emal_imprime_periodo'] ?? null,
                'valor_afiliacion_fijo' => isset($params['eapa_valor_afiliacion_fijo']) ? (int) $params['eapa_valor_afiliacion_fijo'] : null,
                'valor_administracion' => isset($params['eapa_valor_administracion']) ? (int) $params['eapa_valor_administracion'] : null,
                'prefijo_recibo' => $params['eapa_prefijo_recibo_pago'] ?? null,
                'ano_parametro' => $params['eapa_ano'] ?? null,
            ],
        ];
    }

    /**
     * Decode Samuel's HTTP body even when `Content-Type` is `text/html` or
     * when PHP appends trailing `<br /><b>Notice</b>:` blocks after valid JSON.
     *
     * @return array<string, mixed>|list<mixed>
     */
    public function decodeBody(Response $response, string $endpoint, bool $allowPhpNotices = true): array
    {
        $raw = trim($response->body());

        if ($raw === '') {
            return [];
        }

        // Remove UTF-8 BOM if present
        $raw = ltrim($raw, "\xEF\xBB\xBF");

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if ($allowPhpNotices) {
            $extracted = $this->extractFirstBalancedJson($raw);
            if ($extracted !== null) {
                $recovered = json_decode($extracted, true);
                if (is_array($recovered)) {
                    Log::warning('Samuel API response included trailing non-JSON output (e.g. PHP Notice).', [
                        'endpoint' => $endpoint,
                        'http_status' => $response->status(),
                    ]);

                    return $recovered;
                }
            }
        }

        throw new SamuelException(
            'La respuesta de Samuel Empresarial no tiene un formato JSON válido.',
            endpoint: $endpoint,
            httpStatus: $response->status(),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|list<mixed>
     */
    private function requestJson(
        string $method,
        string $endpoint,
        array $payload,
        ?User $actor,
        string $operation,
        int $timeoutSeconds,
        bool $allowPhpNotices = true,
        ?string $idempotencyKey = null,
    ): array {
        $session = $this->authenticate(false, $actor);
        $started = microtime(true);

        try {
            $response = $this->sendWithSession($method, $endpoint, $payload, $session, $timeoutSeconds);

            // Retry once with a fresh session on 401/403
            if (in_array($response->status(), [401, 403], true)) {
                $session = $this->authenticate(true, $actor);
                $response = $this->sendWithSession($method, $endpoint, $payload, $session, $timeoutSeconds);
            }
        } catch (ConnectionException $e) {
            $this->logCall($actor, $operation, $endpoint, $method, 'failed', null, $started, 'Timeout o fallo de red al consultar Samuel.', null, $idempotencyKey);

            throw new SamuelException(
                'Tiempo de espera agotado o error de red comunicándose con Samuel Empresarial.',
                endpoint: $endpoint,
                previous: $e,
            );
        }

        if (! $response->successful()) {
            $this->logCall($actor, $operation, $endpoint, $method, 'failed', $response->status(), $started, 'HTTP '.$response->status(), null, $idempotencyKey);

            throw new SamuelException(
                sprintf('Samuel Empresarial respondió con HTTP %d en %s.', $response->status(), $endpoint),
                endpoint: $endpoint,
                httpStatus: $response->status(),
            );
        }

        $decoded = $this->decodeBody($response, $endpoint, $allowPhpNotices);

        $this->logCall($actor, $operation, $endpoint, $method, 'success', $response->status(), $started, null, [
            'response_flag' => $decoded['response'] ?? null,
        ], $idempotencyKey);

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWithSession(
        string $method,
        string $endpoint,
        array $payload,
        SamuelSession $session,
        int $timeoutSeconds,
    ): Response {
        $request = $this->buildPendingRequest($session, $timeoutSeconds);
        $url = $this->baseUrl().$endpoint;

        if ($method === 'GET') {
            return $request->get($url, $payload);
        }

        return $request->asForm()->post($url, $payload);
    }

    private function buildPendingRequest(SamuelSession $session, int $timeoutSeconds): PendingRequest
    {
        $request = Http::timeout($timeoutSeconds)->connectTimeout(8);
        $host = parse_url($this->baseUrl(), PHP_URL_HOST);

        if ($session->phpSessionId !== null && is_string($host) && $host !== '') {
            $request = $request->withCookies(['PHPSESSID' => $session->phpSessionId], $host);
        }

        return $request;
    }

    private function extractPhpSessionCookie(Response $response): ?string
    {
        $setCookie = $response->header('Set-Cookie');
        if (is_string($setCookie) && preg_match('/PHPSESSID=([^;,\s]+)/', $setCookie, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Extract the first balanced JSON object `{...}` or array `[...]` from raw text.
     */
    private function extractFirstBalancedJson(string $raw): ?string
    {
        $objPos = strpos($raw, '{');
        $arrPos = strpos($raw, '[');

        if ($objPos === false && $arrPos === false) {
            return null;
        }

        if ($objPos === false) {
            $start = $arrPos;
            $open = '[';
            $close = ']';
        } elseif ($arrPos === false) {
            $start = $objPos;
            $open = '{';
            $close = '}';
        } elseif ($objPos < $arrPos) {
            $start = $objPos;
            $open = '{';
            $close = '}';
        } else {
            $start = $arrPos;
            $open = '[';
            $close = ']';
        }

        $len = strlen($raw);
        $depth = 0;
        $inString = false;
        $escaped = false;

        for ($i = $start; $i < $len; $i++) {
            $ch = $raw[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($ch === '"') {
                $inString = true;

                continue;
            }

            if ($ch === $open) {
                $depth++;
            } elseif ($ch === $close) {
                $depth--;
                if ($depth === 0) {
                    return substr($raw, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    private function defaultTimeout(): int
    {
        $configured = (int) config('services.samuel.timeout_seconds', 15);

        return max(5, min(60, $configured));
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    private function logCall(
        ?User $actor,
        string $operation,
        string $endpoint,
        string $method,
        string $status,
        ?int $httpStatus,
        float $startedAt,
        ?string $errorMessage = null,
        ?array $metadata = null,
        ?string $idempotencyKey = null,
    ): void {
        try {
            // Only reserve the UNIQUE `idempotency_key` column on `success` so transient
            // failed attempts never poison legitimate retries with the same key.
            $persistedIdempotencyKey = $status === 'success' ? $idempotencyKey : null;
            if ($status !== 'success' && $idempotencyKey !== null) {
                $metadata = array_merge($metadata ?? [], ['attempted_idempotency_key' => $idempotencyKey]);
            }

            SamuelSyncLog::query()->create([
                'user_id' => $actor?->id,
                'operation' => $operation,
                'endpoint' => mb_substr($endpoint, 0, 200),
                'http_method' => strtoupper($method),
                'idempotency_key' => $persistedIdempotencyKey,
                'status' => $status,
                'http_status' => $httpStatus,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error_message' => $errorMessage !== null ? mb_substr($errorMessage, 0, 500) : null,
                'metadata' => $metadata,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not persist SamuelSyncLog row.', ['error' => $e->getMessage()]);
        }
    }
}
