<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import AppModal from '@/components/ui/AppModal.vue';
import { fecha } from '@/composables/useFormatters';
import { useAuthStore } from '@/stores/auth';
import { a05 } from '@/services/a05';
import { ApiError } from '@/services/http';

import type { ClientProfileUpdateRequest } from '@/types/api';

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

function badgeClass(status: string): string {
    return {
        pending: 'cdh-badge--info',
        approved: 'cdh-badge--success',
        rejected: 'cdh-badge--danger',
        cancelled: 'cdh-badge--neutral',
    }[status] ?? 'cdh-badge--neutral';
}

/**
 * The proposals a client has made about their own data, and the decision to take on them.
 *
 * A05-R1 §3: the permissions existed and nothing consumed them, so a client could submit
 * a change and staff had no way to act on it. This panel lives inside the client record
 * rather than in a module of its own — a proposal is about one client, and putting it on
 * a separate screen would make the reviewer open two pages to answer one question.
 *
 * Approving runs A02's `UpdateClient`, so the change lands through the same action, with
 * the same audit event, as any other edit of a client.
 */

const props = defineProps<{ clientId: number }>();
const emit = defineEmits<{ approved: [] }>();

const auth = useAuthStore();

const requests = ref<ClientProfileUpdateRequest[]>([]);
const loading = ref(true);
const errorMessage = ref<string | null>(null);
const actionMessage = ref<string | null>(null);
const working = ref<{ id: number; action: 'approve' | 'reject' } | null>(null);
const rejectTarget = ref<ClientProfileUpdateRequest | null>(null);
const rejectReason = ref('');
const rejectError = ref<string | null>(null);

async function cargar(): Promise<void> {
    if (!auth.can('client_update_requests.view')) {
        requests.value = [];
        loading.value = false;

        return;
    }

    loading.value = true;
    errorMessage.value = null;

    try {
        const respuesta = await a05.clients.updateRequests(props.clientId);

        // A shape that is not a list is a failed load, not an empty one. This panel sits
        // inside the ficha, so letting it throw on a surprise payload would take down the
        // whole page over a section that is not what the reader came for; the error state
        // below says plainly that these requests could not be read.
        if (!Array.isArray(respuesta.data)) {
            throw new TypeError('la respuesta no es una lista de solicitudes');
        }

        requests.value = respuesta.data;
    } catch (e) {
        // §60: a failed request is not an empty list.
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudieron cargar las solicitudes.';
    } finally {
        loading.value = false;
    }
}

onMounted(cargar);
watch(() => props.clientId, () => void cargar());

async function aprobar(request: ClientProfileUpdateRequest): Promise<void> {
    errorMessage.value = null;
    actionMessage.value = null;
    working.value = { id: request.id, action: 'approve' };

    try {
        await a05.clients.approveUpdateRequest(request.id);
        actionMessage.value = 'Solicitud aprobada y aplicada.';
        emit('approved');
        await cargar();
    } catch (e) {
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudo aprobar la solicitud.';
    } finally {
        working.value = null;
    }
}

function abrirRechazo(request: ClientProfileUpdateRequest): void {
    rejectTarget.value = request;
    rejectReason.value = '';
    rejectError.value = null;
}

async function confirmarRechazo(): Promise<void> {
    if (rejectTarget.value === null) {
        return;
    }

    const motivo = rejectReason.value.trim();

    if (motivo === '') {
        rejectError.value = 'Escriba el motivo del rechazo para que el cliente sepa qué corregir.';

        return;
    }

    const targetId = rejectTarget.value.id;
    errorMessage.value = null;
    actionMessage.value = null;
    rejectError.value = null;
    working.value = { id: targetId, action: 'reject' };

    try {
        await a05.clients.rejectUpdateRequest(targetId, motivo);
        rejectTarget.value = null;
        actionMessage.value = 'Solicitud rechazada.';
        await cargar();
    } catch (e) {
        rejectError.value = e instanceof ApiError ? e.message : 'No se pudo rechazar la solicitud.';
    } finally {
        working.value = null;
    }
}
</script>

<template>
    <article
        v-if="auth.can('client_update_requests.view')"
        class="cdh-card"
        data-testid="client-update-requests"
    >
        <div class="cdh-card__header">
            <h2 class="cdh-card__title">
                Solicitudes de actualización del perfil
                <span
                    v-if="requests.filter((r) => r.status === 'pending').length > 0"
                    class="cdh-badge cdh-badge--warning"
                >
                    {{ requests.filter((r) => r.status === 'pending').length }} pendiente(s)
                </span>
            </h2>
        </div>

        <AppLoading v-if="loading" label="Cargando solicitudes…" />

        <template v-else>
            <AppAlert v-if="errorMessage" variant="danger" :message="errorMessage" class="m-3" />
            <AppAlert
                v-if="actionMessage"
                variant="success"
                :message="actionMessage"
                class="m-3"
            />

            <AppEmptyState
                v-if="requests.length === 0"
                title="Sin solicitudes"
                description="Este cliente no ha propuesto cambios de perfil."
            />

            <ul v-else class="list-group list-group-flush">
                <li v-for="r in requests" :key="r.id" class="list-group-item px-4 py-3">
                    <div class="d-flex flex-wrap justify-content-between gap-3">
                        <div>
                            <span class="cdh-badge" :class="badgeClass(r.status)">
                                {{ r.status_label }}
                            </span>
                            <span class="cdh-text-xs cdh-text-muted ms-2">
                                {{ fecha(r.created_at) }}
                            </span>

                            <ul class="small mb-1 mt-2 ps-3">
                                <li v-for="(valor, campo) in r.proposed_changes" :key="campo">
                                    <strong>{{ labelForField(String(campo)) }}:</strong> {{ valor }}
                                </li>
                            </ul>

                            <p v-if="r.review_note" class="cdh-text-xs cdh-text-muted mb-0">
                                Nota: {{ r.review_note }}
                            </p>
                        </div>

                        <div
                            v-if="auth.can('client_update_requests.review') && r.status === 'pending'"
                            class="d-flex flex-wrap gap-2 align-items-start"
                        >
                            <AppButton
                                variant="primary"
                                size="sm"
                                :loading="working?.id === r.id && working?.action === 'approve'"
                                :disabled="working?.id === r.id"
                                @click="aprobar(r)"
                            >
                                Aprobar
                            </AppButton>
                            <AppButton
                                variant="secondary"
                                size="sm"
                                :loading="working?.id === r.id && working?.action === 'reject'"
                                :disabled="working?.id === r.id"
                                @click="abrirRechazo(r)"
                            >
                                Rechazar
                            </AppButton>
                        </div>
                    </div>
                </li>
            </ul>
        </template>

        <AppModal
            :open="rejectTarget !== null"
            title="Rechazar solicitud de actualización"
            confirm-label="Rechazar solicitud"
            destructive
            :busy="working?.action === 'reject'"
            @confirm="confirmarRechazo"
            @cancel="rejectTarget = null"
        >
            <AppAlert v-if="rejectError" variant="danger" :message="rejectError" class="mb-3" />
            <label class="cdh-form-label" for="reject-update-reason">
                Motivo del rechazo <span class="cdh-form-label__required">*</span>
            </label>
            <textarea
                id="reject-update-reason"
                v-model="rejectReason"
                class="form-control"
                rows="3"
                placeholder="Explique brevemente por qué no se aprueba el cambio…"
            />
        </AppModal>
    </article>
</template>