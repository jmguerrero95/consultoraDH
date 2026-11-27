<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Users\UserStatus;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

/**
 * An account that can sign in to Consultora DH.
 *
 * Authentication is session based. The browser only ever receives an HttpOnly
 * session cookie, never a bearer token; see docs/SECURITY.md.
 */
#[Fillable(['name', 'email', 'password', 'status', 'email_verified_at', 'account_type', 'client_id', 'notification_preferences'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'notification_preferences' => 'array',
        ];
    }

    /**
     * The effective value of one personal notification preference.
     *
     * Internal and Push notifications keep the behaviour the application had
     * before this setting existed. Telegram task reminders are opt-in: an
     * employee who never opened the screen is not enrolled in a new external
     * channel by a deployment.
     */
    public function notificationPreference(string $channel): bool
    {
        $defaults = [
            'in_app' => true,
            'push' => true,
            'push_tasks' => true,
            'push_support' => true,
            'push_documents' => true,
            'push_reports_ai' => true,
            'push_system' => true,
            'push_privacy_mode' => false,
            'push_quiet_hours_enabled' => false,
            'telegram_task_reminders' => false,
            'telegram_report_ready' => false,
        ];

        $preferences = $this->notification_preferences;

        if (is_array($preferences) && array_key_exists($channel, $preferences)) {
            return (bool) $preferences[$channel];
        }

        return $defaults[$channel] ?? false;
    }

    public function notificationPreferenceString(string $key, string $default): string
    {
        $preferences = $this->notification_preferences;

        if (is_array($preferences) && is_string($preferences[$key] ?? null) && $preferences[$key] !== '') {
            return $preferences[$key];
        }

        return $default;
    }

    public function allowsPushCategory(?string $category = null): bool
    {
        if (! $this->notificationPreference('push')) {
            return false;
        }

        if ($category === null || $category === '') {
            return true;
        }

        $key = match ($category) {
            'tasks' => 'push_tasks',
            'support' => 'push_support',
            'documents' => 'push_documents',
            'reports_ai' => 'push_reports_ai',
            'system' => 'push_system',
            default => null,
        };

        return $key === null ? true : $this->notificationPreference($key);
    }

    public function prefersPrivatePush(): bool
    {
        return $this->notificationPreference('push_privacy_mode');
    }

    public function isInPushQuietHours(?CarbonInterface $now = null): bool
    {
        if (! $this->notificationPreference('push_quiet_hours_enabled')) {
            return false;
        }

        $start = $this->notificationPreferenceString('push_quiet_start', '20:00');
        $end = $this->notificationPreferenceString('push_quiet_end', '07:00');

        if (! preg_match('/^(\d{2}):(\d{2})$/', $start, $sm) || ! preg_match('/^(\d{2}):(\d{2})$/', $end, $em)) {
            return false;
        }

        $tz = config('app.timezone', 'America/Bogota') ?: 'America/Bogota';
        $local = ($now ?? now())->copy()->setTimezone($tz);
        $currentMinutes = ((int) $local->format('H')) * 60 + (int) $local->format('i');
        $startMinutes = ((int) $sm[1]) * 60 + (int) $sm[2];
        $endMinutes = ((int) $em[1]) * 60 + (int) $em[2];

        if ($startMinutes === $endMinutes) {
            return false;
        }

        // Overnight window (e.g. 20:00 -> 07:00)
        if ($startMinutes > $endMinutes) {
            return $currentMinutes >= $startMinutes || $currentMinutes < $endMinutes;
        }

        // Same-day window (e.g. 12:00 -> 14:00)
        return $currentMinutes >= $startMinutes && $currentMinutes < $endMinutes;
    }

    /**
     * @return array<string, bool|string>
     */
    public function notificationPreferenceMap(): array
    {
        return [
            'in_app' => $this->notificationPreference('in_app'),
            'push' => $this->notificationPreference('push'),
            'push_tasks' => $this->notificationPreference('push_tasks'),
            'push_support' => $this->notificationPreference('push_support'),
            'push_documents' => $this->notificationPreference('push_documents'),
            'push_reports_ai' => $this->notificationPreference('push_reports_ai'),
            'push_system' => $this->notificationPreference('push_system'),
            'push_privacy_mode' => $this->notificationPreference('push_privacy_mode'),
            'push_quiet_hours_enabled' => $this->notificationPreference('push_quiet_hours_enabled'),
            'push_quiet_start' => $this->notificationPreferenceString('push_quiet_start', '20:00'),
            'push_quiet_end' => $this->notificationPreferenceString('push_quiet_end', '07:00'),
            'telegram_task_reminders' => $this->notificationPreference('telegram_task_reminders'),
            'telegram_report_ready' => $this->notificationPreference('telegram_report_ready'),
        ];
    }

    /**
     * The private Telegram chats bound to this employee.
     *
     * A personal destination is one this employee established with a one-time
     * code, not an administrative channel somebody else created.
     */
    public function telegramEndpoints(): HasMany
    {
        return $this->hasMany(TelegramEndpoint::class, 'user_id');
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class, 'user_id');
    }

    /**
     * Normalise the address on the way in.
     *
     * Combined with the unique index on `users.email` this guarantees that
     * "Admin@Example.com" and "admin@example.com" can never both exist.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value === null
                ? null
                : mb_strtolower(trim($value)),
        );
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Initials for the interface avatar, derived from the display name.
     */
    public function initials(): string
    {
        $parts = preg_split('/\s+/u', trim($this->name)) ?: [];

        $letters = '';

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $letters .= mb_substr($part, 0, 1);

            if (mb_strlen($letters) === 2) {
                break;
            }
        }

        return mb_strtoupper($letters === '' ? '?' : $letters);
    }

    /**
     * The highest ranked role, used for the "current role" label.
     */
    public function primaryRoleName(): ?string
    {
        return $this->getRoleNames()->first();
    }

    /**
     * @return HasMany<AuditEvent, $this>
     */
    public function auditEvents(): HasMany
    {
        return $this->hasMany(AuditEvent::class);
    }

    /**
     * The files this person attached to the assistant.
     *
     * Scoped by owner at the relation rather than at each call site, so a query
     * that forgets the owner is visibly missing a filter rather than quietly
     * returning everyone's documents.
     *
     * @return HasMany<AiAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(AiAttachment::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', UserStatus::Active);
    }
}
