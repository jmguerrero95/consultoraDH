<script setup lang="ts">
import { reactive, ref } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import { ApiError } from '@/services/http';
import { samuelApi, type SamuelCatalogItem } from '@/services/samuel';
import { useToastStore } from '@/stores/toast';

defineProps<{
    canOperate: boolean;
    periods: SamuelCatalogItem[];
    paymentMethods: SamuelCatalogItem[];
    voidReasons: SamuelCatalogItem[];
}>();

const toast = useToastStore();

const busy = ref(false);
const error = ref<string | null>(null);

// Pending lookup & liquidation
const pendingForm = reactive({
    document_number: '',
    period: '',
    document_type_id: '3',
});
const todayIso = new Date().toISOString().slice(0, 10);
const pendingRows = ref<Record<string, unknown>[]>([]);
const liquidationDays = ref<number>(30);
const liquidationRetiro = ref<boolean>(false);
const liquidationResult = ref<Record<string, unknown> | null>(null);
const liquidatedPayload = ref<Record<string, unknown>>({});
const emittedPrintUrl = ref<string | null>(null);
const emittedReceiptRef = ref<string | null>(null);

// Receipt emission (auto-filled from liquidation, requires explicit confirmation)
const receiptForm = reactive({
    identificacion: '',
    periodo: '',
    recaudo: '',
    fecha_pago: todayIso,
    afad_id_forma_pago: '66',
    referencia_pago_1: 'NA',
    referencia_pago_2: 'NA',
    afda_observacion: '',
    confirmed: false,
});

function fullRowName(row: Record<string, unknown>): string {
    const parts = [
        row.afda_primernombre ?? row.rpded_primernombre_afiliado,
        row.afda_segundonombre ?? row.rpded_segundonombre_afiliado,
        row.afda_primerapellido ?? row.rpded_primerapellido_afiliado,
        row.afda_segundoapellido ?? row.rpded_segundoapellido_afiliado,
    ]
        .map((v) => String(v ?? '').trim())
        .filter(Boolean);

    if (parts.length > 0) return parts.join(' ');

    return String(row.nombre ?? row.afiliado ?? row.afda_numeroidentificacion ?? '—');
}

function handleFormaPagoChange(): void {
    if (receiptForm.afad_id_forma_pago === '66') {
        receiptForm.referencia_pago_1 = 'NA';
        receiptForm.referencia_pago_2 = 'NA';
    } else if (receiptForm.afad_id_forma_pago === '184') {
        receiptForm.referencia_pago_1 = '';
        receiptForm.referencia_pago_2 = '';
    } else {
        receiptForm.referencia_pago_1 = '';
        receiptForm.referencia_pago_2 = 'NA';
    }
}

// Pending confirmations
const confirmations = ref<Record<string, unknown>[]>([]);
const confirmDateStart = ref('');
const confirmDateEnd = ref('');

// Void receipt
const voidForm = reactive({
    id_recibo: '',
    numero_recibo: '',
    motivo_anulacion: '',
    motivo_observacion: '',
    confirmed: false,
});

async function searchPending(): Promise<void> {
    if (!pendingForm.document_number.trim() || !pendingForm.period) {
        error.value = 'Ingresa cédula y periodo para consultar recaudo pendiente.';
        return;
    }
    busy.value = true;
    error.value = null;
    liquidationResult.value = null;
    liquidatedPayload.value = {};
    try {
        const res = await samuelApi.pendingPayments({
            document_number: pendingForm.document_number.trim(),
            period: pendingForm.period,
            document_type_id: pendingForm.document_type_id,
        });
        pendingRows.value = res.rows;
        receiptForm.identificacion = pendingForm.document_number.trim();
        receiptForm.periodo = pendingForm.period;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo consultar recaudo pendiente.';
    } finally {
        busy.value = false;
    }
}

