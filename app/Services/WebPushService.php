<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendWebPushNotification;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Integrations\IntegrationConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription as WebPushSubscription;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    /**
     * What the push service said, in the only terms the interface may show.
     *
     * `accepted` means the push service took the message; it does not mean a
     * person saw it. `displayed` and `dismissed` are recorded by the device
     * through the signed links, never inferred here.
     */
    public const OUTCOME_ACCEPTED = 'accepted';

    public const OUTCOME_REJECTED = 'rejected';

    public const OUTCOME_TEMPORARY = 'temporary';

    public const OUTCOME_UNKNOWN = 'unknown';

    public const OUTCOME_NOT_CONFIGURED = 'not_configured';

    public const OUTCOME_NO_SUBSCRIPTIONS = 'no_subscriptions';

    /**
     * How long the signed acknowledgement and dismissal links stay valid.
     *
     * Long enough for a notification that sat on a lock screen overnight, short
     * enough that a leaked payload is not a permanent capability. The link is
     * the authorisation: it is signed for one task and one employee.
     */
    private const ACTION_LINK_TTL_DAYS = 2;

    /**
     * Built on first use, not in the constructor.
     *
     * `new WebPushService` is also how the subscription eligibility is read
     * (`activeSubscriptions`), and that question has nothing to do with VAPID:
     * asking "which devices would be written to" must not require a key pair.
     */
    private ?WebPush $webPush = null;

    public function __construct(private readonly ?IntegrationConfig $integrations = null) {}

    private function configuration(): IntegrationConfig
    {
        return $this->integrations ?? app(IntegrationConfig::class);
    }

    private function client(): ?WebPush
    {
        if ($this->webPush !== null) {
            return $this->webPush;
        }

        $config = $this->configuration();

        $publicKey = $config->vapidPublicKey();
        $privateKey = $config->vapidPrivateKey();

        if ($publicKey === null || $privateKey === null) {
            return null;
        }

        return $this->webPush = new WebPush([
            'VAPID' => [
                'subject' => $config->vapidSubject(),
                'publicKey' => $publicKey,
                'privateKey' => $privateKey,
            ],
        ]);
    }

    public function configured(): bool
    {
        return $this->configuration()->vapidConfigured();
    }

    public function sendNotification(User $user, string $title, string $body, array $data = []): void
    {
        $data['user_id'] = $user->id;
        $type = is_string($data['type'] ?? null) ? $data['type'] : null;
        $category = is_string($data['category'] ?? null) ? $data['category'] : $this->inferCategory($type);

        if ($type !== 'push_test') {
            if (! $user->allowsPushCategory($category)) {
                return;
            }

            $bypassQuiet = (bool) ($data['bypass_quiet_hours'] ?? false) || $type === 'sla_breach';
            if (! $bypassQuiet && $user->isInPushQuietHours()) {
                return;
            }
        }

        // Only operational task reminders carry signed reminder action links.
        if ($type === 'task_reminder' && isset($data['task_id'])) {
            $routeParams = ['task' => (int) $data['task_id'], 'user' => $user->id];
            $expires = now()->addDays(self::ACTION_LINK_TTL_DAYS);

            $data['ack_url'] = URL::temporarySignedRoute('api.push.reminders.ack', $expires, $routeParams);
            $data['dismiss_url'] = URL::temporarySignedRoute('api.push.reminders.dismiss', $expires, $routeParams);
            $data['snooze_url'] = URL::temporarySignedRoute('api.push.reminders.snooze', $expires, [...$routeParams, 'minutes' => 15]);
            $data['complete_url'] = URL::temporarySignedRoute('api.push.reminders.complete', $expires, $routeParams);
        }

        // Support alerts carry a signed quick "Marcar leído" action.
        if (in_array($type, ['support_message', 'support_assigned', 'sla_warning', 'sla_breach', 'portal_support_reply'], true)
            && isset($data['conversation_id'])) {
            $data['mark_read_url'] = URL::temporarySignedRoute(
                'api.push.support.read',
                now()->addDays(self::ACTION_LINK_TTL_DAYS),
                ['conversation' => (int) $data['conversation_id'], 'user' => $user->id],
            );
        }

        // Lock-screen privacy mode: redact titles/subjects when user opted in.
        if ($type !== 'push_test' && $user->prefersPrivatePush()) {
            $title = is_string($data['private_title'] ?? null) && $data['private_title'] !== ''
                ? $data['private_title']
                : $this->defaultPrivateTitle($category);
            $body = is_string($data['private_body'] ?? null) && $data['private_body'] !== ''
                ? $data['private_body']
                : 'Tienes una nueva actualización en Consultora DH. Toca para ver los detalles.';
        }

        $subscriptions = $this->activeSubscriptions($user);

        if ($subscriptions->isEmpty()) {
            return;
        }

        if ($subscriptions->count() === 1) {
            $this->sendToSubscription($subscriptions->first(), $title, $body, $data);

            return;
        }

        $client = $this->client();

        if ($client === null) {
            return;
        }

        $payload = $this->payload($title, $body, $data);
        $options = $this->deliveryOptions($data);
        $byEndpoint = [];

        foreach ($subscriptions as $subscription) {
            try {
                $endpoint = decrypt($subscription->endpoint);
                $byEndpoint[$endpoint] = $subscription;

                $client->queueNotification(
                    WebPushSubscription::create([
                        'endpoint' => $endpoint,
                        'publicKey' => decrypt($subscription->p256dh),
                        'authToken' => decrypt($subscription->auth),
                    ]),
                    $payload,
                    $options,
                );
            } catch (\Throwable $e) {
                Log::error('Web Push queue failed', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'error_class' => $e::class,
                ]);
            }
        }

        try {
            foreach ($client->flush() as $sent) {
                if (! $sent instanceof MessageSentReport) {
                    continue;
                }

                $endpoint = $sent->getEndpoint();
                $subscription = $byEndpoint[$endpoint] ?? null;

                if ($subscription !== null) {
                    $this->classify($subscription, $sent);
                }
            }
        } catch (\Throwable $e) {
            Log::error('Web Push batch flush failed', [
                'user_id' => $user->id,
                'error_class' => $e::class,
            ]);
        }
    }

    /**
     * The subscriptions this person can still be reached on.
     *
     * A subscription the push service has told us is gone is skipped forever
     * rather than retried.
     *
     * @return Collection<int, PushSubscription>
     */
    public function activeSubscriptions(User $user)
    {
        return PushSubscription::where('user_id', $user->id)
            ->whereNull('failed_at')
            ->get();
    }

    /**
     * Send to one device and report what the push service answered.
     *
     * @return array{outcome: string, http_status: int|null, detail: string, subscription_id: int}
     */
    public function sendToSubscription(PushSubscription $subscription, string $title, string $body, array $data = []): array
    {
        $client = $this->client();

        if ($client === null) {
            return $this->result($subscription, self::OUTCOME_NOT_CONFIGURED, null, 'VAPID no está configurado.');
        }

        try {
            $webPushSubscription = WebPushSubscription::create([
                'endpoint' => decrypt($subscription->endpoint),
                'publicKey' => decrypt($subscription->p256dh),
                'authToken' => decrypt($subscription->auth),
            ]);

            $client->queueNotification(
                $webPushSubscription,
                $this->payload($title, $body, $data),
                $this->deliveryOptions($data),
            );

            $report = null;

            // `flush()` is a generator in web-push v11. Iterating it is what
            // actually performs the request; calling it without a loop sent
            // nothing and reported nothing.
            foreach ($client->flush() as $sent) {
                if ($sent instanceof MessageSentReport) {
                    $report = $sent;
                }
            }

            if ($report === null) {
                return $this->result($subscription, self::OUTCOME_UNKNOWN, null, 'El servicio Push no devolvió un resultado.');
            }

            return $this->classify($subscription, $report);
        } catch (\Throwable $e) {
            Log::error('Web Push failed', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'error_class' => $e::class,
            ]);

            return $this->result($subscription, self::OUTCOME_UNKNOWN, null, 'No se pudo completar la entrega.');
        }
    }

    /**
     * Send a real test message and answer with the classified result.
     *
     * @return array{outcome: string, http_status: int|null, detail: string, subscription_id: int}
     */
    public function sendTest(PushSubscription $subscription, string $title, string $body): array
    {
        return $this->sendToSubscription($subscription, $title, $body, [
            'type' => 'push_test',
            'tag' => 'push-test-'.$subscription->id,
            'renotify' => true,
            'require_interaction' => false,
            'urgency' => 'high',
            'ttl' => 300,
            'url' => '/settings/notifications',
            'actions' => [
                ['action' => 'open', 'title' => 'Abrir ajustes'],
                ['action' => 'dismiss', 'title' => 'Entendido'],
            ],
        ]);
    }

    public function sendToAllStaff(string $title, string $body, array $data = []): void
    {
        $staffIds = User::query()
            ->where('account_type', 'staff')
            ->where('status', 'active')
            ->pluck('id');

        foreach ($staffIds as $userId) {
            SendWebPushNotification::dispatch((int) $userId, $title, $body, $data);
        }
    }

    private function inferCategory(?string $type): ?string
    {
        return match ($type) {
            'task_reminder', 'task_assigned' => 'tasks',
            'support_message', 'support_assigned', 'sla_warning', 'sla_breach', 'portal_support_reply' => 'support',
            'document_uploaded', 'document_requested', 'document_reviewed', 'profile_update_request', 'portal_profile_reviewed' => 'documents',
            'report_ready', 'ai_task_completed' => 'reports_ai',
            'automation_alert', 'import_ready' => 'system',
            default => null,
        };
    }

    private function defaultPrivateTitle(?string $category): string
    {
        return match ($category) {
            'tasks' => 'Recordatorio de tarea · Consultora DH',
            'support' => 'Actualización en soporte · Consultora DH',
            'documents' => 'Actividad en documentos · Consultora DH',
            'reports_ai' => 'Resultado disponible · Consultora DH',
            'system' => 'Alerta del sistema · Consultora DH',
            default => 'Nuevo aviso · Consultora DH',
        };
    }

    /**
     * @return list<int>
     */
    private function vibratePattern(?string $type): array
    {
        return match ($type) {
            'sla_breach' => [250, 100, 250, 100, 250],
            'task_reminder', 'sla_warning', 'support_message', 'support_assigned', 'portal_support_reply' => [180, 80, 180],
            default => [120],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{TTL: int, urgency: string}
     */
    private function deliveryOptions(array $data): array
    {
        $type = is_string($data['type'] ?? null) ? $data['type'] : null;
        $isUrgent = in_array($type, ['task_reminder', 'sla_breach', 'sla_warning', 'support_message', 'portal_support_reply', 'push_test'], true);

        $ttl = is_int($data['ttl'] ?? null)
            ? max(60, min(2419200, $data['ttl']))
            : ($isUrgent ? 3600 : 86400);

        $urgency = is_string($data['urgency'] ?? null) && in_array($data['urgency'], ['very-low', 'low', 'normal', 'high'], true)
            ? $data['urgency']
            : ($isUrgent ? 'high' : 'normal');

        return [
            'TTL' => $ttl,
            'urgency' => $urgency,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function payload(string $title, string $body, array $data): string
    {
        $type = is_string($data['type'] ?? null) ? $data['type'] : null;
        $hasSnooze = isset($data['snooze_url']) && is_string($data['snooze_url']) && $data['snooze_url'] !== '';
        $hasComplete = isset($data['complete_url']) && is_string($data['complete_url']) && $data['complete_url'] !== '';
        $hasMarkRead = isset($data['mark_read_url']) && is_string($data['mark_read_url']) && $data['mark_read_url'] !== '';
        $hasDismiss = isset($data['dismiss_url']) && is_string($data['dismiss_url']) && $data['dismiss_url'] !== '';

        $tag = is_string($data['tag'] ?? null) && $data['tag'] !== ''
            ? $data['tag']
            : match ($type) {
                'task_reminder', 'task_assigned' => isset($data['task_id']) ? 'task-'.(int) $data['task_id'] : null,
                'ai_task_completed' => isset($data['ai_task_id']) ? 'ai-task-'.(int) $data['ai_task_id'] : null,
                'support_message', 'support_assigned', 'sla_breach', 'sla_warning', 'portal_support_reply' => isset($data['conversation_id']) ? 'support-conv-'.(int) $data['conversation_id'] : null,
                'report_ready' => isset($data['generated_report_id']) ? 'report-ready-'.(int) $data['generated_report_id'] : null,
                'import_ready' => isset($data['import_id']) ? 'import-'.(int) $data['import_id'] : null,
                default => null,
            };

        $requireInteraction = array_key_exists('require_interaction', $data)
            ? (bool) $data['require_interaction']
            : in_array($type, ['task_reminder', 'sla_breach'], true);

        $renotify = array_key_exists('renotify', $data)
            ? (bool) $data['renotify']
            : ($tag !== null && in_array($type, ['task_reminder', 'sla_breach', 'sla_warning', 'support_message', 'portal_support_reply', 'push_test'], true));

        if (is_array($data['actions'] ?? null) && $data['actions'] !== []) {
            $actions = $data['actions'];
        } elseif ($hasSnooze && $hasComplete) {
            $actions = [
                ['action' => 'snooze', 'title' => 'Posponer 15m'],
                ['action' => 'complete', 'title' => 'Completar'],
            ];
        } elseif ($hasMarkRead) {
            $actions = [
                ['action' => 'open', 'title' => 'Abrir chat'],
                ['action' => 'mark_read', 'title' => 'Marcar leído'],
            ];
        } elseif ($hasDismiss) {
            $actions = [
                ['action' => 'open', 'title' => 'Ver'],
                ['action' => 'dismiss', 'title' => 'Descartar'],
            ];
        } else {
            $openTitle = match ($type) {
                'document_uploaded', 'document_requested', 'document_reviewed', 'profile_update_request', 'portal_profile_reviewed' => 'Revisar ahora',
                'report_ready', 'ai_task_completed' => 'Ver resultado',
                'task_assigned' => 'Ver tarea',
                'import_ready' => 'Abrir importación',
                'automation_alert' => 'Ver ejecución',
                default => 'Abrir',
            };
            $actions = [['action' => 'open', 'title' => $openTitle]];
        }

        return (string) json_encode([
            'title' => $title,
            'body' => $body,
            'icon' => '/icons/icon-192x192.png',
            'badge' => '/icons/badge-72x72.png',
            'vibrate' => $this->vibratePattern($type),
            'url' => $data['url'] ?? null,
            'type' => $type,
            'tag' => $tag,
            'renotify' => $renotify,
            'timestamp' => now()->getTimestampMs(),
            'taskId' => $data['task_id'] ?? $data['ai_task_id'] ?? null,
            'ackUrl' => $data['ack_url'] ?? null,
            'dismissUrl' => $data['dismiss_url'] ?? null,
            'snoozeUrl' => $data['snooze_url'] ?? null,
            'completeUrl' => $data['complete_url'] ?? null,
            'markReadUrl' => $data['mark_read_url'] ?? null,
            'actions' => $actions,
            'requireInteraction' => $requireInteraction,
        ]);
    }

    /**
     * Turn one push-service answer into an outcome and a durable state.
     *
     * Only 404 and 410 prove a subscription is gone, so only those retire it.
     * A 429 or a 5xx is temporary and can be retried later. Any other refusal
     * is a rejection of this message, not of the device.
     *
     * @return array{outcome: string, http_status: int|null, detail: string, subscription_id: int}
     */
    private function classify(PushSubscription $subscription, MessageSentReport $report): array
    {
        $status = $report->getResponse()?->getStatusCode();

        if ($report->isSuccess()) {
            $subscription->update(['last_success_at' => now()]);

            return $this->result($subscription, self::OUTCOME_ACCEPTED, $status);
        }

        if ($report->isSubscriptionExpired()) {
            $subscription->update(['failed_at' => now()]);

            return $this->result(
                $subscription,
                self::OUTCOME_REJECTED,
                $status,
                'El servicio Push indicó que la suscripción ya no existe.',
            );
        }

        if ($status === null) {
            return $this->result(
                $subscription,
                self::OUTCOME_UNKNOWN,
                null,
                'No hubo respuesta del servicio Push; no se sabe si el mensaje llegó.',
            );
        }

        if ($status === 429 || $status >= 500) {
            return $this->result(
                $subscription,
                self::OUTCOME_TEMPORARY,
                $status,
                'El servicio Push pidió reintentar más tarde.',
            );
        }

        return $this->result(
            $subscription,
            self::OUTCOME_REJECTED,
            $status,
            'El servicio Push rechazó el mensaje.',
        );
    }

    /**
     * @return array{outcome: string, http_status: int|null, detail: string, subscription_id: int}
     */
    private function result(
        PushSubscription $subscription,
        string $outcome,
        ?int $status,
        ?string $detail = null,
    ): array {
        return [
            'outcome' => $outcome,
            'http_status' => $status,
            'detail' => $detail ?? match ($outcome) {
                self::OUTCOME_ACCEPTED => 'El servicio Push aceptó el mensaje. La visualización solo la confirma el dispositivo.',
                default => 'Sin detalle.',
            },
            'subscription_id' => $subscription->id,
        ];
    }
}
