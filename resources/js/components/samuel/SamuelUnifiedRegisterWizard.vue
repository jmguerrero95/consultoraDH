<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import { ApiError } from '@/services/http';
import { samuelApi, type SamuelCatalogItem } from '@/services/samuel';
import { useToastStore } from '@/stores/toast';

const props = defineProps<{
    initialDocumentType: string;
    initialDocumentNumber: string;
    catalogs: Record<string, SamuelCatalogItem[]>;
    canOperate: boolean;
}>();

const emit = defineEmits<{
    (e: 'registered', payload: { document_type: string; document_number: string }): void;
}>();

const toast = useToastStore();

const step = ref<1 | 2 | 3>(1);
const busy = ref(false);
const error = ref<string | null>(null);
const cities = ref<{ external_id: string; code: string | null; label: string }[]>([]);
const loadingCities = ref(false);

const form = reactive({
    document_type: props.initialDocumentType || 'CC',
    document_number: props.initialDocumentNumber || '',
    first_name: '',
    second_name: '',
    first_last_name: '',
    second_last_name: '',
    birth_date: '',
    document_expedition_date: '',
    sex_code: '',
    phone: '',
    landline_phone: '',
    email: '',
    address: '',
    neighborhood: '',
    department_code: '',
    city_code: '',

    samuel_plan_id: '',
    samuel_planilla_company_id: '',
    samuel_client_tercero_id: '',
    samuel_advisor_tercero_id: '',
    eps_enabled: true,
    samuel_eps_id: '',
    afp_enabled: true,
    samuel_afp_id: '',
    ccf_enabled: false,
    samuel_ccf_id: '',
    arl_risk_class: '1',
    pila_cotizante_type: '03',
    pila_subtipo_cotizante: '00',
    ibc_cop: '1750905',
    admin_fee_cop: '0',
    billing_period_type: '101',
    job_title: '',
    emergency_contact_name: '',
    emergency_contact_phone: '',
    emergency_contact_cell: '',
    notes: '',

    start_date: new Date().toISOString().slice(0, 10),
    affiliation_fee_cop: '0',
    payment_method_id: '66',
    payment_reference: '',
    affiliate_in_samuel: true,
    confirmed: false,
});

watch(
    () => [props.initialDocumentType, props.initialDocumentNumber],
    ([t, n]) => {
        if (t) form.document_type = t;
        if (n) form.document_number = n;
    },
);

watch(
    () => form.department_code,
    async (dept) => {
        form.city_code = '';
        if (!dept) {
            cities.value = [];
            return;
        }
        loadingCities.value = true;
        try {
            const res = await samuelApi.cities(dept);
            cities.value = res.cities;
        } catch {
            cities.value = [];
        } finally {
            loadingCities.value = false;
        }
    },
);

watch(
    () => form.afp_enabled,
    (enabled) => {
        if (!enabled && form.pila_subtipo_cotizante === '00') {
            form.pila_subtipo_cotizante = '99';
        } else if (enabled && form.pila_subtipo_cotizante === '99') {
            form.pila_subtipo_cotizante = '00';
        }
    },
);

const cotizanteTypeOptions = computed<SamuelCatalogItem[]>(() =>
    (props.catalogs.domain_18 ?? []).filter((item) => /^\d+$/.test((item.code ?? '').trim())),
);

const subtipoCotizanteOptions = computed<SamuelCatalogItem[]>(() =>
    (props.catalogs.domain_19 ?? []).filter((item) => /^\d+$/.test((item.code ?? '').trim())),
);

