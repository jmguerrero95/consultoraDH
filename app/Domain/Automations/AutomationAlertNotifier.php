<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use App\Domain\Users\UserStatus;
use App\Jobs\SendWebPushNotification;
use App\Models\AutomationRun;
use App\Models\User;
use App\Services\Telegram\TelegramNotifier;

/**
 * Announces a failed or blocked automation run to the subscribed destinations.
 *
 * The alert is about an internal rule and its outcome. It carries the rule's
 * name, the run id and the state — not the payload the rule was processing, and
 * not the client record it touched.
 */
final class AutomationAlertNotifier
{
    public function __construct(private readonly TelegramNotifier $telegram) {}

    public function runFinished(AutomationRun $run, string $status): void
    {
        if (! in_array($status, ['partial', 'blocked'], true)) {
            return;
        }

        $ruleName = $run->rule?->name ?? 'Regla sin nombre';
        $safeRuleName = htmlspecialchars($ruleName, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $statusLabel = $status === 'blocked' ? 'bloqueada' : 'parcial';

        $appUrl = rtrim((string) config('app.url'), '/');
        $replyMarkup = str_starts_with($appUrl, 'https://')
            ? ['inline_keyboard' => [[['text' => '🔗 Abrir automatizaciones', 'url' => $appUrl.'/automatizaciones']]]]
            : null;

        $this->telegram->notifyEvent(
            'automation_alert',
            "⚠️ <b>Alerta de automatización</b>\n\nLa regla «{$safeRuleName}» terminó como <b>{$statusLabel}</b>.\nEjecución #{$run->id}.",
            null,
            'automation-run:'.$run->id.':'.$status,
            $replyMarkup,
        );

        $recipients = User::query()
            ->where('account_type', 'staff')
            ->where('status', UserStatus::Active->value)
            ->get()
            ->filter(fn (User $u): bool => $u->can('automations.view') && $u->allowsPushCategory('system'));

        foreach ($recipients as $recipient) {
            SendWebPushNotification::dispatch(
                (int) $recipient->id,
                'Alerta de automatización',
                "La regla «{$ruleName}» terminó {$statusLabel} (Ejecución #{$run->id}).",
                [
                    'type' => 'automation_alert',
                    'category' => 'system',
                    'tag' => 'automation-run-'.(int) $run->id,
                    'url' => '/automatizaciones',
                    'private_title' => 'Alerta de automatización · Consultora DH',
                    'private_body' => 'Una regla automática requiere revisión.',
                ],
            );
        }
    }
}
