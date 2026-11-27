<script setup lang="ts">
import { onMounted, ref } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { fecha, fechaHora } from '@/composables/useFormatters';
import { usePushNotifications } from '@/composables/usePushNotifications';
import { a05 } from '@/services/a05';
import { api } from '@/services/api';
import { ApiError } from '@/services/http';

import type { ClientProfileUpdateRequest, PortalProfile, PushDevice } from '@/types/api';

/**
 * Mi perfil.
 *
 * §43/§44: el cliente **propone** cambios, no los aplica. Enviar este formulario crea
 * una solicitud que un miembro del personal revisa; el registro del cliente no se toca
 * hasta que esa revisión la apruebe usando la acción de actualización de A02.
 *
 * Los campos de identidad —tipo y número de documento— no son editables aquí a
 * propósito: corregirlos es una decisión que el personal toma, no un ajuste que un
 * titular de cuenta escriba por su cuenta.
 */

const perfil = ref<PortalProfile | null>(null);
const solicitudes = ref<ClientProfileUpdateRequest[]>([]);
const push = usePushNotifications();
const pushDevices = ref<PushDevice[]>([]);
const pushNotice = ref<string | null>(null);
const pushError = ref<string | null>(null);
const pushPrivacyMode = ref(false);
const savingPushPrivacy = ref(false);
const testingDeviceId = ref<number | null>(null);
const revokingDeviceId = ref<number | null>(null);

const formulario = ref({
    first_names: '',
    last_names: '',
    email: '',
    phone: '',
    address: '',
});

const cargando = ref(true);
const errorMessage = ref<string | null>(null);
const actionMessage = ref<string | null>(null);
const enviando = ref(false);

async function cargarPush(): Promise<void> {
    try {
        await push.refresh();
        const [devicesRes, prefsRes] = await Promise.all([
            api.pushDevices.list(),
            api.notificationPreferences.show(),
        ]);
        pushDevices.value = devicesRes.data;
        pushPrivacyMode.value = Boolean(prefsRes.preferences.push_privacy_mode);
    } catch {
        // Push status is progressive enhancement; never block the profile view.
    }
}

async function activarPush(): Promise<void> {
    pushNotice.value = null;
    pushError.value = null;
    const ok = await push.enable();

    if (ok) {
        try {
            await api.notificationPreferences.update({ push: true });
        } catch {
            // Best-effort preference enable.
        }
        await cargarPush();
        pushNotice.value = 'Notificaciones activadas en este dispositivo.';
    } else if (push.error.value) {
        pushError.value = push.error.value;
    }
}

async function desactivarPush(): Promise<void> {
    pushNotice.value = null;
    pushError.value = null;
    const ok = await push.disable();

    if (ok) {
        await cargarPush();
        pushNotice.value = 'Este dispositivo dejó de recibir notificaciones push.';
    } else if (push.error.value) {
        pushError.value = push.error.value;
    }
}

async function cambiarModoDiscreto(): Promise<void> {
    savingPushPrivacy.value = true;
    pushError.value = null;
    try {
        await api.notificationPreferences.update({ push_privacy_mode: pushPrivacyMode.value });
        pushNotice.value = pushPrivacyMode.value
            ? 'Modo discreto activado: se ocultará el detalle en la pantalla bloqueada.'
            : 'Modo discreto desactivado.';
    } catch (e) {
        pushPrivacyMode.value = !pushPrivacyMode.value;
        pushError.value = e instanceof ApiError ? e.message : 'No se pudo actualizar la preferencia.';
    } finally {
        savingPushPrivacy.value = false;
    }
}

async function probarDispositivo(device: PushDevice): Promise<void> {
    testingDeviceId.value = device.id;
    pushNotice.value = null;
    pushError.value = null;
    try {
        const res = await api.pushDevices.test(device.id);
        if (res.outcome === 'accepted') {
            pushNotice.value = res.detail || 'Notificación de prueba enviada.';
        } else {
            pushError.value = res.detail || 'El servicio Push rechazó la prueba.';
        }
        await cargarPush();
    } catch (e) {
        pushError.value = e instanceof ApiError ? e.message : 'No se pudo enviar la prueba.';
    } finally {
        testingDeviceId.value = null;
    }
}

async function revocarDispositivo(device: PushDevice): Promise<void> {
    revokingDeviceId.value = device.id;
    pushNotice.value = null;
    pushError.value = null;
    try {
        await api.pushDevices.revoke(device.id);
        await cargarPush();
        pushNotice.value = 'Dispositivo desconectado.';
    } catch (e) {
        pushError.value = e instanceof ApiError ? e.message : 'No se pudo desconectar el dispositivo.';
    } finally {
        revokingDeviceId.value = null;
    }
}

onMounted(async () => {
    try {
        perfil.value = await a05.portal.profile();
        formulario.value = {
            first_names: perfil.value.first_names,
            last_names: perfil.value.last_names,
            email: perfil.value.email ?? '',
            phone: perfil.value.phone ?? '',
            address: perfil.value.address ?? '',
        };

        const lista = await a05.portal.updateRequests();
        solicitudes.value = lista.data;
        void cargarPush();
    } catch (e) {
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudo cargar su perfil.';
    } finally {
        cargando.value = false;
    }
});