async function liquidateRow(row: Record<string, unknown>): Promise<void> {
    busy.value = true;
    error.value = null;
    try {
        const diasRetiro = liquidationRetiro.value ? Math.max(1, Math.min(30, Number(liquidationDays.value || 1))) : null;
        const afdaId = String(row.afda_id ?? row.id ?? '');
        const docNumber = String(row.afda_numeroidentificacion ?? pendingForm.document_number.trim());
        const fullName = fullRowName(row);
        const planId = String(row.afad_id_plan ?? row.id_plan ?? '');
        const planName = String(row.plan_nombre ?? row.plan ?? '');
        const riesgo = Number(row.afad_riesgo_arl ?? row.riesgo ?? 1);
        const ibcVal = Number(row.afad_id_ibc ?? row.ibc ?? 1750905);
        const admonVal = Number(row.afad_valor_administracion ?? row.admon ?? 0);
        const fechaIng = String(row.afad_fechainicioafiliacion ?? todayIso);

        const res = await samuelApi.liquidatePayment({
            plan: planId,
            ibc: ibcVal,
            admon: admonVal,
            // Match `Pagos.html` L563: omit `dias` unless retiring so Samuel preserves exact SMMLV IBC
            dias: diasRetiro,
            fechaingreso: fechaIng,
            id: afdaId,
            periodo: pendingForm.period,
            riesgo,
            planespecial: '0',
        });
        liquidationResult.value = res.liquidation;

        // Parse exact keys returned by `Afiliaciones/CalcularValorPago` (`Pagos.html` L572-612)
        const raw = (res.liquidation.result ?? res.liquidation) as Record<string, unknown>;
        const first = Array.isArray(raw) ? ((raw[0] ?? {}) as Record<string, unknown>) : raw;
        const totalCta = Number(first.v_cuenta ?? first.total_cta ?? first.valor_total ?? first.total ?? 0);
        const vAdmon = Number(first.v_admon ?? first.admon ?? admonVal);
        const vIbc = Number(first.v_ibc ?? ibcVal);
        const vEps = Number(first.v_eps ?? first.eps ?? 0);
        const vArl = Number(first.v_arl ?? first.arl ?? 0);
        const vCcf = Number(first.v_ccf ?? first.ccf ?? 0);
        const vPension = Number(first.v_pension ?? first.pension ?? first.afp ?? 0);
        const vFsfsp = Number(first.v_fsfsp ?? first.fsp ?? 0);
        const vParafiscales = Number(first.v_parafiscales ?? 0);
        const vVacaciones = Number(first.v_vacaciones ?? 0);
        const vDiasPension = String(first.v_diaspension ?? diasRetiro ?? 30);
        const vIbcPension = String(first.v_ibcpension ?? vIbc);
        const vDiasCotizados = String(first.v_diascotizados ?? diasRetiro ?? 30);

        const rowPayload: Record<string, unknown> = {
            id_afiliadoDato: afdaId,
            nombre: fullName,
            empresaplanilla: String(row.emplanilla ?? ''),
            nombreeps: String(row.nombreeps ?? ''),
            nombreccf: String(row.nombreccf ?? ''),
            nombreafp: String(row.nombreafp ?? ''),
            cant_afiliado: '1',
            id_afiliado: [afdaId],
            identificacion_fila: docNumber,
            plan: [planName],
            id_plan: [planId],
            riesgo: [String(riesgo)],
            ibc: [String(vIbc)],
            vradmon: [String(vAdmon)],
            fechaing: [fechaIng],
            dias: [diasRetiro !== null ? String(diasRetiro) : ''],
            vrcuenta: [String(totalCta)],
            v_eps: [String(vEps)],
            v_arl: [String(vArl)],
            v_ccf: [String(vCcf)],
            v_pension: [String(vPension)],
            v_fsfsp: [String(vFsfsp)],
            v_parafiscales: [String(vParafiscales)],
            v_vacaciones: [String(vVacaciones)],
            v_diaspension: [vDiasPension],
            v_ibcpension: [vIbcPension],
            v_diascotizados: [vDiasCotizados],
            valor_fsfsp: String(vFsfsp),
            valor_parafiscales: String(vParafiscales),
            valor_vacaciones: String(vVacaciones),
            total_admon: String(vAdmon),
            total_plan: String(totalCta),
            total_cta: String(totalCta),
            total_cta_sin_mensajeria: String(totalCta),
            total_cta_otros: '0',
            valor_total_cta: String(totalCta),
            // Summary helpers for display
            _display_eps: String(vEps),
            _display_arl: String(vArl),
            _display_ccf: String(vCcf),
            _display_pension: String(vPension),
        };

        if (liquidationRetiro.value) {
            rowPayload.retiro = ['SI'];
        }

        liquidatedPayload.value = rowPayload;

        if (totalCta > 0) {
            receiptForm.recaudo = String(totalCta);
        }
        receiptForm.identificacion = docNumber;
        receiptForm.periodo = pendingForm.period;
        toast.success('Liquidación cargada y auto-rellenada en el formulario de recibo.');
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo liquidar en Samuel.';
    } finally {
        busy.value = false;
    }
}

