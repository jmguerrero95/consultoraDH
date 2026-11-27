<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import { ApiError } from '@/services/http';
import { samuelApi, type SamuelCatalogItem } from '@/services/samuel';
import { useToastStore } from '@/stores/toast';

const props = defineProps<{
    canOperate: boolean;
    canManage: boolean;
    planillaCompanies: SamuelCatalogItem[];
    periods: SamuelCatalogItem[];
    samuelBaseUrl?: string;
}>();

const toast = useToastStore();

const PLANILLA_OPTIONS = [
    { value: '1', label: '1 — OPCIÓN A Y C' },
    { value: '32', label: '32 — PLANILLA INTEGRAL (EPS - ARL - CCF)' },
    { value: '25', label: '25 — PLAN 5' },
    { value: '26', label: '26 — PLANILLA (Opción Nueva)' },
    { value: '33', label: '33 — PLAN 10 (EPS - ARL - CCF)' },
    { value: '22', label: '22 — CCF Y ARL' },
    { value: '8', label: '8 — ASOINTEGRAL' },
    { value: '5', label: '5 — TIPO K (ARL Riesgo 1–3)' },
    { value: '6', label: '6 — TIPO Y (ARL Riesgo 4–5)' },
    { value: '7', label: '7 — TIPO J (Mora)' },
];

const busy = ref(false);
const error = ref<string | null>(null);

const filterForm = reactive({
    empresa_planilla_id: '',
    period: '',
    opcion: '32',
});
const eligibleAffiliates = ref<Record<string, unknown>[]>([]);
const selectedIndices = ref<number[]>([]);
const generateVariant = ref('PlanoPlanillaEps');
const confirmGenerate = ref(false);
const generatedPlanillaResult = ref<Record<string, unknown> | null>(null);

const allSelected = computed(
    () => eligibleAffiliates.value.length > 0 && selectedIndices.value.length === eligibleAffiliates.value.length,
);

const planillaListEstado = ref<'P' | 'A'>('P');
const planillasList = ref<Record<string, unknown>[]>([]);

const transferForm = reactive({
    idplanilla: '',
    idtranferencia: '',
    numeroplanilla: '',
    nit: '',
    totales: '',
    pse: '',
    local_sheet_id: '',
    confirmed: false,
});

const operatorValidationResult = ref<Record<string, unknown> | null>(null);

const deleteFileName = ref('');
const deleteItems = ref<Record<string, unknown>[]>([]);
const selectedDeleteIds = ref<string[]>([]);
const loadingDeleteItems = ref(false);
const confirmDelete = ref(false);

function formatEligibleName(row: Record<string, unknown>): string {
    const parts = [
        row.rpded_primernombre_afiliado,
        row.rpded_segundonombre_afiliado,
        row.rpded_primerapellido_afiliado,
        row.rpded_segundoapellido_afiliado,
    ]
        .map((v) => String(v ?? '').trim())
        .filter(Boolean);

    if (parts.length > 0) return parts.join(' ');

    return String(row.nombre ?? row.afiliado ?? '—');
}

function eligibleRowTotal(row: Record<string, unknown>): number {
    const sum =
        Number(row.rpded_eps_valor ?? 0) +
        Number(row.rpded_arl_valor ?? 0) +
        Number(row.rpded_caja_valor ?? 0) +
        Number(row.rpded_pension_valor ?? 0) +
        Number(row.rpded_fsfsp_valor ?? 0);

    return sum > 0 ? Math.round(sum) : Math.round(Number(row.total ?? row.valor_total ?? 0));
}

function flatFileDownloadUrl(fileName: unknown): string | null {
    const clean = String(fileName ?? '').trim();
    if (!clean) return null;
    const base = (props.samuelBaseUrl ?? 'http://64.79.71.234/Samuel/').replace(/\/?$/, '/');

    return `${base}PrySamuelOperativo/Public/Pages/ModuloReportes/PLAN2025/${encodeURIComponent(clean)}.txt`;
}

function prefillTransferFromRow(row: Record<string, unknown>): void {
    transferForm.idplanilla = String(row.plpa_id ?? row.idplanilla ?? '');
    transferForm.numeroplanilla = String(row.plpa_numero_planilla ?? row.plpa_nombre_archivo_planilla ?? '');
    transferForm.nit = String(row.emus_nit ?? '');
    transferForm.totales = String(row.plpa_valor_planilla ?? '');
    transferForm.pse = String(row.plpa_pse ?? '');
}

