<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppFormField from '@/components/ui/AppFormField.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { api } from '@/services/api';
import { ApiError } from '@/services/http';
import { useToastStore } from '@/stores/toast';

import type { PushOverviewPayload } from '@/types/api';

const toast = useToastStore();

const overview = ref<PushOverviewPayload | null>(null);
const loading = ref(true);
const error = ref<string | null>(null);

const saving = ref(false);
const generating = ref(false);
const purging = ref(false);
const saveError = ref<string | null>(null);
const requiresConfirmation = ref(false);
const requiresGenerateConfirmation = ref(false);

const testingId = ref<number | null>(null);
const revokingId = ref<number | null>(null);

const vapidForm = reactive({
    public_key: '',
    private_key: '',
    subject: '',
});

async function load(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        overview.value = await api.push.overview();
        vapidForm.subject = overview.value.vapid.subject ?? '';
    } catch (caught) {
        error.value = caught instanceof ApiError
            ? caught.message
            : 'No fue posible cargar la configuración de notificaciones push.';
    } finally {
        loading.value = false;
    }
}

async function saveVapid(confirm = false): Promise<void> {
    saving.value = true;
    saveError.value = null;

    try {
        const payload: { public_key?: string; private_key?: string; subject?: string; confirm?: boolean } = { confirm };
        if (vapidForm.public_key.trim()) payload.public_key = vapidForm.public_key.trim();
        if (vapidForm.private_key.trim()) payload.private_key = vapidForm.private_key.trim();
        if (vapidForm.subject.trim() && vapidForm.subject.trim() !== (overview.value?.vapid.subject ?? '')) {
            payload.subject = vapidForm.subject.trim();
        }

        const result = await api.push.saveVapidKeys(payload);

        if (result.requires_confirmation) {
            requiresConfirmation.value = true;
            return;
        }

        requiresConfirmation.value = false;
        vapidForm.public_key = '';
        vapidForm.private_key = '';
        toast.success(result.message || 'Claves VAPID actualizadas.');
        await load();
    } catch (caught) {
        if (caught instanceof ApiError && caught.status === 409) {
            requiresConfirmation.value = true;
            return;
        }
        saveError.value = caught instanceof ApiError
            ? caught.message
            : 'No fue posible guardar las claves VAPID.';
    } finally {
        saving.value = false;
    }
}

async function generateVapid(confirm = false): Promise<void> {
    generating.value = true;
    saveError.value = null;

    try {
        const result = await api.push.generateVapidKeys(confirm);

        if (result.requires_confirmation) {
            requiresGenerateConfirmation.value = true;
            return;
        }

        requiresGenerateConfirmation.value = false;
        toast.success(result.message || 'Nuevo par VAPID generado.');
        await load();
    } catch (caught) {
        if (caught instanceof ApiError && caught.status === 409) {
            requiresGenerateConfirmation.value = true;
            return;
        }
        saveError.value = caught instanceof ApiError
            ? caught.message
            : 'No fue posible generar el par VAPID.';
    } finally {
        generating.value = false;
    }
}

async function purgeFailed(): Promise<void> {
    purging.value = true;

    try {
        const result = await api.push.purgeFailedDevices();
        toast.success(result.message);
        await load();
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible limpiar los dispositivos fallidos.');
    } finally {
        purging.value = false;
    }
}

async function testDevice(id: number): Promise<void> {
    testingId.value = id;

    try {
        const result = await api.pushDevices.test(id);
        if (result.outcome === 'accepted') {
            toast.success(result.detail || 'Notificación de prueba aceptada por el servicio push.');
        } else {
            toast.warning(result.detail || 'La prueba no pudo confirmarse.');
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
        const result = await api.pushDevices.revoke(id);
        toast.success(result.message || 'Dispositivo revocado.');
        await load();
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible revocar el dispositivo.');
    } finally {
        revokingId.value = null;
    }
}

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }
    const parsed = new Date(value);
    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('es-CO');
}

onMounted(load);
</script>

