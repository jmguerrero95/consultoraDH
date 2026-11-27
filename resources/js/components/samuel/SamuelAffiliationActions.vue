<script setup lang="ts">
import { reactive, ref, watch } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import { ApiError } from '@/services/http';
import {
    samuelApi,
    type SamuelCatalogItem,
    type SamuelClientDocumentOption,
    type SamuelReadinessResult,
} from '@/services/samuel';
import { useToastStore } from '@/stores/toast';

const props = defineProps<{
    clientId: number;
    clientName: string;
    canOperate: boolean;
    isLinkedInSamuel?: boolean;
    readiness: SamuelReadinessResult | null;
    paymentMethods: SamuelCatalogItem[];
}>();

const emit = defineEmits<{
    (e: 'updated'): void;
}>();

const toast = useToastStore();

type ActionPanel = null | 'pre' | 'affiliate' | 'documents' | 'deactivate';
const activePanel = ref<ActionPanel>(null);
const busy = ref(false);
const confirmed = ref(false);
const actionFeedback = ref<string | null>(null);
const actionError = ref<string | null>(null);
const quoteResult = ref<Record<string, unknown> | null>(null);
const arlResult = ref<Record<string, unknown> | null>(null);

const localDocs = ref<SamuelClientDocumentOption[]>([]);
const loadingDocs = ref(false);

const preForm = reactive({
    start_date: new Date().toISOString().slice(0, 10),
    affiliation_fee_cop: '0',
    payment_method_id: '66',
    payment_reference: '',
});

const affForm = reactive({
    op: props.isLinkedInSamuel ? 'M' : 'G',
    start_date: new Date().toISOString().slice(0, 10),
    affiliation_fee_cop: '0',
    payment_method_id: '66',
    payment_reference: '',
    id_document_id: '',
});
const affiliationPrintUrl = ref<string | null>(null);

