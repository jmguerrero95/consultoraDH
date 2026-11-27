<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Bridge mapping between a Consultora DH local record and a Samuel Empresarial ID.
 *
 * @property int $id
 * @property string $local_type
 * @property int $local_id
 * @property string $samuel_entity
 * @property string $samuel_id
 * @property string|null $samuel_code
 * @property string|null $samuel_label
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $last_synced_at
 */
#[Fillable([
    'local_type',
    'local_id',
    'samuel_entity',
    'samuel_id',
    'samuel_code',
    'samuel_label',
    'metadata',
    'last_synced_at',
    'synced_by',
])]
final class SamuelEntityMapping extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'local_id' => 'integer',
            'metadata' => 'array',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function syncer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'synced_by');
    }
}
