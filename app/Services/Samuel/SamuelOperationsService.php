<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\SamuelSyncLog;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Fase 5 complementary operations: delinquent affiliates report (Sin Recaudo),
 * CIE-10 diagnosis autocomplete, and Incapacidades submission / status updates.
 */
final class SamuelOperationsService
{
    public function __construct(
        private readonly SamuelClient $client,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Read-only list of affiliates without payment receipt for a period.
     *
     * @return list<array<string, mixed>>
     */
    public function listDelinquentAffiliates(string $period, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        $resp = $this->client->getOperativo(
            'InformesGestion/ConsultarAfiliadosSinRecaudos',
            [
                'lapso' => trim($period),
                'id_aliada' => $session->aliadaId,
                'id_asesor' => '',
                'tercero' => '',
            ],
            actor: $actor,
            operation: 'ops.delinquent_affiliates',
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
     * Read-only CIE-10 diagnosis search.
     * Matches `Frm_Incapacidades.html` L512-538:
     * - `Tramites/ConsultarAutoCompleteDiagnosticoxcodigo` searches by CIE-10 code (`value` = code, `disa_nombre_diagnostico` = name).
     * - `Tramites/ConsultarAutoCompleteDiagnostico` searches by name (`value` = name, `disa_codigo` = code).
     *
     * @return list<array<string, mixed>>
     */
    public function searchCie10(string $term, User $actor): array
    {
        $clean = trim($term);
        $looksLikeCode = preg_match('/^[A-Za-z]\d{1,4}/', $clean) === 1;
        $primaryEndpoint = $looksLikeCode
            ? 'Tramites/ConsultarAutoCompleteDiagnosticoxcodigo'
            : 'Tramites/ConsultarAutoCompleteDiagnostico';

        $resp = $this->client->getOperativo(
            $primaryEndpoint,
            ['term' => $clean],
            actor: $actor,
            operation: 'ops.cie10_search',
        );

        $raw = array_is_list($resp)
            ? array_values(array_filter($resp, 'is_array'))
            : (is_array($resp['result'] ?? null) ? array_values(array_filter($resp['result'], 'is_array')) : []);

        if ($raw === [] && $looksLikeCode) {
            $fallback = $this->client->getOperativo(
                'Tramites/ConsultarAutoCompleteDiagnostico',
                ['term' => $clean],
                actor: $actor,
                operation: 'ops.cie10_search_fallback',
            );
            $raw = array_is_list($fallback)
                ? array_values(array_filter($fallback, 'is_array'))
                : (is_array($fallback['result'] ?? null) ? array_values(array_filter($fallback['result'], 'is_array')) : []);
        }

        return array_values(array_map(static function (array $row): array {
            if (isset($row['disa_nombre_diagnostico'])) {
                return [
                    'codigo' => (string) ($row['value'] ?? $row['disa_codigo'] ?? ''),
                    'nombre' => (string) $row['disa_nombre_diagnostico'],
                ];
            }

            return [
                'codigo' => (string) ($row['disa_codigo'] ?? $row['codigo'] ?? $row['id'] ?? ''),
                'nombre' => (string) ($row['value'] ?? $row['nombre'] ?? $row['label'] ?? ''),
            ];
        }, $raw));
    }

    /**
     * Read-only incapacity list by status (`172..177`) or affiliate document.
     * Note: LIVE Samuel returns a top-level JSON array (`ListadosIncapacidad_estado.html` L463).
     *
     * @return list<array<string, mixed>>
     */
    public function listIncapacities(?string $statusId, ?string $documentNumber, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        if ($documentNumber !== null && trim($documentNumber) !== '') {
            $resp = $this->client->getOperativo(
                'Tramites/ConsultarIncapacidadxIdentificacionxAliada_estado',
                [
                    'identificacion' => SamuelPayloadSanitizer::sanitizeDigits($documentNumber),
                    'id_aliada' => $session->aliadaId,
                    'estado' => (string) ($statusId ?? ''),
                ],
                actor: $actor,
                operation: 'ops.incapacities_by_doc',
            );
        } else {
            $resp = $this->client->getOperativo(
                'Tramites/ConsultarIncapacidadxEstadoxAliada',
                [
                    'id_aliada' => $session->aliadaId,
                    'estado' => (string) ($statusId ?? '172'),
                ],
                actor: $actor,
                operation: 'ops.incapacities_by_status',
            );
        }

        $rows = array_is_list($resp)
            ? array_filter($resp, 'is_array')
            : (is_array($resp['result'] ?? null) ? array_filter($resp['result'], 'is_array') : []);

        return array_values(array_map(
            static fn (array $r): array => SamuelPayloadSanitizer::stripSensitiveKeys($r),
            $rows,
        ));
    }

    /**
     * Submit an incapacity claim in 2 steps (`GestionIncapacidad` + optional PDF upload).
     * Matches `Frm_Incapacidades.html` L605-724 (`inen_incapacidad_prorroga` = `"SI"`/`"NO"`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitIncapacity(
        array $payload,
        ?Client $localClient,
        ?int $clientDocumentId,
        User $actor,
        string $idempotencyKey,
    ): array {
        $already = SamuelSyncLog::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'success')
            ->exists();

        if ($already) {
            throw new SamuelException('Esta incapacidad ya fue radicada anteriormente con la misma clave de idempotencia.');
        }

        $session = $this->client->authenticate(false, $actor);

        // `Frm_Incapacidades.html` L842 uses `SelectDominiosReferenciaNombreCorto` -> `"SI"` / `"NO"`
        $rawProrroga = strtoupper(trim((string) ($payload['inen_incapacidad_prorroga'] ?? 'NO')));
        $prorroga = match ($rawProrroga) {
            'SI', 'S', '46', '1', 'TRUE' => 'SI',
            default => 'NO',
        };

        $docDigits = SamuelPayloadSanitizer::sanitizeDigits((string) ($payload['afda_numeroidentificacion'] ?? ''));

        $body = array_merge([
            'afda_id_tipo_identificacion' => (string) ($payload['afda_id_tipo_identificacion'] ?? '3'),
            'afad_id_eps_inc' => (string) ($payload['afad_id_eps_inc'] ?? ''),
            'afad_arl_inc' => (string) ($payload['afad_arl_inc'] ?? ''),
            'afiliado' => (string) ($payload['afiliado'] ?? ($localClient?->fullName() ?? '')),
            'id_incapacidad' => '',
        ], $payload, [
            'op' => (string) ($payload['op'] ?? 'G'),
            'afda_numeroidentificacion' => $docDigits,
            'inen_incapacidad_prorroga' => $prorroga,
            'afad_id_empresa_aliada' => $session->aliadaId,
            'id_login' => $session->loginId,
            'inen_incapacidad_observacion' => SamuelPayloadSanitizer::truncateObservation((string) ($payload['inen_incapacidad_observacion'] ?? '')),
        ]);

        $response = $this->client->postOperativo(
            'Tramites/GestionIncapacidad',
            $body,
            actor: $actor,
            operation: 'ops.incapacity_submit',
            idempotencyKey: $idempotencyKey,
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no pudo radicar la incapacidad.'));
        }

        $incapacityId = (string) ($response['result'] ?? '');
        $uploadedFile = false;

        if ($incapacityId !== '' && $localClient !== null && $clientDocumentId !== null && $clientDocumentId > 0) {
            $doc = ClientDocument::query()
                ->where('id', $clientDocumentId)
                ->where('client_id', $localClient->id)
                ->whereNull('archived_at')
                ->first();

            if ($doc !== null && Storage::disk('documents')->exists($doc->stored_path)) {
                $this->client->postMultipartOperativo(
                    'Tramites/CargarDocumentoIncapacidad',
                    [
                        'id_incapacidad' => $incapacityId,
                        'afad_id_empresa_aliada' => $session->aliadaId,
                        'afda_numeroidentificacion' => $docDigits,
                        'afda_id_afiliado' => (string) ($payload['afda_id_afiliado'] ?? ''),
                        'id_login' => $session->loginId,
                    ],
                    [
                        'inen_archivo' => [
                            'contents' => (string) Storage::disk('documents')->get($doc->stored_path),
                            'filename' => $doc->original_name ?: ('incapacidad-'.$doc->id.'.pdf'),
                        ],
                    ],
                    actor: $actor,
                    operation: 'ops.incapacity_upload',
                );
                $uploadedFile = true;
            }
        }

        $this->audit->record(AuditAction::SamuelIncapacitySubmitted, $actor, [
            'incapacity_id' => $incapacityId,
            'uploaded_file' => $uploadedFile,
        ]);

        return [
            'ok' => true,
            'incapacity_id' => $incapacityId,
            'uploaded_file' => $uploadedFile,
        ];
    }

    /**
     * Update an incapacity claim status (`172..177`).
     * Matches `ListadosIncapacidad_estado.html` L159-269 & L481-489.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateIncapacityStatus(array $payload, User $actor): array
    {
        $session = $this->client->authenticate(false, $actor);

        $response = $this->client->postOperativo(
            'Tramites/ActualizacionCambioEstado',
            [
                'id_inca_encabezado' => (string) ($payload['id_inca_encabezado'] ?? ''),
                'inmo_login' => $session->loginId,
                'id_estado' => (string) ($payload['id_estado'] ?? ''),
                'inmo_estado' => (string) ($payload['inmo_estado'] ?? ''),
                'afiliado' => (string) ($payload['afiliado'] ?? ''),
                'inca_estado' => (string) ($payload['inca_estado'] ?? ''),
                'inca_nota' => SamuelPayloadSanitizer::truncateObservation((string) ($payload['inca_nota'] ?? '')),
                'inca_valor_pagado' => (string) ($payload['inca_valor_pagado'] ?? ''),
                'inca_forma_pago' => (string) ($payload['inca_forma_pago'] ?? ''),
                'inca_banco_origen' => (string) ($payload['inca_banco_origen'] ?? ''),
                'inca_cta_destino' => (string) ($payload['inca_cta_destino'] ?? ''),
                'inca_banco_destino' => (string) ($payload['inca_banco_destino'] ?? ''),
                'inca_banco_pagado' => (string) ($payload['inca_banco_pagado'] ?? ''),
                'inca_fecha_estado' => (string) ($payload['inca_fecha_estado'] ?? now()->format('Y-m-d')),
                'op' => 'G',
                'peticion' => '',
            ],
            actor: $actor,
            operation: 'ops.incapacity_status',
        );

        if (($response['response'] ?? false) !== true) {
            throw new SamuelException((string) ($response['message'] ?? 'Samuel no pudo actualizar el estado de la incapacidad.'));
        }

        return SamuelPayloadSanitizer::stripSensitiveKeys($response);
    }
}