async function enviar(): Promise<void> {
    errorMessage.value = null;
    actionMessage.value = null;
    enviando.value = true;

    try {
        await a05.portal.submitUpdateRequest(formulario.value);

        actionMessage.value =
            'Su solicitud fue registrada. Nuestro equipo la revisará antes de aplicarla.';

        const lista = await a05.portal.updateRequests();
        solicitudes.value = lista.data;
    } catch (e) {
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudo enviar la solicitud.';
    } finally {
        enviando.value = false;
    }
}
const FIELD_LABELS: Record<string, string> = {
    first_names: 'Nombres',
    last_names: 'Apellidos',
    email: 'Correo electrónico',
    phone: 'Teléfono',
    address: 'Dirección',
    city: 'Ciudad',
    department: 'Departamento',
};

function labelForField(field: string): string {
    return FIELD_LABELS[field] ?? field;
}

function statusBadge(status: string): string {
    return {
        pending: 'cdh-badge--info',
        approved: 'cdh-badge--success',
        rejected: 'cdh-badge--danger',
        cancelled: 'cdh-badge--neutral',
    }[status] ?? 'cdh-badge--neutral';
}
</script>

<template>
    <div>
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Mi perfil</h1>
                <p class="cdh-page-header__subtitle">
                    Consulte sus datos de contacto o envíe una solicitud de actualización.
                </p>
            </div>
        </header>

        <AppAlert v-if="errorMessage" variant="danger" :message="errorMessage" class="mb-3" />
        <AppAlert v-if="actionMessage" variant="success" :message="actionMessage" class="mb-3" />
        <AppLoading v-if="cargando" label="Cargando perfil…" />

        <div v-else-if="perfil" class="row g-4">
            <div class="col-12 col-lg-7">
                <form class="cdh-card" @submit.prevent="enviar">
                    <div class="cdh-card__header">
                        <h2 class="cdh-card__title">Proponer cambios</h2>
                    </div>
                    <div class="cdh-card__body">
                        <p class="cdh-text-sm cdh-text-muted mb-3">
                            Puede solicitar cambios en su nombre o datos de contacto. Nuestro equipo los revisará antes de aplicarlos. Para corregir su tipo o número de documento, escríbanos por Soporte.
                        </p>

                        <div class="row g-3">
                            <div class="col-12 col-md-6">
                                <label class="cdh-form-label" for="nombres">Nombres</label>
                                <input
                                    id="nombres"
                                    v-model="formulario.first_names"
                                    class="form-control"
                                    autocomplete="given-name"
                                />
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="cdh-form-label" for="apellidos">Apellidos</label>
                                <input
                                    id="apellidos"
                                    v-model="formulario.last_names"
                                    class="form-control"
                                    autocomplete="family-name"
                                />
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="cdh-form-label" for="correo">Correo electrónico</label>
                                <input
                                    id="correo"
                                    v-model="formulario.email"
                                    type="email"
                                    inputmode="email"
                                    autocomplete="email"
                                    class="form-control"
                                />
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="cdh-form-label" for="telefono">Teléfono</label>
                                <input
                                    id="telefono"
                                    v-model="formulario.phone"
                                    type="tel"
                                    inputmode="tel"
                                    autocomplete="tel"
                                    class="form-control"
                                />
                            </div>
                            <div class="col-12">
                                <label class="cdh-form-label" for="direccion">Dirección</label>
                                <input
                                    id="direccion"
                                    v-model="formulario.address"
                                    class="form-control"
                                    autocomplete="street-address"
                                />
                            </div>
                        </div>

                        <AppButton type="submit" variant="primary" class="mt-4" :loading="enviando">
                            Enviar solicitud de actualización
                        </AppButton>
                    </div>
                </form>
            </div>

            <div class="col-12 col-lg-5 d-flex flex-column gap-4">
                <section class="cdh-card">
                    <div class="cdh-card__header d-flex justify-content-between align-items-center gap-2 flex-wrap">
                        <h2 class="cdh-card__title mb-0">
                            <i class="bi bi-bell me-2 text-primary" aria-hidden="true" />
                            Notificaciones en este dispositivo
                        </h2>
                        <span
                            class="cdh-badge"
                            :class="push.subscribed.value ? 'cdh-badge--success' : 'cdh-badge--neutral'"
                        >
                            {{ push.subscribed.value ? 'Activadas' : 'Desactivadas' }}
                        </span>
                    </div>
                    <div class="cdh-card__body">
                        <p class="cdh-text-sm cdh-text-muted mb-3">
                            Reciba avisos al instante cuando soporte responda su consulta, le solicitemos un documento o revisemos su solicitud de perfil.
                        </p>

                        <AppAlert v-if="pushNotice" variant="success" :message="pushNotice" class="mb-3" />
                        <AppAlert v-if="pushError" variant="danger" :message="pushError" class="mb-3" />

                        <div v-if="push.needsIosHomeScreen.value" class="alert alert-info py-2 px-3 small mb-3">
                            <i class="bi bi-phone me-1" aria-hidden="true" />
                            En iPhone o iPad, pulse <strong>Compartir</strong> y luego <strong>Añadir a pantalla de inicio</strong> para activar las notificaciones.
                        </div>

                        <div v-else-if="push.isDenied.value" class="alert alert-warning py-2 px-3 small mb-3">
                            <i class="bi bi-shield-exclamation me-1" aria-hidden="true" />
                            Las notificaciones están bloqueadas en su navegador. Habilítelas desde el candado de la barra de direcciones y recargue esta página.
                        </div>

                        <div v-else-if="!push.supported.value" class="alert alert-secondary py-2 px-3 small mb-3">
                            Este navegador no admite notificaciones push.
                        </div>

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <AppButton
                                v-if="!push.subscribed.value"
                                variant="primary"
                                size="sm"
                                :loading="push.busy.value"
                                :disabled="!push.supported.value || push.needsIosHomeScreen.value || push.isDenied.value"
                                @click="activarPush"
                            >
                                <i class="bi bi-bell-fill me-1" aria-hidden="true" />
                                Activar notificaciones
                            </AppButton>
                            <AppButton
                                v-else
                                variant="secondary"
                                size="sm"
                                :loading="push.busy.value"
                                @click="desactivarPush"
                            >
                                <i class="bi bi-bell-slash me-1" aria-hidden="true" />
                                Desactivar en este dispositivo
                            </AppButton>
                        </div>

                        <div class="form-check form-switch mb-3">
                            <input
                                id="portal-push-privacy"
                                v-model="pushPrivacyMode"
                                class="form-check-input"
                                type="checkbox"
                                role="switch"
                                :disabled="savingPushPrivacy"
                                @change="cambiarModoDiscreto"
                            />
                            <label class="form-check-label small" for="portal-push-privacy">
                                <strong>Modo discreto en pantalla bloqueada</strong>
                                <span class="d-block text-body-secondary">
                                    Oculta el asunto o resumen del mensaje en la notificación del teléfono.
                                </span>
                            </label>
                        </div>

                        <div v-if="pushDevices.length > 0" class="border-top pt-3">
                            <p class="cdh-text-xs text-uppercase fw-semibold text-body-secondary mb-2">
                                Dispositivos vinculados ({{ pushDevices.length }})
                            </p>
                            <div class="d-flex flex-column gap-2">
                                <div
                                    v-for="device in pushDevices"
                                    :key="device.id"
                                    class="d-flex justify-content-between align-items-center gap-2 flex-wrap p-2 rounded border bg-body-tertiary"
                                >
                                    <div class="small">
                                        <div class="fw-medium d-flex align-items-center gap-2 flex-wrap">
                                            <span>{{ device.label }}</span>
                                            <span
                                                v-if="push.currentFingerprint.value && device.fingerprint && push.currentFingerprint.value === device.fingerprint"
                                                class="badge text-bg-primary"
                                            >
                                                Este dispositivo
                                            </span>
                                        </div>
                                        <div class="text-body-secondary cdh-text-xs">
                                            {{ device.last_success_at ? `Última entrega: ${fechaHora(device.last_success_at)}` : 'Registrado recientemente' }}
                                        </div>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <AppButton
                                            variant="ghost"
                                            size="sm"
                                            :loading="testingDeviceId === device.id"
                                            @click="probarDispositivo(device)"
                                        >
                                            Probar
                                        </AppButton>
                                        <AppButton
                                            variant="ghost"
                                            size="sm"
                                            :loading="revokingDeviceId === device.id"
                                            @click="revocarDispositivo(device)"
                                        >
                                            Quitar
                                        </AppButton>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <div class="cdh-card">
                    <div class="cdh-card__header">
                        <h2 class="cdh-card__title">Mis solicitudes</h2>
                    </div>
                    <div v-if="solicitudes.length === 0" class="cdh-card__body">
                        <AppEmptyState
                            title="Sin solicitudes"
                            description="No ha enviado solicitudes de actualización."
                        />
                    </div>
                    <div v-else class="list-group list-group-flush">
                        <div
                            v-for="s in solicitudes"
                            :key="s.id"
                            class="list-group-item px-4 py-3"
                        >
                            <div class="d-flex justify-content-between align-items-center gap-2">
                                <span class="cdh-badge" :class="statusBadge(s.status)">
                                    {{ s.status_label }}
                                </span>
                                <small class="cdh-text-xs cdh-text-muted">{{ fecha(s.created_at) }}</small>
                            </div>
                            <ul class="small mb-0 mt-2 ps-3">
                                <li v-for="(valor, campo) in s.proposed_changes" :key="campo">
                                    <strong>{{ labelForField(String(campo)) }}:</strong> {{ valor }}
                                </li>
                            </ul>
                            <p
                                v-if="s.review_note"
                                class="small mb-0 mt-2"
                                :class="s.status === 'rejected' ? 'cdh-danger' : 'cdh-text-muted'"
                            >
                                {{ s.review_note }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>