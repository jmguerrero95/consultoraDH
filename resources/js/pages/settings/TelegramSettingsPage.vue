<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppFormField from '@/components/ui/AppFormField.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import AppModal from '@/components/ui/AppModal.vue';
import { businessApi } from '@/services/api';
import { ApiError } from '@/services/http';
import { useToastStore } from '@/stores/toast';

import type {
    TelegramDelivery,
    TelegramEndpoint,
    TelegramEventDefinition,
    TelegramEventPreference,
    TelegramReconciliation,
    TelegramStatusPayload,
} from '@/types/api';

/**
 * Full administrative console for Telegram.
 *
 * Exposes every operational control the backend offers:
 * 1. Destinations (administrative channels & bound staff personal chats, with revoke).
 * 2. Bot credentials (verified via live `getMe` before persisting) & Webhook lifecycle
 *    (live probe, registration + `/` command menu sync, zero-downtime secret rotation, disable).
 * 3. Recent deliveries ledger with status filter and error codes.
 * 4. Pending external-effect reconciliations (`failed_external`).
 */

type AdminTab = 'destinations' | 'bot' | 'deliveries' | 'reconciliations';

const toast = useToastStore();

/** Delivered to the private chat of one person, never to a shared destination. */
const PERSONAL_ONLY_EVENTS = ['task_reminder', 'report_available'];

const EVENT_PREFERENCES = ref<{ value: TelegramEventPreference; label: string }[]>([
    { value: 'support_sla_breach', label: 'Incumplimiento de SLA' },
    { value: 'automation_alert', label: 'Alerta de automatización' },
    { value: 'document_overdue', label: 'Documento vencido' },
]);

const eventDefinitions = ref<Record<string, TelegramEventDefinition>>({});

const activeTab = ref<AdminTab>('destinations');
const kindFilter = ref<'all' | 'admin' | 'personal'>('all');

const endpoints = ref<TelegramEndpoint[]>([]);
const loading = ref(true);
const error = ref<string | null>(null);

const statusData = ref<TelegramStatusPayload | null>(null);
const webhookInfo = ref<Record<string, unknown> | null>(null);
const webhookBusy = ref(false);
const webhookError = ref<string | null>(null);

const deliveries = ref<TelegramDelivery[]>([]);
const deliveriesLoading = ref(false);
const deliveryStatusFilter = ref('');

const reconciliations = ref<TelegramReconciliation[]>([]);
const reconciliationsLoading = ref(false);
const reconciliationFilter = ref<'pending' | 'resolved' | 'all'>('pending');

let requestId = 0;

const filteredEndpoints = computed(() => {
    if (kindFilter.value === 'all') {
        return endpoints.value;
    }

    return endpoints.value.filter((ep) => (ep.kind ?? 'admin') === kindFilter.value);
});

const hasMixedKinds = computed(() => {
    const kinds = new Set(endpoints.value.map((ep) => ep.kind ?? 'admin'));

    return kinds.size > 1;
});

async function load(): Promise<void> {
    const current = ++requestId;

    loading.value = true;
    error.value = null;

    try {
        const payload = await businessApi.telegram.list();

        if (current !== requestId) {
            return;
        }

        endpoints.value = Array.isArray(payload) ? payload : [];
    } catch (cause) {
        if (current !== requestId) {
            return;
        }

        endpoints.value = [];
        error.value = cause instanceof ApiError ? cause.message : 'No fue posible cargar los destinos.';
    } finally {
        if (current === requestId) {
            loading.value = false;
        }
    }
}

async function loadStatus(): Promise<void> {
    try {
        const payload = await businessApi.telegram.status();
        if (payload && typeof payload === 'object' && 'bot' in payload && 'counts' in payload) {
            statusData.value = payload;
        }
    } catch {
        // Status banner is progressive enhancement; never block the destinations table.
    }
}

async function loadEvents(): Promise<void> {
    try {
        const payload = await businessApi.telegram.events();
        if (!payload || typeof payload !== 'object' || !('events' in payload)) {
            return;
        }

        const definitions = payload.events ?? {};
        eventDefinitions.value = definitions;

        EVENT_PREFERENCES.value = (payload.admin_available ?? payload.available ?? [])
            .filter((key: string) => {
                const definition = definitions[key];

                return definition !== undefined
                    && definition.available
                    && !PERSONAL_ONLY_EVENTS.includes(key);
            })
            .map((key: string) => ({
                value: key as TelegramEventPreference,
                label: definitions[key].label,
            }));
    } catch {
        // Maintain defaults if the catalogue cannot be read.
    }
}

async function loadDeliveries(): Promise<void> {
    deliveriesLoading.value = true;

    try {
        const payload = await businessApi.telegram.deliveries({
            status: deliveryStatusFilter.value || undefined,
            per_page: 25,
        });
        deliveries.value = Array.isArray(payload?.data) ? payload.data : [];
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No fue posible cargar las entregas.');
    } finally {
        deliveriesLoading.value = false;
    }
}

async function loadReconciliations(): Promise<void> {
    reconciliationsLoading.value = true;

    try {
        const payload = await businessApi.telegram.reconciliations({
            state: reconciliationFilter.value,
            per_page: 25,
        });
        reconciliations.value = Array.isArray(payload?.data) ? payload.data : [];
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No fue posible cargar las conciliaciones.');
    } finally {
        reconciliationsLoading.value = false;
    }
}

