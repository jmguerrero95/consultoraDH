<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';

import SamuelPdfPreviewModal from '@/components/samuel/SamuelPdfPreviewModal.vue';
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

export interface SamuelDocumentSlotsInfo {
    uploaded_count: number;
    total_slots: number;
    missing_files_count?: number;
    slots: { cc: boolean; eps: boolean; arl: boolean; ccf: boolean; afp: boolean };
    declared_slots?: { cc: boolean; eps: boolean; arl: boolean; ccf: boolean; afp: boolean };
    preview_urls?: Record<string, string | null>;
    arl_sent: boolean;
}

const props = withDefaults(
    defineProps<{
        mode?: 'tramite' | 'documentos';
        clientId?: number | null;
        clientName: string;
        documentNumber: string;
        canOperate: boolean;
        isLinkedInSamuel?: boolean;
        readiness: SamuelReadinessResult | null;
        paymentMethods: SamuelCatalogItem[];
        documentSlots?: SamuelDocumentSlotsInfo | null;
    }>(),
    {
        mode: 'tramite',
        clientId: null,
        isLinkedInSamuel: false,
        documentSlots: null,
    },
);

const emit = defineEmits<{
    (e: 'updated'): void;
}>();

const toast = useToastStore();

const SAM_SLOTS = [
    { key: 'cc', uploadKey: 'file_cc', label: 'Documento de identidad (CC)', short: 'CC' },
    { key: 'eps', uploadKey: 'file_eps', label: 'Soporte EPS (Salud)', short: 'EPS' },
    { key: 'arl', uploadKey: 'file_arl', label: 'Soporte ARL (Riesgos)', short: 'ARL' },
    { key: 'ccf', uploadKey: 'file_ccf', label: 'Soporte Caja de Compensación (CCF)', short: 'CCF' },
    { key: 'afp', uploadKey: 'file_afp', label: 'Soporte Fondo de Pensión (AFP)', short: 'AFP' },
] as const;

type TramiteForm = 'affiliate' | 'pre' | null;
const activeTramite = ref<TramiteForm>(null);
const showDeactivate = ref(false);
const showUploadForm = ref(false);

const busy = ref(false);
const confirmed = ref(false);
const actionFeedback = ref<string | null>(null);
const actionError = ref<string | null>(null);
const quoteResult = ref<Record<string, unknown> | null>(null);
const arlResult = ref<Record<string, unknown> | null>(null);

const localDocs = ref<SamuelClientDocumentOption[]>([]);
const loadingDocs = ref(false);

// Embedded HTTPS PDF Preview Modal state
const pdfModal = reactive({
    open: false,
    title: '',
    subtitle: '',
    url: null as string | null,
    blobUrl: null as string | null,
});

function closePdfModal(): void {
    pdfModal.open = false;
    if (pdfModal.blobUrl) {
        URL.revokeObjectURL(pdfModal.blobUrl);
        pdfModal.blobUrl = null;
    }
    pdfModal.url = null;
}

function openPdfPreview(title: string, url: string, subtitle = ''): void {
    closePdfModal();
    pdfModal.title = title;
    pdfModal.subtitle = subtitle;
    pdfModal.url = url;
    pdfModal.open = true;
}

function openBase64PdfPreview(base64: string, title: string): void {
    const byteCharacters = atob(base64);
    const byteNumbers = new Array(byteCharacters.length);
    for (let i = 0; i < byteCharacters.length; i += 1) {
        byteNumbers[i] = byteCharacters.charCodeAt(i);
    }
    const blob = new Blob([new Uint8Array(byteNumbers)], { type: 'application/pdf' });
    const blobUrl = URL.createObjectURL(blob);
    closePdfModal();
    pdfModal.title = title;
    pdfModal.subtitle = props.clientName;
    pdfModal.blobUrl = blobUrl;
    pdfModal.url = blobUrl;
    pdfModal.open = true;
}

