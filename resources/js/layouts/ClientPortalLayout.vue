<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router';

import AppWordmark from '@/components/brand/AppWordmark.vue';
import { usePushNotifications } from '@/composables/usePushNotifications';
import { usePWAInstallation } from '@/composables/usePWAInstallation';
import { useAuthStore } from '@/stores/auth';
import { api } from '@/services/api';

/**
 * El portal del cliente.
 *
 * §41: un área autenticada **distinta** dentro de la misma aplicación, con su propio
 * layout. No renderiza la barra lateral administrativa y no la debe renderizar nunca:
 * un cliente no ve, ni por un fallo de maquetación, el menú de la operación interna.
 *
 * Que la ruta sea `/portal` es presentación. La autoridad es el servidor, que comprueba
 * `account_type` y la pertenencia del recurso al cliente en cada petición.
 */

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const push = usePushNotifications();
const { isInstalled, canInstall, install } = usePWAInstallation();

const navigation = computed(() => [
    { to: '/portal', label: 'Inicio', icon: 'bi-house-door', exact: true },
    { to: '/portal/cuenta', label: 'Mi cuenta', icon: 'bi-wallet2', exact: false },
    { to: '/portal/relaciones', label: 'Mis relaciones', icon: 'bi-diagram-3', exact: false },
    { to: '/portal/documentos', label: 'Documentos', icon: 'bi-folder2-open', exact: false },
    { to: '/portal/solicitudes', label: 'Solicitudes', icon: 'bi-inbox', exact: false },
    { to: '/portal/soporte', label: 'Soporte', icon: 'bi-headset', exact: false },
    { to: '/portal/perfil', label: 'Mi perfil', icon: 'bi-person-circle', exact: false },
]);

const mobileBottomNav = computed(() => [
    { to: '/portal', label: 'Inicio', icon: 'bi-house-door', exact: true },
    { to: '/portal/cuenta', label: 'Cuenta', icon: 'bi-wallet2', exact: false },
    { to: '/portal/documentos', label: 'Docs', icon: 'bi-folder2-open', exact: false },
    { to: '/portal/soporte', label: 'Soporte', icon: 'bi-headset', exact: false },
    { to: '/portal/perfil', label: 'Perfil', icon: 'bi-person-circle', exact: false },
]);

function isActive(to: string, exact: boolean): boolean {
    return exact ? route.path === to : route.path.startsWith(to);
}

async function cerrarSesion(): Promise<void> {
    await push.detachOnLogout();
    await api.auth.logout().catch(() => undefined);
    auth.clear();
    await router.push({ name: 'login' });
}

async function instalarApp(): Promise<void> {
    await install();
}
</script>

<template>
    <div class="cdh-portal-shell d-flex flex-column min-vh-100">
        <header class="cdh-portal-header sticky-top">
            <div class="container py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <RouterLink to="/portal" class="d-flex align-items-center gap-2 text-decoration-none">
                    <AppWordmark compact hide-descriptor />
                    <span class="cdh-badge cdh-badge--info">Portal de clientes</span>
                </RouterLink>

                <div class="d-flex align-items-center gap-2 gap-sm-3">
                    <span class="small text-body-secondary d-none d-sm-inline">
                        {{ auth.user?.name }}
                    </span>
                    <button
                        v-if="!isInstalled && canInstall"
                        type="button"
                        class="btn btn-sm btn-outline-primary"
                        @click="instalarApp"
                    >
                        <i class="bi bi-download me-1" aria-hidden="true" />
                        Instalar
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-secondary"
                        @click="cerrarSesion"
                    >
                        <i class="bi bi-box-arrow-right me-1" aria-hidden="true" />
                        Salir
                    </button>
                </div>
            </div>

            <nav class="container cdh-portal-nav" aria-label="Navegación del portal">
                <ul class="nav nav-underline flex-nowrap overflow-auto">
                    <li v-for="item in navigation" :key="item.to" class="nav-item flex-shrink-0">
                        <RouterLink
                            :to="item.to"
                            class="nav-link py-2"
                            :class="{ active: isActive(item.to, item.exact) }"
                        >
                            <i class="bi me-1" :class="item.icon" aria-hidden="true" />
                            {{ item.label }}
                        </RouterLink>
                    </li>
                </ul>
            </nav>
        </header>

        <main class="cdh-portal-main flex-grow-1 py-4">
            <div class="container">
                <RouterView />
            </div>
        </main>

        <footer class="cdh-portal-footer border-top py-3">
            <div class="container small text-body-secondary">
                Consultora DH — portal de clientes.
            </div>
        </footer>

        <nav class="cdh-bottom-nav d-md-none" aria-label="Accesos rápidos del portal">
            <RouterLink
                v-for="item in mobileBottomNav"
                :key="item.to"
                :to="item.to"
                class="cdh-bottom-nav__item"
                :class="{ 'cdh-bottom-nav__item--active': isActive(item.to, item.exact) }"
            >
                <i class="bi cdh-bottom-nav__icon" :class="item.icon" aria-hidden="true" />
                <span class="cdh-bottom-nav__label">{{ item.label }}</span>
            </RouterLink>
        </nav>
    </div>
</template>

<style scoped>
.cdh-portal-shell {
    background: var(--cdh-canvas);
}

.cdh-portal-header {
    background: rgba(255, 255, 255, 0.94);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    border-bottom: 1px solid var(--cdh-border);
    z-index: 30;
}

.cdh-portal-nav .nav-link {
    color: var(--cdh-ink-muted);
    font-size: var(--cdh-text-sm);
    font-weight: 500;
    white-space: nowrap;
}

.cdh-portal-nav .nav-link.active,
.cdh-portal-nav .nav-link:hover {
    color: var(--cdh-primary-interactive);
}

.cdh-portal-footer {
    background: var(--cdh-surface);
    border-color: var(--cdh-border) !important;
}

@media (max-width: 767.98px) {
    .cdh-portal-main {
        padding-bottom: calc(var(--cdh-bottom-nav-height, 4rem) + env(safe-area-inset-bottom, 0px) + 1.5rem) !important;
    }

    .cdh-portal-footer {
        display: none;
    }
}
</style>