function selectTab(tab: AdminTab): void {
    activeTab.value = tab;

    if (tab === 'deliveries' && deliveries.value.length === 0) {
        void loadDeliveries();
    } else if (tab === 'reconciliations' && reconciliations.value.length === 0) {
        void loadReconciliations();
    }
}

onMounted(() => {
    void load();
    void loadEvents();
    void loadStatus();
});

function eventLabel(value: string): string {
    return EVENT_PREFERENCES.value.find((event) => event.value === value)?.label
        ?? eventDefinitions.value[value]?.label
        ?? value;
}

function storedUnavailable(endpoint: TelegramEndpoint): string[] {
    const offered = new Set(EVENT_PREFERENCES.value.map((event) => event.value));

    return (endpoint.event_preferences ?? []).filter((preference) => !offered.has(preference));
}

function storedUnavailableReason(value: string): string {
    return eventDefinitions.value[value]?.unavailable_reason
        ?? 'Este evento no se ofrece como suscripción nueva; el valor guardado se conserva.';
}

function scopeLabel(endpoint: TelegramEndpoint): string {
    if (endpoint.kind === 'personal') {
        return endpoint.owner ? `Personal · ${endpoint.owner.name}` : 'Chat personal';
    }

    return endpoint.conversation_id === null || endpoint.conversation_id === undefined
        ? 'Todos los chats'
        : `Conversación #${endpoint.conversation_id}`;
}

function formatDate(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }
    const parsed = new Date(value);

    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('es-CO');
}

function deliveryStatusBadge(status: string): string {
    return {
        sent: 'cdh-badge--success',
        pending: 'cdh-badge--info',
        sending: 'cdh-badge--info',
        failed: 'cdh-badge--warning',
        unknown: 'cdh-badge--danger',
        suppressed: 'cdh-badge--danger',
    }[status] ?? 'cdh-badge--neutral';
}

// --- Create and edit destination --------------------------------------------

const formOpen = ref(false);
const editing = ref<TelegramEndpoint | null>(null);
const submitting = ref(false);
const formError = ref<string | null>(null);

const form = reactive({
    label: '',
    chat_id: '',
    conversation_id: '',
    enabled: true,
    event_preferences: [] as TelegramEventPreference[],
});

function openCreate(): void {
    editing.value = null;
    form.label = '';
    form.chat_id = '';
    form.conversation_id = '';
    form.enabled = true;
    form.event_preferences = [];
    formError.value = null;

    formOpen.value = true;
}

function openEdit(endpoint: TelegramEndpoint): void {
    editing.value = endpoint;
    form.label = endpoint.label;
    form.chat_id = endpoint.chat_id;
    form.conversation_id = endpoint.conversation_id === null || endpoint.conversation_id === undefined
        ? ''
        : String(endpoint.conversation_id);
    form.enabled = endpoint.enabled;
    form.event_preferences = [...(endpoint.event_preferences ?? [])];
    formError.value = null;

    formOpen.value = true;
}

async function save(): Promise<void> {
    submitting.value = true;
    formError.value = null;

    const payload: {
        label: string;
        conversation_id: number | null;
        enabled: boolean;
        event_preferences: TelegramEventPreference[];
        chat_id?: string;
    } = {
        label: form.label,
        conversation_id: form.conversation_id === '' ? null : Number(form.conversation_id),
        enabled: form.enabled,
        event_preferences: form.event_preferences,
    };

    if (editing.value === null) {
        payload.chat_id = form.chat_id;
    }

    try {
        if (editing.value === null) {
            await businessApi.telegram.create({
                ...payload,
                chat_id: form.chat_id,
            });
            toast.success('Destino creado');
        } else {
            await businessApi.telegram.update(editing.value.id, payload);
            toast.success('Destino actualizado');
        }

        formOpen.value = false;
        await Promise.all([load(), loadStatus()]);
    } catch (cause) {
        formError.value = cause instanceof ApiError ? cause.message : 'No fue posible guardar el destino.';
    } finally {
        submitting.value = false;
    }
}

// --- Test, toggle and revoke destination ------------------------------------

const busyEndpointId = ref<number | null>(null);
const revokingTarget = ref<TelegramEndpoint | null>(null);
const revokeBusy = ref(false);

async function sendTest(endpoint: TelegramEndpoint): Promise<void> {
    busyEndpointId.value = endpoint.id;

    try {
        const result = await businessApi.telegram.test(endpoint.id);
        toast.success(result.message);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No fue posible encolar el mensaje.');
    } finally {
        busyEndpointId.value = null;
    }
}