function samuelSlotPreviewUrl(slotKey: 'cc' | 'eps' | 'arl' | 'ccf' | 'afp'): string | null {
    const fromApi = props.documentSlots?.preview_urls?.[slotKey];
    if (typeof fromApi === 'string' && fromApi.length > 0) {
        return fromApi;
    }
    if (props.documentSlots?.slots[slotKey] && props.documentNumber) {
        return samuelApi.samuelDocumentPreviewUrl(props.documentNumber, slotKey);
    }
    return null;
}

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

const docSlots = reactive({
    file_cc: '',
    file_eps: '',
    file_arl: '',
    file_ccf: '',
    file_afp: '',
});

const deactivateObs = ref('');

const hasSelectedUploadSlot = computed(() =>
    Boolean(docSlots.file_cc || docSlots.file_eps || docSlots.file_arl || docSlots.file_ccf || docSlots.file_afp),
);

function selectTramite(form: TramiteForm): void {
    activeTramite.value = activeTramite.value === form ? null : form;
    confirmed.value = false;
    actionError.value = null;
    actionFeedback.value = null;

    if (form === 'affiliate' && props.clientId && localDocs.value.length === 0) {
        void loadClientDocs();
    }
}

async function loadClientDocs(): Promise<void> {
    if (!props.clientId) {
        localDocs.value = [];
        return;
    }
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
    if (!props.clientId) return;
    busy.value = true;
    actionError.value = null;
    quoteResult.value = null;
    try {
        const res = await samuelApi.calculateAffiliation(props.clientId);
        quoteResult.value = res.quote;
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo cotizar la afiliación.';
    } finally {
        busy.value = false;
    }
}

async function submitPreAffiliation(): Promise<void> {
    if (!confirmed.value || !props.clientId) return;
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
        activeTramite.value = null;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'Error enviando Pre-Afiliación.';
    } finally {
        busy.value = false;
    }
}

async function submitAffiliation(): Promise<void> {
    if (!confirmed.value || !props.clientId) return;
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
        activeTramite.value = null;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'Error enviando Afiliación.';
    } finally {
        busy.value = false;
    }
}

async function uploadDocuments(): Promise<void> {
    if (!confirmed.value || !props.clientId || !hasSelectedUploadSlot.value) return;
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
        showUploadForm.value = false;
        confirmed.value = false;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'Error subiendo documentos.';
    } finally {
        busy.value = false;
    }
}