async function emitReceipt(): Promise<void> {
    if (!receiptForm.confirmed) return;
    busy.value = true;
    error.value = null;
    emittedPrintUrl.value = null;
    emittedReceiptRef.value = null;
    try {
        const cleanPayload: Record<string, unknown> = {};
        for (const [k, v] of Object.entries(liquidatedPayload.value)) {
            if (!k.startsWith('_display_') && k !== 'identificacion_fila') {
                cleanPayload[k] = v;
            }
        }
        const res = await samuelApi.generateReceipt({
            confirmed: true,
            identificacion: receiptForm.identificacion.trim(),
            periodo: receiptForm.periodo,
            recaudo: Number(receiptForm.recaudo),
            fecha_pago: receiptForm.fecha_pago,
            afad_id_forma_pago: receiptForm.afad_id_forma_pago,
            referencia_pago_1: receiptForm.referencia_pago_1.trim() || 'NA',
            referencia_pago_2: receiptForm.referencia_pago_2.trim() || 'NA',
            afda_observacion: receiptForm.afda_observacion.trim(),
            payload: cleanPayload,
        });
        toast.success(res.message);
        emittedReceiptRef.value = String(res.data.receipt_ref ?? '');
        emittedPrintUrl.value = typeof res.data.print_url === 'string' ? res.data.print_url : null;
        receiptForm.confirmed = false;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'Error al emitir recibo en Samuel.';
    } finally {
        busy.value = false;
    }
}

async function loadConfirmations(): Promise<void> {
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.pendingConfirmations(
            confirmDateStart.value && confirmDateEnd.value
                ? { fecha_inicial: confirmDateStart.value, fecha_final: confirmDateEnd.value }
                : undefined,
        );
        confirmations.value = res.receipts;
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudieron consultar confirmaciones.';
    } finally {
        busy.value = false;
    }
}

async function confirmOne(receiptNumber: string): Promise<void> {
    if (!window.confirm(`¿Confirmas el recibo ${receiptNumber} en Samuel producción?`)) return;
    busy.value = true;
    try {
        const res = await samuelApi.confirmReceipt({
            confirmed: true,
            receipt_number: receiptNumber,
            observation: 'Confirmado desde Consultora DH',
        });
        toast.success(res.message);
        await loadConfirmations();
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'Error confirmando recibo.');
    } finally {
        busy.value = false;
    }
}

function prefillVoidFromRow(row: Record<string, unknown>): void {
    voidForm.id_recibo = String(row.rpen_id ?? row.id ?? '');
    voidForm.numero_recibo = String(row.rpen_consecutivo_recibo ?? row.numero_recibo ?? row.rpen_id ?? '');
    voidForm.confirmed = false;
}