async function loadDeleteItems(): Promise<void> {
    if (!deleteFileName.value.trim()) return;
    loadingDeleteItems.value = true;
    error.value = null;
    try {
        const res = await samuelApi.planillaItems(deleteFileName.value.trim());
        deleteItems.value = res.items;
        selectedDeleteIds.value = res.items
            .map((item) => String(item.rpded_id ?? '').trim())
            .filter(Boolean);
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudieron consultar los afiliados de la planilla.';
        deleteItems.value = [];
        selectedDeleteIds.value = [];
    } finally {
        loadingDeleteItems.value = false;
    }
}

function toggleDeleteId(id: string): void {
    const idx = selectedDeleteIds.value.indexOf(id);
    if (idx >= 0) {
        selectedDeleteIds.value.splice(idx, 1);
    } else {
        selectedDeleteIds.value.push(id);
    }
}

function toggleAll(): void {
    if (allSelected.value) {
        selectedIndices.value = [];
    } else {
        selectedIndices.value = eligibleAffiliates.value.map((_, i) => i);
    }
}

function toggleRow(index: number): void {
    const pos = selectedIndices.value.indexOf(index);
    if (pos >= 0) {
        selectedIndices.value.splice(pos, 1);
    } else {
        selectedIndices.value.push(index);
    }
}

async function searchEligible(): Promise<void> {
    if (!filterForm.empresa_planilla_id || !filterForm.period) {
        error.value = 'Selecciona Empresa Planilla y Periodo para consultar afiliados listos.';
        return;
    }
    busy.value = true;
    error.value = null;
    selectedIndices.value = [];
    confirmGenerate.value = false;
    generatedPlanillaResult.value = null;
    try {
        const res = await samuelApi.eligiblePlanillaAffiliates({
            empresa_planilla_id: Number(filterForm.empresa_planilla_id),
            period: filterForm.period,
            opcion: filterForm.opcion,
        });
        eligibleAffiliates.value = res.affiliates;
        selectedIndices.value = res.affiliates.map((_, i) => i);
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'Error consultando afiliados para planilla.';
    } finally {
        busy.value = false;
    }
}

async function runGeneratePlanilla(): Promise<void> {
    if (!confirmGenerate.value || selectedIndices.value.length === 0) return;
    busy.value = true;
    error.value = null;
    try {
        const selectedRows = selectedIndices.value.map((i) => eligibleAffiliates.value[i]);
        const idPg = selectedRows
            .map((r) => String(r.rpded_id ?? r.afda_id ?? '').trim())
            .filter(Boolean);
        const totalPlano = selectedRows.reduce((acc, r) => acc + eligibleRowTotal(r), 0);
        const tipoPlanilla = filterForm.opcion === '5' ? 'K' : filterForm.opcion === '6' ? 'Y' : 'E';
        const keyPlano = `CDH_${tipoPlanilla}_${filterForm.empresa_planilla_id}_${Date.now()}`;

        const res = await samuelApi.generatePlanilla({
            confirmed: true,
            variant: generateVariant.value,
            payload: {
                empresaplanilla: filterForm.empresa_planilla_id,
                periodo_s: filterForm.period,
                periodo_c: filterForm.period,
                opciongenera: filterForm.opcion,
                tipoplanilla: tipoPlanilla,
                id_pg: idPg,
                totalafiliados: String(idPg.length),
                totalplano: String(totalPlano),
                nombreplano: keyPlano,
            },
        });
        generatedPlanillaResult.value = res.data;
        confirmGenerate.value = false;
        toast.success(res.message);
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo generar el plano PILA en Samuel.';
    } finally {
        busy.value = false;
    }
}

async function loadPlanillas(estado: 'P' | 'A'): Promise<void> {
    planillaListEstado.value = estado;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.listPlanillas(estado);
        planillasList.value = res.planillas;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'Error consultando planillas en Samuel.';
    } finally {
        busy.value = false;
    }
}

