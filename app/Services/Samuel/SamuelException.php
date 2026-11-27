<?php

declare(strict_types=1);

namespace App\Services\Samuel;

use RuntimeException;
use Throwable;

/**
 * Typed operational error raised when communicating with Samuel Empresarial.
 */
final class SamuelException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $endpoint = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $isAuthError = false,
        public readonly bool $isConfigurationError = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }
}
