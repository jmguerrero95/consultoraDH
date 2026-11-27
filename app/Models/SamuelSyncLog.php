<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operational audit and idempotency log for Samuel Empresarial requests.
 *
 * Never stores credentials or raw customer PII payloads.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $operation
 * @property string $endpoint
 * @property string $http_method
 * @property string|null $idempotency_key
 * @property string $status
 * @property int|null $http_status
 * @property int|null $latency_ms
 * @property string|null $error_message
 * @property array<string, mixed>|null $metadata
 */
#[Fillable([
    'user_id',
    'operation',
    'endpoint',
    'http_method',
    'idempotency_key',
    'local_type',
    'local_id',
    'samuel_ref',
    'status',
    'http_status',
    'latency_ms',
    'error_message',
    'metadata',
])]
final class SamuelSyncLog extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'local_id' => 'integer',
            'http_status' => 'integer',
            'latency_ms' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
