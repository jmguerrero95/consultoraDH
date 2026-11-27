<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import { useRouter } from 'vue-router';

import AppModal from '@/components/ui/AppModal.vue';
import { usePushNotifications } from '@/composables/usePushNotifications';
import { usePWAInstallation } from '@/composables/usePWAInstallation';
import { useAuthStore } from '@/stores/auth';
import { useToastStore } from '@/stores/toast';

/**
 * Account menu: current user, current role, profile link and sign out.
 *
 * Signing out asks for confirmation, because losing a half filled form is
 * worse than one extra click.
 */
const auth = useAuthStore();
const toasts = useToastStore();
const router = useRouter();

const menu = useTemplateRef<HTMLDivElement>('menu');
const trigger = useTemplateRef<HTMLButtonElement>('trigger');
const open = ref(false);
const confirmOpen = ref(false);
const busy = ref(false);

const push = usePushNotifications();
const { isInstalled, canInstall, install } = usePWAInstallation();

function toggle(): void {
    open.value = !open.value;
}

function close(): void {
    open.value = false;
    trigger.value?.focus();
}

function onDocumentPointerDown(event: PointerEvent): void {
    const target = event.target as Node | null;

    if (target !== null && !menu.value?.contains(target) && !trigger.value?.contains(target)) {
        open.value = false;
    }
}

function onDocumentKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && open.value) {
        event.stopPropagation();
        close();
    }
}

async function confirmLogout(): Promise<void> {
    busy.value = true;

    try {
        // Detach this browser's Push endpoint from the current account before
        // invalidating the session so a shared PC never receives another user's alerts.
        await push.detachOnLogout();

        try {
            await auth.logout();
        } catch {
            // `auth.logout()` clears local session state in its `finally` block;
            // even on network/419 failure the user must leave the admin screen.
        }

        toasts.clear();
        toasts.success('Sesión cerrada', 'Ha cerrado la sesión de forma segura.');

        confirmOpen.value = false;
        open.value = false;

        await router.push({ name: 'login' });
    } finally {
        busy.value = false;
    }
}

/**
 * Turning notifications on and off.
 *
 * Each outcome is reported rather than collapsed into a single failure: a user
 * who declines the browser prompt is not in an error state, and being told
 * they are would be simply wrong.
 */
async function togglePush(): Promise<void> {
    if (push.subscribed.value) {
        await push.disable();

        if (push.error.value === null) {
            toasts.success('Notificaciones desactivadas', 'No recibirá avisos en este dispositivo.');
        }
    } else {
        const enabled = await push.enable();

        if (enabled) {
            toasts.success('Notificaciones activadas', 'Recibirá avisos en este dispositivo.');
        }
    }

    if (push.error.value !== null) {
        toasts.error('No se pudo cambiar la configuración', push.error.value);
    }
}

async function installPWA(): Promise<void> {
    if (!canInstall.value) {
        return;
    }

    const result = await install();

    if (result) {
        toasts.success('Aplicación instalada', 'Consultora DH ahora se abre como aplicación independiente.');
    }
}

onMounted(() => {
    document.addEventListener('pointerdown', onDocumentPointerDown);
    document.addEventListener('keydown', onDocumentKeydown);
    void push.refresh();
});

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onDocumentPointerDown);
    document.removeEventListener('keydown', onDocumentKeydown);
});
</script>

<template>
    <div class="cdh-dropdown">
        <button
            id="user-menu-trigger"
            ref="trigger"
            type="button"
            class="cdh-user"
            aria-haspopup="menu"
            :aria-expanded="open"
            aria-controls="user-menu"
            @click="toggle"
        >
            <span class="cdh-avatar" aria-hidden="true">{{ auth.user?.initials ?? '—' }}</span>

            <span class="cdh-user__meta">
                <span class="cdh-user__name">{{ auth.user?.name }}</span>
                <span class="cdh-user__role">{{ auth.user?.primary_role ?? 'Sin rol' }}</span>
            </span>

            <i class="bi bi-chevron-down cdh-text-subtle" aria-hidden="true" />
        </button>

        <div
            v-show="open"
            id="user-menu"
            ref="menu"
            class="cdh-dropdown__menu"
            role="menu"
            aria-labelledby="user-menu-trigger"
        >
            <div class="cdh-dropdown__header">
                <p class="cdh-dropdown__name">{{ auth.user?.name }}</p>
                <p class="cdh-dropdown__email">{{ auth.user?.email }}</p>
            </div>

            <RouterLink to="/profile" class="cdh-dropdown__item" role="menuitem" @click="close">
                <i class="bi bi-person" aria-hidden="true" />
                <span>Mi perfil</span>
            </RouterLink>

            <button
                v-if="push.supported.value"
                type="button"
                class="cdh-dropdown__item"
                role="menuitemcheckbox"
                :aria-checked="push.subscribed.value"
                :disabled="push.busy.value"
                @click="togglePush"
            >
                <i
                    class="bi"
                    :class="push.subscribed.value ? 'bi-bell-fill' : 'bi-bell'"
                    aria-hidden="true"
                />
                <span>{{ push.subscribed.value ? 'Notificaciones: activadas' : 'Notificaciones: desactivadas' }}</span>
            </button>

            <!--
                §A1: Install PWA option.
                Shows an "Instalar Consultora DH" item when the app is installable
                and not yet installed. Hidden when already installed.
            -->
            <button
                v-if="!isInstalled && canInstall"
                type="button"
                class="cdh-dropdown__item"
                role="menuitem"
                @click="installPWA"
            >
                <i class="bi bi-window-install" aria-hidden="true" />
                <span>Instalar Consultora DH</span>
            </button>

            <button
                type="button"
                class="cdh-dropdown__item cdh-dropdown__item--danger"
                role="menuitem"
                @click="confirmOpen = true"
            >
                <i class="bi bi-box-arrow-right" aria-hidden="true" />
                <span>Cerrar sesión</span>
            </button>
        </div>
    </div>

    <AppModal
        :open="confirmOpen"
        title="¿Desea cerrar la sesión?"
        confirm-label="Cerrar sesión"
        :busy="busy"
        @confirm="confirmLogout"
        @cancel="confirmOpen = false"
    >
        Se cerrará la sesión en este navegador. Cualquier trabajo sin guardar se perderá.
    </AppModal>
</template>
