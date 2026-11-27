<script setup lang="ts">
import { onMounted, ref } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { api } from '@/services/api';
import { ApiError } from '@/services/http';
import { useAuthStore } from '@/stores/auth';

import type { SettingsPayload } from '@/types/api';

/**
 * The configuration hub.
 *
 * Notifications, Telegram, Push and personal preferences are actionable; the
 * infrastructure and security read-only detail lives in its own screen so this
 * page is a place to decide, not a place to read a deployment dump.
 *
 * Every card is still guarded by the server permission behind it. A link that
 * is hidden for lack of a permission is a courtesy; the request is refused
 * regardless.
 */
const auth = useAuthStore();

const data = ref<SettingsPayload | null>(null);
const loading = ref(true);
const error = ref<string | null>(null);

async function load(): Promise<void> {
    if (!auth.can('settings.view')) {
        loading.value = false;
        return;
    }

    loading.value = true;
    error.value = null;

    try {
        data.value = await api.settings();
    } catch (caught) {
        if (caught instanceof ApiError && caught.isForbidden) {
            data.value = null;
            return;
        }

        error.value = caught instanceof ApiError ? caught.message : 'No fue posible cargar la configuración.';
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div>
        <div class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Configuración</h1>
                <p class="cdh-page-header__subtitle">
                    Parámetros de facturación, catálogos, canales de aviso y estado del sistema.
                </p>
            </div>

            <span v-if="data" class="cdh-badge cdh-badge--neutral">
                v{{ data.application.version }}
            </span>
        </div>

        <AppLoading v-if="loading" label="Cargando configuración…" />

        <AppAlert v-else-if="error" variant="danger" :title="error" class="mb-4" />

        <div v-else class="cdh-stack-5">
            <section
                v-if="
                    auth.can('cutoffs.view') ||
                    auth.can('rates.view') ||
                    auth.can('social_security_entities.view')
                "
                aria-labelledby="settings-business-heading"
            >
                <h2 id="settings-business-heading" class="cdh-text-xs text-uppercase cdh-text-muted fw-semibold mb-3">
                    Facturación y catálogos
                </h2>
                <div class="cdh-grid-2">
                    <RouterLink
                        v-if="auth.can('cutoffs.view') || auth.can('rates.view')"
                        :to="{ name: 'billing-settings' }"
                        class="cdh-quick-action"
                    >
                        <span class="cdh-quick-action__icon" aria-hidden="true">
                            <i class="bi bi-sliders2-vertical" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Fechas de corte y valores</span>
                            <span class="cdh-quick-action__desc">
                                Reglas de vencimiento y tarifas mensuales por cliente y empresa.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>

                    <RouterLink
                        v-if="auth.can('social_security_entities.view')"
                        :to="{ name: 'social-security-entities' }"
                        class="cdh-quick-action"
                    >
                        <span class="cdh-quick-action__icon cdh-quick-action__icon--success" aria-hidden="true">
                            <i class="bi bi-hospital" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Entidades de seguridad social</span>
                            <span class="cdh-quick-action__desc">
                                Catálogo de EPS, AFP, ARL y Cajas de Compensación disponibles.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>
                </div>
            </section>

            <section aria-labelledby="settings-notifications-heading">
                <h2 id="settings-notifications-heading" class="cdh-text-xs text-uppercase cdh-text-muted fw-semibold mb-3">
                    Canales y mis notificaciones
                </h2>
                <div class="cdh-grid-2">
                    <RouterLink :to="{ name: 'notification-preferences' }" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon" aria-hidden="true">
                            <i class="bi bi-bell" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Mis notificaciones</span>
                            <span class="cdh-quick-action__desc">
                                Elige qué avisos recibir y en qué dispositivos.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>

                    <RouterLink :to="{ name: 'telegram-personal' }" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon" aria-hidden="true">
                            <i class="bi bi-telegram" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Mi Telegram</span>
                            <span class="cdh-quick-action__desc">
                                Vincula tu chat personal con un código de un solo uso.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>

                    <RouterLink
                        v-if="auth.can('notification_channels.manage')"
                        :to="{ name: 'telegram-settings' }"
                        class="cdh-quick-action"
                    >
                        <span class="cdh-quick-action__icon cdh-quick-action__icon--warning" aria-hidden="true">
                            <i class="bi bi-send" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Notificaciones por Telegram</span>
                            <span class="cdh-quick-action__desc">
                                Destinos administrativos del bot, alertas y conciliaciones.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>

                    <RouterLink
                        v-if="auth.can('notification_channels.manage')"
                        :to="{ name: 'push-settings' }"
                        class="cdh-quick-action"
                    >
                        <span class="cdh-quick-action__icon cdh-quick-action__icon--warning" aria-hidden="true">
                            <i class="bi bi-phone" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Push y dispositivos</span>
                            <span class="cdh-quick-action__desc">
                                Suscripciones activas del equipo y configuración del canal push.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>
                </div>
            </section>

            <section v-if="auth.can('settings.view')" aria-labelledby="settings-system-heading">
                <h2 id="settings-system-heading" class="cdh-text-xs text-uppercase cdh-text-muted fw-semibold mb-3">
                    Diagnóstico técnico
                </h2>
                <div class="cdh-grid-2">
                    <RouterLink :to="{ name: 'system-status' }" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon cdh-quick-action__icon--success" aria-hidden="true">
                            <i class="bi bi-activity" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">Estado del sistema</span>
                            <span class="cdh-quick-action__desc">
                                Verificación de base de datos, colas, Reverb, Push y Telegram.
                            </span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>
                </div>
            </section>
        </div>
    </div>
</template>