<template>
    <section class="cdh-content">
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Push y dispositivos</h1>
                <p class="cdh-page-header__subtitle">
                    Claves VAPID, suscripciones registradas y estado de entregas push.
                </p>
            </div>

            <RouterLink :to="{ name: 'settings' }" class="btn btn-outline-secondary btn-sm">
                Volver a configuración
            </RouterLink>
        </header>

        <AppLoading v-if="loading" label="Cargando configuración push…" />

        <AppAlert v-else-if="error" variant="danger" :title="error" class="mb-4" />

        <template v-else-if="overview">
            <div class="cdh-grid-2 mb-4">
                <article class="cdh-card">
                    <div class="cdh-card__body">
                        <h2 class="cdh-card__title">Estado VAPID</h2>
                        <p class="mb-2">
                            <span
                                class="cdh-badge"
                                :class="overview.vapid.configured ? 'cdh-badge--success' : 'cdh-badge--warning'"
                            >
                                {{ overview.vapid.configured ? 'Configurado' : 'Sin configurar' }}
                            </span>
                            <span class="ms-2 small text-body-secondary">
                                Origen: {{ overview.vapid.source }}
                            </span>
                        </p>
                        <p v-if="overview.vapid.public_key" class="small text-break mb-2">
                            <strong>Clave pública:</strong> <code>{{ overview.vapid.public_key }}</code>
                        </p>
                        <p v-if="overview.vapid.subject" class="small text-break mb-2">
                            <strong>Identificador (Subject):</strong>
                            <code class="ms-1">{{ overview.vapid.subject }}</code>
                            <span
                                class="cdh-badge ms-2"
                                :class="overview.vapid.subject_valid ? 'cdh-badge--success' : 'cdh-badge--danger'"
                            >
                                {{ overview.vapid.subject_valid ? 'Válido' : 'Dominio inválido' }}
                            </span>
                        </p>
                        <p class="small text-body-secondary mb-0">
                            {{ overview.vapid.rotation_warning }}
                        </p>
                    </div>
                </article>

                <article class="cdh-card">
                    <div class="cdh-card__body">
                        <h2 class="cdh-card__title">Resumen de dispositivos</h2>
                        <ul class="list-unstyled mb-2 small">
                            <li><strong>Dispositivos registrados:</strong> {{ overview.counts.devices }}</li>
                            <li><strong>Activos:</strong> {{ overview.counts.active }}</li>
                            <li><strong>Fallidos:</strong> {{ overview.counts.failed }}</li>
                            <li><strong>Personas con push:</strong> {{ overview.counts.people }}</li>
                            <li><strong>Recordatorios recibidos:</strong> {{ overview.acknowledgements.received_tasks }}</li>
                            <li><strong>Recordatorios descartados:</strong> {{ overview.acknowledgements.dismissed_tasks }}</li>
                        </ul>
                        <p class="small text-body-secondary mb-0">{{ overview.acknowledgements.note }}</p>
                    </div>
                </article>
            </div>

            <article class="cdh-card mb-4">
                <div class="cdh-card__body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h2 class="cdh-card__title mb-0">Configurar o rotar claves VAPID</h2>
                        <AppButton
                            variant="secondary"
                            size="sm"
                            :loading="generating"
                            @click="generateVapid(false)"
                        >
                            <i class="bi bi-key me-1" aria-hidden="true" />
                            Generar nuevo par VAPID
                        </AppButton>
                    </div>

                    <AppAlert v-if="saveError" variant="danger" :title="saveError" class="mb-3" />

                    <AppAlert
                        v-if="requiresConfirmation"
                        variant="warning"
                        title="Rotar las claves VAPID invalida todas las suscripciones push actuales."
                        class="mb-3"
                    >
                        <AppButton variant="danger" size="sm" :loading="saving" @click="saveVapid(true)">
                            Confirmar rotación de claves
                        </AppButton>
                    </AppAlert>

                    <AppAlert
                        v-if="requiresGenerateConfirmation"
                        variant="warning"
                        title="Generar un nuevo par VAPID reemplazará el actual e invalidará todas las suscripciones activas."
                        class="mb-3"
                    >
                        <AppButton variant="danger" size="sm" :loading="generating" @click="generateVapid(true)">
                            Confirmar generación de nuevas claves
                        </AppButton>
                    </AppAlert>

                    <form class="cdh-form" @submit.prevent="saveVapid(false)">
                        <AppFormField
                            v-model="vapidForm.subject"
                            label="Identificador de contacto (VAPID Subject)"
                            name="vapid-subject"
                            placeholder="https://tu-dominio.com o mailto:soporte@tu-dominio.com"
                            hint="Requerido por Apple Push y Mozilla: debe ser una URL https:// o correo mailto: con dominio real (no .local)."
                        />
                        <AppFormField
                            v-model="vapidForm.public_key"
                            label="Clave pública VAPID (Base64URL)"
                            name="vapid-public-key"
                        />
                        <AppFormField
                            v-model="vapidForm.private_key"
                            label="Clave privada VAPID (Base64URL)"
                            name="vapid-private-key"
                            type="password"
                        />
                        <div>
                            <AppButton type="submit" :loading="saving">Guardar configuración VAPID</AppButton>
                        </div>
                    </form>
                </div>
            </article>

            <article class="cdh-card">
                <div class="cdh-card__body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h2 class="cdh-card__title mb-0">Suscripciones push</h2>
                        <AppButton
                            v-if="overview.counts.failed > 0"
                            variant="secondary"
                            size="sm"
                            :loading="purging"
                            @click="purgeFailed"
                        >
                            Limpiar fallidos ({{ overview.counts.failed }})
                        </AppButton>
                    </div>

                    <AppEmptyState
                        v-if="overview.devices.length === 0"
                        title="Sin dispositivos registrados"
                        description="Ningún usuario ha activado las notificaciones push en este entorno."
                    />

                    <div v-else class="cdh-table-wrap">
                        <table class="cdh-table">
                            <thead>
                                <tr>
                                    <th scope="col">Usuario</th>
                                    <th scope="col">Dispositivo</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col">Último envío</th>
                                    <th scope="col"><span class="cdh-visually-hidden">Acciones</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="device in overview.devices" :key="device.id">
                                    <td data-label="Usuario">{{ device.user?.name || '—' }}</td>
                                    <td data-label="Dispositivo">
                                        <div>{{ device.label }}</div>
                                        <small class="text-body-secondary">{{ device.host }}</small>
                                    </td>
                                    <td data-label="Estado">
                                        <span
                                            class="cdh-badge"
                                            :class="device.active ? 'cdh-badge--success' : 'cdh-badge--danger'"
                                        >
                                            {{ device.active ? 'Activo' : 'Fallido' }}
                                        </span>
                                    </td>
                                    <td data-label="Último envío">{{ formatDate(device.last_success_at) }}</td>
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
                                            Revocar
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
