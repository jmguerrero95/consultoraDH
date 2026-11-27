<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use App\Domain\Clients\DocumentType;
use App\Models\Client;
use App\Models\ClientAffiliation;
use App\Models\ClientPilaProfile;
use Illuminate\Support\Collection;

/**
 * Enforces every strict formatting and PILA consistency rule required by Samuel
 * Empresarial's backend (extracted from `config.js` and inline view scripts).
 */
final class SamuelPayloadSanitizer
{
    /** Default Colombian SMMLV observed in Samuel's `IngresoAfiliado.html` IBC default. */
    public const DEFAULT_MIN_IBC_COP = 1750905;

    /**
     * Strip `#` and `-` from addresses because Samuel's backend rejects them.
     * Example: `Calle 45 #12-23` -> `Calle 45 No 12 23`.
     */
    public static function sanitizeAddress(?string $address): string
    {
        if ($address === null) {
            return '';
        }

        $clean = str_replace('#', ' No ', $address);
        $clean = str_replace(['-', '–', '—'], ' ', $clean);
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Keep only ASCII digits for document numbers and Colombian phone numbers.
     */
    public static function sanitizeDigits(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return preg_replace('/\D+/', '', $value) ?? '';
    }

    /**
     * Keep letters and spaces only, matching Samuel's person name validator.
     */
    public static function sanitizeName(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = preg_replace('/[^\p{L}\s]/u', ' ', $value) ?? $value;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Truncate observations to Samuel's `maxlength="200"` hard limit.
     */
    public static function truncateObservation(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return mb_substr(trim($value), 0, 200);
    }

    /**
     * Split Consultora DH's combined `first_names` / `last_names` into the four
     * discrete fields Samuel requires.
     *
     * @return array{first_name: string, second_name: string, first_last_name: string, second_last_name: string}
     */
    public static function splitFullNames(?string $firstNames, ?string $lastNames): array
    {
        $firstParts = array_values(array_filter(explode(' ', self::sanitizeName($firstNames))));
        $lastParts = array_values(array_filter(explode(' ', self::sanitizeName($lastNames))));

        return [
            'first_name' => $firstParts[0] ?? '',
            'second_name' => count($firstParts) > 1 ? implode(' ', array_slice($firstParts, 1)) : '',
            'first_last_name' => $lastParts[0] ?? '',
            'second_last_name' => count($lastParts) > 1 ? implode(' ', array_slice($lastParts, 1)) : '',
        ];
    }

    /**
     * Map Consultora DH `DocumentType` to Samuel's Domain 2 `para_id`.
     */
    public static function mapDocumentTypeToSamuelId(DocumentType $type): int
    {
        return match ($type) {
            DocumentType::CedulaDeCiudadania => 3,
            DocumentType::Pasaporte => 4,
            DocumentType::TarjetaDeIdentidad => 6,
            DocumentType::PermisoProteccionTemporal => 62,
            DocumentType::CedulaDeExtranjeria => 143,
            DocumentType::Otro => 3,
        };
    }

    /**
     * Map Consultora DH `DocumentType` to Samuel's Domain 2 `para_referencianombrecorto`
     * (`CC`, `CE`, `TI`, `PT`, `PA`). Verified LIVE against Samuel `domain_2` (`para_id=62 -> code=PT`).
     */
    public static function mapDocumentTypeToShortCode(DocumentType $type): string
    {
        return match ($type) {
            DocumentType::CedulaDeCiudadania => 'CC',
            DocumentType::CedulaDeExtranjeria => 'CE',
            DocumentType::TarjetaDeIdentidad => 'TI',
            DocumentType::PermisoProteccionTemporal => 'PT',
            DocumentType::Pasaporte => 'PA',
            DocumentType::Otro => 'CC',
        };
    }

    /**
     * Reverse-map Samuel Domain 2 `para_id` or short code to Consultora DH `DocumentType`.
     */
    public static function mapSamuelDocTypeToLocal(int|string|null $value): DocumentType
    {
        $normalized = strtoupper(trim((string) $value));

        return match ($normalized) {
            '3', 'CC' => DocumentType::CedulaDeCiudadania,
            '143', 'CE' => DocumentType::CedulaDeExtranjeria,
            '6', 'TI' => DocumentType::TarjetaDeIdentidad,
            '62', 'PT', 'PPT' => DocumentType::PermisoProteccionTemporal,
            '4', 'PA', 'PASSPORT' => DocumentType::Pasaporte,
            default => DocumentType::Otro,
        };
    }

    /**
     * Remove sensitive keys (such as EPS master credentials or SMTP passwords)
     * from any raw Samuel payload before caching or exposing to the UI.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function stripSensitiveKeys(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            $keyStr = (string) $key;

            if (preg_match('/clave|password|pass|usuario_maestro|token|secret/i', $keyStr) === 1) {
                continue;
            }

            $clean[$key] = is_array($value) ? self::stripSensitiveKeys($value) : $value;
        }

        return $clean;
    }

    /**
     * Evaluate whether a Consultora DH client + optional PILA profile meets
     * Samuel Empresarial's exact mandatory fields and PILA consistency rules.
     *
     * @param  Collection<int, ClientAffiliation>|array<int, ClientAffiliation>  $activeAffiliations
     * @return array{
     *     mode: string,
     *     ready: bool,
     *     completion_pct: int,
     *     missing: list<array{field: string, label: string, section: string}>,
     *     warnings: list<array{field: string, message: string}>,
     *     sanitized_preview: array<string, mixed>
     * }
     */
    public static function validateAffiliationReadiness(
        Client $client,
        ?ClientPilaProfile $profile,
        Collection|array $activeAffiliations = [],
        string $mode = 'affiliation',
    ): array {
        $split = self::splitFullNames($client->first_names, $client->last_names);
        $firstName = self::sanitizeName($profile?->first_name ?: $split['first_name']);
        $firstLastName = self::sanitizeName($profile?->first_last_name ?: $split['first_last_name']);
        $docNumber = self::sanitizeDigits($client->document_number);
        $cellPhone = self::sanitizeDigits($client->phone);
        $rawAddress = $client->address ?? '';
        $sanitizedAddress = self::sanitizeAddress($rawAddress);

        $affiliations = $activeAffiliations instanceof Collection
            ? $activeAffiliations
            : collect($activeAffiliations);

        $hasEps = $affiliations->contains(fn (ClientAffiliation $a): bool => $a->type->value === 'EPS');
        $hasAfp = $affiliations->contains(fn (ClientAffiliation $a): bool => $a->type->value === 'AFP');
        $hasCcf = $affiliations->contains(fn (ClientAffiliation $a): bool => $a->type->value === 'CCF');
        $arlRow = $affiliations->first(fn (ClientAffiliation $a): bool => $a->type->value === 'ARL');
        $arlRisk = $profile?->arl_risk_class ?? $arlRow?->arl_risk_class;

        $epsEnabled = $profile ? $profile->eps_enabled : true;
        $afpEnabled = $profile ? $profile->afp_enabled : true;
        $ccfEnabled = $profile ? $profile->ccf_enabled : true;

        $required = [
            ['field' => 'samuel_plan_id', 'label' => 'Tipo de Plan Samuel', 'section' => 'afiliacion', 'ok' => (int) ($profile?->samuel_plan_id ?? 0) > 0],
            ['field' => 'samuel_planilla_company_id', 'label' => 'Empresa Planilla', 'section' => 'afiliacion', 'ok' => (int) ($profile?->samuel_planilla_company_id ?? 0) > 0],
            ['field' => 'document_number', 'label' => 'Número de identificación (solo dígitos)', 'section' => 'identificacion', 'ok' => $docNumber !== ''],
            ['field' => 'first_name', 'label' => 'Primer nombre', 'section' => 'personal', 'ok' => $firstName !== ''],
            ['field' => 'first_last_name', 'label' => 'Primer apellido', 'section' => 'personal', 'ok' => $firstLastName !== ''],
            ['field' => 'address', 'label' => 'Dirección de residencia', 'section' => 'ubicacion', 'ok' => $sanitizedAddress !== ''],
            ['field' => 'phone', 'label' => 'Celular (solo dígitos)', 'section' => 'contacto', 'ok' => strlen($cellPhone) >= 7],
            ['field' => 'sex_code', 'label' => 'Sexo', 'section' => 'personal', 'ok' => trim((string) ($profile?->sex_code ?? '')) !== ''],
            ['field' => 'arl_risk_class', 'label' => 'Clase de riesgo ARL (0–5)', 'section' => 'seguridad_social', 'ok' => $arlRisk !== null && $arlRisk >= 0 && $arlRisk <= 5],
            ['field' => 'ibc_cop', 'label' => 'Valor IBC', 'section' => 'pila', 'ok' => (int) ($profile?->ibc_cop ?? 0) > 0],
        ];

        if ($mode === 'affiliation') {
            $required = array_merge($required, [
                ['field' => 'department_code', 'label' => 'Departamento (código Samuel)', 'section' => 'ubicacion', 'ok' => trim((string) ($profile?->department_code ?? '')) !== ''],
                ['field' => 'city_code', 'label' => 'Ciudad de residencia (código Samuel)', 'section' => 'ubicacion', 'ok' => trim((string) ($profile?->city_code ?? '')) !== ''],
                ['field' => 'birth_date', 'label' => 'Fecha de nacimiento', 'section' => 'personal', 'ok' => $profile?->birth_date !== null],
                ['field' => 'document_expedition_date', 'label' => 'Fecha de expedición del documento', 'section' => 'personal', 'ok' => $profile?->document_expedition_date !== null],
                ['field' => 'pila_cotizante_type', 'label' => 'Tipo de cotizante PILA', 'section' => 'pila', 'ok' => trim((string) ($profile?->pila_cotizante_type ?? '')) !== ''],
                ['field' => 'pila_subtipo_cotizante', 'label' => 'Subtipo de cotizante PILA', 'section' => 'pila', 'ok' => trim((string) ($profile?->pila_subtipo_cotizante ?? '')) !== ''],
                ['field' => 'admin_fee_cop', 'label' => 'Valor de administración', 'section' => 'pila', 'ok' => $profile?->admin_fee_cop !== null && $profile->admin_fee_cop >= 0],
            ]);
        }

        $missing = [];
        $passed = 0;

        foreach ($required as $check) {
            if ($check['ok']) {
                $passed++;
            } else {
                $missing[] = [
                    'field' => $check['field'],
                    'label' => $check['label'],
                    'section' => $check['section'],
                ];
            }
        }

        $warnings = [];

        if ($rawAddress !== '' && (str_contains($rawAddress, '#') || str_contains($rawAddress, '-'))) {
            $warnings[] = [
                'field' => 'address',
                'message' => sprintf(
                    'Samuel rechaza los caracteres "#" y "-" en direcciones. Se enviará sanitizada como "%s".',
                    $sanitizedAddress,
                ),
            ];
        }

        $subtipo = trim((string) ($profile?->pila_subtipo_cotizante ?? ''));
        if ($mode === 'affiliation' && $subtipo !== '') {
            if ($afpEnabled && $subtipo === '99') {
                $warnings[] = [
                    'field' => 'pila_subtipo_cotizante',
                    'message' => 'Inconsistencia PILA: con Pensión (AFP) activa el subtipo habitual debe ser "00", no "99".',
                ];
            } elseif (! $afpEnabled && $subtipo === '00') {
                $warnings[] = [
                    'field' => 'pila_subtipo_cotizante',
                    'message' => 'Inconsistencia PILA: sin Pensión (AFP=NO) el subtipo debe ser "99" (o "03"/"04" según excepción).',
                ];
            }
        }

        if ($ccfEnabled && ! $epsEnabled) {
            $warnings[] = [
                'field' => 'ccf_enabled',
                'message' => 'Regla Samuel: para liquidar CCF sin EPS, Samuel requiere habilitar/deshabilitar EPS según su guía operativa.',
            ];
        }

        if ($epsEnabled && ! $hasEps) {
            $warnings[] = [
                'field' => 'eps_enabled',
                'message' => 'El cliente tiene EPS habilitada pero no registra una afiliación EPS activa en Consultora DH.',
            ];
        }

        if ($afpEnabled && ! $hasAfp) {
            $warnings[] = [
                'field' => 'afp_enabled',
                'message' => 'El cliente tiene AFP habilitada pero no registra un fondo de pensión activo en Consultora DH.',
            ];
        }

        if ($ccfEnabled && ! $hasCcf) {
            $warnings[] = [
                'field' => 'ccf_enabled',
                'message' => 'El cliente tiene CCF habilitada pero no registra una caja de compensación activa en Consultora DH.',
            ];
        }

        if ($profile?->ibc_cop !== null && $profile->ibc_cop > 0 && $profile->ibc_cop < self::DEFAULT_MIN_IBC_COP) {
            $warnings[] = [
                'field' => 'ibc_cop',
                'message' => sprintf(
                    'El IBC ($%s) es inferior al valor base de referencia actual en Samuel ($%s). Verifica si corresponde a cotización por días o SMMLV.',
                    number_format($profile->ibc_cop, 0, ',', '.'),
                    number_format(self::DEFAULT_MIN_IBC_COP, 0, ',', '.'),
                ),
            ];
        }

        $totalChecks = max(1, count($required));
        $completionPct = (int) round(($passed / $totalChecks) * 100);

        return [
            'mode' => $mode,
            'ready' => $missing === [],
            'completion_pct' => $completionPct,
            'missing' => $missing,
            'warnings' => $warnings,
            'sanitized_preview' => [
                'afda_id_tipo_identificacion' => self::mapDocumentTypeToSamuelId($client->document_type),
                'afda_numeroidentificacion' => $docNumber,
                'afda_primernombre' => $firstName,
                'afda_segundonombre' => self::sanitizeName($profile?->second_name ?: $split['second_name']),
                'afda_primerapellido' => $firstLastName,
                'afda_segundoapellido' => self::sanitizeName($profile?->second_last_name ?: $split['second_last_name']),
                'afda_direccion' => $sanitizedAddress,
                'afda_celular' => $cellPhone,
                'afda_observacion' => self::truncateObservation($profile?->notes),
            ],
        ];
    }
}
