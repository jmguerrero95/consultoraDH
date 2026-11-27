<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Audit\AuditAction;
use App\Domain\Audit\AuditRecorder;
use App\Domain\Operations\Actions\CompleteTask;
use App\Domain\Operations\OperationNotApplicable;
use App\Domain\Operations\TaskStatus;
use App\Domain\Support\Actions\MarkConversationRead;
use App\Domain\Users\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\OperationalTask;
use App\Models\PushSubscription;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\Integrations\IntegrationConfig;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Web Push devices and their configuration.
 *
 * ## Two audiences again
 *
 * Every signed-in employee manages their own devices: list, test, revoke. Only
 * `notification_channels.manage` may read every device or change the VAPID
 * pair, because rotating those keys invalidates every subscription in the
 * deployment.
 *
 * ## What a device list may contain
 *
 * A push endpoint is a capability URL: anybody who holds it can send to that
 * browser. The list therefore returns a masked host, a browser label and
 * timestamps, never the endpoint, the `p256dh` key or the auth secret.
 *
 * ## Accepted is not displayed
 *
 * A push service answering 201 only says it took the message. The service
 * worker posts acknowledgement and dismissal back through signed links, and
 * those are the only writer of `reminder_received_at` / `reminder_dismissed_at`.
 * The overview keeps the two apart.
 */
final class PushController extends Controller
{
    public function __construct(
        private readonly IntegrationConfig $integrations,
        private readonly WebPushService $push,
        private readonly AuditRecorder $audit,
    ) {}

    /* ---------------------------------------------------------------------
     | Personal devices
     | ------------------------------------------------------------------ */

    public function vapidPublicKey(Request $request): JsonResponse
    {
        $publicKey = $this->integrations->vapidPublicKey();

        if ($publicKey === null) {
            return response()->json(['message' => 'VAPID no configurado'], 503);
        }

        return response()->json(['public_key' => $publicKey]);
    }

    public function devices(Request $request): JsonResponse
    {
        $devices = PushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (PushSubscription $subscription): array => $this->presentDevice($subscription))
            ->all();

        return response()->json([
            'data' => $devices,
            'configured' => $this->integrations->vapidConfigured(),
            'permission_hint' => 'El navegador solo permite pedir el permiso de notificaciones después de una acción de la persona.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => 'required|string|url',
            'keys' => 'required|array',
            'keys.p256dh' => 'required|string',
            'keys.auth' => 'required|string',
        ]);

        $endpointHash = hash('sha256', $validated['endpoint']);

        // A physical browser push endpoint belongs to one signed-in user at a
        // time: detach it from any previous account that used this same browser.
        PushSubscription::query()
            ->where('endpoint_hash', $endpointHash)
            ->where('user_id', '!=', $request->user()->id)
            ->delete();

        $subscription = PushSubscription::updateOrCreate(
            ['user_id' => $request->user()->id, 'endpoint_hash' => $endpointHash],
            [
                'endpoint' => encrypt($validated['endpoint']),
                'p256dh' => encrypt($validated['keys']['p256dh']),
                'auth' => encrypt($validated['keys']['auth']),
                'user_agent_summary' => $this->shortUserAgent($request->header('User-Agent')),
                'failed_at' => null,
            ]
        );

