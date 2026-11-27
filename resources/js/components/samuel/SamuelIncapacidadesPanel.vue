<script setup lang="ts">
import { computed, reactive, ref } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import { ApiError } from '@/services/http';
import { samuelApi, type SamuelCatalogItem } from '@/services/samuel';
import { useToastStore } from '@/stores/toast';

defineProps<{
    canOperate: boolean;
    incapacityTypes: SamuelCatalogItem[];
    externalCauses: SamuelCatalogItem[];
    incapacityStatuses: SamuelCatalogItem[];
}>();

const toast = useToastStore();

const busy = ref(false);
const error = ref<string | null>(null);
const filterStatus = ref('172');
const filterDoc = ref('');
const rows = ref<Record<string, unknown>[]>([]);

// CIE-10 autocomplete
const cieTerm = ref('');
const cieResults = ref<Record<string, unknown>[]>([]);
const searchingCie = ref(false);

// Submit new incapacity
const showCreate = ref(false);
const createForm = reactive({
    afda_numeroidentificacion: '',
    afda_id_afiliado: '',
    afda_id_tipo_identificacion: '3',
    afad_id_empresa_planilla: '',
    afad_id_eps_inc: '',
    afad_arl_inc: '',
    afiliado: '',
    inen_fecha_inicio: new Date().toISOString().slice(0, 10),
    inen_fecha_final: new Date().toISOString().slice(0, 10),
    inen_fecha_expedicion: new Date().toISOString().slice(0, 10),
    inen_id_incapacidad_tipo: '29',
    inen_incapacidad_prorroga: 'NO',
    inen_codigo_diagnostico: '',
    inen_nombre_diagnostico: '',
    inen_causa: '169',
    inen_incapacidad_observacion: '',
    confirmed: false,
});

// Status update modal/panel
const statusTarget = ref<Record<string, unknown> | null>(null);
const statusForm = reactive({
    id_inca_encabezado: '',
    id_estado: '',
    inmo_estado: '',
    afiliado: '',
    inca_estado: '173',
    inca_nota: '',
    inca_fecha_estado: new Date().toISOString().slice(0, 10),
    confirmed: false,
});

const calculatedDays = computed(() => {
    if (!createForm.inen_fecha_inicio || !createForm.inen_fecha_final) return 1;
    const start = new Date(`${createForm.inen_fecha_inicio}T00:00:00`);
    const end = new Date(`${createForm.inen_fecha_final}T00:00:00`);
    const diff = Math.floor((end.getTime() - start.getTime()) / 86_400_000) + 1;

    return Number.isFinite(diff) && diff > 0 ? diff : 1;
});

async function loadIncapacities(): Promise<void> {
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.listIncapacities({
            status: filterStatus.value,
            document_number: filterDoc.value.trim() || undefined,
        });
        rows.value = res.incapacities;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudieron consultar incapacidades.';
    } finally {
        busy.value = false;
    }
}

async function resolveAffiliateByDoc(): Promise<void> {
    const doc = createForm.afda_numeroidentificacion.trim();
    if (doc.length < 4) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.lookup({ document_number: doc, document_type: 'CC', include_bdua: false });
        if (res.samuel?.summary) {
            const s = res.samuel.summary;
            createForm.afda_id_afiliado = String(s.samuel_afda_id ?? '');
            createForm.afda_id_tipo_identificacion = String(s.document_type_id ?? '3');
            createForm.afad_id_empresa_planilla = String(s.samuel_planilla_company_id ?? '');
            createForm.afad_id_eps_inc = String(s.eps_id ?? '');
            createForm.afad_arl_inc = String(s.arl_id ?? '');
            createForm.afiliado = String(s.full_name ?? '');
            toast.success(`Afiliado encontrado en Samuel: ${String(s.full_name ?? doc)}`);
        } else {
            error.value = 'No se encontró ese afiliado en Samuel para radicar incapacidad.';
        }
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'Error consultando afiliado.';
    } finally {
        busy.value = false;
    }
}

async function runCieSearch(): Promise<void> {
    if (cieTerm.value.trim().length < 2) return;
    searchingCie.value = true;
    try {
        const res = await samuelApi.searchCie10(cieTerm.value.trim());
        cieResults.value = res.items.slice(0, 12);
    } catch {
        cieResults.value = [];
    } finally {
        searchingCie.value = false;
    }
}

