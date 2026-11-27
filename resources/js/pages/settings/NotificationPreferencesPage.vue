<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { usePushNotifications } from '@/composables/usePushNotifications';
import { api } from '@/services/api';
import { ApiError } from '@/services/http';
import { useToastStore } from '@/stores/toast';

import type { NotificationPreferencesPayload, PushDevicesPayload } from '@/types/api';

type ChannelKey = keyof NotificationPreferencesPayload['available'];
type PushCategoryKey = keyof NonNullable<NotificationPreferencesPayload['push_categories']>;

const toast = useToastStore();
const push = usePushNotifications();

const data = ref<NotificationPreferencesPayload | null>(null);
const devices = ref<PushDevicesPayload | null>(null);
const loading = ref(true);
const error = ref<string | null>(null);
const saving = ref(false);
const testingId = ref<number | null>(null);
const revokingId = ref<number | null>(null);

const form = reactive({
    in_app: true,
    push: true,
    push_tasks: true,
    push_support: true,
    push_documents: true,
    push_reports_ai: true,
    push_system: true,
    push_privacy_mode: false,
    push_quiet_hours_enabled: false,
    push_quiet_start: '20:00',
    push_quiet_end: '07:00',
    telegram_task_reminders: false,
    telegram_report_ready: false,
});

async function load(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        const [prefsPayload, devicesPayload] = await Promise.all([
            api.notificationPreferences.show(),
            api.pushDevices.list(),
        ]);

        data.value = prefsPayload;
        devices.value = devicesPayload;
        Object.assign(form, {
            push_tasks: true,
            push_support: true,
            push_documents: true,
            push_reports_ai: true,
            push_system: true,
            push_privacy_mode: false,
            push_quiet_hours_enabled: false,
            push_quiet_start: '20:00',
            push_quiet_end: '07:00',
            ...prefsPayload.preferences,
        });
        await push.refresh(devicesPayload.data);
    } catch (caught) {
        error.value = caught instanceof ApiError
            ? caught.message
            : 'No fue posible cargar sus preferencias de notificación.';
    } finally {
        loading.value = false;
    }
}

async function save(): Promise<void> {
    saving.value = true;

    try {
        const updated = await api.notificationPreferences.update({ ...form });
        Object.assign(form, updated.preferences);
        if (data.value) {
            data.value.preferences = updated.preferences;
            data.value.telegram_linked = updated.telegram_linked;
            data.value.push_devices = updated.push_devices;
        }
        toast.success(updated.message || 'Preferencias guardadas.');
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible guardar las preferencias.');
    } finally {
        saving.value = false;
    }
}

async function toggleBrowserPush(): Promise<void> {
    if (push.subscribed.value) {
        await push.disable();
    } else {
        await push.enable();
    }
    await load();
}

async function testDevice(id: number): Promise<void> {
    testingId.value = id;

    try {
        const result = await api.pushDevices.test(id, {
            title: 'Prueba interactiva · Consultora DH',
            body: 'Las notificaciones push están funcionando en este dispositivo.',
        });
        if (result.outcome === 'accepted') {
            toast.success(result.detail || 'Prueba enviada.');
        } else {
            toast.warning(result.detail || 'No se pudo confirmar la entrega.');
        }
        await load();
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'Error al probar el dispositivo.');
    } finally {
        testingId.value = null;
    }
}

async function revokeDevice(id: number): Promise<void> {
    revokingId.value = id;

    try {
        await api.pushDevices.revoke(id);
        toast.success('Dispositivo desconectado.');
        await load();
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible desconectar el dispositivo.');
    } finally {
        revokingId.value = null;
    }
}

function channelKeys(): ChannelKey[] {
    return Object.keys(data.value?.available ?? {}) as ChannelKey[];
}

function pushCategoryKeys(): PushCategoryKey[] {
    return Object.keys(data.value?.push_categories ?? {}) as PushCategoryKey[];
}

onMounted(load);
</script>

