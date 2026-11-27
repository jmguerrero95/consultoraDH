<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Cached catalog item synchronized from Samuel Empresarial.
 *
 * @property int $id
 * @property string $catalog
 * @property string $external_id
 * @property string|null $code
 * @property string $label
 * @property string|null $parent_id
 * @property bool $active
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $synced_at
 */
#[Fillable([
    'catalog',
    'external_id',
    'code',
    'label',
    'parent_id',
    'active',
    'payload',
    'synced_at',
])]
final class SamuelCatalogItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'payload' => 'array',
            'synced_at' => 'immutable_datetime',
        ];
    }
}