async function runReportPlanilla(row: Record<string, unknown>): Promise<void> {
    if (!window.confirm('¿Confirmas REPORTAR esta planilla en Samuel producción?')) return;
    busy.value = true;
    try {
        const plpaId = String(row.plpa_id ?? row.idplanilla ?? row.id ?? '').trim();
        const res = await samuelApi.reportPlanilla({
            confirmed: true,
            payload: { idplanilla: [plpaId] },
        });
        toast.success(res.message);
        await loadPlanillas('P');
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'Error reportando planilla.');
    } finally {
        busy.value = false;
    }
}

async function validateOperator(operator: 'arus' | 'simple', row: Record<string, unknown>): Promise<void> {
    if (!window.confirm(`¿Validar esta planilla ante operador ${operator.toUpperCase()} en Samuel producción?`)) return;
    busy.value = true;
    operatorValidationResult.value = null;
    try {
        const res = await samuelApi.validatePlanillaOperator({
            confirmed: true,
            operator,
            payload: {
                idempresaplanilla: String(row.plpa_id_empresa_planilla ?? ''),
                nombreArchivo: String(row.plpa_nombre_archivo_planilla ?? ''),
            },
        });
        operatorValidationResult.value = res.data;
        if (res.data.estadoValidacion === 'OK') {
            transferForm.idplanilla = String(row.plpa_id ?? '');
            transferForm.numeroplanilla = String(res.data.numeroPlanilla ?? '');
            transferForm.idtranferencia = String(res.data.numeroPlanilla ?? '');
            transferForm.nit = String(res.data.nit ?? row.emus_nit ?? '');
            transferForm.totales = String(res.data.totales ?? row.plpa_valor_planilla ?? '');
            transferForm.pse = String(res.data.pse ?? '');
            toast.success(`Planilla #${String(res.data.numeroPlanilla ?? '')} validada en ${operator.toUpperCase()}. Enlace PSE listo.`);
        } else {
            toast.error(String(res.data.message ?? `El operador ${operator.toUpperCase()} devolvió una novedad.`));
        }
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : `Error validando en ${operator.toUpperCase()}.`);
    } finally {
        busy.value = false;
    }
}

async function submitTransfer(): Promise<void> {
    if (!transferForm.confirmed) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.recordPlanillaTransfer({
            confirmed: true,
            idplanilla: transferForm.idplanilla.trim(),
            idtranferencia: transferForm.idtranferencia.trim(),
            numeroplanilla: transferForm.numeroplanilla.trim() || undefined,
            nit: transferForm.nit.trim() || undefined,
            totales: transferForm.totales ? Number(transferForm.totales) : undefined,
            pse: transferForm.pse.trim() || undefined,
            local_sheet_id: transferForm.local_sheet_id ? Number(transferForm.local_sheet_id) : null,
        });
        toast.success(res.message);
        transferForm.confirmed = false;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo registrar la transferencia.';
    } finally {
        busy.value = false;
    }
}