        return response()->json([
            'id' => $subscription->id,
            'fingerprint' => substr($endpointHash, 0, 16),
        ], 201);
    }

    /**
     * Remove the exact subscription for the caller's current browser by
     * matching its endpoint hash, avoiding ambiguity when a person uses
     * multiple devices with the same push host (e.g. Chrome on PC & Android).
     */
    public function destroyCurrent(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => 'required|string|url',
        ]);

        $endpointHash = hash('sha256', $validated['endpoint']);

        $deleted = PushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', $endpointHash)
            ->delete();

        return response()->json([
            'message' => 'Dispositivo eliminado',
            'deleted' => $deleted,
        ]);
    }

    public function destroy(Request $request, PushSubscription $subscription): JsonResponse
    {
        $isOwner = $subscription->user_id === $request->user()->id;
        $isAdmin = $request->user()->can('notification_channels.manage');

        if (! $isOwner && ! $isAdmin) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $targetUserId = $subscription->user_id;
        $subscriptionId = $subscription->id;
        $subscription->delete();

        if (! $isOwner) {
            $this->audit->record(AuditAction::PushSettingsUpdated, $request->user(), [
                'action' => 'device_revoked',
                'subscription_id' => $subscriptionId,
                'target_user_id' => $targetUserId,
            ]);
        }

        return response()->json(['message' => 'Dispositivo eliminado']);
    }

    /**
     * Send one real message to a device (own device, or any device for
     * administrators holding `notification_channels.manage`).
     *
     * The result is the push service's answer, classified. It is never reported
     * as `displayed`: that can only come from the device.
     */
    public function test(Request $request, PushSubscription $subscription): JsonResponse
    {
        $isOwner = $subscription->user_id === $request->user()->id;
        $isAdmin = $request->user()->can('notification_channels.manage');

        if (! $isOwner && ! $isAdmin) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:120',
            'body' => 'sometimes|string|max:500',
        ]);

        $result = $this->push->sendTest(
            $subscription,
            $validated['title'] ?? 'Prueba de Consultora DH',
            $validated['body'] ?? 'Si ves este mensaje, este dispositivo recibe notificaciones.',
        );

        if (! $isOwner) {
            $this->audit->record(AuditAction::PushSettingsUpdated, $request->user(), [
                'action' => 'device_tested',
                'subscription_id' => $subscription->id,
                'target_user_id' => $subscription->user_id,
                'outcome' => $result['outcome'],
            ]);
        }

        $status = $result['outcome'] === WebPushService::OUTCOME_NOT_CONFIGURED ? 503 : 200;

        return response()->json($result, $status);
    }

    /* ---------------------------------------------------------------------
     | Administration
     | ------------------------------------------------------------------ */

    public function overview(Request $request): JsonResponse
    {
        $subscriptions = PushSubscription::query()
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->get();

        $subject = $this->integrations->vapidSubject();

        return response()->json([
            'vapid' => [
                'configured' => $this->integrations->vapidConfigured(),
                'public_key' => $this->integrations->vapidPublicKey(),
                'source' => $this->integrations->vapidSource(),
                'subject' => $subject,
                'subject_valid' => $this->integrations->vapidSubjectValid(),
                'service_worker' => file_exists(public_path('sw.js')),
                'rotation_warning' => 'Rotar el par VAPID invalida todas las suscripciones existentes: cada persona tendrá que volver a activar las notificaciones en cada dispositivo.',
            ],
            'counts' => [
                'devices' => $subscriptions->count(),
                'active' => $subscriptions->whereNull('failed_at')->count(),
                'failed' => $subscriptions->whereNotNull('failed_at')->count(),
                'people' => $subscriptions->pluck('user_id')->unique()->count(),
            ],
            'devices' => $subscriptions->map(fn (PushSubscription $subscription): array => [
                ...$this->presentDevice($subscription),
                'user' => $subscription->user === null ? null : [
                    'id' => $subscription->user->id,
                    'name' => $subscription->user->name,
                ],
            ])->all(),
            'acknowledgements' => [
                'received_tasks' => OperationalTask::query()->whereNotNull('reminder_received_at')->count(),
                'dismissed_tasks' => OperationalTask::query()->whereNotNull('reminder_dismissed_at')->count(),
                'note' => 'Una entrega aceptada por el servicio Push no prueba que la persona la haya visto. Solo el acuse firmado del dispositivo lo prueba.',
            ],
        ]);
    }

    /**
     * Store or rotate the VAPID pair (and optional contact subject).
     *
     * Rotating is disruptive: every browser subscription was created against
     * the old public key. An existing configuration therefore requires
     * `confirm: true`, and an empty value is refused rather than stored.
     */
    public function saveSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'public_key' => 'sometimes|nullable|string|min:20|max:255',
            'private_key' => 'sometimes|nullable|string|min:20|max:255',
            'subject' => 'sometimes|nullable|string|max:255',
            'confirm' => 'sometimes|boolean',
        ]);

        $hasKeyChange = array_key_exists('public_key', $validated) || array_key_exists('private_key', $validated);
        $hasSubjectChange = array_key_exists('subject', $validated);

        if (! $hasKeyChange && ! $hasSubjectChange) {
            return response()->json(['message' => 'No hay cambios de configuración que guardar.'], 422);
        }

        if ($hasKeyChange && $this->integrations->vapidConfigured() && ! ($validated['confirm'] ?? false)) {
            return response()->json([
                'message' => 'Rotar las claves invalida todos los dispositivos suscritos. Confirme la rotación.',
                'requires_confirmation' => true,
            ], 409);
        }

        try {
            if ($hasSubjectChange) {
                $this->integrations->saveVapidSubject((string) ($validated['subject'] ?? ''), $request->user());
            }

            if ($hasKeyChange) {
                $values = [];

                if (array_key_exists('public_key', $validated)) {
                    $values['public_key'] = $validated['public_key'];
                }

                if (array_key_exists('private_key', $validated)) {
                    $values['private_key'] = $validated['private_key'];
                }

                $this->integrations->saveVapidKeys($values, $request->user());
            }
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($hasKeyChange) {
            $this->audit->record(AuditAction::PushSettingsUpdated, $request->user(), [
                'rotated' => true,
            ]);
        }

        return response()->json([
            'message' => $hasKeyChange
                ? 'Claves VAPID guardadas. Los dispositivos existentes deben volver a suscribirse.'
                : 'Identificador VAPID actualizado.',
            'configured' => $this->integrations->vapidConfigured(),
            'source' => $this->integrations->vapidSource(),
            'public_key' => $this->integrations->vapidPublicKey(),
            'subject' => $this->integrations->vapidSubject(),
            'subject_valid' => $this->integrations->vapidSubjectValid(),
        ]);
    }

    /**
     * Generate a brand-new P-256 VAPID key pair on the server and store it
     * encrypted without ever returning the private half over HTTP.
     */
    public function generateVapidKeys(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirm' => 'sometimes|boolean',
        ]);

        if ($this->integrations->vapidConfigured() && ! ($validated['confirm'] ?? false)) {
            return response()->json([
                'message' => 'Generar un nuevo par VAPID invalida todas las suscripciones actuales. Confirme la rotación.',
                'requires_confirmation' => true,
            ], 409);
        }

        $publicKey = $this->integrations->generateVapidKeys($request->user());

        return response()->json([
            'message' => 'Nuevo par VAPID generado y guardado. Los dispositivos existentes deberán volver a activar notificaciones.',
            'configured' => true,
            'source' => $this->integrations->vapidSource(),
            'public_key' => $publicKey,
            'subject' => $this->integrations->vapidSubject(),
            'subject_valid' => $this->integrations->vapidSubjectValid(),
        ]);
    }

    /**
     * Remove every subscription already marked as expired/failed.
     */
    public function purgeFailed(Request $request): JsonResponse
    {
        $deleted = PushSubscription::query()->whereNotNull('failed_at')->delete();

        if ($deleted > 0) {
            $this->audit->record(AuditAction::PushSettingsUpdated, $request->user(), [
                'action' => 'failed_devices_purged',
                'deleted' => $deleted,
            ]);
        }

        return response()->json([
            'message' => $deleted > 0
                ? "Se eliminaron {$deleted} suscripciones fallidas."
                : 'No había suscripciones fallidas por limpiar.',
            'deleted' => $deleted,
        ]);
    }

    /* ---------------------------------------------------------------------
     | Reminder actions (signed links from the service worker)
     | ------------------------------------------------------------------ */

    public function acknowledge(Request $request, OperationalTask $task): JsonResponse
    {
        if (! $this->signedFor($request, $task)) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        if ($task->reminder_received_at === null) {
            $task->forceFill(['reminder_received_at' => now()])->save();
        }

        return response()->json([
            'acknowledged' => true,
            'task_id' => $task->id,
            'received_at' => $task->fresh()?->reminder_received_at?->toIso8601String(),
        ]);
    }

    public function dismiss(Request $request, OperationalTask $task): JsonResponse
    {
        if (! $this->signedFor($request, $task)) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        if ($task->reminder_dismissed_at === null) {
            $task->forceFill(['reminder_dismissed_at' => now()])->save();
        }

        return response()->json([
            'dismissed' => true,
            'task_id' => $task->id,
            'dismissed_at' => $task->fresh()?->reminder_dismissed_at?->toIso8601String(),
        ]);
    }

    /**
     * Snooze a task reminder by 15 minutes directly from the notification
     * button. Signed URL authorizes the task's active assignee.
     */
    public function snooze(Request $request, OperationalTask $task): JsonResponse
    {
        if (! $this->signedFor($request, $task)) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        if ($task->status !== TaskStatus::Pending || $task->completed_at !== null || $task->cancelled_at !== null) {
            return response()->json([
                'snoozed' => false,
                'task_id' => $task->id,
                'message' => 'La tarea ya no está pendiente.',
            ]);
        }

        $minutes = max(5, min(120, (int) $request->query('minutes', 15)));
        $nextAt = now()->addMinutes($minutes);

        $task->forceFill([
            'reminder_at' => $nextAt,
            'reminder_sent_at' => null,
            'reminder_received_at' => null,
            'reminder_second_sent_at' => null,
            'reminder_dismissed_at' => null,
            'reminder_attempts' => 0,
        ])->save();

        return response()->json([
            'snoozed' => true,
            'task_id' => $task->id,
            'reminder_at' => $nextAt->toIso8601String(),
        ]);
    }

    /**
     * Complete an operational task directly from the push notification button.
     * Idempotent: a second tap returns 200 without duplicating audit entries.
     */
    public function completeTask(Request $request, OperationalTask $task, CompleteTask $completer): JsonResponse
    {
        if (! $this->signedFor($request, $task)) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $userId = (int) $request->query('user', 0);
        $actor = User::query()->find($userId);

        if ($actor === null || $actor->status !== UserStatus::Active) {
            return response()->json(['message' => 'Cuenta inactiva'], 403);
        }

        if ($task->status === TaskStatus::Done) {
            return response()->json([
                'completed' => true,
                'already_done' => true,
                'task_id' => $task->id,
            ]);
        }

        try {
            $completer->handle($task, $actor);
            $task->forceFill(['reminder_dismissed_at' => $task->reminder_dismissed_at ?? now()])->save();
        } catch (OperationNotApplicable $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'completed' => true,
            'already_done' => false,
            'task_id' => $task->id,
        ]);
    }

    /**
     * Mark a support conversation as read directly from a push notification
     * action button, verifying active user ownership / queue access.
     */
    public function markSupportRead(Request $request, SupportConversation $conversation, MarkConversationRead $marker): JsonResponse
    {
        $userId = (int) $request->query('user', 0);
        $user = $userId > 0 ? User::query()->find($userId) : null;

        if ($user === null || $user->status !== UserStatus::Active) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $authorized = false;
        if ($user->account_type === 'client') {
            $authorized = $user->client_id !== null && (int) $conversation->client_id === (int) $user->client_id;
        } else {
            $authorized = (int) $conversation->assigned_to_user_id === (int) $user->id
                || $user->hasPermissionTo('support.view_all')
                || ($conversation->queue && $conversation->queue->members()->where('user_id', $user->id)->exists());
        }

        if (! $authorized) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $lastMessage = SupportMessage::query()
            ->where('conversation_id', $conversation->id)
            ->when($user->account_type === 'client', fn ($q) => $q->where('client_visible', true))
            ->orderByDesc('id')
            ->first();

        if ($lastMessage === null) {
            return response()->json(['marked' => false, 'conversation_id' => $conversation->id]);
        }

        $marker->execute($conversation, $user, $lastMessage);

        return response()->json([
            'marked' => true,
            'conversation_id' => $conversation->id,
            'up_to_message_id' => $lastMessage->id,
        ]);
    }

    /* ---------------------------------------------------------------------
     | Helpers
     | ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    private function presentDevice(PushSubscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'label' => $this->deviceLabel($subscription),
            'host' => $this->maskedHost($subscription),
            'fingerprint' => is_string($subscription->endpoint_hash) && $subscription->endpoint_hash !== ''
                ? substr($subscription->endpoint_hash, 0, 16)
                : null,
            'created_at' => $subscription->created_at?->toIso8601String(),
            'last_success_at' => $subscription->last_success_at?->toIso8601String(),
            'failed_at' => $subscription->failed_at?->toIso8601String(),
            'active' => $subscription->failed_at === null,
        ];
    }

    /**
     * The signature is validated by the `signed` middleware; this checks that
     * the employee the link was signed for is the task's assignee.
     */
    private function signedFor(Request $request, OperationalTask $task): bool
    {
        $userId = (int) $request->query('user', 0);

        return $userId > 0 && (int) $task->assigned_to === $userId;
    }

    private function deviceLabel(PushSubscription $subscription): string
    {
        $agent = (string) $subscription->user_agent_summary;

        if ($agent === '') {
            return 'Dispositivo';
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') || str_contains($agent, 'EdgA/') || str_contains($agent, 'EdgiOS/') => 'Microsoft Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox/') || str_contains($agent, 'FxiOS/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => null,
        };

        $os = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Macintosh') || str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        if ($browser !== null && $os !== null) {
            return "{$browser} en {$os}";
        }

        if ($browser !== null) {
            return $browser;
        }

        return mb_substr($agent, 0, 60);
    }

    /**
     * The push service host, which identifies the browser vendor without
     * publishing the capability URL.
     */
    private function maskedHost(PushSubscription $subscription): string
    {
        try {
            $endpoint = decrypt($subscription->endpoint);
        } catch (\Throwable) {
            return '••••';
        }

        $host = parse_url($endpoint, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : '••••';
    }

    private function shortUserAgent(?string $agent): ?string
    {
        if ($agent === null || $agent === '') {
            return null;
        }

        return mb_substr($agent, 0, 255);
    }
}
