import { ref, computed, readonly } from 'vue';
import { api } from '@/services/api';
import { usePWAInstallation } from '@/composables/usePWAInstallation';

import type { PushDevice } from '@/types/api';

/**
 * Web Push subscription manager for the signed-in user.
 *
 * Handles:
 * - Browser capability detection including iOS Home Screen standalone requirement.
 * - Clear feedback when permission is `denied` instead of silent failure.
 * - Automatic key mismatch handling (`InvalidStateError` prevention after VAPID rotation).
 * - Exact endpoint-hash revocation so multi-device users (e.g. Chrome PC + Android)
 *   never revoke the wrong device after a page reload.
 * - Clean server-side detachment on logout so shared office computers never leak
 *   push notifications across users.
 */

const storedSubscriptionId = ref<number | null>(null);
const currentFingerprint = ref<string | null>(null);
const permission = ref<NotificationPermission | 'unsupported'>('default');
const subscribed = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);

function supported(): boolean {
    return typeof window !== 'undefined'
        && 'serviceWorker' in navigator
        && 'PushManager' in window
        && 'Notification' in window;
}

function urlBase64ToUint8Array(base64String: string): Uint8Array<ArrayBuffer> {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');

    const raw = window.atob(base64);
    const output = new Uint8Array(new ArrayBuffer(raw.length));
    for (let i = 0; i < raw.length; i++) {
        output[i] = raw.charCodeAt(i);
    }

    return output;
}

function bytesEqual(a: Uint8Array, b: Uint8Array): boolean {
    if (a.length !== b.length) {
        return false;
    }

    for (let i = 0; i < a.length; i++) {
        if (a[i] !== b[i]) {
            return false;
        }
    }

    return true;
}

async function endpointFingerprint(endpoint: string): Promise<string | null> {
    if (typeof crypto === 'undefined' || !crypto.subtle) {
        return null;
    }

    try {
        const bytes = new TextEncoder().encode(endpoint);
        const digest = await crypto.subtle.digest('SHA-256', bytes);
        const hex = Array.from(new Uint8Array(digest))
            .map((b) => b.toString(16).padStart(2, '0'))
            .join('');

        return hex.slice(0, 16);
    } catch {
        return null;
    }
}

async function currentSubscription(): Promise<PushSubscription | null> {
    if (!supported()) {
        return null;
    }

    try {
        const registration = await navigator.serviceWorker.ready;

        return await registration.pushManager.getSubscription();
    } catch {
        return null;
    }
}

