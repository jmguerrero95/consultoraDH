<?php

declare(strict_types=1);

namespace App\Services\Ai\Tools;

use App\Domain\Ai\AiToolRejected;
use App\Models\User;
use App\Services\Samuel\SamuelLookupService;

/**
 * Read-only AI tool to inspect a person's status across Consultora DH and
 * Samuel Empresarial (active, pre-affiliated, retired, receipts and BDUA/RUAF).
 */
final class SamuelLookupTool extends AbstractAiTool
{
    public function __construct(
        private readonly SamuelLookupService $lookup,
    ) {}

    public function name(): string
    {
        return 'samuel_lookup';
    }

    public function description(): string
    {
        return 'Consulta en solo lectura el estado de una cédula simultáneamente en Consultora DH y en Samuel Empresarial (afiliación, diferencias, recibos y BDUA/RUAF opcional).';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'document_number' => ['type' => 'string', 'description' => 'Número de identificación (solo dígitos o formato estándar).'],
                'document_type' => ['type' => 'string', 'description' => 'Tipo de documento (CC, CE, TI, PPT, PASSPORT). Por defecto CC.'],
                'include_bdua' => ['type' => 'boolean', 'description' => 'Si true, incluye consulta externa BDUA/RUAF y subtipo PILA.'],
            ],
            'required' => ['document_number'],
        ];
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function validate(array $arguments): array
    {
        $doc = trim((string) ($arguments['document_number'] ?? ''));
        if (strlen($doc) < 4) {
            throw new AiToolRejected('El parámetro document_number debe tener al menos 4 caracteres.');
        }

        return [
            'document_number' => $doc,
            'document_type' => strtoupper(trim((string) ($arguments['document_type'] ?? 'CC'))),
            'include_bdua' => (bool) ($arguments['include_bdua'] ?? false),
        ];
    }

    public function describe(array $arguments): string
    {
        return 'Consultar la identificación '.$arguments['document_number'].' en Consultora DH y Samuel Empresarial.';
    }

    public function execute(array $arguments, User $user): array
    {
        $this->authorize($user, 'samuel.view');

        return $this->lookup->lookupByDocument(
            rawDocumentNumber: (string) $arguments['document_number'],
            documentTypeCode: (string) $arguments['document_type'],
            includeBdua: (bool) $arguments['include_bdua'],
            actor: $user,
        );
    }
}
