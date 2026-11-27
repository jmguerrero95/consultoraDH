<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationRule extends Model
{
    use HasFactory;

    protected $table = 'automation_rules';

    protected $fillable = [
        'name',
        'description',
        'active',
        'trigger_type',
        'trigger_config',
        'condition_config',
        'owner_user_id',
        'revision',
        'activated_at',
        'next_run_at',
        'last_run_at',
    ];

    protected $casts = [
        'active' => 'boolean',
        'trigger_config' => 'array',
        'condition_config' => 'array',
        'revision' => 'integer',
        'activated_at' => 'datetime',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(AutomationAction::class, 'automation_rule_id')->orderBy('position');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class, 'automation_rule_id');
    }

    public function cursors(): HasMany
    {
        return $this->hasMany(AutomationRuleCursor::class, 'automation_rule_id');
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function activate(): void
    {
        $this->active = true;
        $this->activated_at = now();

        if ($this->trigger_type === 'schedule' && $this->next_run_at === null) {
            $this->next_run_at = $this->calculateNextRun(now());
        }

        $this->save();
    }

    public function calculateNextRun(?Carbon $from = null): ?Carbon
    {
        $from = ($from ?? now())->copy()->setTimezone(config('app.timezone'));
        $config = $this->trigger_config ?? [];
        $frequency = (string) ($config['frequency'] ?? 'daily');
        $time = (string) ($config['time'] ?? '00:00');

        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $matches)) {
            $hour = 0;
            $minute = 0;
        } else {
            $hour = (int) $matches[1];
            $minute = (int) $matches[2];
        }

        $next = $from->copy()->setTime($hour, $minute, 0);

        switch ($frequency) {
            case 'daily':
                if ($next->lte($from)) {
                    $next->addDay();
                }
                break;
            case 'weekly':
                $dayOfWeek = max(0, min(6, (int) ($config['day_of_week'] ?? 0)));
                $next->dayOfWeek = $dayOfWeek;
                if ($next->lte($from)) {
                    $next->addWeek();
                }
                break;
            case 'monthly':
                $dayOfMonth = max(1, min(31, (int) ($config['day_of_month'] ?? 1)));
                $next->day = min($dayOfMonth, $next->daysInMonth);
                if ($next->lte($from)) {
                    $next->addMonthNoOverflow();
                    $next->day = min($dayOfMonth, $next->daysInMonth);
                }
                break;
        }

        return $next;
    }

    public function deactivate(): void
    {
        $this->active = false;
        $this->save();
    }
}