function downloadBase64Pdf(base64: string, filename = 'certificado-arl.pdf'): void {
    const byteCharacters = atob(base64);
    const byteNumbers = new Array(byteCharacters.length);
    for (let i = 0; i < byteCharacters.length; i += 1) {
        byteNumbers[i] = byteCharacters.charCodeAt(i);
    }
    const blob = new Blob([new Uint8Array(byteNumbers)], { type: 'application/pdf' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

const docSlots = reactive({
    file_cc: '',
    file_eps: '',
    file_arl: '',
    file_ccf: '',
    file_afp: '',
});

const deactivateObs = ref('');

function openPanel(panel: ActionPanel): void {
    activePanel.value = activePanel.value === panel ? null : panel;
    confirmed.value = false;
    actionError.value = null;
    actionFeedback.value = null;

    if ((panel === 'documents' || panel === 'affiliate') && localDocs.value.length === 0) {
        void loadClientDocs();
    }
}

async function loadClientDocs(): Promise<void> {
    loadingDocs.value = true;
    try {
        const res = await samuelApi.clientDocuments(props.clientId);
        localDocs.value = res.documents;
    } catch {
        localDocs.value = [];
    } finally {
        loadingDocs.value = false;
    }
}

async function runCalculate(): Promise<void> {
    busy.value = true;
    actionError.value = null;
    quoteResult.value = null;
    try {
        const res = await samuelApi.calculateAffiliation(props.clientId);
        quoteResult.value = res.quote;
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo cotizar en Samuel.';
    } finally {
        busy.value = false;
    }
}

async function submitPreAffiliation(): Promise<void> {
    if (!confirmed.value) return;
    busy.value = true;
    actionError.value = null;
    try {
        const res = await samuelApi.submitPreAffiliation(props.clientId, {
            confirmed: true,
            start_date: preForm.start_date,
            affiliation_fee_cop: Number(preForm.affiliation_fee_cop || 0),
            payment_method_id: preForm.payment_method_id,
            payment_reference: preForm.payment_reference || null,
        });
        toast.success(res.message);
        actionFeedback.value = res.message;
        affiliationPrintUrl.value = typeof res.data.print_url === 'string' ? res.data.print_url : null;
        activePanel.value = null;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'Error enviando Pre-Afiliación.';
    } finally {
        busy.value = false;
    }
}

async function submitAffiliation(): Promise<void> {
    if (!confirmed.value) return;
    busy.value = true;
    actionError.value = null;
    try {
        const res = await samuelApi.submitAffiliation(props.clientId, {
            confirmed: true,
            op: affForm.op,
            start_date: affForm.start_date,
            affiliation_fee_cop: Number(affForm.affiliation_fee_cop || 0),
            payment_method_id: affForm.payment_method_id,
            payment_reference: affForm.payment_reference || null,
            id_document_id: affForm.id_document_id ? Number(affForm.id_document_id) : null,
        });
        toast.success(res.message);
        actionFeedback.value = res.message;
        affiliationPrintUrl.value = typeof res.data.print_url === 'string' ? res.data.print_url : null;
        activePanel.value = null;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'Error enviando Afiliación.';
    } finally {
        busy.value = false;
    }
}

async function uploadDocuments(): Promise<void> {
    if (!confirmed.value) return;
    busy.value = true;
    actionError.value = null;
    try {
        const payload: Record<string, unknown> = { confirmed: true };
        for (const key of ['file_cc', 'file_eps', 'file_arl', 'file_ccf', 'file_afp'] as const) {
            if (docSlots[key]) payload[key] = Number(docSlots[key]);
        }
        const res = await samuelApi.uploadDocuments(props.clientId, payload);
        toast.success(res.message);
        actionFeedback.value = res.message;
        affiliationPrintUrl.value = typeof res.data.print_url === 'string' ? res.data.print_url : null;
        activePanel.value = null;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'Error subiendo documentos.';
    } finally {
        busy.value = false;
    }
}

async function runArlEnroll(): Promise<void> {
    if (!window.confirm(`¿Confirmas solicitar la afiliación ARL automática en Samuel producción para ${props.clientName}?`)) {
        return;
    }
    busy.value = true;
    actionError.value = null;
    arlResult.value = null;
    try {
        const res = await samuelApi.enrollArl(props.clientId);
        arlResult.value = res.data;
        toast.success(res.message);
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo afiliar ARL.';
    } finally {
        busy.value = false;
    }
}

async function runArlCertificate(): Promise<void> {
    busy.value = true;
    actionError.value = null;
    arlResult.value = null;
    try {
        const res = await samuelApi.arlCertificate(props.clientId);
        arlResult.value = res.data;
        if (typeof res.data.external_url === 'string') {
            window.open(res.data.external_url, '_blank', 'noopener,noreferrer');
        }
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo consultar el certificado ARL.';
    } finally {
        busy.value = false;
    }
}

async function runDeactivate(): Promise<void> {
    if (!confirmed.value || deactivateObs.value.trim().length < 4) return;
    busy.value = true;
    actionError.value = null;
    try {
        const res = await samuelApi.deactivateAffiliate(props.clientId, deactivateObs.value.trim());
        toast.success(res.message);
        actionFeedback.value = res.message;
        deactivateObs.value = '';
        activePanel.value = null;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo inactivar al afiliado.';
    } finally {
        busy.value = false;
    }
}

watch(
    () => [props.clientId, props.isLinkedInSamuel],
    () => {
        activePanel.value = null;
        affForm.op = props.isLinkedInSamuel ? 'M' : 'G';
        localDocs.value = [];
        quoteResult.value = null;
        arlResult.value = null;
        actionError.value = null;
        actionFeedback.value = null;
    },
);
</script>

<template>
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-transparent py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="fw-semibold small">
                <i class="bi bi-lightning-charge text-primary me-1" />
                Acciones directas en Samuel Empresarial — {{ clientName }}
            </span>
            <span class="badge text-bg-light border text-body-secondary">
                Todas las escrituras requieren confirmación humana
            </span>
        </div>
        <div class="card-body py-2 px-3">
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-info" :disabled="busy" @click="runCalculate">
                    <i class="bi bi-calculator me-1" />Cotizar afiliación (Solo lectura)
                </button>
                <button
                    v-if="canOperate"
                    type="button"
                    class="btn btn-sm btn-outline-primary"
                    :class="{ active: activePanel === 'pre' }"
                    @click="openPanel('pre')"
                >
                    <i class="bi bi-person-plus me-1" />Pre-Afiliar
                </button>
                <button
                    v-if="canOperate"
                    type="button"
                    class="btn btn-sm btn-primary"
                    :class="{ active: activePanel === 'affiliate' }"
                    @click="openPanel('affiliate')"
                >
                    <i class="bi bi-send-check me-1" />Afiliar / Actualizar
                </button>
                <button
                    v-if="canOperate"
                    type="button"
                    class="btn btn-sm btn-outline-secondary"
                    :class="{ active: activePanel === 'documents' }"
                    @click="openPanel('documents')"
                >
                    <i class="bi bi-file-earmark-arrow-up me-1" />Subir 5 PDFs
                </button>
                <button
                    v-if="canOperate"
                    type="button"
                    class="btn btn-sm btn-outline-success"
                    :disabled="busy"
                    @click="runArlEnroll"
                >
                    <i class="bi bi-shield-plus me-1" />Generar ARL (AXA/SURA)
                </button>
                <button type="button" class="btn btn-sm btn-outline-dark" :disabled="busy" @click="runArlCertificate">
                    <i class="bi bi-award me-1" />Certificado ARL
                </button>
                <button
                    v-if="canOperate"
                    type="button"
                    class="btn btn-sm btn-outline-danger ms-auto"
                    :class="{ active: activePanel === 'deactivate' }"
                    @click="openPanel('deactivate')"
                >
                    <i class="bi bi-person-dash me-1" />Inactivar
                </button>
            </div>

            <AppAlert v-if="actionError" variant="danger" class="mt-2 mb-0 small">{{ actionError }}</AppAlert>
            <AppAlert v-if="actionFeedback" variant="success" class="mt-2 mb-0 small">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span>{{ actionFeedback }}</span>
                    <a
                        v-if="affiliationPrintUrl"
                        :href="affiliationPrintUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="btn btn-sm btn-success"
                    >
                        <i class="bi bi-printer me-1" />Imprimir formato de afiliación
                    </a>
                </div>
            </AppAlert>

            <div v-if="quoteResult" class="alert alert-info mt-2 mb-0 small">
                <div class="fw-semibold mb-1">Cotización LIVE Samuel (Solo lectura):</div>
                <div v-if="quoteResult.v_eps !== undefined || quoteResult.v_arl !== undefined" class="row g-2">
                    <div class="col-6 col-sm-4 col-md-2">EPS: <strong>${{ Number(quoteResult.v_eps ?? 0).toLocaleString('es-CO') }}</strong></div>
                    <div class="col-6 col-sm-4 col-md-2">ARL: <strong>${{ Number(quoteResult.v_arl ?? 0).toLocaleString('es-CO') }}</strong></div>
                    <div class="col-6 col-sm-4 col-md-2">CCF: <strong>${{ Number(quoteResult.v_ccf ?? 0).toLocaleString('es-CO') }}</strong></div>
                    <div class="col-6 col-sm-4 col-md-2">AFP: <strong>${{ Number(quoteResult.v_pension ?? 0).toLocaleString('es-CO') }}</strong></div>
                    <div class="col-6 col-sm-4 col-md-2">Cuota Plan: <strong>${{ Number(quoteResult.v_cuenta ?? 0).toLocaleString('es-CO') }}</strong></div>
                    <div class="col-6 col-sm-4 col-md-2">
                        Total est.:
                        <strong>
                            ${{
                                (
                                    Number(quoteResult.v_eps ?? 0) +
                                    Number(quoteResult.v_arl ?? 0) +
                                    Number(quoteResult.v_ccf ?? 0) +
                                    Number(quoteResult.v_pension ?? 0) +
                                    Number(quoteResult.v_cuenta ?? 0)
                                ).toLocaleString('es-CO')
                            }}
                        </strong>
                    </div>
                </div>
                <pre v-else class="mb-0 mt-1 small">{{ JSON.stringify(quoteResult.result ?? quoteResult, null, 2) }}</pre>
            </div>

            <div v-if="arlResult" class="alert alert-success mt-2 mb-0 small">
                <strong>Respuesta ARL:</strong>
                <div v-if="arlResult.external_url" class="mt-1">
                    Portal oficial:
                    <a :href="String(arlResult.external_url)" target="_blank" rel="noopener noreferrer">
                        {{ arlResult.external_url }}
                    </a>
                </div>
                <div v-else-if="typeof arlResult.pdf_base64 === 'string' && arlResult.pdf_base64.length > 0" class="mt-2">
                    <button
                        type="button"
                        class="btn btn-sm btn-success"
                        @click="downloadBase64Pdf(String(arlResult.pdf_base64), `certificado-arl-${clientId}.pdf`)"
                    >
                        <i class="bi bi-file-earmark-pdf me-1" />Descargar Certificado ARL (PDF)
                    </button>
                </div>
                <pre v-else class="mb-0 mt-1 small">{{ JSON.stringify(arlResult, null, 2) }}</pre>
            </div>

            <!-- Pre-Affiliation Panel -->
            <form v-if="activePanel === 'pre'" class="border rounded p-3 mt-3 bg-body-tertiary small" @submit.prevent="submitPreAffiliation">
                <h6 class="fw-semibold mb-2">Enviar Pre-Afiliación a Samuel</h6>
                <div class="row g-2 mb-2">
                    <div class="col-md-3">
                        <label class="form-label mb-1">Fecha ingreso *</label>
                        <input v-model="preForm.start_date" type="date" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1">Valor afiliación (COP) *</label>
                        <input v-model="preForm.affiliation_fee_cop" type="number" min="0" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1">Forma de pago *</label>
                        <select v-model="preForm.payment_method_id" class="form-select form-select-sm">
                            <option v-for="pm in paymentMethods" :key="pm.id" :value="pm.id">{{ pm.label }}</option>
                            <option v-if="paymentMethods.length === 0" value="66">Efectivo</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1">No. Comprobante</label>
                        <input v-model="preForm.payment_reference" type="text" class="form-control form-control-sm" />
                    </div>
                </div>
                <div class="form-check mb-2">
                    <input id="confirm-pre" v-model="confirmed" class="form-check-input" type="checkbox" />
                    <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-pre">
                        Confirmo enviar esta Pre-Afiliación a Samuel Empresarial (producción).
                    </label>
                </div>
                <AppButton type="submit" size="sm" :loading="busy" :disabled="!confirmed">
                    Confirmar y enviar Pre-Afiliación
                </AppButton>
            </form>

            <!-- Full Affiliation Panel -->
            <form v-if="activePanel === 'affiliate'" class="border rounded p-3 mt-3 bg-body-tertiary small" @submit.prevent="submitAffiliation">
                <h6 class="fw-semibold mb-2">Enviar Afiliación Completa a Samuel</h6>
                <div v-if="readiness && !readiness.ready" class="alert alert-warning py-2 mb-2">
                    Aún faltan {{ readiness.missing.length }} campos obligatorios en el Perfil PILA. Complétalos arriba antes de enviar.
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-md-3">
                        <label class="form-label mb-1">Operación</label>
                        <select v-model="affForm.op" class="form-select form-select-sm">
                            <option value="G">Crear nuevo afiliado (Guardar)</option>
                            <option value="M">Actualizar afiliado existente (Modificar)</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1">Fecha ingreso (días 1–30) *</label>
                        <input v-model="affForm.start_date" type="date" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1">Valor afiliación (COP)</label>
                        <input v-model="affForm.affiliation_fee_cop" type="number" min="0" class="form-control form-control-sm" />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label mb-1">Forma de pago</label>
                        <select v-model="affForm.payment_method_id" class="form-select form-select-sm">
                            <option v-for="pm in paymentMethods" :key="pm.id" :value="pm.id">{{ pm.label }}</option>
                            <option v-if="paymentMethods.length === 0" value="66">Efectivo</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label mb-1">No. Comprobante (opcional)</label>
                        <input v-model="affForm.payment_reference" type="text" class="form-control form-control-sm" placeholder="En efectivo se envía NA si está vacío" />
                    </div>
                    <div class="col-md-6">
                        <label class="form-label mb-1">Adjuntar PDF Cédula desde Consultora DH (opcional, máx. 300 KB)</label>
                        <select v-model="affForm.id_document_id" class="form-select form-select-sm" :disabled="loadingDocs">
                            <option value="">Sin adjunto</option>
                            <option v-for="d in localDocs" :key="d.id" :value="String(d.id)">
                                {{ d.title }} ({{ d.original_name }} · {{ Math.ceil((d.size_bytes || 0) / 1024) }} KB)
                            </option>
                        </select>
                    </div>
                </div>
                <div class="form-check mb-2">
                    <input id="confirm-aff" v-model="confirmed" class="form-check-input" type="checkbox" />
                    <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-aff">
                        Confirmo enviar esta Afiliación Completa a Samuel Empresarial (producción).
                    </label>
                </div>
                <AppButton type="submit" size="sm" :loading="busy" :disabled="!confirmed || (readiness !== null && !readiness.ready)">
                    Confirmar y enviar Afiliación
                </AppButton>
            </form>

            <!-- 5 PDFs Upload Panel -->
            <form v-if="activePanel === 'documents'" class="border rounded p-3 mt-3 bg-body-tertiary small" @submit.prevent="uploadDocuments">
                <h6 class="fw-semibold mb-2">Enviar Soportes PDF desde Consultora DH hacia Samuel (5 slots)</h6>
                <div class="row g-2 mb-2">
                    <div v-for="slot in [
                        { key: 'file_cc', label: 'Cédula (CC)' },
                        { key: 'file_eps', label: 'Soporte EPS' },
                        { key: 'file_arl', label: 'Soporte ARL' },
                        { key: 'file_ccf', label: 'Soporte Caja (CCF)' },
                        { key: 'file_afp', label: 'Soporte Pensión (AFP)' },
                    ] as const" :key="slot.key" class="col-md-4">
                        <label class="form-label mb-1">{{ slot.label }}</label>
                        <select v-model="docSlots[slot.key]" class="form-select form-select-sm" :disabled="loadingDocs">
                            <option value="">No enviar</option>
                            <option v-for="d in localDocs" :key="d.id" :value="String(d.id)">
                                {{ d.title }}
                            </option>
                        </select>
                    </div>
                </div>
                <div class="form-check mb-2">
                    <input id="confirm-docs" v-model="confirmed" class="form-check-input" type="checkbox" />
                    <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-docs">
                        Confirmo subir los documentos seleccionados a Samuel Empresarial.
                    </label>
                </div>
                <AppButton type="submit" size="sm" :loading="busy" :disabled="!confirmed">
                    Subir documentos a Samuel
                </AppButton>
            </form>

            <!-- Deactivate Panel -->
            <form v-if="activePanel === 'deactivate'" class="border border-danger rounded p-3 mt-3 bg-danger-subtle bg-opacity-10 small" @submit.prevent="runDeactivate">
                <h6 class="fw-semibold text-danger mb-2">Inactivar Afiliado en Samuel Empresarial</h6>
                <div class="mb-2">
                    <label class="form-label mb-1">Motivo / Observación (obligatorio, máx. 200 caracteres) *</label>
                    <input v-model="deactivateObs" type="text" maxlength="200" class="form-control form-control-sm" required />
                </div>
                <div class="form-check mb-2">
                    <input id="confirm-deact" v-model="confirmed" class="form-check-input" type="checkbox" />
                    <label class="form-check-label fw-semibold text-danger" for="confirm-deact">
                        Confirmo inactivar este afiliado en Samuel producción.
                    </label>
                </div>
                <AppButton type="submit" size="sm" variant="danger" :loading="busy" :disabled="!confirmed || deactivateObs.trim().length < 4">
                    Confirmar inactivación
                </AppButton>
            </form>
        </div>
    </div>
</template>