async function submitVoid(): Promise<void> {
    if (!voidForm.confirmed) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await samuelApi.voidReceipt({ ...voidForm });
        toast.success(res.message);
        voidForm.confirmed = false;
        voidForm.id_recibo = '';
        voidForm.numero_recibo = '';
        voidForm.motivo_observacion = '';
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo anular el recibo.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="row g-3">
        <div v-if="error" class="col-12">
            <AppAlert variant="danger" class="mb-0 small">{{ error }}</AppAlert>
        </div>

        <!-- Lookup & Live Liquidation -->
        <div class="col-12 col-lg-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent fw-semibold small">
                    <i class="bi bi-cash-coin text-primary me-1" />
                    1. Consultar pendiente y Liquidar en vivo (Solo lectura)
                </div>
                <div class="card-body small">
                    <form class="row g-2 align-items-end mb-3" @submit.prevent="searchPending">
                        <div class="col-12 col-sm-5">
                            <label class="form-label mb-1">Cédula del afiliado</label>
                            <input v-model="pendingForm.document_number" type="text" class="form-control form-control-sm" placeholder="Ej. 1020304050" />
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label mb-1">Periodo</label>
                            <select v-model="pendingForm.period" class="form-select form-select-sm">
                                <option value="">Seleccione...</option>
                                <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }}</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-3">
                            <AppButton type="submit" size="sm" class="w-100" :loading="busy">Consultar</AppButton>
                        </div>
                    </form>

                    <div v-if="pendingRows.length > 0" class="table-responsive mb-2">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Afiliado</th>
                                    <th>IBC / Riesgo</th>
                                    <th class="text-end">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(r, idx) in pendingRows" :key="idx">
                                    <td>
                                        <div class="fw-semibold">{{ fullRowName(r) }}</div>
                                        <div class="text-body-secondary">{{ r.plan_nombre || '' }}</div>
                                    </td>
                                    <td>
                                        <div>IBC {{ r.afad_id_ibc || '—' }} · R{{ r.afad_riesgo_arl ?? '—' }}</div>
                                        <div class="d-flex align-items-center gap-2 mt-1">
                                            <label class="form-check-label d-inline-flex align-items-center gap-1">
                                                <input v-model="liquidationRetiro" type="checkbox" class="form-check-input mt-0" />
                                                Retiro
                                            </label>
                                            <input
                                                v-if="liquidationRetiro"
                                                v-model.number="liquidationDays"
                                                type="number"
                                                min="1"
                                                max="30"
                                                class="form-control form-control-sm"
                                                style="width: 70px"
                                                title="Días retiro (1–30)"
                                            />
                                        </div>
                                    </td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-primary" :disabled="busy" @click="liquidateRow(r)">
                                            Liquidar y auto-llenar
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div v-if="liquidationResult" class="alert alert-info py-2 mb-0">
                        <div class="fw-semibold mb-1">Desglose liquidado y cargado al formulario:</div>
                        <div class="row g-1">
                            <div class="col-6 col-sm-4">EPS: <strong>{{ liquidatedPayload._display_eps }}</strong></div>
                            <div class="col-6 col-sm-4">ARL: <strong>{{ liquidatedPayload._display_arl }}</strong></div>
                            <div class="col-6 col-sm-4">CCF: <strong>{{ liquidatedPayload._display_ccf }}</strong></div>
                            <div class="col-6 col-sm-4">AFP: <strong>{{ liquidatedPayload._display_pension }}</strong></div>
                            <div class="col-6 col-sm-4">Admin: <strong>{{ liquidatedPayload.total_admon }}</strong></div>
                            <div class="col-6 col-sm-4">Total: <strong>{{ liquidatedPayload.total_cta }}</strong></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Emit Receipt -->
        <div class="col-12 col-lg-5">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent fw-semibold small d-flex justify-content-between align-items-center">
                    <span>
                        <i class="bi bi-receipt text-success me-1" />
                        2. Emitir Recibo de Recaudo
                    </span>
                    <span v-if="Object.keys(liquidatedPayload).length > 0" class="badge text-bg-info">
                        Desglose cargado
                    </span>
                </div>
                <form class="card-body small" @submit.prevent="emitReceipt">
                    <div class="row g-2 mb-2">
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Cédula *</label>
                            <input v-model="receiptForm.identificacion" type="text" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Periodo *</label>
                            <select v-model="receiptForm.periodo" class="form-select form-select-sm" required :disabled="!canOperate">
                                <option value="">Seleccione...</option>
                                <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }}</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Valor recaudo (COP) *</label>
                            <input v-model="receiptForm.recaudo" type="number" min="0" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Fecha pago (máx. hoy) *</label>
                            <input v-model="receiptForm.fecha_pago" type="date" :max="todayIso" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Medio de pago *</label>
                            <select v-model="receiptForm.afad_id_forma_pago" class="form-select form-select-sm" :disabled="!canOperate" @change="handleFormaPagoChange">
                                <option v-for="pm in paymentMethods" :key="pm.id" :value="pm.id">{{ pm.label }}</option>
                                <option v-if="paymentMethods.length === 0" value="66">Efectivo</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Referencia pago 1 *</label>
                            <input v-model="receiptForm.referencia_pago_1" type="text" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Referencia pago 2 (Nequi / NA)</label>
                            <input v-model="receiptForm.referencia_pago_2" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                        </div>
                        <div class="col-12">
                            <label class="form-label mb-1">Observación (máx. 200)</label>
                            <input v-model="receiptForm.afda_observacion" type="text" maxlength="200" class="form-control form-control-sm" :disabled="!canOperate" />
                        </div>
                    </div>
                    <div v-if="canOperate" class="form-check mb-2">
                        <input id="confirm-rcpt" v-model="receiptForm.confirmed" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold text-danger-emphasis" for="confirm-rcpt">
                            Confirmo emitir este recibo en Samuel producción.
                        </label>
                    </div>
                    <AppButton v-if="canOperate" type="submit" size="sm" class="w-100 w-sm-auto" :loading="busy" :disabled="!receiptForm.confirmed">
                        Emitir recibo
                    </AppButton>

                    <div v-if="emittedPrintUrl" class="alert alert-success mt-3 mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span>Recibo <strong>#{{ emittedReceiptRef }}</strong> generado.</span>
                        <a :href="emittedPrintUrl" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-success">
                            <i class="bi bi-printer me-1" />Imprimir recibo PDF
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Confirmations -->
        <div class="col-12 col-lg-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                    <span class="fw-semibold">
                        <i class="bi bi-check2-circle text-info me-1" />
                        3. Confirmación de Recibos
                    </span>
                    <div class="d-flex flex-wrap gap-1 w-100 w-sm-auto">
                        <input v-model="confirmDateStart" type="date" class="form-control form-control-sm flex-grow-1" style="min-width: 130px" />
                        <input v-model="confirmDateEnd" type="date" class="form-control form-control-sm flex-grow-1" style="min-width: 130px" />
                        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="busy" @click="loadConfirmations">
                            Consultar
                        </button>
                    </div>
                </div>
                <div class="card-body small">
                    <div v-if="confirmations.length > 0" class="table-responsive" style="max-height: 240px">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th>Recibo</th>
                                    <th>Afiliado</th>
                                    <th>Valor</th>
                                    <th />
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(c, idx) in confirmations" :key="idx">
                                    <td class="font-monospace">{{ c.rpen_consecutivo_recibo || c.numero_recibo || c.rpen_id || '—' }}</td>
                                    <td>{{ fullRowName(c) }}</td>
                                    <td>{{ c.rpen_valortotal_recibo || c.valor || c.total || '—' }}</td>
                                    <td class="text-end">
                                        <div v-if="canOperate" class="d-inline-flex gap-1">
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-success"
                                                @click="confirmOne(String(c.rpen_id || c.numero_recibo || c.recibo || c.id))"
                                            >
                                                Confirmar
                                            </button>
                                            <button
                                                type="button"
                                                class="btn btn-sm btn-outline-danger"
                                                title="Cargar en formulario de anulación"
                                                @click="prefillVoidFromRow(c)"
                                            >
                                                Anular
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="text-body-secondary mb-0">
                        Pulsa Consultar para cargar recibos pendientes de confirmación (hoy o por rango de fechas).
                    </p>
                </div>
            </div>
        </div>

        <!-- Void Receipt -->
        <div class="col-12 col-lg-5">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-transparent fw-semibold small text-danger">
                    <i class="bi bi-x-octagon me-1" />
                    4. Anular Recibo
                </div>
                <form class="card-body small" @submit.prevent="submitVoid">
                    <div class="row g-2 mb-2">
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">ID Recibo *</label>
                            <input v-model="voidForm.id_recibo" type="text" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label mb-1">Número Recibo *</label>
                            <input v-model="voidForm.numero_recibo" type="text" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                        <div class="col-12">
                            <label class="form-label mb-1">Motivo (Samuel tipo=20) *</label>
                            <select v-model="voidForm.motivo_anulacion" class="form-select form-select-sm" required :disabled="!canOperate">
                                <option value="">Seleccione motivo...</option>
                                <option v-for="m in voidReasons" :key="m.id" :value="m.id">{{ m.label }}</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label mb-1">Observación *</label>
                            <input v-model="voidForm.motivo_observacion" type="text" maxlength="200" class="form-control form-control-sm" required :disabled="!canOperate" />
                        </div>
                    </div>
                    <div v-if="canOperate" class="form-check mb-2">
                        <input id="confirm-void" v-model="voidForm.confirmed" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold text-danger" for="confirm-void">
                            Confirmo anular este recibo en Samuel producción.
                        </label>
                    </div>
                    <AppButton v-if="canOperate" type="submit" size="sm" variant="danger" class="w-100 w-sm-auto" :loading="busy" :disabled="!voidForm.confirmed">
                        Anular recibo
                    </AppButton>
                </form>
            </div>
        </div>
    </div>
</template>