async function runArlEnroll(): Promise<void> {
    if (!props.clientId) return;
    if (!window.confirm(`¿Confirmas solicitar la afiliación ARL automática para ${props.clientName}?`)) {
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
    if (!props.clientId) return;
    busy.value = true;
    actionError.value = null;
    arlResult.value = null;
    try {
        const res = await samuelApi.arlCertificate(props.clientId);
        arlResult.value = res.data;
        if (typeof res.data.pdf_base64 === 'string' && res.data.pdf_base64.length > 0) {
            openBase64PdfPreview(res.data.pdf_base64, 'Certificado ARL');
        } else if (typeof res.data.external_url === 'string') {
            window.open(res.data.external_url, '_blank', 'noopener,noreferrer');
        }
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo consultar el certificado ARL.';
    } finally {
        busy.value = false;
    }
}

async function runDeactivate(): Promise<void> {
    if (!confirmed.value || deactivateObs.value.trim().length < 4 || !props.clientId) return;
    busy.value = true;
    actionError.value = null;
    try {
        const res = await samuelApi.deactivateAffiliate(props.clientId, deactivateObs.value.trim());
        toast.success(res.message);
        actionFeedback.value = res.message;
        deactivateObs.value = '';
        showDeactivate.value = false;
        confirmed.value = false;
        emit('updated');
    } catch (cause) {
        actionError.value = cause instanceof ApiError ? cause.message : 'No se pudo inactivar al afiliado.';
    } finally {
        busy.value = false;
    }
}

onMounted(() => {
    if (props.mode === 'documentos' && props.clientId) {
        void loadClientDocs();
    }
});

watch(
    () => [props.clientId, props.isLinkedInSamuel, props.mode],
    () => {
        activeTramite.value = null;
        showDeactivate.value = false;
        affForm.op = props.isLinkedInSamuel ? 'M' : 'G';
        quoteResult.value = null;
        arlResult.value = null;
        actionError.value = null;
        actionFeedback.value = null;
        if (props.mode === 'documentos' && props.clientId) {
            void loadClientDocs();
        } else {
            localDocs.value = [];
        }
    },
);
</script>

<template>
    <div>
        <AppAlert v-if="actionError" variant="danger" class="mb-3 small">{{ actionError }}</AppAlert>
        <AppAlert v-if="actionFeedback" variant="success" class="mb-3 small">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span>{{ actionFeedback }}</span>
                <a
                    v-if="affiliationPrintUrl"
                    :href="affiliationPrintUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="btn btn-sm btn-success"
                >
                    <i class="bi bi-printer me-1" />Imprimir formato
                </a>
            </div>
        </AppAlert>

        <!-- ==================== MODE: TRAMITE Y ARL ==================== -->
        <div v-if="mode === 'tramite'" class="row g-3">
            <!-- Card 1: Cotización y Radicación -->
            <div class="col-12 col-lg-7">
                <article class="cdh-card h-100">
                    <header class="cdh-card__header">
                        <h3 class="cdh-card__title mb-0">Trámite de Afiliación</h3>
                        <p class="cdh-card__subtitle mb-0">
                            Cotiza en solo lectura o radica la afiliación con confirmación explícita.
                        </p>
                    </header>
                    <div class="cdh-card__body small">
                        <div class="d-flex flex-wrap gap-2">
                            <AppButton
                                v-if="canOperate && clientId"
                                type="button"
                                size="sm"
                                :variant="activeTramite === 'affiliate' ? 'primary' : 'secondary'"
                                @click="selectTramite('affiliate')"
                            >
                                <i class="bi bi-send-check me-1" />
                                {{ isLinkedInSamuel ? 'Actualizar afiliación' : 'Radicar afiliación' }}
                            </AppButton>
                            <AppButton
                                v-if="canOperate && clientId && !isLinkedInSamuel"
                                type="button"
                                size="sm"
                                :variant="activeTramite === 'pre' ? 'primary' : 'secondary'"
                                @click="selectTramite('pre')"
                            >
                                <i class="bi bi-person-plus me-1" />Pre-Afiliar
                            </AppButton>
                            <AppButton
                                v-if="clientId"
                                type="button"
                                size="sm"
                                variant="secondary"
                                :loading="busy"
                                @click="runCalculate"
                            >
                                <i class="bi bi-calculator me-1" />Cotizar valor
                            </AppButton>
                        </div>

                        <div v-if="quoteResult" class="alert alert-info mt-3 mb-0">
                            <div class="fw-semibold mb-1">Cotización estimada (Solo lectura)</div>
                            <div v-if="quoteResult.v_eps !== undefined || quoteResult.v_arl !== undefined" class="row g-2">
                                <div class="col-6 col-sm-4" :class="{ 'text-body-secondary text-decoration-line-through': (quoteResult.subsystems as Record<string, boolean> | undefined)?.eps === false }">
                                    EPS: <strong>${{ Number(quoteResult.v_eps ?? 0).toLocaleString('es-CO') }}</strong>
                                </div>
                                <div class="col-6 col-sm-4">ARL: <strong>${{ Number(quoteResult.v_arl ?? 0).toLocaleString('es-CO') }}</strong></div>
                                <div class="col-6 col-sm-4" :class="{ 'text-body-secondary text-decoration-line-through': (quoteResult.subsystems as Record<string, boolean> | undefined)?.ccf === false }">
                                    CCF: <strong>${{ Number(quoteResult.v_ccf ?? 0).toLocaleString('es-CO') }}</strong>
                                </div>
                                <div class="col-6 col-sm-4" :class="{ 'text-body-secondary text-decoration-line-through': (quoteResult.subsystems as Record<string, boolean> | undefined)?.afp === false }">
                                    AFP: <strong>${{ Number(quoteResult.v_pension ?? 0).toLocaleString('es-CO') }}</strong>
                                </div>
                                <div class="col-6 col-sm-4">Plan: <strong>${{ Number(quoteResult.v_cuenta ?? 0).toLocaleString('es-CO') }}</strong></div>
                                <div class="col-6 col-sm-4">
                                    Total aplicable:
                                    <strong>
                                        ${{
                                            Number(
                                                quoteResult.applicable_total ??
                                                    Number(quoteResult.v_eps ?? 0) +
                                                        Number(quoteResult.v_arl ?? 0) +
                                                        Number(quoteResult.v_ccf ?? 0) +
                                                        Number(quoteResult.v_pension ?? 0) +
                                                        Number(quoteResult.v_cuenta ?? 0),
                                            ).toLocaleString('es-CO')
                                        }}
                                    </strong>
                                </div>
                            </div>
                        </div>

                        <!-- Pre-Affiliation Form -->
                        <form v-if="activeTramite === 'pre'" class="border rounded p-3 mt-3 bg-body-tertiary" @submit.prevent="submitPreAffiliation">
                            <h6 class="fw-semibold mb-2">Enviar Pre-Afiliación</h6>
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <label class="cdh-form-label">Fecha ingreso *</label>
                                    <input v-model="preForm.start_date" type="date" class="form-control form-control-sm" required />
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">Valor afiliación (COP) *</label>
                                    <input v-model="preForm.affiliation_fee_cop" type="number" min="0" class="form-control form-control-sm" required />
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">Forma de pago *</label>
                                    <select v-model="preForm.payment_method_id" class="form-select form-select-sm">
                                        <option v-for="pm in paymentMethods" :key="pm.id" :value="pm.id">{{ pm.label }}</option>
                                        <option v-if="paymentMethods.length === 0" value="66">Efectivo</option>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">No. Comprobante</label>
                                    <input v-model="preForm.payment_reference" type="text" class="form-control form-control-sm" />
                                </div>
                            </div>
                            <div class="form-check mb-2">
                                <input id="confirm-pre" v-model="confirmed" class="form-check-input" type="checkbox" />
                                <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-pre">
                                    Confirmo radicar esta Pre-Afiliación en producción.
                                </label>
                            </div>
                            <AppButton type="submit" size="sm" :loading="busy" :disabled="!confirmed">
                                Confirmar Pre-Afiliación
                            </AppButton>
                        </form>

                        <!-- Full Affiliation Form -->
                        <form v-if="activeTramite === 'affiliate'" class="border rounded p-3 mt-3 bg-body-tertiary" @submit.prevent="submitAffiliation">
                            <h6 class="fw-semibold mb-2">
                                {{ affForm.op === 'M' ? 'Actualizar Afiliación Existente' : 'Radicar Afiliación Completa' }}
                            </h6>
                            <div v-if="readiness && !readiness.ready" class="alert alert-warning py-2 mb-2">
                                Aún faltan {{ readiness.missing.length }} campo(s) obligatorio(s) en la pestaña <strong>Datos PILA</strong>.
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <label class="cdh-form-label">Operación</label>
                                    <select v-model="affForm.op" class="form-select form-select-sm">
                                        <option value="G">Nuevo afiliado</option>
                                        <option value="M">Actualizar afiliado</option>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">Fecha ingreso (días 1–30) *</label>
                                    <input v-model="affForm.start_date" type="date" class="form-control form-control-sm" required />
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">Valor afiliación (COP)</label>
                                    <input v-model="affForm.affiliation_fee_cop" type="number" min="0" class="form-control form-control-sm" />
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">Forma de pago</label>
                                    <select v-model="affForm.payment_method_id" class="form-select form-select-sm">
                                        <option v-for="pm in paymentMethods" :key="pm.id" :value="pm.id">{{ pm.label }}</option>
                                        <option v-if="paymentMethods.length === 0" value="66">Efectivo</option>
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">No. Comprobante</label>
                                    <input v-model="affForm.payment_reference" type="text" class="form-control form-control-sm" placeholder="Opcional" />
                                </div>
                                <div class="col-6">
                                    <label class="cdh-form-label">Adjuntar PDF Cédula (opcional)</label>
                                    <select v-model="affForm.id_document_id" class="form-select form-select-sm" :disabled="loadingDocs">
                                        <option value="">Sin adjunto</option>
                                        <option v-for="d in localDocs" :key="d.id" :value="String(d.id)">
                                            {{ d.title }} ({{ Math.ceil((d.size_bytes || 0) / 1024) }} KB)
                                        </option>
                                    </select>
                                </div>
                            </div>
                            <div class="form-check mb-2">
                                <input id="confirm-aff" v-model="confirmed" class="form-check-input" type="checkbox" />
                                <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-aff">
                                    Confirmo enviar esta afiliación a producción.
                                </label>
                            </div>
                            <AppButton type="submit" size="sm" :loading="busy" :disabled="!confirmed || (readiness !== null && !readiness.ready)">
                                Confirmar y radicar
                            </AppButton>
                        </form>
                    </div>
                </article>
            </div>

            <!-- Card 2: ARL & Danger Zone -->
            <div class="col-12 col-lg-5 d-flex flex-column gap-3">
                <article class="cdh-card">
                    <header class="cdh-card__header">
                        <h3 class="cdh-card__title mb-0">ARL y Certificado</h3>
                        <p class="cdh-card__subtitle mb-0">
                            Genera la cobertura ARL (AXA / SURA) o visualiza el certificado PDF.
                        </p>
                    </header>
                    <div class="cdh-card__body small">
                        <div class="d-flex flex-wrap gap-2">
                            <AppButton
                                v-if="canOperate && clientId"
                                type="button"
                                size="sm"
                                variant="secondary"
                                :disabled="busy"
                                @click="runArlEnroll"
                            >
                                <i class="bi bi-shield-plus me-1" />Generar ARL (AXA/SURA)
                            </AppButton>
                            <AppButton
                                v-if="clientId"
                                type="button"
                                size="sm"
                                variant="secondary"
                                :disabled="busy"
                                @click="runArlCertificate"
                            >
                                <i class="bi bi-file-earmark-pdf me-1" />Ver Certificado ARL
                            </AppButton>
                        </div>

                        <div v-if="arlResult" class="alert alert-success mt-3 mb-0">
                            <div class="fw-semibold mb-1">Respuesta ARL</div>
                            <div v-if="arlResult.external_url">
                                Portal oficial:
                                <a :href="String(arlResult.external_url)" target="_blank" rel="noopener noreferrer">
                                    Abrir enlace oficial
                                </a>
                            </div>
                            <div v-else-if="typeof arlResult.pdf_base64 === 'string' && arlResult.pdf_base64.length > 0" class="mt-2">
                                <AppButton
                                    type="button"
                                    size="sm"
                                    @click="openBase64PdfPreview(String(arlResult.pdf_base64), 'Certificado ARL')"
                                >
                                    <i class="bi bi-eye me-1" />Abrir vista previa PDF
                                </AppButton>
                            </div>
                            <div v-else class="text-body-secondary">Solicitud procesada correctamente.</div>
                        </div>
                    </div>
                </article>

                <!-- Separated Retiro / Inactivación -->
                <article v-if="canOperate && clientId" class="cdh-card border-danger-subtle">
                    <header class="cdh-card__header d-flex align-items-center justify-content-between gap-2">
                        <div>
                            <h3 class="cdh-card__title mb-0 text-danger">Retiro / Inactivación</h3>
                            <p class="cdh-card__subtitle mb-0">Acción administrativa con confirmación.</p>
                        </div>
                        <button
                            type="button"
                            class="btn btn-sm btn-outline-danger"
                            @click="showDeactivate = !showDeactivate; confirmed = false"
                        >
                            {{ showDeactivate ? 'Cancelar' : 'Inactivar' }}
                        </button>
                    </header>
                    <form v-if="showDeactivate" class="cdh-card__body small" @submit.prevent="runDeactivate">
                        <div class="mb-2">
                            <label class="cdh-form-label">Motivo del retiro (máx. 200 caracteres) *</label>
                            <input v-model="deactivateObs" type="text" maxlength="200" class="form-control form-control-sm" required />
                        </div>
                        <div class="form-check mb-2">
                            <input id="confirm-deact" v-model="confirmed" class="form-check-input" type="checkbox" />
                            <label class="form-check-label fw-semibold text-danger" for="confirm-deact">
                                Confirmo inactivar a {{ clientName }}.
                            </label>
                        </div>
                        <AppButton type="submit" size="sm" variant="danger" :loading="busy" :disabled="!confirmed || deactivateObs.trim().length < 4">
                            Confirmar inactivación
                        </AppButton>
                    </form>
                </article>
            </div>
        </div>

        <!-- ==================== MODE: DOCUMENTOS PDF ==================== -->
        <div v-else class="row g-3">
            <!-- Section A: 5 Official PDF Support Slots -->
            <div class="col-12 col-lg-7">
                <article class="cdh-card h-100">
                    <header class="cdh-card__header d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div>
                            <h3 class="cdh-card__title mb-0">Soportes PDF de Afiliación</h3>
                            <p class="cdh-card__subtitle mb-0">
                                Documentos oficiales asociados a la cédula {{ documentNumber }}.
                            </p>
                        </div>
                        <span
                            v-if="documentSlots"
                            class="cdh-badge"
                            :class="documentSlots.uploaded_count > 0 ? 'cdh-badge--success' : 'cdh-badge--neutral'"
                        >
                            {{ documentSlots.uploaded_count }} / {{ documentSlots.total_slots }} cargados
                        </span>
                    </header>

                    <div class="cdh-card__body p-0">
                        <div
                            v-if="(documentSlots?.missing_files_count ?? 0) > 0"
                            class="px-3 py-2 border-bottom bg-warning-subtle text-warning-emphasis small"
                        >
                            <i class="bi bi-info-circle me-1" aria-hidden="true" />
                            Samuel registra {{ documentSlots?.missing_files_count }} soporte(s) marcado(s) como «SI», pero el servidor de Samuel no tiene el archivo PDF físico almacenado. Puedes subir el PDF desde Consultora DH para habilitarlo.
                        </div>
                        <div class="cdh-table-wrap border-0 rounded-0">
                            <table class="cdh-table">
                                <thead>
                                    <tr>
                                        <th>Soporte</th>
                                        <th>Estado</th>
                                        <th class="text-end">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="slot in SAM_SLOTS" :key="slot.key">
                                        <td data-label="Soporte">
                                            <span class="fw-semibold">{{ slot.label }}</span>
                                        </td>
                                        <td data-label="Estado">
                                            <span
                                                v-if="documentSlots?.slots[slot.key]"
                                                class="cdh-badge cdh-badge--success"
                                            >
                                                Cargado
                                            </span>
                                            <span
                                                v-else-if="documentSlots?.declared_slots?.[slot.key]"
                                                class="cdh-badge cdh-badge--warning"
                                            >
                                                Sin archivo en Samuel
                                            </span>
                                            <span
                                                v-else
                                                class="cdh-badge cdh-badge--neutral"
                                            >
                                                Pendiente
                                            </span>
                                        </td>
                                        <td data-label="Acciones" class="text-end">
                                            <div v-if="samuelSlotPreviewUrl(slot.key)" class="d-inline-flex gap-1">
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-outline-primary"
                                                    @click="openPdfPreview(slot.label, samuelSlotPreviewUrl(slot.key)!, `${clientName} · ${documentNumber}`)"
                                                >
                                                    <i class="bi bi-eye me-1" />Vista previa
                                                </button>
                                                <a
                                                    :href="samuelSlotPreviewUrl(slot.key)!"
                                                    download
                                                    class="btn btn-sm btn-outline-secondary"
                                                    title="Descargar PDF"
                                                >
                                                    <i class="bi bi-download" aria-hidden="true" />
                                                </a>
                                            </div>
                                            <span
                                                v-else-if="documentSlots?.declared_slots?.[slot.key]"
                                                class="text-body-secondary small"
                                            >
                                                No disponible en servidor
                                            </span>
                                            <span v-else class="text-body-secondary small">—</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </article>
            </div>

            <!-- Section B: Local Consultora DH PDFs + Upload to Samuel -->
            <div class="col-12 col-lg-5 d-flex flex-column gap-3">
                <article class="cdh-card">
                    <header class="cdh-card__header d-flex align-items-center justify-content-between gap-2">
                        <div>
                            <h3 class="cdh-card__title mb-0">Documentos en Consultora DH</h3>
                            <p class="cdh-card__subtitle mb-0">Archivos PDF guardados en la ficha local.</p>
                        </div>
                        <button
                            v-if="canOperate && clientId && localDocs.length > 0"
                            type="button"
                            class="btn btn-sm btn-outline-primary"
                            @click="showUploadForm = !showUploadForm; confirmed = false"
                        >
                            <i class="bi bi-cloud-upload me-1" />
                            {{ showUploadForm ? 'Cerrar envío' : 'Enviar a soportes' }}
                        </button>
                    </header>

                    <div class="cdh-card__body small">
                        <div v-if="loadingDocs" class="text-body-secondary py-2">Cargando documentos locales…</div>

                        <div v-else-if="localDocs.length > 0" class="d-flex flex-column gap-2">
                            <div
                                v-for="doc in localDocs"
                                :key="doc.id"
                                class="d-flex align-items-center justify-content-between gap-2 p-2 rounded border bg-body-tertiary"
                            >
                                <div class="min-w-0">
                                    <div class="fw-semibold text-truncate">{{ doc.title }}</div>
                                    <div class="text-body-secondary text-truncate" style="font-size: 0.78rem">
                                        {{ doc.original_name }} · {{ Math.ceil((doc.size_bytes || 0) / 1024) }} KB
                                    </div>
                                </div>
                                <button
                                    v-if="clientId"
                                    type="button"
                                    class="btn btn-sm btn-outline-primary flex-shrink-0"
                                    @click="openPdfPreview(doc.title, samuelApi.localDocumentPreviewUrl(clientId, doc.id), doc.original_name)"
                                >
                                    <i class="bi bi-eye me-1" />Ver PDF
                                </button>
                            </div>
                        </div>

                        <div v-else class="text-body-secondary mb-0">
                            <p class="mb-2">
                                {{ clientId ? 'Este cliente aún no tiene documentos PDF cargados en Consultora DH.' : 'Importa o registra el cliente en Consultora DH para adjuntar documentos locales.' }}
                            </p>
                            <RouterLink
                                v-if="clientId"
                                :to="{ name: 'documentos' }"
                                class="cdh-btn cdh-btn--secondary btn btn-sm"
                            >
                                <i class="bi bi-upload me-1" />Subir documento en Documentos
                            </RouterLink>
                        </div>

                        <!-- Upload Local PDFs to Samuel 5 Slots -->
                        <form v-if="showUploadForm && canOperate && clientId" class="border-top pt-3 mt-3" @submit.prevent="uploadDocuments">
                            <div class="fw-semibold mb-2">Asignar PDFs locales a los 5 soportes</div>
                            <div class="row g-2 mb-2">
                                <div v-for="slot in SAM_SLOTS" :key="slot.uploadKey" class="col-12">
                                    <label class="cdh-form-label">{{ slot.label }}</label>
                                    <select v-model="docSlots[slot.uploadKey]" class="form-select form-select-sm">
                                        <option value="">No enviar</option>
                                        <option v-for="d in localDocs" :key="d.id" :value="String(d.id)">
                                            {{ d.title }} ({{ Math.ceil((d.size_bytes || 0) / 1024) }} KB)
                                        </option>
                                    </select>
                                </div>
                            </div>
                            <div class="form-check mb-2">
                                <input id="confirm-docs" v-model="confirmed" class="form-check-input" type="checkbox" />
                                <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-docs">
                                    Confirmo cargar los soportes PDF seleccionados.
                                </label>
                            </div>
                            <AppButton type="submit" size="sm" :loading="busy" :disabled="!confirmed || !hasSelectedUploadSlot">
                                Subir soportes seleccionados
                            </AppButton>
                        </form>
                    </div>
                </article>
            </div>
        </div>

        <SamuelPdfPreviewModal
            :open="pdfModal.open"
            :title="pdfModal.title"
            :subtitle="pdfModal.subtitle"
            :url="pdfModal.url"
            @close="closePdfModal"
        />
    </div>
</template>
