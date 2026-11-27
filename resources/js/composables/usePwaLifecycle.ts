import { readonly, ref } from 'vue';
import { useToastStore } from '@/stores/toast';

/**
 * Global PWA runtime lifecycle:
 * - Registers `/sw.js` in production and watches for new versions cleanly.
 * - Exposes `updateAvailable` + `applyUpdate()` (controlled `SKIP_WAITING` + single reload).
 * - Tracks browser online/offline state for the global status banner.
 * - Listens for `outbox-rejected` messages from the Service Worker so offline
 *   actions refused by the server never disappear silently.
 */

const updateAvailable = ref(false);
const isOffline = ref(typeof navigator !== 'undefined' ? !navigator.onLine : false);

let waitingWorker: ServiceWorker | null = null;
let initialized = false;
let refreshingOnControllerChange = false;

function watchRegistration(registration: ServiceWorkerRegistration): void {
    if (registration.waiting && navigator.serviceWorker.controller) {
        waitingWorker = registration.waiting;
        updateAvailable.value = true;
    }

    registration.addEventListener('updatefound', () => {
        const candidate = registration.installing;
        if (!candidate) {
            return;
        }

        candidate.addEventListener('statechange', () => {
            if (candidate.state === 'installed' && navigator.serviceWorker.controller) {
                waitingWorker = candidate;
                updateAvailable.value = true;
            }
        });
    });
}

export function initPwaLifecycle(): void {
    if (typeof window === 'undefined' || initialized) {
        return;
    }

    initialized = true;

    window.addEventListener('online', () => {
        isOffline.value = false;
    });

    window.addEventListener('offline', () => {
        isOffline.value = true;
    });

    if (!('serviceWorker' in navigator)) {
        return;
    }

    navigator.serviceWorker.addEventListener('message', (event: MessageEvent) => {
        const payload = event.data as { type?: string; status?: number } | null;

        if (payload?.type === 'outbox-rejected') {
            try {
                const toasts = useToastStore();
                toasts.warning(
                    'Acción offline no aplicada',
                    payload.status === 403
                        ? 'Una acción pendiente fue rechazada por permisos al recuperar la conexión.'
                        : 'Una acción realizada sin conexión no pudo aplicarse. Revísela nuevamente.',
                );
            } catch {
                // Store may not be ready in non-mounted contexts.
            }
        }
    });

    if (!import.meta.env.PROD) {
        return;
    }

    navigator.serviceWorker.addEventListener('controllerchange', () => {
        if (refreshingOnControllerChange) {
            return;
        }
        refreshingOnControllerChange = true;
        window.location.reload();
    });

    window.addEventListener('load', () => {
        navigator.serviceWorker
            .register('/sw.js')
            .then((registration) => {
                watchRegistration(registration);

                // Check for updates politely when returning to the tab.
                document.addEventListener('visibilitychange', () => {
                    if (document.visibilityState === 'visible') {
                        void registration.update().catch(() => undefined);
                    }
                });
            })
            .catch((err) => {
                console.error('Service Worker registration failed:', err);
            });
    });
}

export function usePwaLifecycle() {
    function applyUpdate(): void {
        if (waitingWorker) {
            waitingWorker.postMessage({ type: 'SKIP_WAITING' });
            return;
        }

        window.location.reload();
    }

    function dismissUpdate(): void {
        updateAvailable.value = false;
    }

    return {
        updateAvailable: readonly(updateAvailable),
        isOffline: readonly(isOffline),
        applyUpdate,
        dismissUpdate,
    };
}