export function usePushNotifications() {
    const { platform, isInstalled } = usePWAInstallation();

    /**
     * On iOS/iPadOS, Apple only exposes Web Push once the app is installed on
     * the Home Screen (`display-mode: standalone`).
     */
    const needsIosHomeScreen = computed(
        () => platform.value === 'ios' && !isInstalled.value && !supported(),
    );

    const isDenied = computed(() => permission.value === 'denied');

    async function refresh(serverDevices?: PushDevice[]): Promise<void> {
        if (!supported()) {
            permission.value = 'unsupported';
            subscribed.value = false;
            currentFingerprint.value = null;
            return;
        }

        permission.value = Notification.permission;
        const subscription = await currentSubscription();

        if (subscription === null) {
            subscribed.value = false;
            currentFingerprint.value = null;
            return;
        }

        const fingerprint = await endpointFingerprint(subscription.endpoint);
        currentFingerprint.value = fingerprint;

        if (serverDevices && fingerprint !== null) {
            const serverMatch = serverDevices.find((device) => device.fingerprint === fingerprint);

            if (serverMatch) {
                storedSubscriptionId.value = serverMatch.id;
                subscribed.value = serverMatch.active;
                return;
            }

            // Browser holds a subscription that the server does not know about
            // (e.g. rotated VAPID or revoked from another session).
            subscribed.value = false;
            return;
        }

        subscribed.value = true;
    }

    async function enable(): Promise<boolean> {
        if (needsIosHomeScreen.value) {
            error.value = 'En iPhone o iPad primero debe añadir Consultora DH a la pantalla de inicio y abrirla desde el ícono.';
            return false;
        }

        if (!supported()) {
            error.value = 'Este navegador no admite notificaciones push.';
            return false;
        }

        if (Notification.permission === 'denied') {
            permission.value = 'denied';
            error.value = 'El permiso de notificaciones está bloqueado en este navegador. Habilítelo desde el ícono del candado en la barra de direcciones.';
            return false;
        }

        busy.value = true;
        error.value = null;

        try {
            const result = await Notification.requestPermission();
            permission.value = result;

            if (result === 'denied') {
                error.value = 'Permiso bloqueado. Para recibir avisos, permita notificaciones en la configuración del sitio en su navegador.';
                return false;
            }

            if (result !== 'granted') {
                return false;
            }

            const { public_key: publicKey } = await api.push.vapidPublicKey();
            const expectedKey = urlBase64ToUint8Array(publicKey);

            const registration = await navigator.serviceWorker.ready;
            const existing = await registration.pushManager.getSubscription();

            // Prevent `InvalidStateError` when VAPID keys were rotated on the server.
            if (existing !== null) {
                const existingKey = existing.options?.applicationServerKey
                    ? new Uint8Array(existing.options.applicationServerKey)
                    : null;

                if (existingKey === null || !bytesEqual(existingKey, expectedKey)) {
                    await existing.unsubscribe().catch(() => undefined);
                }
            }

            const subscription = (await registration.pushManager.getSubscription())
                ?? await registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: expectedKey,
                });

            const json = subscription.toJSON() as { endpoint?: string; keys?: { p256dh?: string; auth?: string } };

            if (!json.endpoint || !json.keys?.p256dh || !json.keys?.auth) {
                throw new Error('La suscripción no trae los datos necesarios.');
            }

            const stored = await api.push.storeSubscription({
                endpoint: json.endpoint,
                keys: { p256dh: json.keys.p256dh, auth: json.keys.auth },
            });

            storedSubscriptionId.value = stored.id ?? null;
            currentFingerprint.value = stored.fingerprint ?? await endpointFingerprint(json.endpoint);
            subscribed.value = true;

            return true;
        } catch (e: unknown) {
            error.value = e instanceof Error ? e.message : 'No se pudo activar las notificaciones.';
            return false;
        } finally {
            busy.value = false;
        }
    }

    async function disable(): Promise<boolean> {
        busy.value = true;
        error.value = null;

        try {
            const subscription = await currentSubscription();
            const endpoint = subscription?.endpoint ?? null;

            await subscription?.unsubscribe();
            subscribed.value = false;
            currentFingerprint.value = null;

            if (endpoint !== null) {
                await api.push.destroyCurrentSubscription(endpoint);
                storedSubscriptionId.value = null;
            } else if (storedSubscriptionId.value !== null) {
                await api.push.destroySubscription(storedSubscriptionId.value);
                storedSubscriptionId.value = null;
            }

            return true;
        } catch (e: unknown) {
            error.value = e instanceof Error ? e.message : 'No se pudo desactivar las notificaciones.';
            return false;
        } finally {
            busy.value = false;
        }
    }

    /**
     * Best-effort detachment called right before logging out so a shared
     * computer does not keep delivering notifications for the previous user.
     */
    async function detachOnLogout(): Promise<void> {
        try {
            const subscription = await currentSubscription();

            if (subscription?.endpoint) {
                await api.push.destroyCurrentSubscription(subscription.endpoint).catch(() => undefined);
                await subscription.unsubscribe().catch(() => undefined);
            }
        } catch {
            // Logout must never be blocked by a push detachment failure.
        } finally {
            subscribed.value = false;
            storedSubscriptionId.value = null;
            currentFingerprint.value = null;
        }
    }

    /**
     * Dismiss any OS notifications matching `tag` once the user has opened the
     * underlying task or conversation inside the app.
     */
    async function closeNotificationsByTag(tag: string): Promise<void> {
        if (!supported() || !tag) {
            return;
        }

        try {
            const registration = await navigator.serviceWorker.ready;
            registration.active?.postMessage({ type: 'CLOSE_NOTIFICATIONS_BY_TAG', tag });

            if (typeof registration.getNotifications === 'function') {
                const open = await registration.getNotifications({ tag });
                open.forEach((n) => n.close());
            }
        } catch {
            // Best-effort tray hygiene.
        }
    }

    return {
        supported: computed(() => supported()),
        needsIosHomeScreen,
        isDenied,
        permission: readonly(permission),
        subscribed: readonly(subscribed),
        currentFingerprint: readonly(currentFingerprint),
        busy: readonly(busy),
        error: readonly(error),
        refresh,
        enable,
        disable,
        detachOnLogout,
        closeNotificationsByTag,
    };
}