function selectCie(item: Record<string, unknown>): void {
    createForm.inen_codigo_diagnostico = String(item.codigo ?? item.id ?? item.value ?? '');
    createForm.inen_nombre_diagnostico = String(item.nombre ?? item.label ?? item.descripcion ?? '');
    cieResults.value = [];
}

async function submitNewIncapacity(): Promise<void> {
    if (!createForm.confirmed) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.submitIncapacity({
            confirmed: true,
            afda_numeroidentificacion: createForm.afda_numeroidentificacion.trim(),
            afda_id_afiliado: createForm.afda_id_afiliado.trim(),
            afda_id_tipo_identificacion: createForm.afda_id_tipo_identificacion || '3',
            afad_id_empresa_planilla: createForm.afad_id_empresa_planilla.trim() || null,
            afad_id_eps_inc: createForm.afad_id_eps_inc || null,
            afad_arl_inc: createForm.afad_arl_inc || null,
            afiliado: createForm.afiliado || null,
            inen_fecha_inicio: createForm.inen_fecha_inicio,
            inen_fecha_final: createForm.inen_fecha_final,
            inen_fecha_expedicion: createForm.inen_fecha_expedicion,
            inen_dias: calculatedDays.value,
            inen_id_incapacidad_tipo: createForm.inen_id_incapacidad_tipo,
            inen_incapacidad_prorroga: createForm.inen_incapacidad_prorroga,
            inen_codigo_diagnostico: createForm.inen_codigo_diagnostico.trim(),
            inen_nombre_diagnostico: createForm.inen_nombre_diagnostico.trim() || null,
            inen_causa: createForm.inen_causa,
            inen_incapacidad_observacion: createForm.inen_incapacidad_observacion.trim() || null,
        });
        toast.success(res.message);
        createForm.confirmed = false;
        showCreate.value = false;
        await loadIncapacities();
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo radicar la incapacidad.';
    } finally {
        busy.value = false;
    }
}

function openStatusUpdate(row: Record<string, unknown>): void {
    statusTarget.value = row;
    statusForm.id_inca_encabezado = String(row.id_inca_encabezado ?? row.inen_id ?? row.id ?? '');
    statusForm.id_estado = String(row.inen_id_estado ?? '');
    statusForm.inmo_estado = String(row.estado_incapacidad ?? '');
    statusForm.afiliado = String(row.afiliado ?? '');
    statusForm.inca_estado = '173';
    statusForm.inca_nota = '';
    statusForm.confirmed = false;
}