async function runDeletePlanilla(): Promise<void> {
    if (!confirmDelete.value || !deleteFileName.value.trim()) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.deletePlanilla(deleteFileName.value.trim(), selectedDeleteIds.value);
        toast.success(res.message);
        deleteFileName.value = '';
        deleteItems.value = [];
        selectedDeleteIds.value = [];
        confirmDelete.value = false;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo eliminar la planilla.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="row g-3">
        <div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                    <div class="d-flex flex-wrap align-items-center gap-1">
                        <span class="badge text-bg-primary p-2">1. Afiliación</span>
                        <i class="bi bi-arrow-right text-body-secondary" />
                        <span class="badge text-bg-primary p-2">2. Recaudo</span>
                        <i class="bi bi-arrow-right text-body-secondary" />
                        <span class="badge text-bg-warning p-2">3. Confirmación</span>
                        <i class="bi bi-arrow-right text-body-secondary" />
                        <span class="badge text-bg-success p-2">4. Plano PILA + ARUS/SIMPLE</span>
                        <i class="bi bi-arrow-right text-body-secondary" />
                        <span class="badge text-bg-dark p-2">5. Reportar y PSE</span>
                    </div>
                    <RouterLink :to="{ name: 'planillas' }" class="btn btn-sm btn-outline-primary">
                        Planillas en Consultora DH →
                    </RouterLink>
                </div>
            </div>
        </div>

        <div v-if="error" class="col-12">
            <AppAlert variant="danger" class="mb-0 small">{{ error }}</AppAlert>
        </div>

        <!-- Eligible Affiliates + Generate Flat File -->
        <div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent fw-semibold small">
                    <i class="bi bi-file-earmark-spreadsheet text-primary me-1" />
                    1. Consultar Afiliados Listos y Generar Plano PILA
                </div>
                <div class="card-body small">
                    <form class="row g-2 align-items-end mb-3" @submit.prevent="searchEligible">
                        <div class="col-12 col-md-4">
                            <label class="form-label mb-1">Empresa Planilla *</label>
                            <select v-model="filterForm.empresa_planilla_id" class="form-select form-select-sm" required>
                                <option value="">Seleccione...</option>
                                <option v-for="ep in planillaCompanies" :key="ep.id" :value="ep.id">
                                    {{ ep.label }}
                                </option>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label mb-1">Periodo cotización *</label>
                            <select v-model="filterForm.period" class="form-select form-select-sm" required>
                                <option value="">Seleccione...</option>
                                <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }}</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label mb-1">Tipo / Opción *</label>
                            <select v-model="filterForm.opcion" class="form-select form-select-sm">
                                <option v-for="opt in PLANILLA_OPTIONS" :key="opt.value" :value="opt.value">
                                    {{ opt.label }}
                                </option>
                            </select>
                        </div>
                        <div class="col-12 col-md-2">
                            <AppButton type="submit" size="sm" class="w-100" :loading="busy">Consultar</AppButton>
                        </div>
                    </form>

                    <template v-if="eligibleAffiliates.length > 0">
                        <div class="table-responsive mb-3" style="max-height: 280px">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 36px">
                                            <input type="checkbox" class="form-check-input" :checked="allSelected" @change="toggleAll" />
                                        </th>
                                        <th>Documento</th>
                                        <th>Afiliado</th>
                                        <th>IBC</th>
                                        <th>Días</th>
                                        <th>Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(row, idx) in eligibleAffiliates" :key="idx">
                                        <td>
                                            <input
                                                type="checkbox"
                                                class="form-check-input"
                                                :checked="selectedIndices.includes(idx)"
                                                @change="toggleRow(idx)"
                                            />
                                        </td>
                                        <td class="font-monospace">{{ row.rpded_numeroidentificacion_afiliado || row.afda_numeroidentificacion || row.identificacion || '—' }}</td>
                                        <td>{{ formatEligibleName(row) }}</td>
                                        <td>{{ row.rpded_nombre_eps_afiliado || row.afad_id_ibc || row.ibc || '—' }}</td>
                                        <td>{{ row.rpded_dias_retiro ?? row.rpded_dias_cotizados ?? row.dias ?? '30' }}</td>
                                        <td>{{ eligibleRowTotal(row).toLocaleString('es-CO') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div v-if="canOperate" class="border rounded p-3 bg-body-tertiary">
                            <div class="row g-2 align-items-end">
                                <div class="col-12 col-md-4">
                                    <label class="form-label mb-1">Variante de plano Samuel</label>
                                    <select v-model="generateVariant" class="form-select form-select-sm">
                                        <option value="PlanoPlanillaEps">PlanoPlanillaEps (Estándar)</option>
                                        <option value="PlanoPlanillaEps_PA">PlanoPlanillaEps_PA (Pago Asistido)</option>
                                        <option value="PlanoPlanillaEps_A">PlanoPlanillaEps_A</option>
                                        <option value="PlanoPlanillaEps_C">PlanoPlanillaEps_C</option>
                                        <option value="PlanoPlanillaEps_X">PlanoPlanillaEps_X</option>
                                    </select>
                                </div>
                                <div class="col-12 col-md-5">
                                    <div class="form-check mb-1">
                                        <input id="confirm-gen-pln" v-model="confirmGenerate" class="form-check-input" type="checkbox" />
                                        <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-gen-pln">
                                            Confirmo generar plano para {{ selectedIndices.length }} afiliado(s) en Samuel.
                                        </label>
                                    </div>
                                </div>
                                <div class="col-12 col-md-3">
                                    <AppButton
                                        type="button"
                                        size="sm"
                                        class="w-100"
                                        :loading="busy"
                                        :disabled="!confirmGenerate || selectedIndices.length === 0"
                                        @click="runGeneratePlanilla"
                                    >
                                        Generar Plano PILA
                                    </AppButton>
                                </div>
                            </div>
                        </div>

                        <div v-if="generatedPlanillaResult" class="alert alert-success mt-2 mb-0">
                            <strong>Respuesta de plano PILA:</strong>
                            <pre class="mb-0 mt-1 small">{{ JSON.stringify(generatedPlanillaResult, null, 2) }}</pre>
                        </div>
                    </template>
                    <p v-else class="text-body-secondary mb-0">
                        Selecciona empresa, periodo y tipo de planilla para ver los afiliados con recaudo listo.
                    </p>
                </div>
            </div>
        </div>

        <!-- Pending Report / Pending Pay -->
        <div class="col-12 col-lg-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                    <span class="fw-semibold">
                        <i class="bi bi-cloud-check text-success me-1" />
                        2. Planillas en Samuel (Reportar / Pagar)
                    </span>
                    <div class="btn-group btn-group-sm">
                        <button
                            type="button"
                            class="btn"
                            :class="planillaListEstado === 'P' ? 'btn-primary' : 'btn-outline-primary'"
                            :disabled="busy"
                            @click="loadPlanillas('P')"
                        >
                            Por Reportar (P)
                        </button>
                        <button
                            type="button"
                            class="btn"
                            :class="planillaListEstado === 'A' ? 'btn-primary' : 'btn-outline-primary'"
                            :disabled="busy"
                            @click="loadPlanillas('A')"
                        >
                            Por Pagar (A)
                        </button>
                    </div>
                </div>
                <div class="card-body small">
                    <div v-if="planillasList.length > 0" class="table-responsive" style="max-height: 280px">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Archivo / ID</th>
                                    <th>Empresa</th>
                                    <th>Valor</th>
                                    <th class="text-end">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(p, idx) in planillasList" :key="idx">
                                    <td class="font-monospace">
                                        <div>{{ p.plpa_nombre_archivo_planilla || p.plpa_id || '—' }}</div>
                                        <div v-if="p.operador" class="text-body-secondary">{{ p.operador }} · {{ p.cantidad ?? 0 }} afil.</div>
                                    </td>
                                    <td>{{ p.emus_nombre || p.empresa || '—' }}</td>
                                    <td>{{ p.plpa_valor_planilla ? Number(p.plpa_valor_planilla).toLocaleString('es-CO') : (p.totales || p.valor || '—') }}</td>
                                    <td class="text-end">
                                        <div v-if="canOperate" class="d-inline-flex flex-wrap gap-1 justify-content-end">
                                            <a
                                                v-if="flatFileDownloadUrl(p.plpa_nombre_archivo_planilla)"
                                                :href="flatFileDownloadUrl(p.plpa_nombre_archivo_planilla)!"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="btn btn-sm btn-outline-dark"
                                            >
                                                .txt
                                            </a>
                                            <button
                                                v-if="planillaListEstado === 'P'"
                                                type="button"
                                                class="btn btn-sm btn-success"
                                                @click="runReportPlanilla(p)"
                                            >
                                                Reportar
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="validateOperator('arus', p)">ARUS</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="validateOperator('simple', p)">SIMPLE</button>
                                            <button type="button" class="btn btn-sm btn-outline-primary" @click="prefillTransferFromRow(p)">PSE</button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="operatorValidationResult" class="alert alert-info mt-2 mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div>
                            <strong>Operador:</strong> {{ operatorValidationResult.estadoValidacion || 'Respuesta recibida' }}
                            <template v-if="operatorValidationResult.numeroPlanilla">
                                · Planilla #<strong>{{ operatorValidationResult.numeroPlanilla }}</strong>
                            </template>
                            <template v-if="operatorValidationResult.message">
                                · {{ operatorValidationResult.message }}
                            </template>
                        </div>
                        <a
                            v-if="typeof operatorValidationResult.pse === 'string' && operatorValidationResult.pse.startsWith('http')"
                            :href="String(operatorValidationResult.pse)"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="btn btn-sm btn-success"
                        >
                            <i class="bi bi-box-arrow-up-right me-1" />Abrir Pasarela PSE
                        </a>
                    </div>
                    <p v-else class="text-body-secondary mb-0">
                        Pulsa "Por Reportar (P)" o "Por Pagar (A)" para consultar planillas actuales en Samuel.
                    </p>
                </div>
            </div>
        </div>

        <!-- Transfer Sync & Safe Delete -->
        <div class="col-12 col-lg-5">
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-transparent fw-semibold small">
                    <i class="bi bi-bank text-primary me-1" />
                    3. Registrar Pago PSE / Vincular con Planilla DH
                </div>
                <form class="card-body small" @submit.prevent="submitTransfer">
                    <div class="row g-2 mb-2">
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">ID Planilla Samuel *</label>
                            <input v-model="transferForm.idplanilla" type="text" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">No. Transferencia PSE *</label>
                            <input v-model="transferForm.idtranferencia" type="text" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">No. Planilla (opcional)</label>
                            <input v-model="transferForm.numeroplanilla" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">ID Planilla DH (vincular)</label>
                            <input v-model="transferForm.local_sheet_id" type="number" min="1" class="form-control form-control-sm" :disabled="!canOperate" />
                        </div>
                    </div>
                    <div v-if="canOperate" class="form-check mb-2">
                        <input id="confirm-trf" v-model="transferForm.confirmed" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-trf">
                            Confirmo registrar esta transferencia en Samuel producción.
                        </label>
                    </div>
                    <AppButton v-if="canOperate" type="submit" size="sm" class="w-100 w-sm-auto" :loading="busy" :disabled="!transferForm.confirmed">
                        Registrar y vincular
                    </AppButton>
                </form>
            </div>

            <div v-if="canManage" class="card border-danger-subtle shadow-sm">
                <div class="card-header bg-transparent fw-semibold small text-danger">
                    <i class="bi bi-trash me-1" />
                    4. Eliminar Planilla (Solo Admin)
                </div>
                <form class="card-body small" @submit.prevent="runDeletePlanilla">
                    <p class="text-body-secondary mb-2">
                        Consulta primero los afiliados (`rpded_id[]`) vinculados al archivo para desmarcar o desvincular antes de eliminar en Samuel.
                    </p>
                    <div class="input-group input-group-sm mb-2">
                        <input v-model="deleteFileName" type="text" class="form-control" placeholder="Nombre archivo (plpa_nombre_archivo_planilla)" required />
                        <button type="button" class="btn btn-outline-secondary" :disabled="loadingDeleteItems || !deleteFileName.trim()" @click="loadDeleteItems">
                            {{ loadingDeleteItems ? '...' : 'Ver afiliados' }}
                        </button>
                    </div>
                    <div v-if="deleteItems.length > 0" class="border rounded p-2 mb-2" style="max-height: 150px; overflow-y: auto">
                        <div class="fw-semibold mb-1">Afiliados en planilla ({{ selectedDeleteIds.length }}/{{ deleteItems.length }} seleccionados):</div>
                        <div v-for="(item, idx) in deleteItems" :key="idx" class="form-check">
                            <input
                                :id="`del-rpded-${idx}`"
                                type="checkbox"
                                class="form-check-input"
                                :checked="selectedDeleteIds.includes(String(item.rpded_id ?? ''))"
                                @change="toggleDeleteId(String(item.rpded_id ?? ''))"
                            />
                            <label class="form-check-label" :for="`del-rpded-${idx}`">
                                <span class="font-monospace">{{ item.rpded_numeroidentificacion_afiliado }}</span> —
                                {{ item.rpded_primernombre_afiliado }} {{ item.rpded_primerapellido_afiliado }}
                            </label>
                        </div>
                    </div>
                    <div class="form-check mb-2">
                        <input id="confirm-del-pln" v-model="confirmDelete" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold text-danger" for="confirm-del-pln">
                            Confirmo desvincular/eliminar esta planilla en Samuel producción.
                        </label>
                    </div>
                    <AppButton type="submit" size="sm" variant="danger" class="w-100 w-sm-auto" :loading="busy" :disabled="!confirmDelete">
                        Eliminar planilla
                    </AppButton>
                </form>
            </div>
        </div>
    </div>
</template>
