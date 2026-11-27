<?php

declare(strict_types=1);

namespace App\Domain\Support\Listeners;

use App\Domain\Support\Events\SupportSlaEventEmitted;
use App\Jobs\SendWebPushNotification;
use App\Mail\SupportSlaEscalationEmail;
use App\Models\SupportConversation;
use App\Models\SupportSlaEvent;
use App\Models\User;
use App\Notifications\SupportSlaNotification;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Support\Facades\Mail;

class EscalateSupportSla
{
    public function __construct(private readonly ?TelegramNotifier $telegram = null) {}

    public function handle(SupportSlaEventEmitted $event): void
    {
        $slaEvent = $event->slaEvent;
        $conversation = $slaEvent->conversation;

        if (! $conversation) {
            return;
        }

        // Escalate based on level
        if ($slaEvent->level === 'breach') {
            $this->escalateBreach($slaEvent, $conversation);
        } elseif ($slaEvent->level === 'warning') {
            $this->escalateWarning($slaEvent, $conversation);
        }
    }

    private function escalateBreach(SupportSlaEvent $slaEvent, SupportConversation $conversation): void
    {
        $queue = $conversation->queue;

        // The escalation recipient is resolved once. Looking the user up inside
        // each block, as this did, meant every later block re-read the row and
        // silently operated on its own undefined copy when the first guard had
        // not run.
        $escalationUser = $queue && $queue->escalation_user_id
            ? User::find($queue->escalation_user_id)
            : null;

        // 1. Internal notification to escalation staff
        if ($escalationUser && $escalationUser->status->value === 'active') {
            $breachMessage = $this->buildBreachMessage($slaEvent, $conversation);

            $escalationUser->notify(new SupportSlaNotification(
                'Incumplimiento SLA',
                $breachMessage,
                [
                    'type' => 'sla_breach',
                    'conversation_id' => $conversation->id,
                    'metric' => $slaEvent->metric,
                    'level' => 'breach',
                    'url' => "/soporte/{$conversation->id}",
                ],
            ));

            // 2. Email to escalation staff (if configured and active user has email)
            if ($escalationUser->email) {
                Mail::to($escalationUser->email)->queue(new SupportSlaEscalationEmail(
                    "Incumplimiento SLA — Conversación #{$conversation->id}",
                    $breachMessage,
                ));
            }

            // 3. Web Push escalation (no client PII on lock screen)
            if ($escalationUser->allowsPushCategory('support')) {
                $queueName = $queue?->name ?? 'Soporte';
                $metricLabel = $this->metricLabel($slaEvent->metric);

                SendWebPushNotification::dispatch(
                    (int) $escalationUser->id,
                    "SLA vencido · {$queueName}",
                    "Conversación #{$conversation->id} · {$metricLabel} vencida.\nRequiere atención inmediata.",
                    [
                        'type' => 'sla_breach',
                        'category' => 'support',
                        'conversation_id' => (int) $conversation->id,
                        'tag' => 'support-conv-'.(int) $conversation->id,
                        'require_interaction' => true,
                        'urgency' => 'high',
                        'bypass_quiet_hours' => true,
                        'url' => "/soporte/{$conversation->id}",
                        'private_title' => 'Alerta crítica de SLA · Soporte',
                        'private_body' => "La conversación #{$conversation->id} superó el tiempo de SLA.",
                    ],
                );
            }
        }

        // 4. Telegram escalation if enabled
        if ($queue && $queue->telegram_escalation_enabled) {
            $this->sendTelegramEscalation($slaEvent, $conversation);
        }
    }

    private function escalateWarning(SupportSlaEvent $slaEvent, SupportConversation $conversation): void
    {
        // For warnings, only send internal notification to assigned staff
        if ($conversation->assigned_to_user_id) {
            $assignee = User::find($conversation->assigned_to_user_id);
            if ($assignee && $assignee->status->value === 'active') {
                $assignee->notify(new SupportSlaNotification(
                    'Advertencia SLA',
                    $this->buildWarningMessage($slaEvent, $conversation),
                    [
                        'type' => 'sla_warning',
                        'conversation_id' => $conversation->id,
                        'metric' => $slaEvent->metric,
                        'level' => 'warning',
                        'url' => "/soporte/{$conversation->id}",
                    ],
                ));

                if ($assignee->allowsPushCategory('support')) {
                    $queueName = $conversation->queue?->name ?? 'Soporte';
                    $metricLabel = $this->metricLabel($slaEvent->metric);

                    SendWebPushNotification::dispatch(
                        (int) $assignee->id,
                        "SLA próximo a vencer · {$queueName}",
                        "Conversación #{$conversation->id} · {$metricLabel} por vencer.",
                        [
                            'type' => 'sla_warning',
                            'category' => 'support',
                            'conversation_id' => (int) $conversation->id,
                            'tag' => 'support-conv-'.(int) $conversation->id,
                            'require_interaction' => false,
                            'urgency' => 'high',
                            'url' => "/soporte/{$conversation->id}",
                            'private_title' => 'Advertencia de SLA · Soporte',
                            'private_body' => "La conversación #{$conversation->id} está próxima a vencer su SLA.",
                        ],
                    );
                }
            }
        }
    }

    private function metricLabel(string $metric): string
    {
        return match ($metric) {
            'first_response' => 'Primera respuesta',
            'next_response' => 'Siguiente respuesta',
            'resolution' => 'Resolución',
            default => $metric,
        };
    }

    private function buildBreachMessage(SupportSlaEvent $slaEvent, SupportConversation $conversation): string
    {
        $metricLabels = [
            'first_response' => 'Primera respuesta',
            'next_response' => 'Siguiente respuesta',
            'resolution' => 'Resolución',
        ];

        $metricLabel = $metricLabels[$slaEvent->metric] ?? $slaEvent->metric;
        $dueAt = $slaEvent->due_at?->format('d/m/Y H:i') ?? 'desconocido';

        return "Incumplimiento de SLA: {$metricLabel} vencida el {$dueAt}.\nConversación: {$conversation->subject} (#{$conversation->id})";
    }

    private function buildWarningMessage(SupportSlaEvent $slaEvent, SupportConversation $conversation): string
    {
        $metricLabels = [
            'first_response' => 'Primera respuesta',
            'next_response' => 'Siguiente respuesta',
            'resolution' => 'Resolución',
        ];

        $metricLabel = $metricLabels[$slaEvent->metric] ?? $slaEvent->metric;
        $dueAt = $slaEvent->due_at?->format('d/m/Y H:i') ?? 'desconocido';

        return "Advertencia SLA: {$metricLabel} por vencer el {$dueAt}.\nConversación: {$conversation->subject} (#{$conversation->id})";
    }

    private function sendTelegramEscalation(SupportSlaEvent $slaEvent, SupportConversation $conversation): void
    {
        $appUrl = rtrim((string) config('app.url'), '/');
        $url = $appUrl."/soporte/{$conversation->id}";
        $message = "🚨 <b>Incumplimiento SLA</b>\n\n".
            e($this->buildBreachMessage($slaEvent, $conversation)).
            "\n\n<a href=\"".e($url).'">Ver conversación</a>';

        $replyMarkup = str_starts_with($appUrl, 'https://')
            ? ['inline_keyboard' => [[['text' => '🔗 Abrir conversación', 'url' => $url]]]]
            : null;

        ($this->telegram ?? app(TelegramNotifier::class))->notifyEvent(
            'support_sla_breach',
            $message,
            (int) $conversation->id,
            'sla:'.(int) $slaEvent->id,
            $replyMarkup,
        );
    }
}