async function submitStatusUpdate(): Promise<void> {
    if (!statusForm.confirmed || !statusForm.id_inca_encabezado) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.updateIncapacityStatus({
            confirmed: true,
            id_inca_encabezado: statusForm.id_inca_encabezado,
            id_estado: statusForm.id_estado || null,
            inmo_estado: statusForm.inmo_estado || null,
            afiliado: statusForm.afiliado || null,
            inca_estado: statusForm.inca_estado,
            inca_nota: statusForm.inca_nota.trim() || null,
            inca_fecha_estado: statusForm.inca_fecha_estado,
        });
        toast.success(res.message);
        statusTarget.value = null;
        await loadIncapacities();
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'Error actualizando estado.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2 small">
            <span class="fw-semibold">
                <i class="bi bi-heart-pulse text-danger me-1" />
                Trámites: Incapacidades CIE-10 en Samuel
            </span>
            <div class="d-flex flex-wrap gap-2">
                <button
                    v-if="canOperate"
                    type="button"
                    class="btn btn-sm btn-primary"
                    @click="showCreate = !showCreate"
                >
                    <i class="bi bi-plus-circle me-1" />
                    {{ showCreate ? 'Cerrar formulario' : 'Radicar incapacidad' }}
                </button>
            </div>
        </div>

        <div class="card-body small">
            <AppAlert v-if="error" variant="danger" class="mb-3">{{ error }}</AppAlert>

            <!-- Create Form -->
            <form v-if="showCreate && canOperate" class="border rounded p-3 mb-3 bg-body-tertiary" @submit.prevent="submitNewIncapacity">
                <h6 class="fw-semibold mb-2">Radicar nueva incapacidad en Samuel</h6>
                <div class="row g-2 mb-2">
                    <div class="col-12 col-sm-6 col-md-4">
                        <label class="form-label mb-1">Cédula del afiliado *</label>
                        <div class="input-group input-group-sm">
                            <input v-model="createForm.afda_numeroidentificacion" type="text" class="form-control" required />
                            <button type="button" class="btn btn-outline-secondary" :disabled="busy" @click="resolveAffiliateByDoc">
                                Buscar
                            </button>
                        </div>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label mb-1">ID Afiliado Samuel *</label>
                        <input v-model="createForm.afda_id_afiliado" type="text" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label mb-1">Tipo incapacidad *</label>
                        <select v-model="createForm.inen_id_incapacidad_tipo" class="form-select form-select-sm">
                            <option v-for="t in incapacityTypes" :key="t.id" :value="t.id">{{ t.label }}</option>
                            <option v-if="incapacityTypes.length === 0" value="29">Enfermedad Común</option>
                            <option v-if="incapacityTypes.length === 0" value="30">Licencia Maternidad</option>
                            <option v-if="incapacityTypes.length === 0" value="31">Licencia Paternidad</option>
                        </select>
                    </div>

                    <div class="col-6 col-md-3">
                        <label class="form-label mb-1">Fecha inicio *</label>
                        <input v-model="createForm.inen_fecha_inicio" type="date" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label mb-1">Fecha final *</label>
                        <input v-model="createForm.inen_fecha_final" type="date" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label mb-1">Fecha expedición *</label>
                        <input v-model="createForm.inen_fecha_expedicion" type="date" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label mb-1">Días calculados</label>
                        <input :value="calculatedDays" type="number" class="form-control form-control-sm" readonly />
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="form-label mb-1">Buscar diagnóstico CIE-10</label>
                        <div class="input-group input-group-sm">
                            <input v-model="cieTerm" type="text" class="form-control" placeholder="Ej. J00 o lumbago..." @keyup.enter.prevent="runCieSearch" />
                            <button type="button" class="btn btn-outline-primary" :disabled="searchingCie" @click="runCieSearch">
                                Buscar CIE-10
                            </button>
                        </div>
                        <div v-if="cieResults.length > 0" class="list-group mt-1" style="max-height: 140px; overflow-y: auto">
                            <button
                                v-for="(item, idx) in cieResults"
                                :key="idx"
                                type="button"
                                class="list-group-item list-group-item-action py-1 px-2 small"
                                @click="selectCie(item)"
                            >
                                <strong>{{ item.codigo || item.id }}</strong> — {{ item.nombre || item.label || item.descripcion }}
                            </button>
                        </div>
                    </div>
                    <div class="col-5 col-md-2">
                        <label class="form-label mb-1">Código CIE-10 *</label>
                        <input v-model="createForm.inen_codigo_diagnostico" type="text" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-7 col-md-4">
                        <label class="form-label mb-1">Diagnóstico</label>
                        <input v-model="createForm.inen_nombre_diagnostico" type="text" class="form-control form-control-sm" />
                    </div>

                    <div class="col-6 col-md-3">
                        <label class="form-label mb-1">Prórroga *</label>
                        <select v-model="createForm.inen_incapacidad_prorroga" class="form-select form-select-sm">
                            <option value="NO">NO</option>
                            <option value="SI">SÍ</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label mb-1">Causa externa *</label>
                        <select v-model="createForm.inen_causa" class="form-select form-select-sm">
                            <option v-for="c in externalCauses" :key="c.id" :value="c.id">{{ c.label }}</option>
                            <option v-if="externalCauses.length === 0" value="169">Enfermedad general</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-5">
                        <label class="form-label mb-1">Observación (máx. 200)</label>
                        <input v-model="createForm.inen_incapacidad_observacion" type="text" maxlength="200" class="form-control form-control-sm" />
                    </div>
                </div>

                <div class="form-check mb-2">
                    <input id="confirm-inc" v-model="createForm.confirmed" class="form-check-input" type="checkbox" />
                    <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-inc">
                        Confirmo radicar esta incapacidad en Samuel producción.
                    </label>
                </div>
                <AppButton type="submit" size="sm" :loading="busy" :disabled="!createForm.confirmed">
                    Radicar incapacidad en Samuel
                </AppButton>
            </form>

            <!-- Search bar -->
            <form class="row g-2 align-items-end mb-3" @submit.prevent="loadIncapacities">
                <div class="col-12 col-sm-5">
                    <label class="form-label mb-1">Estado</label>
                    <select v-model="filterStatus" class="form-select form-select-sm">
                        <option v-for="st in incapacityStatuses" :key="st.id" :value="st.id">{{ st.label }}</option>
                        <option v-if="incapacityStatuses.length === 0" value="172">172 — Radicado</option>
                        <option v-if="incapacityStatuses.length === 0" value="173">173 — Aprobado</option>
                        <option v-if="incapacityStatuses.length === 0" value="174">174 — Rechazado</option>
                        <option v-if="incapacityStatuses.length === 0" value="176">176 — Consignado</option>
                        <option v-if="incapacityStatuses.length === 0" value="177">177 — Pagada</option>
                    </select>
                </div>
                <div class="col-12 col-sm-4">
                    <label class="form-label mb-1">Cédula (opcional)</label>
                    <input v-model="filterDoc" type="text" class="form-control form-control-sm" placeholder="Filtrar por documento" />
                </div>
                <div class="col-12 col-sm-3">
                    <AppButton type="submit" size="sm" class="w-100" :loading="busy">Consultar</AppButton>
                </div>
            </form>

            <!-- Status Update Panel -->
            <form v-if="statusTarget && canOperate" class="border border-primary rounded p-3 mb-3 bg-body-tertiary" @submit.prevent="submitStatusUpdate">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-semibold">Actualizar estado incapacidad #{{ statusForm.id_inca_encabezado }}</span>
                    <button type="button" class="btn-close btn-sm" @click="statusTarget = null" />
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6 col-md-4">
                        <label class="form-label mb-1">Nuevo estado *</label>
                        <select v-model="statusForm.inca_estado" class="form-select form-select-sm">
                            <option value="172">Radicado</option>
                            <option value="173">Aprobado</option>
                            <option value="174">Rechazado</option>
                            <option value="175">Con Tutela</option>
                            <option value="176">Consignado Banco</option>
                            <option value="177">Pagada Afiliado</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label mb-1">Fecha estado *</label>
                        <input v-model="statusForm.inca_fecha_estado" type="date" class="form-control form-control-sm" required />
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label mb-1">Nota</label>
                        <input v-model="statusForm.inca_nota" type="text" maxlength="200" class="form-control form-control-sm" />
                    </div>
                </div>
                <div class="form-check mb-2">
                    <input id="confirm-inc-st" v-model="statusForm.confirmed" class="form-check-input" type="checkbox" />
                    <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-inc-st">
                        Confirmo cambiar el estado en Samuel producción.
                    </label>
                </div>
                <AppButton type="submit" size="sm" :loading="busy" :disabled="!statusForm.confirmed">
                    Guardar estado
                </AppButton>
            </form>

            <!-- Results -->
            <div v-if="rows.length > 0" class="table-responsive" style="max-height: 260px">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Afiliado</th>
                            <th>Tipo / Periodo</th>
                            <th>Días</th>
                            <th>Estado</th>
                            <th class="text-end">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(inc, idx) in rows" :key="idx">
                            <td>
                                <div class="fw-semibold">{{ inc.afiliado || inc.nombre || '—' }}</div>
                                <div class="font-monospace text-body-secondary">{{ inc.inen_numero_identificacion || '' }}</div>
                            </td>
                            <td>
                                <div>{{ inc.tipo_incapacidad || inc.inen_codigo_diagnostico || '—' }}</div>
                                <div class="text-body-secondary">{{ inc.inen_fecha_inicio || '' }} → {{ inc.inen_fecha_final || '' }}</div>
                            </td>
                            <td>{{ inc.inen_dias || '—' }}</td>
                            <td><span class="badge text-bg-light border">{{ inc.estado_incapacidad || '—' }}</span></td>
                            <td class="text-end">
                                <button
                                    v-if="canOperate"
                                    type="button"
                                    class="btn btn-sm btn-outline-primary"
                                    @click="openStatusUpdate(inc)"
                                >
                                    Cambiar estado
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="text-body-secondary mb-0">
                Pulsa Consultar para ver incapacidades registradas en Samuel o radica una nueva arriba.
            </p>
        </div>
    </div>
</template>