async function toggleEnabled(endpoint: TelegramEndpoint): Promise<void> {
    busyEndpointId.value = endpoint.id;

    try {
        await businessApi.telegram.update(endpoint.id, { enabled: !endpoint.enabled });
        await Promise.all([load(), loadStatus()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No fue posible cambiar el estado.');
    } finally {
        busyEndpointId.value = null;
    }
}

async function confirmRevoke(): Promise<void> {
    if (!revokingTarget.value) {
        return;
    }

    revokeBusy.value = true;

    try {
        const res = await businessApi.telegram.revoke(revokingTarget.value.id);
        toast.success(res.message || 'Destino eliminado.');
        revokingTarget.value = null;
        await Promise.all([load(), loadStatus()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No fue posible revocar el destino.');
    } finally {
        revokeBusy.value = false;
    }
}

// --- Bot credentials & webhook management -----------------------------------

const credentialsForm = reactive({
    bot_token: '',
    bot_username: '',
    webhook_secret: '',
});
const credentialsBusy = ref(false);
const credentialsError = ref<string | null>(null);
const disableWebhookOpen = ref(false);

async function saveCredentials(): Promise<void> {
    credentialsBusy.value = true;
    credentialsError.value = null;

    const payload: { bot_token?: string; bot_username?: string; webhook_secret?: string; verify?: boolean } = {};
    if (credentialsForm.bot_token.trim() !== '') {
        payload.bot_token = credentialsForm.bot_token.trim();
        payload.verify = true;
    }
    if (credentialsForm.bot_username.trim() !== '') {
        payload.bot_username = credentialsForm.bot_username.trim().replace(/^@/, '');
    }
    if (credentialsForm.webhook_secret.trim() !== '') {
        payload.webhook_secret = credentialsForm.webhook_secret.trim();
    }

    if (Object.keys(payload).length === 0) {
        credentialsError.value = 'Ingrese al menos un campo para actualizar.';
        credentialsBusy.value = false;

        return;
    }

    try {
        const res = await businessApi.telegram.saveCredentials(payload);
        toast.success(res.message || 'Credenciales verificadas y guardadas.');
        credentialsForm.bot_token = '';
        credentialsForm.webhook_secret = '';
        credentialsForm.bot_username = '';
        await loadStatus();
    } catch (cause) {
        credentialsError.value = cause instanceof ApiError
            ? cause.message
            : 'No fue posible guardar las credenciales del bot.';
    } finally {
        credentialsBusy.value = false;
    }
}

async function probeWebhook(): Promise<void> {
    webhookBusy.value = true;
    webhookError.value = null;

    try {
        webhookInfo.value = await businessApi.telegram.webhookStatus();
    } catch (cause) {
        webhookError.value = cause instanceof ApiError
            ? cause.message
            : 'No fue posible consultar el estado del webhook en Telegram.';
    } finally {
        webhookBusy.value = false;
    }
}

async function registerWebhook(): Promise<void> {
    webhookBusy.value = true;
    webhookError.value = null;

    try {
        const res = await businessApi.telegram.registerWebhook();
        toast.success(res.message || 'Webhook registrado.');
        await Promise.all([loadStatus(), probeWebhook()]);
    } catch (cause) {
        webhookError.value = cause instanceof ApiError
            ? cause.message
            : 'No fue posible registrar el webhook.';
    } finally {
        webhookBusy.value = false;
    }
}

async function rotateWebhookSecret(): Promise<void> {
    webhookBusy.value = true;
    webhookError.value = null;

    try {
        const res = await businessApi.telegram.rotateWebhookSecret();
        toast.success(res.message || 'Secreto del webhook rotado sin interrupción.');
        await loadStatus();
    } catch (cause) {
        webhookError.value = cause instanceof ApiError
            ? cause.message
            : 'No fue posible rotar el secreto del webhook.';
    } finally {
        webhookBusy.value = false;
    }
}

async function confirmDisableWebhook(): Promise<void> {
    webhookBusy.value = true;
    webhookError.value = null;

    try {
        const res = await businessApi.telegram.disableWebhook();
        toast.success(res.message || 'Webhook desactivado.');
        disableWebhookOpen.value = false;
        webhookInfo.value = null;
        await loadStatus();
    } catch (cause) {
        webhookError.value = cause instanceof ApiError
            ? cause.message
            : 'No fue posible desactivar el webhook.';
    } finally {
        webhookBusy.value = false;
    }
}

// --- Reconciliation resolution ----------------------------------------------

const reconcilingRow = ref<TelegramReconciliation | null>(null);
const reconcileForm = reactive({
    outcome: 'effect_confirmed' as 'effect_confirmed' | 'effect_not_performed' | 'inconclusive',
    note: '',
});
const reconcileBusy = ref(false);
const reconcileError = ref<string | null>(null);

function openReconcile(row: TelegramReconciliation): void {
    reconcilingRow.value = row;
    reconcileForm.outcome = 'effect_confirmed';
    reconcileForm.note = '';
    reconcileError.value = null;
}

async function submitReconciliation(): Promise<void> {
    if (!reconcilingRow.value) {
        return;
    }

    if (reconcileForm.note.trim().length < 5) {
        reconcileError.value = 'Escriba una nota explicativa de al menos 5 caracteres.';

        return;
    }

    reconcileBusy.value = true;
    reconcileError.value = null;

    try {
        const res = await businessApi.telegram.resolveReconciliation(reconcilingRow.value.id, {
            outcome: reconcileForm.outcome,
            note: reconcileForm.note.trim(),
        });
        toast.success(res.message || 'Conciliación registrada.');
        reconcilingRow.value = null;
        await Promise.all([loadReconciliations(), loadStatus()]);
    } catch (cause) {
        reconcileError.value = cause instanceof ApiError
            ? cause.message
            : 'No fue posible registrar la conciliación.';
    } finally {
        reconcileBusy.value = false;
    }
}
</script>

<template>
    <section class="cdh-content">
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Notificaciones por Telegram</h1>
                <p class="cdh-page-header__subtitle">
                    {{ endpoints.length }}
                    {{ endpoints.length === 1 ? 'destino configurado' : 'destinos configurados' }}
                </p>
            </div>

            <div class="d-flex flex-wrap gap-2">
                <RouterLink :to="{ name: 'settings' }" class="btn btn-outline-secondary btn-sm">
                    Volver a configuración
                </RouterLink>
                <AppButton icon="bi-plus-lg" @click="openCreate">Nuevo destino</AppButton>
            </div>
        </header>

        <!-- Executive status summary strip -->
        <div v-if="statusData" class="row g-3 mb-4">
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="cdh-card h-100">
                    <div class="cdh-card__body py-3">
                        <div class="cdh-text-xs text-uppercase text-body-secondary fw-semibold mb-1">
                            Bot de Telegram
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span
                                class="cdh-badge"
                                :class="statusData.bot.configured ? 'cdh-badge--success' : 'cdh-badge--warning'"
                            >
                                {{ statusData.bot.configured ? 'Configurado' : 'Sin configurar' }}
                            </span>
                            <span v-if="statusData.bot.username" class="small fw-medium">
                                @{{ statusData.bot.username }}
                            </span>
                        </div>
                        <div class="cdh-text-xs text-body-secondary mt-1">
                            Origen: {{ statusData.bot.source }}
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="cdh-card h-100">
                    <div class="cdh-card__body py-3">
                        <div class="cdh-text-xs text-uppercase text-body-secondary fw-semibold mb-1">
                            Destinos activos
                        </div>
                        <div class="h5 mb-0 fw-semibold">{{ statusData.counts.enabled }}</div>
                        <div class="cdh-text-xs text-body-secondary mt-1">
                            {{ statusData.counts.admin }} administrativos · {{ statusData.counts.personal }} personales
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="cdh-card h-100">
                    <div class="cdh-card__body py-3">
                        <div class="cdh-text-xs text-uppercase text-body-secondary fw-semibold mb-1">
                            Conciliaciones pendientes
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="h5 mb-0 fw-semibold">{{ statusData.counts.pending_reconciliations }}</span>
                            <span
                                v-if="statusData.counts.pending_reconciliations > 0"
                                class="cdh-badge cdh-badge--warning"
                            >
                                Revisar
                            </span>
                        </div>
                        <div class="cdh-text-xs text-body-secondary mt-1">
                            Actualizaciones con efecto externo incierto
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="cdh-card h-100">
                    <div class="cdh-card__body py-3">
                        <div class="cdh-text-xs text-uppercase text-body-secondary fw-semibold mb-1">
                            Último incidente de envío
                        </div>
                        <div v-if="statusData.last_error" class="small">
                            <span class="cdh-badge cdh-badge--danger me-1">{{ statusData.last_error.status }}</span>
                            <code>{{ statusData.last_error.code ?? 'error' }}</code>
                            <div class="cdh-text-xs text-body-secondary mt-1">
                                {{ formatDate(statusData.last_error.at) }}
                            </div>
                        </div>
                        <div v-else class="small text-success fw-medium">
                            <i class="bi bi-check-circle me-1" aria-hidden="true" />
                            Sin errores recientes
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Navigation tabs -->
        <ul class="nav nav-tabs mb-4" role="tablist">
            <li class="nav-item" role="presentation">
                <button
                    type="button"
                    class="nav-link"
                    :class="{ active: activeTab === 'destinations' }"
                    @click="selectTab('destinations')"
                >
                    <i class="bi bi-send me-1" aria-hidden="true" />
                    Destinos
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button
                    type="button"
                    class="nav-link"
                    :class="{ active: activeTab === 'bot' }"
                    @click="selectTab('bot')"
                >
                    <i class="bi bi-robot me-1" aria-hidden="true" />
                    Bot y Webhook
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button
                    type="button"
                    class="nav-link"
                    :class="{ active: activeTab === 'deliveries' }"
                    @click="selectTab('deliveries')"
                >
                    <i class="bi bi-clock-history me-1" aria-hidden="true" />
                    Entregas recientes
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button
                    type="button"
                    class="nav-link d-flex align-items-center gap-2"
                    :class="{ active: activeTab === 'reconciliations' }"
                    @click="selectTab('reconciliations')"
                >
                    <span>
                        <i class="bi bi-shield-check me-1" aria-hidden="true" />
                        Conciliaciones
                    </span>
                    <span
                        v-if="statusData && statusData.counts.pending_reconciliations > 0"
                        class="badge text-bg-warning"
                    >
                        {{ statusData.counts.pending_reconciliations }}
                    </span>
                </button>
            </li>
        </ul>

        <!-- TAB 1: Destinations -->
        <div v-show="activeTab === 'destinations'">
            <AppAlert v-if="error" variant="danger" :title="error" class="mb-4" />

            <div v-if="hasMixedKinds" class="d-flex gap-2 mb-3 flex-wrap">
                <button
                    type="button"
                    class="btn btn-sm"
                    :class="kindFilter === 'all' ? 'btn-primary' : 'btn-outline-secondary'"
                    @click="kindFilter = 'all'"
                >
                    Todos ({{ endpoints.length }})
                </button>
                <button
                    type="button"
                    class="btn btn-sm"
                    :class="kindFilter === 'admin' ? 'btn-primary' : 'btn-outline-secondary'"
                    @click="kindFilter = 'admin'"
                >
                    Administrativos
                </button>
                <button
                    type="button"
                    class="btn btn-sm"
                    :class="kindFilter === 'personal' ? 'btn-primary' : 'btn-outline-secondary'"
                    @click="kindFilter = 'personal'"
                >
                    Chats personales
                </button>
            </div>

            <AppLoading v-if="loading && endpoints.length === 0" label="Cargando destinos" />

            <AppEmptyState
                v-else-if="!error && endpoints.length === 0"
                title="No hay destinos de Telegram"
                description="Cree un destino con el chat id que entrega el bot para empezar a recibir avisos."
                action-label="Nuevo destino"
                @action="openCreate"
            />

            <div v-else class="cdh-table-wrap">
                <table class="cdh-table">
                    <caption class="cdh-visually-hidden">Destinos de notificación por Telegram</caption>
                    <thead>
                        <tr>
                            <th scope="col">Etiqueta</th>
                            <th scope="col">Chat ID</th>
                            <th scope="col">Alcance</th>
                            <th scope="col">Eventos</th>
                            <th scope="col">Estado</th>
                            <th scope="col"><span class="cdh-visually-hidden">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="endpoint in filteredEndpoints" :key="endpoint.id">
                            <td data-label="Etiqueta">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <strong>{{ endpoint.label }}</strong>
                                    <span
                                        v-if="endpoint.kind === 'personal'"
                                        class="cdh-badge cdh-badge--neutral"
                                    >
                                        Personal
                                    </span>
                                </div>
                            </td>
                            <td data-label="Chat ID"><code>{{ endpoint.chat_id }}</code></td>
                            <td data-label="Alcance">{{ scopeLabel(endpoint) }}</td>
                            <td data-label="Eventos">
                                <div class="d-flex flex-wrap gap-1">
                                    <span
                                        v-for="preference in endpoint.event_preferences ?? []"
                                        :key="preference"
                                        class="cdh-badge"
                                        :class="storedUnavailable(endpoint).includes(preference)
                                            ? 'cdh-badge--warning'
                                            : 'cdh-badge--info'"
                                        :title="storedUnavailable(endpoint).includes(preference)
                                            ? storedUnavailableReason(preference)
                                            : undefined"
                                    >
                                        {{ eventLabel(preference) }}
                                    </span>
                                    <span
                                        v-if="(endpoint.event_preferences ?? []).length === 0"
                                        class="cdh-text-muted"
                                    >
                                        {{ endpoint.kind === 'personal' ? 'Preferencias del empleado' : 'Sin eventos' }}
                                    </span>
                                </div>
                            </td>
                            <td data-label="Estado">
                                <span
                                    class="cdh-badge"
                                    :class="endpoint.enabled ? 'cdh-badge--success' : 'cdh-badge--neutral'"
                                >
                                    {{ endpoint.enabled ? 'Activo' : 'Inactivo' }}
                                </span>
                            </td>
                            <td data-label="Acciones" class="cdh-table__actions">
                                <AppButton
                                    variant="link"
                                    :disabled="busyEndpointId === endpoint.id"
                                    @click="toggleEnabled(endpoint)"
                                >
                                    {{ endpoint.enabled ? 'Desactivar' : 'Activar' }}
                                </AppButton>
                                <AppButton
                                    variant="link"
                                    :disabled="busyEndpointId === endpoint.id"
                                    @click="sendTest(endpoint)"
                                >
                                    Enviar prueba
                                </AppButton>
                                <AppButton variant="link" @click="openEdit(endpoint)">Editar</AppButton>
                                <AppButton
                                    variant="link"
                                    class="text-danger"
                                    :disabled="busyEndpointId === endpoint.id"
                                    @click="revokingTarget = endpoint"
                                >
                                    Revocar
                                </AppButton>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TAB 2: Bot credentials & Webhook -->
        <div v-if="activeTab === 'bot'" class="row g-4">
            <div class="col-12 col-lg-6">
                <section class="cdh-card h-100">
                    <div class="cdh-card__header">
                        <h2 class="cdh-card__title mb-0">Credenciales del Bot</h2>
                    </div>
                    <div class="cdh-card__body">
                        <p class="cdh-text-sm cdh-text-muted mb-3">
                            El token se verifica en vivo contra Telegram (<code>getMe</code>) antes de guardarse cifrado. Nunca se muestra de vuelta.
                        </p>

                        <AppAlert v-if="credentialsError" variant="danger" :title="credentialsError" class="mb-3" />

                        <form class="cdh-form" @submit.prevent="saveCredentials">
                            <div class="mb-3">
                                <label class="cdh-form-label" for="tg-bot-token">Bot Token (de @BotFather)</label>
                                <input
                                    id="tg-bot-token"
                                    v-model="credentialsForm.bot_token"
                                    type="password"
                                    autocomplete="off"
                                    class="form-control"
                                    placeholder="123456789:AAH..."
                                />
                            </div>

                            <div class="mb-3">
                                <label class="cdh-form-label" for="tg-bot-username">Usuario del bot (opcional)</label>
                                <input
                                    id="tg-bot-username"
                                    v-model="credentialsForm.bot_username"
                                    type="text"
                                    class="form-control"
                                    placeholder="Se detecta automáticamente al verificar el token"
                                />
                            </div>

                            <div class="mb-3">
                                <label class="cdh-form-label" for="tg-webhook-secret">
                                    Secreto de webhook (opcional)
                                </label>
                                <input
                                    id="tg-webhook-secret"
                                    v-model="credentialsForm.webhook_secret"
                                    type="password"
                                    autocomplete="off"
                                    class="form-control"
                                    placeholder="Dejar vacío para generar automáticamente al registrar webhook"
                                />
                            </div>

                            <AppButton type="submit" variant="primary" :loading="credentialsBusy">
                                Verificar y guardar credenciales
                            </AppButton>
                        </form>
                    </div>
                </section>
            </div>

            <div class="col-12 col-lg-6">
                <section class="cdh-card h-100">
                    <div class="cdh-card__header d-flex justify-content-between align-items-center gap-2 flex-wrap">
                        <h2 class="cdh-card__title mb-0">Webhook y menú de comandos</h2>
                        <AppButton variant="ghost" size="sm" :loading="webhookBusy" @click="probeWebhook">
                            Consultar en vivo
                        </AppButton>
                    </div>
                    <div class="cdh-card__body">
                        <AppAlert v-if="webhookError" variant="danger" :title="webhookError" class="mb-3" />

                        <dl class="row small mb-3">
                            <dt class="col-sm-4 text-body-secondary">URL esperada</dt>
                            <dd class="col-sm-8">
                                <code class="text-break">{{ statusData?.webhook.expected_url ?? 'Configure APP_URL con HTTPS' }}</code>
                            </dd>

                            <dt class="col-sm-4 text-body-secondary">Secreto</dt>
                            <dd class="col-sm-8">{{ statusData?.bot.webhook_secret_source ?? '—' }}</dd>

                            <template v-if="webhookInfo">
                                <dt class="col-sm-4 text-body-secondary">Estado vivo</dt>
                                <dd class="col-sm-8">
                                    <span
                                        class="cdh-badge"
                                        :class="webhookInfo.matches_expected ? 'cdh-badge--success' : 'cdh-badge--warning'"
                                    >
                                        {{ webhookInfo.matches_expected ? 'Verificado' : 'No coincide' }}
                                    </span>
                                </dd>
                                <dt class="col-sm-4 text-body-secondary">URL registrada</dt>
                                <dd class="col-sm-8">
                                    <code class="text-break">{{ webhookInfo.registered_url || 'Sin registrar' }}</code>
                                </dd>
                                <dt class="col-sm-4 text-body-secondary">Updates pendientes</dt>
                                <dd class="col-sm-8">{{ webhookInfo.pending_updates ?? 0 }}</dd>
                                <template v-if="webhookInfo.last_error_message">
                                    <dt class="col-sm-4 text-body-secondary">Último error</dt>
                                    <dd class="col-sm-8 text-danger">{{ webhookInfo.last_error_message }}</dd>
                                </template>
                            </template>
                        </dl>

                        <p class="cdh-text-xs text-body-secondary mb-3">
                            Al registrar el webhook también se sincroniza automáticamente el menú de comandos <code>/</code> del bot en Telegram (<code>/resumen</code>, <code>/tareas</code>, <code>/soporte</code>, <code>/cartera</code>, <code>/documentos</code>, etc.).
                        </p>

                        <div class="d-flex flex-wrap gap-2">
                            <AppButton
                                variant="primary"
                                size="sm"
                                :loading="webhookBusy"
                                :disabled="!statusData?.bot.configured"
                                @click="registerWebhook"
                            >
                                Registrar webhook y menú /
                            </AppButton>
                            <AppButton
                                variant="secondary"
                                size="sm"
                                :loading="webhookBusy"
                                :disabled="!statusData?.bot.configured"
                                @click="rotateWebhookSecret"
                            >
                                Rotar secreto sin caída
                            </AppButton>
                            <AppButton
                                variant="danger"
                                size="sm"
                                :loading="webhookBusy"
                                :disabled="!statusData?.bot.configured"
                                @click="disableWebhookOpen = true"
                            >
                                Desactivar webhook
                            </AppButton>
                        </div>
                    </div>
                </section>
            </div>
        </div>

        <!-- TAB 3: Recent deliveries -->
        <div v-if="activeTab === 'deliveries'">
            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
                <div class="d-flex align-items-center gap-2">
                    <label for="tg-delivery-status" class="small text-body-secondary mb-0">Estado:</label>
                    <select
                        id="tg-delivery-status"
                        v-model="deliveryStatusFilter"
                        class="form-select form-select-sm"
                        style="width: auto"
                        @change="loadDeliveries"
                    >
                        <option value="">Todos</option>
                        <option value="sent">Enviados (sent)</option>
                        <option value="failed">Fallidos (failed)</option>
                        <option value="suppressed">Rechazados (suppressed)</option>
                        <option value="unknown">Inciertos (unknown)</option>
                        <option value="pending">Pendientes (pending)</option>
                    </select>
                </div>

                <AppButton variant="ghost" size="sm" :loading="deliveriesLoading" @click="loadDeliveries">
                    Actualizar
                </AppButton>
            </div>

            <AppLoading v-if="deliveriesLoading" label="Cargando entregas recientes…" />

            <AppEmptyState
                v-else-if="deliveries.length === 0"
                title="Sin entregas registradas"
                description="No hay envíos de Telegram que coincidan con el filtro seleccionado."
            />

            <div v-else class="cdh-table-wrap">
                <table class="cdh-table">
                    <thead>
                        <tr>
                            <th scope="col">ID</th>
                            <th scope="col">Estado</th>
                            <th scope="col">Intentos</th>
                            <th scope="col">Error / Código</th>
                            <th scope="col">Referencia</th>
                            <th scope="col">Fecha</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="d in deliveries" :key="d.id">
                            <td data-label="ID">#{{ d.id }}</td>
                            <td data-label="Estado">
                                <span class="cdh-badge" :class="deliveryStatusBadge(d.status)">
                                    {{ d.status }}
                                </span>
                            </td>
                            <td data-label="Intentos">{{ d.attempts }}</td>
                            <td data-label="Error">
                                <code v-if="d.error_code">{{ d.error_code }}</code>
                                <span v-else class="text-body-secondary">—</span>
                            </td>
                            <td data-label="Referencia" class="small">
                                <span v-if="d.conversation_id">Conv. #{{ d.conversation_id }}</span>
                                <span v-else-if="d.recipient_user_id">Usuario #{{ d.recipient_user_id }}</span>
                                <span v-else class="text-body-secondary">Canal admin</span>
                            </td>
                            <td data-label="Fecha" class="small">{{ formatDate(d.sent_at ?? d.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TAB 4: Reconciliations -->
        <div v-if="activeTab === 'reconciliations'">
            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
                <div class="d-flex align-items-center gap-2">
                    <label for="tg-reconcile-filter" class="small text-body-secondary mb-0">Ver:</label>
                    <select
                        id="tg-reconcile-filter"
                        v-model="reconciliationFilter"
                        class="form-select form-select-sm"
                        style="width: auto"
                        @change="loadReconciliations"
                    >
                        <option value="pending">Pendientes</option>
                        <option value="resolved">Resueltas</option>
                        <option value="all">Todas</option>
                    </select>
                </div>

                <AppButton variant="ghost" size="sm" :loading="reconciliationsLoading" @click="loadReconciliations">
                    Actualizar
                </AppButton>
            </div>

            <AppLoading v-if="reconciliationsLoading" label="Cargando conciliaciones…" />

            <AppEmptyState
                v-else-if="reconciliations.length === 0"
                title="Sin conciliaciones en este estado"
                description="Cuando un envío a Telegram termine con resultado externo incierto aparecerá aquí para dictamen manual sin reenvíos duplicados."
            />

            <div v-else class="cdh-table-wrap">
                <table class="cdh-table">
                    <thead>
                        <tr>
                            <th scope="col">Update ID</th>
                            <th scope="col">Chat</th>
                            <th scope="col">Código</th>
                            <th scope="col">Fecha</th>
                            <th scope="col">Dictamen</th>
                            <th scope="col"><span class="cdh-visually-hidden">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in reconciliations" :key="row.id">
                            <td data-label="Update ID"><code>{{ row.update_id }}</code></td>
                            <td data-label="Chat"><code>{{ row.chat_id ?? '—' }}</code></td>
                            <td data-label="Código"><code>{{ row.failure_code ?? 'failed_external' }}</code></td>
                            <td data-label="Fecha" class="small">{{ formatDate(row.created_at) }}</td>
                            <td data-label="Dictamen" class="small">
                                <template v-if="row.reconciled_at">
                                    <span class="cdh-badge cdh-badge--success me-1">{{ row.outcome }}</span>
                                    <span class="text-body-secondary">{{ row.reconciled_by }}</span>
                                </template>
                                <span v-else class="cdh-badge cdh-badge--warning">Pendiente</span>
                            </td>
                            <td data-label="Acciones" class="cdh-table__actions">
                                <AppButton
                                    v-if="!row.reconciled_at"
                                    variant="link"
                                    @click="openReconcile(row)"
                                >
                                    Conciliar
                                </AppButton>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal: Create / Edit destination -->
        <AppModal
            :open="formOpen"
            :title="editing === null ? 'Nuevo destino de Telegram' : 'Editar destino de Telegram'"
            confirm-label="Guardar"
            :busy="submitting"
            @confirm="save"
            @cancel="formOpen = false"
        >
            <AppAlert v-if="formError" variant="danger" :title="formError" class="mb-3" />

            <form class="cdh-form" @submit.prevent>
                <AppFormField
                    label="Etiqueta"
                    name="telegram-label"
                    v-model="form.label"
                    required
                    hint="Un nombre legible para distinguir el destino."
                />

                <AppFormField
                    v-if="editing === null"
                    label="Chat ID"
                    name="telegram-chat-id"
                    v-model="form.chat_id"
                    required
                    hint="El chat o grupo al que el bot puede escribir."
                />

                <div v-else>
                    <label class="cdh-form-label" for="telegram-chat-id-readonly">Chat ID</label>
                    <input
                        id="telegram-chat-id-readonly"
                        class="form-control"
                        type="text"
                        :value="form.chat_id"
                        readonly
                    />
                    <p class="cdh-form-hint">
                        El chat de un destino no se cambia por edición. Para usar otro chat, cree un
                        destino nuevo y desactive este.
                    </p>
                </div>

                <div v-if="editing?.kind !== 'personal'" class="cdh-stack-4">
                    <label class="cdh-form-label" for="telegram-conversation">
                        Conversación (opcional)
                    </label>
                    <input
                        id="telegram-conversation"
                        v-model="form.conversation_id"
                        class="form-control"
                        type="number"
                        inputmode="numeric"
                        placeholder="Vacío para todos los chats"
                    />
                    <p class="cdh-form-hint">
                        Al asociarlo a una conversación, este destino solo avisa sobre ese hilo.
                    </p>
                </div>

                <fieldset v-if="editing?.kind !== 'personal'" class="cdh-card cdh-card__body">
                    <legend class="cdh-form-label">Eventos</legend>

                    <div v-for="event in EVENT_PREFERENCES" :key="event.value" class="form-check">
                        <input
                            :id="`telegram-event-${event.value}`"
                            v-model="form.event_preferences"
                            class="form-check-input"
                            type="checkbox"
                            :value="event.value"
                        />
                        <label class="form-check-label" :for="`telegram-event-${event.value}`">
                            {{ event.label }}
                        </label>
                    </div>
                </fieldset>

                <AppAlert
                    v-if="editing !== null && storedUnavailable(editing).length > 0"
                    variant="warning"
                    title="Eventos guardados que ya no se ofrecen"
                >
                    <p class="mb-2">
                        Estos valores se conservan tal como están y se guardan de nuevo al editar
                        el destino; no se pueden volver a activar desde aquí.
                    </p>
                    <ul class="mb-0 ps-3">
                        <li v-for="preference in storedUnavailable(editing)" :key="preference">
                            <strong>{{ eventLabel(preference) }}:</strong>
                            {{ storedUnavailableReason(preference) }}
                        </li>
                    </ul>
                </AppAlert>
            </form>
        </AppModal>

        <!-- Modal: Revoke destination -->
        <AppModal
            :open="revokingTarget !== null"
            title="Revocar destino de Telegram"
            confirm-label="Sí, revocar"
            confirm-variant="danger"
            :busy="revokeBusy"
            @confirm="confirmRevoke"
            @cancel="revokingTarget = null"
        >
            <p class="mb-0">
                ¿Seguro que desea revocar <strong>{{ revokingTarget?.label }}</strong>?
                <span v-if="revokingTarget?.kind === 'personal'">
                    El empleado dejará de poder consultar datos y recibir avisos en ese chat hasta volver a vincularlo.
                </span>
                <span v-else>
                    El destino dejará de recibir alertas administrativas inmediatamente.
                </span>
            </p>
        </AppModal>

        <!-- Modal: Disable webhook -->
        <AppModal
            :open="disableWebhookOpen"
            title="Desactivar webhook de Telegram"
            confirm-label="Desactivar webhook"
            confirm-variant="danger"
            :busy="webhookBusy"
            @confirm="confirmDisableWebhook"
            @cancel="disableWebhookOpen = false"
        >
            <p class="mb-0">
                Al desactivar el webhook, el bot dejará de recibir comandos, mensajes y confirmaciones de botones hasta que vuelva a registrarlo. Las actualizaciones pendientes no se borrarán.
            </p>
        </AppModal>

        <!-- Modal: Resolve reconciliation -->
        <AppModal
            :open="reconcilingRow !== null"
            title="Registrar dictamen de conciliación"
            confirm-label="Guardar dictamen"
            :busy="reconcileBusy"
            @confirm="submitReconciliation"
            @cancel="reconcilingRow = null"
        >
            <AppAlert v-if="reconcileError" variant="danger" :title="reconcileError" class="mb-3" />

            <p class="small text-body-secondary mb-3">
                Update <code>{{ reconcilingRow?.update_id }}</code> · Esta acción solo registra el dictamen humano en auditoría y no reenvía mensajes.
            </p>

            <div class="mb-3">
                <label class="cdh-form-label" for="tg-reconcile-outcome">Resultado verificado</label>
                <select id="tg-reconcile-outcome" v-model="reconcileForm.outcome" class="form-select">
                    <option value="effect_confirmed">Efecto confirmado (sí llegó a Telegram)</option>
                    <option value="effect_not_performed">Efecto no realizado (no llegó)</option>
                    <option value="inconclusive">No concluyente</option>
                </select>
            </div>

            <div>
                <label class="cdh-form-label" for="tg-reconcile-note">Observación (mín. 5 caracteres)</label>
                <textarea
                    id="tg-reconcile-note"
                    v-model="reconcileForm.note"
                    rows="3"
                    class="form-control"
                    placeholder="Describa qué verificó en el chat o en los registros…"
                />
            </div>
        </AppModal>
    </section>
</template>