<template>
    <section class="cdh-content">
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Mis notificaciones</h1>
                <p class="cdh-page-header__subtitle">
                    Elija qué avisos recibir, configure su privacidad y administre sus dispositivos.
                </p>
            </div>

            <RouterLink :to="{ name: 'settings' }" class="btn btn-outline-secondary btn-sm">
                Volver a configuración
            </RouterLink>
        </header>

        <AppLoading v-if="loading" label="Cargando preferencias…" />

        <AppAlert v-else-if="error" variant="danger" :title="error" class="mb-4" />

        <template v-else-if="data">
            <form class="cdh-stack-4 mb-4" @submit.prevent="save">
                <article class="cdh-card">
                    <div class="cdh-card__body">
                        <h2 class="cdh-card__title mb-3">Canales habilitados</h2>

                        <div class="cdh-stack-3">
                            <div v-for="key in channelKeys()" :key="key" class="form-check form-switch">
                                <input
                                    :id="`pref-${key}`"
                                    v-model="form[key]"
                                    type="checkbox"
                                    class="form-check-input"
                                />
                                <label :for="`pref-${key}`" class="form-check-label fw-medium">
                                    {{ data.available[key].label }}
                                </label>
                                <div class="small text-body-secondary">
                                    {{ data.available[key].description }}
                                </div>
                            </div>
                        </div>
                    </div>
                </article>

                <article v-if="pushCategoryKeys().length > 0" class="cdh-card">
                    <div class="cdh-card__body" :class="{ 'opacity-50': !form.push }">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                            <div>
                                <h2 class="cdh-card__title mb-1">Qué avisos Push recibir</h2>
                                <p class="small text-body-secondary mb-0">
                                    Personalice las categorías que desea recibir como alerta emergente.
                                </p>
                            </div>
                            <span v-if="!form.push" class="cdh-badge cdh-badge--neutral">Push pausado</span>
                        </div>

                        <div class="cdh-stack-3">
                            <div v-for="cat in pushCategoryKeys()" :key="cat" class="form-check form-switch">
                                <input
                                    :id="`pref-${cat}`"
                                    v-model="form[cat]"
                                    type="checkbox"
                                    class="form-check-input"
                                    :disabled="!form.push"
                                />
                                <label :for="`pref-${cat}`" class="form-check-label fw-medium">
                                    {{ data.push_categories?.[cat]?.label }}
                                </label>
                                <div class="small text-body-secondary">
                                    {{ data.push_categories?.[cat]?.description }}
                                </div>
                            </div>
                        </div>

                        <hr class="cdh-divider" />

                        <div class="cdh-stack-3">
                            <div class="form-check form-switch">
                                <input
                                    id="pref-push-privacy"
                                    v-model="form.push_privacy_mode"
                                    type="checkbox"
                                    class="form-check-input"
                                    :disabled="!form.push"
                                />
                                <label for="pref-push-privacy" class="form-check-label fw-medium">
                                    Modo discreto en pantalla de bloqueo
                                </label>
                                <div class="small text-body-secondary">
                                    Oculta asuntos y títulos en la notificación emergente; solo muestra un aviso neutro hasta abrir la aplicación.
                                </div>
                            </div>

                            <div class="form-check form-switch">
                                <input
                                    id="pref-push-quiet"
                                    v-model="form.push_quiet_hours_enabled"
                                    type="checkbox"
                                    class="form-check-input"
                                    :disabled="!form.push"
                                />
                                <label for="pref-push-quiet" class="form-check-label fw-medium">
                                    Horario silencioso (No molestar)
                                </label>
                                <div class="small text-body-secondary">
                                    Pausa avisos Push fuera del horario laboral (solo las alertas críticas de SLA vencido se envían de inmediato).
                                </div>
                            </div>

                            <div v-if="form.push_quiet_hours_enabled && form.push" class="row g-3 ps-md-4 pt-1">
                                <div class="col-6 col-sm-4 col-md-3">
                                    <label class="cdh-form-label" for="quiet-start">Silenciar desde</label>
                                    <input
                                        id="quiet-start"
                                        v-model="form.push_quiet_start"
                                        type="time"
                                        class="form-control"
                                    />
                                </div>
                                <div class="col-6 col-sm-4 col-md-3">
                                    <label class="cdh-form-label" for="quiet-end">Hasta las</label>
                                    <input
                                        id="quiet-end"
                                        v-model="form.push_quiet_end"
                                        type="time"
                                        class="form-control"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                </article>

                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <AppButton type="submit" :loading="saving">Guardar preferencias</AppButton>
                    <span class="small text-body-secondary">
                        Telegram personal:
                        <strong>{{ data.telegram_linked ? 'Vinculado' : 'No vinculado' }}</strong>
                        · Dispositivos push activos: <strong>{{ data.push_devices }}</strong>
                    </span>
                </div>
            </form>

            <article class="cdh-card">
                <div class="cdh-card__body">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h2 class="cdh-card__title mb-0">Mis dispositivos push</h2>
                        <AppButton
                            v-if="push.supported.value"
                            variant="secondary"
                            size="sm"
                            :loading="push.busy.value"
                            @click="toggleBrowserPush"
                        >
                            {{ push.subscribed.value ? 'Desactivar en este navegador' : 'Activar en este navegador' }}
                        </AppButton>
                    </div>

                    <AppAlert v-if="push.error.value" variant="warning" :title="push.error.value" class="mb-3" />

                    <AppAlert
                        v-if="push.needsIosHomeScreen.value"
                        variant="info"
                        title="Notificaciones en iPhone / iPad"
                        class="mb-3"
                    >
                        Para activar notificaciones push en iOS, pulse <strong>Compartir</strong> en Safari, seleccione
                        <strong>Añadir a pantalla de inicio</strong> y abra Consultora DH desde el ícono instalado.
                    </AppAlert>

                    <AppAlert
                        v-else-if="push.isDenied.value"
                        variant="warning"
                        title="Permiso de notificaciones bloqueado en este navegador"
                        class="mb-3"
                    >
                        Haga clic en el ícono del candado junto a la dirección del sitio, cambie
                        <strong>Notificaciones</strong> a <strong>Permitir</strong> y vuelva a intentarlo.
                    </AppAlert>

                    <p v-if="devices?.permission_hint" class="small text-body-secondary mb-3">
                        {{ devices.permission_hint }}
                    </p>

                    <AppEmptyState
                        v-if="!devices || devices.data.length === 0"
                        title="Sin dispositivos activos"
                        description="Active las notificaciones push en este navegador para recibir recordatorios y mensajes en tiempo real."
                    />

                    <div v-else class="cdh-table-wrap">
                        <table class="cdh-table">
                            <caption class="cdh-visually-hidden">Mis dispositivos push</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Dispositivo</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col"><span class="cdh-visually-hidden">Acciones</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="device in devices.data" :key="device.id">
                                    <td data-label="Dispositivo">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <span>{{ device.label }}</span>
                                            <span
                                                v-if="device.fingerprint && device.fingerprint === push.currentFingerprint.value"
                                                class="cdh-badge cdh-badge--info"
                                            >
                                                Este dispositivo
                                            </span>
                                        </div>
                                        <small class="text-body-secondary">{{ device.host }}</small>
                                    </td>
                                    <td data-label="Estado">
                                        <span
                                            class="cdh-badge"
                                            :class="device.active ? 'cdh-badge--success' : 'cdh-badge--danger'"
                                        >
                                            {{ device.active ? 'Activo' : 'Inactivo' }}
                                        </span>
                                    </td>
                                    <td data-label="Acciones" class="cdh-table__actions">
                                        <AppButton
                                            variant="link"
                                            :disabled="testingId === device.id"
                                            @click="testDevice(device.id)"
                                        >
                                            Probar
                                        </AppButton>
                                        <AppButton
                                            variant="link"
                                            :disabled="revokingId === device.id"
                                            @click="revokeDevice(device.id)"
                                        >
                                            Eliminar
                                        </AppButton>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </article>
        </template>
    </section>
</template>