const sanitizedAddressPreview = computed(() =>
    (form.address || '').replace(/#/g, ' No ').replace(/[-–—]/g, ' ').replace(/\s+/g, ' ').trim(),
);

const addressHasForbiddenChars = computed(() => form.address.includes('#') || form.address.includes('-'));

const step1Valid = computed(
    () =>
        form.document_number.trim().length >= 4 &&
        form.first_name.trim() !== '' &&
        form.first_last_name.trim() !== '' &&
        form.birth_date !== '' &&
        form.document_expedition_date !== '' &&
        form.sex_code !== '' &&
        form.phone.replace(/\D+/g, '').length >= 7 &&
        form.address.trim() !== '' &&
        form.department_code !== '' &&
        form.city_code !== '',
);

const step2Valid = computed(
    () =>
        form.samuel_plan_id !== '' &&
        form.samuel_planilla_company_id !== '' &&
        form.pila_cotizante_type !== '' &&
        form.pila_subtipo_cotizante !== '' &&
        Number(form.ibc_cop) > 0 &&
        (!form.eps_enabled || form.samuel_eps_id !== '') &&
        (!form.afp_enabled || form.samuel_afp_id !== '') &&
        (!form.ccf_enabled || form.samuel_ccf_id !== ''),
);

const subtipoWarning = computed(() => {
    if (form.afp_enabled && form.pila_subtipo_cotizante === '99') {
        return 'Con Pensión (AFP) activa el subtipo habitual debe ser "00", no "99".';
    }
    if (!form.afp_enabled && form.pila_subtipo_cotizante === '00') {
        return 'Sin Pensión (AFP=NO) el subtipo debe ser "99" (o "03"/"04" según excepción).';
    }
    return null;
});

async function submitUnified(): Promise<void> {
    if (!props.canOperate) return;
    if (form.affiliate_in_samuel && !form.confirmed) return;

    busy.value = true;
    error.value = null;

    try {
        const res = await samuelApi.registerClient({
            document_type: form.document_type,
            document_number: form.document_number.trim(),
            first_name: form.first_name.trim(),
            second_name: form.second_name.trim() || null,
            first_last_name: form.first_last_name.trim(),
            second_last_name: form.second_last_name.trim() || null,
            birth_date: form.birth_date,
            document_expedition_date: form.document_expedition_date,
            sex_code: form.sex_code,
            phone: form.phone.trim(),
            landline_phone: form.landline_phone.trim() || null,
            email: form.email.trim() || null,
            address: form.address.trim(),
            neighborhood: form.neighborhood.trim() || null,
            department_code: form.department_code,
            city_code: form.city_code,
            samuel_plan_id: Number(form.samuel_plan_id),
            samuel_planilla_company_id: Number(form.samuel_planilla_company_id),
            samuel_client_tercero_id: form.samuel_client_tercero_id ? Number(form.samuel_client_tercero_id) : null,
            samuel_advisor_tercero_id: form.samuel_advisor_tercero_id ? Number(form.samuel_advisor_tercero_id) : null,
            eps_enabled: form.eps_enabled,
            samuel_eps_id: form.eps_enabled ? form.samuel_eps_id : null,
            afp_enabled: form.afp_enabled,
            samuel_afp_id: form.afp_enabled ? form.samuel_afp_id : null,
            ccf_enabled: form.ccf_enabled,
            samuel_ccf_id: form.ccf_enabled ? form.samuel_ccf_id : null,
            arl_risk_class: Number(form.arl_risk_class),
            pila_cotizante_type: form.pila_cotizante_type,
            pila_subtipo_cotizante: form.pila_subtipo_cotizante,
            ibc_cop: Number(form.ibc_cop),
            admin_fee_cop: Number(form.admin_fee_cop || 0),
            billing_period_type: form.billing_period_type || '101',
            job_title: form.job_title.trim() || null,
            emergency_contact_name: form.emergency_contact_name.trim() || null,
            emergency_contact_phone: form.emergency_contact_phone.trim() || null,
            emergency_contact_cell: form.emergency_contact_cell.trim() || null,
            notes: form.notes.trim() || null,
            start_date: form.start_date,
            affiliation_fee_cop: Number(form.affiliation_fee_cop || 0),
            payment_method_id: form.payment_method_id,
            payment_reference: form.payment_reference.trim() || null,
            affiliate_in_samuel: form.affiliate_in_samuel,
            confirmed: form.affiliate_in_samuel ? form.confirmed : false,
        });

        toast.success(res.message);
        emit('registered', {
            document_type: res.client.document_type,
            document_number: res.client.document_number,
        });
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No se pudo completar el registro.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <article class="cdh-card">
        <header class="cdh-card__header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                <h2 class="cdh-card__title mb-0">Registro completo e ingreso a Seguridad Social</h2>
                <p class="cdh-card__subtitle mb-0">
                    Este documento no existe aún. Registra aquí todos los datos una sola vez para Consultora DH y Samuel.
                </p>
            </div>

            <div class="d-flex align-items-center gap-1 small" role="tablist" aria-label="Pasos de registro">
                <button
                    type="button"
                    class="cdh-badge border-0"
                    :class="step === 1 ? 'cdh-badge--info' : 'cdh-badge--neutral'"
                    @click="step = 1"
                >
                    1. Identidad
                </button>
                <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true" />
                <button
                    type="button"
                    class="cdh-badge border-0"
                    :class="step === 2 ? 'cdh-badge--info' : 'cdh-badge--neutral'"
                    :disabled="!step1Valid && step < 2"
                    @click="step = 2"
                >
                    2. Seguridad Social y PILA
                </button>
                <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true" />
                <button
                    type="button"
                    class="cdh-badge border-0"
                    :class="step === 3 ? 'cdh-badge--info' : 'cdh-badge--neutral'"
                    :disabled="(!step1Valid || !step2Valid) && step < 3"
                    @click="step = 3"
                >
                    3. Confirmar
                </button>
            </div>
        </header>

        <form class="cdh-card__body" @submit.prevent="submitUnified">
            <AppAlert v-if="error" variant="danger" class="mb-3">{{ error }}</AppAlert>

            <!-- STEP 1: Identity & Contact -->
            <div v-if="step === 1" class="row g-3 small">
                <div class="col-12 col-sm-4 col-md-2">
                    <label class="cdh-form-label">Tipo doc. *</label>
                    <select v-model="form.document_type" class="form-select form-select-sm">
                        <option value="CC">CC</option>
                        <option value="CE">CE</option>
                        <option value="TI">TI</option>
                        <option value="PPT">PPT</option>
                        <option value="PASSPORT">PA</option>
                    </select>
                </div>
                <div class="col-12 col-sm-8 col-md-4">
                    <label class="cdh-form-label">Número de identificación *</label>
                    <input v-model="form.document_number" type="text" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Fecha nacimiento *</label>
                    <input v-model="form.birth_date" type="date" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Fecha expedición *</label>
                    <input v-model="form.document_expedition_date" type="date" class="form-control form-control-sm" required />
                </div>

                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Primer nombre *</label>
                    <input v-model="form.first_name" type="text" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Segundo nombre</label>
                    <input v-model="form.second_name" type="text" class="form-control form-control-sm" />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Primer apellido *</label>
                    <input v-model="form.first_last_name" type="text" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Segundo apellido</label>
                    <input v-model="form.second_last_name" type="text" class="form-control form-control-sm" />
                </div>

                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Sexo *</label>
                    <select v-model="form.sex_code" class="form-select form-select-sm" required>
                        <option value="">Seleccione…</option>
                        <option v-for="s in catalogs.domain_3 ?? []" :key="s.id" :value="s.id">{{ s.label }}</option>
                        <option v-if="(catalogs.domain_3 ?? []).length === 0" value="14">FEMENINO</option>
                        <option v-if="(catalogs.domain_3 ?? []).length === 0" value="15">MASCULINO</option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Celular *</label>
                    <input v-model="form.phone" type="tel" class="form-control form-control-sm" placeholder="Solo dígitos" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Correo electrónico</label>
                    <input v-model="form.email" type="email" class="form-control form-control-sm" />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Teléfono fijo</label>
                    <input v-model="form.landline_phone" type="tel" class="form-control form-control-sm" />
                </div>

                <div class="col-12 col-md-4">
                    <label class="cdh-form-label">Dirección (sin # ni -) *</label>
                    <input v-model="form.address" type="text" class="form-control form-control-sm" required />
                    <div v-if="addressHasForbiddenChars" class="form-text text-warning-emphasis">
                        Se enviará normalizada: <strong>{{ sanitizedAddressPreview }}</strong>
                    </div>
                </div>
                <div class="col-12 col-sm-4 col-md-2">
                    <label class="cdh-form-label">Barrio</label>
                    <input v-model="form.neighborhood" type="text" class="form-control form-control-sm" />
                </div>
                <div class="col-6 col-sm-4 col-md-3">
                    <label class="cdh-form-label">Departamento *</label>
                    <select v-model="form.department_code" class="form-select form-select-sm" required>
                        <option value="">Seleccione…</option>
                        <option v-for="d in catalogs.departments ?? []" :key="d.id" :value="d.id">{{ d.label }}</option>
                    </select>
                </div>
                <div class="col-6 col-sm-4 col-md-3">
                    <label class="cdh-form-label">Ciudad *</label>
                    <select v-model="form.city_code" class="form-select form-select-sm" :disabled="loadingCities" required>
                        <option value="">{{ loadingCities ? 'Cargando…' : 'Seleccione…' }}</option>
                        <option v-for="c in cities" :key="c.external_id" :value="c.external_id">{{ c.label }}</option>
                    </select>
                </div>

                <div class="col-12 d-flex justify-content-end pt-2 border-top">
                    <AppButton type="button" size="sm" :disabled="!step1Valid" @click="step = 2">
                        Continuar a Seguridad Social →
                    </AppButton>
                </div>
            </div>

            <!-- STEP 2: Plan, Social Security & PILA -->
            <div v-else-if="step === 2" class="row g-3 small">
                <div class="col-12 col-md-4">
                    <label class="cdh-form-label">Plan comercial *</label>
                    <select v-model="form.samuel_plan_id" class="form-select form-select-sm" required>
                        <option value="">Seleccione…</option>
                        <option v-for="p in catalogs.plans ?? []" :key="p.id" :value="p.id">{{ p.label }}</option>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="cdh-form-label">Empresa Planilla *</label>
                    <select v-model="form.samuel_planilla_company_id" class="form-select form-select-sm" required>
                        <option value="">Seleccione…</option>
                        <option v-for="ep in catalogs.planilla_companies ?? []" :key="ep.id" :value="ep.id">{{ ep.label }}</option>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="cdh-form-label">Empresa Cliente (opcional)</label>
                    <select v-model="form.samuel_client_tercero_id" class="form-select form-select-sm">
                        <option value="">Sin empresa cliente</option>
                        <option v-for="tc in catalogs.client_terceros ?? []" :key="tc.id" :value="tc.id">{{ tc.label }}</option>
                    </select>
                </div>

                <!-- Subsystems -->
                <div class="col-12 col-md-4">
                    <div class="form-check form-switch mb-1">
                        <input id="wiz-eps" v-model="form.eps_enabled" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold" for="wiz-eps">Incluir EPS (Salud)</label>
                    </div>
                    <select v-if="form.eps_enabled" v-model="form.samuel_eps_id" class="form-select form-select-sm" required>
                        <option value="">Seleccione EPS…</option>
                        <option v-for="e in catalogs.eps ?? []" :key="e.id" :value="e.id">{{ e.label }}</option>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <div class="form-check form-switch mb-1">
                        <input id="wiz-afp" v-model="form.afp_enabled" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold" for="wiz-afp">Incluir AFP (Pensión)</label>
                    </div>
                    <select v-if="form.afp_enabled" v-model="form.samuel_afp_id" class="form-select form-select-sm" required>
                        <option value="">Seleccione Fondo Pensión…</option>
                        <option v-for="a in catalogs.afp ?? []" :key="a.id" :value="a.id">{{ a.label }}</option>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <div class="form-check form-switch mb-1">
                        <input id="wiz-ccf" v-model="form.ccf_enabled" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold" for="wiz-ccf">Incluir CCF (Caja)</label>
                    </div>
                    <select v-if="form.ccf_enabled" v-model="form.samuel_ccf_id" class="form-select form-select-sm" required>
                        <option value="">Seleccione Caja…</option>
                        <option v-for="c in catalogs.ccf ?? []" :key="c.id" :value="c.id">{{ c.label }}</option>
                    </select>
                </div>

                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Riesgo ARL *</label>
                    <select v-model="form.arl_risk_class" class="form-select form-select-sm">
                        <option value="0">0 (0.000%)</option>
                        <option value="1">1 (0.522%)</option>
                        <option value="2">2 (1.044%)</option>
                        <option value="3">3 (2.436%)</option>
                        <option value="4">4 (4.350%)</option>
                        <option value="5">5 (6.960%)</option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Tipo cotizante PILA *</label>
                    <select v-model="form.pila_cotizante_type" class="form-select form-select-sm">
                        <option value="">Seleccione…</option>
                        <option v-for="c in cotizanteTypeOptions" :key="c.id" :value="c.code || c.id">
                            {{ c.code ? `${c.code} - ` : '' }}{{ c.label }}
                        </option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Subtipo cotizante PILA *</label>
                    <select v-model="form.pila_subtipo_cotizante" class="form-select form-select-sm">
                        <option value="">Seleccione…</option>
                        <option v-for="s in subtipoCotizanteOptions" :key="s.id" :value="s.code || s.id">
                            {{ s.code ? `${s.code} - ` : '' }}{{ s.label }}
                        </option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Periodo cobro</label>
                    <select v-model="form.billing_period_type" class="form-select form-select-sm">
                        <option value="101">VENCIDO (Mes vencido)</option>
                        <option value="100">VIGENTE (Mes actual)</option>
                    </select>
                </div>

                <div v-if="subtipoWarning" class="col-12">
                    <AppAlert variant="warning" class="mb-0 py-2">{{ subtipoWarning }}</AppAlert>
                </div>

                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">IBC (COP) *</label>
                    <input v-model="form.ibc_cop" type="number" min="0" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Administración (COP) *</label>
                    <input v-model="form.admin_fee_cop" type="number" min="0" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Asesor (opcional)</label>
                    <select v-model="form.samuel_advisor_tercero_id" class="form-select form-select-sm">
                        <option value="">Sin asesor</option>
                        <option v-for="adv in catalogs.advisors ?? []" :key="adv.id" :value="adv.id">{{ adv.label }}</option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Cargo a desempeñar</label>
                    <input v-model="form.job_title" type="text" class="form-control form-control-sm" />
                </div>

                <div class="col-12 d-flex justify-content-between pt-2 border-top">
                    <AppButton type="button" variant="secondary" size="sm" @click="step = 1">
                        ← Volver
                    </AppButton>
                    <AppButton type="button" size="sm" :disabled="!step2Valid" @click="step = 3">
                        Continuar a Confirmación →
                    </AppButton>
                </div>
            </div>

            <!-- STEP 3: Confirm & Submit -->
            <div v-else class="row g-3 small">
                <div class="col-12">
                    <div class="p-3 rounded bg-body-tertiary border">
                        <div class="fw-semibold mb-1">
                            {{ form.first_name }} {{ form.second_name }} {{ form.first_last_name }} {{ form.second_last_name }}
                        </div>
                        <div class="text-body-secondary">
                            {{ form.document_type }} {{ form.document_number }} · Tel: {{ form.phone }} · IBC: ${{ Number(form.ibc_cop).toLocaleString('es-CO') }} · Riesgo {{ form.arl_risk_class }}
                        </div>
                    </div>
                </div>

                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Fecha ingreso (días 1–30) *</label>
                    <input v-model="form.start_date" type="date" class="form-control form-control-sm" required />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Valor afiliación (COP)</label>
                    <input v-model="form.affiliation_fee_cop" type="number" min="0" class="form-control form-control-sm" />
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">Forma de pago</label>
                    <select v-model="form.payment_method_id" class="form-select form-select-sm">
                        <option v-for="pm in catalogs.domain_15 ?? []" :key="pm.id" :value="pm.id">{{ pm.label }}</option>
                        <option v-if="(catalogs.domain_15 ?? []).length === 0" value="66">Efectivo</option>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label class="cdh-form-label">No. Comprobante</label>
                    <input v-model="form.payment_reference" type="text" class="form-control form-control-sm" placeholder="Opcional" />
                </div>

                <div class="col-12">
                    <div class="form-check form-switch mb-2">
                        <input id="wiz-send-samuel" v-model="form.affiliate_in_samuel" class="form-check-input" type="checkbox" />
                        <label class="form-check-label fw-semibold" for="wiz-send-samuel">
                            Radicar afiliación inmediatamente en Samuel Empresarial
                        </label>
                    </div>
                    <div v-if="form.affiliate_in_samuel" class="form-check">
                        <input id="wiz-confirm" v-model="form.confirmed" class="form-check-input" type="checkbox" />
                        <label class="form-check-label text-danger-emphasis fw-semibold" for="wiz-confirm">
                            Confirmo crear este cliente en Consultora DH y enviar su afiliación a producción.
                        </label>
                    </div>
                </div>

                <div class="col-12 d-flex justify-content-between pt-2 border-top">
                    <AppButton type="button" variant="secondary" size="sm" @click="step = 2">
                        ← Volver
                    </AppButton>
                    <AppButton
                        v-if="canOperate"
                        type="submit"
                        size="sm"
                        :loading="busy"
                        :disabled="form.affiliate_in_samuel && !form.confirmed"
                    >
                        {{ form.affiliate_in_samuel ? 'Registrar y Afiliar ahora' : 'Guardar solo en Consultora DH' }}
                    </AppButton>
                </div>
            </div>
        </form>
    </article>
</template>
