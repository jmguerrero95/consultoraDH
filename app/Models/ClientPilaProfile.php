<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Extended PILA / Samuel Empresarial profile for a Consultora DH client.
 *
 * Kept 1:1 apart from `clients` so standard portfolio intake stays lean while
 * Samuel-specific mandatory fields (dates, sex, split names, DANE codes, PILA
 * cotizante/subtipo, IBC, beneficiaries) are preserved cleanly and validated
 * strictly only when submitting to Samuel.
 *
 * @property int $id
 * @property int $client_id
 * @property Carbon|null $birth_date
 * @property Carbon|null $document_expedition_date
 * @property int|null $ibc_cop
 * @property int|null $admin_fee_cop
 * @property int|null $arl_risk_class
 * @property bool $eps_enabled
 * @property bool $afp_enabled
 * @property bool $ccf_enabled
 * @property array<int, array<string, mixed>>|null $beneficiaries
 * @property array<int, array<string, mixed>>|null $additional_services
 */
#[Fillable([
    'client_id',
    'first_name',
    'second_name',
    'first_last_name',
    'second_last_name',
    'birth_date',
    'document_expedition_date',
    'sex_code',
    'neighborhood',
    'landline_phone',
    'department_code',
    'city_code',
    'emergency_contact_name',
    'emergency_contact_phone',
    'emergency_contact_cell',
    'pila_cotizante_type',
    'pila_subtipo_cotizante',
    'ibc_cop',
    'admin_fee_cop',
    'billing_period_type',
    'samuel_plan_id',
    'samuel_planilla_company_id',
    'samuel_client_tercero_id',
    'samuel_advisor_tercero_id',
    'arl_insurer_code',
    'arl_risk_class',
    'eps_enabled',
    'afp_enabled',
    'ccf_enabled',
    'job_title',
    'job_cargo_id',
    'notes',
    'beneficiaries',
    'additional_services',
    'updated_by',
])]
final class ClientPilaProfile extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'document_expedition_date' => 'date',
            'ibc_cop' => 'integer',
            'admin_fee_cop' => 'integer',
            'samuel_plan_id' => 'integer',
            'samuel_planilla_company_id' => 'integer',
            'samuel_client_tercero_id' => 'integer',
            'samuel_advisor_tercero_id' => 'integer',
            'arl_risk_class' => 'integer',
            'eps_enabled' => 'boolean',
            'afp_enabled' => 'boolean',
            'ccf_enabled' => 'boolean',
            'beneficiaries' => 'array',
            'additional_services' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
