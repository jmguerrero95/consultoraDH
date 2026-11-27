<?php

declare(strict_types=1);

namespace App\Services\Samuel;

/**
 * Immutable authenticated Samuel Empresarial session metadata.
 */
final readonly class SamuelSession
{
    public function __construct(
        public int $aliadaId,
        public int $loginId,
        public string $usuario,
        public string $nombreCompleto,
        public string $empresaAliada,
        public string $codigoAliada,
        public string $tipoUsuario,
        public ?string $phpSessionId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'aliada_id' => $this->aliadaId,
            'login_id' => $this->loginId,
            'usuario' => $this->usuario,
            'nombre_completo' => $this->nombreCompleto,
            'empresa_aliada' => $this->empresaAliada,
            'codigo_aliada' => $this->codigoAliada,
            'tipo_usuario' => $this->tipoUsuario,
            'php_session_id' => $this->phpSessionId,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            aliadaId: (int) ($data['aliada_id'] ?? 0),
            loginId: (int) ($data['login_id'] ?? 0),
            usuario: (string) ($data['usuario'] ?? ''),
            nombreCompleto: (string) ($data['nombre_completo'] ?? ''),
            empresaAliada: (string) ($data['empresa_aliada'] ?? ''),
            codigoAliada: (string) ($data['codigo_aliada'] ?? ''),
            tipoUsuario: (string) ($data['tipo_usuario'] ?? ''),
            phpSessionId: isset($data['php_session_id']) && is_string($data['php_session_id']) && $data['php_session_id'] !== ''
                ? $data['php_session_id']
                : null,
        );
    }
}
