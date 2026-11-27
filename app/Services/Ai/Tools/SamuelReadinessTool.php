<?php

declare(strict_types=1);

namespace App\Services\Ai\Tools;

use App\Models\Client;
use App\Models\User;
use App\Services\Samuel\SamuelPayloadSanitizer;

/**
 * Read-only AI tool that audits whether a Consultora DH client has all
 * mandatory fields and valid PILA rules to be submitted to Samuel Empresarial.
 */
final class SamuelReadinessTool extends AbstractAiTool
{
    public function name(): string
    {
        return 'samuel_readiness';
    }

    public function description(): string
    {
        return 'Audita si un cliente de Consultora DH cumple todos los campos obligatorios y reglas PILA/formato (#, -, AFP vs subtipo) para enviarlo a Samuel Empresarial.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'client_id' => ['type' => 'integer', 'description' => 'ID del cliente en Consultora DH.'],
                'mode' => ['type' => 'string', 'enum' => ['affiliation', 'pre_affiliation'], 'description' => 'Tipo de trámite a evaluar (por defecto affiliation).'],
            ],
            'required' => ['client_id'],
        ];
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function validate(array $arguments): array
    {
        $mode = (string) ($arguments['mode'] ?? 'affiliation');

        return [
            'client_id' => $this->requireId($arguments, 'client_id'),
            'mode' => in_array($mode, ['affiliation', 'pre_affiliation'], true) ? $mode : 'affiliation',
        ];
    }

    public function describe(array $arguments): string
    {
        return 'Auditar preparación para Samuel Empresarial del cliente #'.$arguments['client_id'].'.';
    }

    public function execute(array $arguments, User $user): array
    {
        $this->authorize($user, 'samuel.view');
        $this->authorize($user, 'clients.view');

        $client = Client::query()
            ->with(['pilaProfile', 'activeAffiliations.entity', 'samuelMappings'])
            ->find($arguments['client_id']);

        if ($client === null) {
            return ['found' => false, 'message' => 'No existe un cliente con ese identificador.'];
        }

        $mapping = $client->samuelMappings->firstWhere('samuel_entity', 'afiliado');
        $readiness = SamuelPayloadSanitizer::validateAffiliationReadiness(
            $client,
            $client->pilaProfile,
            $client->activeAffiliations,
            (string) $arguments['mode'],
        );

        return [
            'found' => true,
            'client_id' => $client->id,
            'full_name' => $client->fullName(),
            'document' => $client->document_type->value.' '.$client->document_number,
            'linked_in_samuel' => $mapping !== null,
            'samuel_id' => $mapping?->samuel_id,
            'samuel_status' => $mapping?->metadata['samuel_status'] ?? null,
            'readiness' => $readiness,
        ];
    }
}
