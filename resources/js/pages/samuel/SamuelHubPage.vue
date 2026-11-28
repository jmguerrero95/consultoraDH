<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';

import SamuelAffiliationActions from '@/components/samuel/SamuelAffiliationActions.vue';
import SamuelContextualHelp, { type SamuelSectionKey } from '@/components/samuel/SamuelContextualHelp.vue';
import SamuelIncapacidadesPanel from '@/components/samuel/SamuelIncapacidadesPanel.vue';
import SamuelPlanillasPanel from '@/components/samuel/SamuelPlanillasPanel.vue';
import SamuelRecaudoPanel from '@/components/samuel/SamuelRecaudoPanel.vue';
import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { ApiError } from '@/services/http';
import {
    samuelApi,
    type SamuelAlignmentPayload,
    type SamuelCatalogItem,
    type SamuelClientQueueItem,
    type SamuelConnectionTestPayload,
    type SamuelLookupPayload,
    type SamuelMappingsPayload,
    type SamuelOverviewPayload,
} from '@/services/samuel';
import { useAuthStore } from '@/stores/auth';
import { useToastStore } from '@/stores/toast';

const route = useRoute();
const auth = useAuthStore();
const toast = useToastStore();

const canOperate = computed(() => auth.can('samuel.operate'));
const canManage = computed(() => auth.can('samuel.manage'));

const activeTab = ref<SamuelSectionKey>('consulta');

const loadingOverview = ref(true);
const overview = ref<SamuelOverviewPayload | null>(null);
const overviewError = ref<string | null>(null);

// Cached catalogs
const catalogs = ref<Record<string, SamuelCatalogItem[]>>({});
const cities = ref<{ external_id: string; code: string | null; label: string }[]>([]);
const loadingCities = ref(false);

// Tab 1: Dual 360° Lookup
const lookupForm = reactive({
    document_type: 'CC',
    document_number: '',
    include_bdua: false,
});
const lookupBusy = ref(false);
const lookupError = ref<string | null>(null);
const lookupResult = ref<SamuelLookupPayload | null>(null);
const importBusy = ref(false);

// Inline PILA Profile Editor (shown when a local client exists)
const showProfileEditor = ref(false);
const savingProfile = ref(false);
const profileForm = reactive({
    first_name: '',
    second_name: '',
    first_last_name: '',
    second_last_name: '',
    birth_date: '',
    document_expedition_date: '',
    sex_code: '',
    address: '',
    neighborhood: '',
    phone: '',
    landline_phone: '',
    email: '',
    department_code: '',
    city_code: '',
    samuel_plan_id: '',
    samuel_planilla_company_id: '',
    samuel_client_tercero_id: '',
    samuel_advisor_tercero_id: '',
    arl_risk_class: '',
    pila_cotizante_type: '',
    pila_subtipo_cotizante: '',
    ibc_cop: '',
    admin_fee_cop: '',
    billing_period_type: '',
    eps_enabled: true,
    afp_enabled: true,
    ccf_enabled: true,
    emergency_contact_name: '',
    emergency_contact_phone: '',
    emergency_contact_cell: '',
    job_title: '',
    notes: '',
});

// Tab 2: Client Queue & Bulk Read-Only Alignment
const queueLoading = ref(false);
const queueSearch = ref('');
const queueFilter = ref('all');
const clientQueue = ref<SamuelClientQueueItem[]>([]);
const aligning = ref(false);
const alignSummary = ref<SamuelAlignmentPayload['alignment'] | null>(null);

// Fase 5: Morosos Sin Recaudo
const delinquentPeriod = ref('');
const delinquentLoading = ref(false);
const delinquentRows = ref<Record<string, unknown>[]>([]);

const cotizanteTypeOptions = computed<SamuelCatalogItem[]>(() =>
    (catalogs.value.domain_18 ?? []).filter((item) => /^\d+$/.test((item.code ?? '').trim())),
);

const subtipoCotizanteOptions = computed<SamuelCatalogItem[]>(() =>
    (catalogs.value.domain_19 ?? []).filter((item) => /^\d+$/.test((item.code ?? '').trim())),
);

// Tab 4: Parametrización (Settings, Test, Sync, Mappings)
const settingsForm = reactive({
    base_url: 'http://64.79.71.234/Samuel/',
    username: '',
    password: '',
    aliada_id: '',
});
const savingSettings = ref(false);
const testingConnection = ref(false);
const connectionTestResult = ref<SamuelConnectionTestPayload | null>(null);
const connectionTestError = ref<string | null>(null);
const syncingCatalogs = ref(false);
const syncResult = ref<{
    synced_at: string;
    total_items: number;
    catalogs: Record<string, number>;
    errors: Record<string, string>;
} | null>(null);

const mappingsData = ref<SamuelMappingsPayload | null>(null);
const loadingMappings = ref(false);
const savingMapping = ref(false);
const mappingForm = reactive({
    local_type: 'company' as 'company' | 'social_security_entity',
    local_id: '',
    samuel_entity: 'empresa_planilla',
    samuel_id: '',
});

const sanitizedAddressPreview = computed(() => {
    const raw = profileForm.address || '';
    return raw
        .replace(/#/g, ' No ')
        .replace(/[-–—]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
});

const addressHasForbiddenChars = computed(
    () => profileForm.address.includes('#') || profileForm.address.includes('-'),
);

const samuelMappingOptions = computed<SamuelCatalogItem[]>(() => {
    if (mappingForm.samuel_entity === 'empresa_planilla') {
        return catalogs.value.planilla_companies ?? [];
    }
    if (mappingForm.samuel_entity === 'tercero_cliente') {
        return catalogs.value.client_terceros ?? [];
    }
    if (mappingForm.samuel_entity === 'tercero_asesor') {
        return catalogs.value.advisors ?? [];
    }
    if (['eps', 'arl', 'ccf', 'afp'].includes(mappingForm.samuel_entity)) {
        return catalogs.value[mappingForm.samuel_entity] ?? [];
    }

    return [];
});

async function loadOverview(): Promise<void> {
    loadingOverview.value = true;
    overviewError.value = null;

    try {
        const data = await samuelApi.overview();
        overview.value = data;
        settingsForm.base_url = data.connection.base_url;
        settingsForm.aliada_id = data.connection.aliada_id ? String(data.connection.aliada_id) : '';
    } catch (cause) {
        overviewError.value =
            cause instanceof ApiError ? cause.message : 'No se pudo cargar el estado de Samuel.';
    } finally {
        loadingOverview.value = false;
    }
}

async function loadCatalogs(): Promise<void> {
    try {
        const res = await samuelApi.catalogs();
        catalogs.value = res.catalogs;
    } catch {
        // Non-blocking: catalogs may not be synced yet
    }
}

async function loadCities(deptCode: string): Promise<void> {
    if (!deptCode) {
        cities.value = [];
        return;
    }

    loadingCities.value = true;
    try {
        const res = await samuelApi.cities(deptCode);
        cities.value = res.cities;
    } catch {
        cities.value = [];
    } finally {
        loadingCities.value = false;
    }
}

async function runLookup(): Promise<void> {
    const doc = lookupForm.document_number.trim();
    if (doc.length < 4) {
        lookupError.value = 'Ingresa un número de documento válido (mínimo 4 caracteres).';
        return;
    }

    lookupBusy.value = true;
    lookupError.value = null;
    showProfileEditor.value = false;

    try {
        const res = await samuelApi.lookup({
            document_number: doc,
            document_type: lookupForm.document_type,
            include_bdua: lookupForm.include_bdua,
        });
        lookupResult.value = res;

        if (res.local) {
            hydrateProfileForm(res.local);
        }
    } catch (cause) {
        lookupError.value =
            cause instanceof ApiError ? cause.message : 'No se pudo completar la consulta.';
    } finally {
        lookupBusy.value = false;
    }
}

function hydrateProfileForm(local: NonNullable<SamuelLookupPayload['local']>): void {
    const p = (local.pila_profile ?? {}) as Record<string, unknown>;
    const firstParts = (local.first_names || '').trim().split(/\s+/).filter(Boolean);
    const lastParts = (local.last_names || '').trim().split(/\s+/).filter(Boolean);

    profileForm.first_name = String(p.first_name ?? firstParts[0] ?? '');
    profileForm.second_name = String(p.second_name ?? firstParts.slice(1).join(' ') ?? '');
    profileForm.first_last_name = String(p.first_last_name ?? lastParts[0] ?? '');
    profileForm.second_last_name = String(p.second_last_name ?? lastParts.slice(1).join(' ') ?? '');
    profileForm.birth_date = p.birth_date ? String(p.birth_date).slice(0, 10) : '';
    profileForm.document_expedition_date = p.document_expedition_date
        ? String(p.document_expedition_date).slice(0, 10)
        : '';
    profileForm.sex_code = String(p.sex_code ?? '');
    profileForm.address = String(local.address ?? '');
    profileForm.neighborhood = String(p.neighborhood ?? '');
    profileForm.phone = String(local.phone ?? '');
    profileForm.landline_phone = String(p.landline_phone ?? '');
    profileForm.email = String(local.email ?? '');
    profileForm.department_code = String(p.department_code ?? '');
    profileForm.city_code = String(p.city_code ?? '');
    profileForm.samuel_plan_id = p.samuel_plan_id ? String(p.samuel_plan_id) : '';
    profileForm.samuel_planilla_company_id = p.samuel_planilla_company_id
        ? String(p.samuel_planilla_company_id)
        : '';
    profileForm.samuel_client_tercero_id = p.samuel_client_tercero_id
        ? String(p.samuel_client_tercero_id)
        : '';
    profileForm.samuel_advisor_tercero_id = p.samuel_advisor_tercero_id
        ? String(p.samuel_advisor_tercero_id)
        : '';
    profileForm.arl_risk_class =
        p.arl_risk_class !== null && p.arl_risk_class !== undefined ? String(p.arl_risk_class) : '';
    profileForm.pila_cotizante_type = String(p.pila_cotizante_type ?? '');
    profileForm.pila_subtipo_cotizante = String(p.pila_subtipo_cotizante ?? '');
    profileForm.ibc_cop = p.ibc_cop ? String(p.ibc_cop) : '1750905';
    profileForm.admin_fee_cop =
        p.admin_fee_cop !== null && p.admin_fee_cop !== undefined ? String(p.admin_fee_cop) : '';
    profileForm.billing_period_type = String(p.billing_period_type ?? '100');
    profileForm.eps_enabled = p.eps_enabled !== undefined ? Boolean(p.eps_enabled) : true;
    profileForm.afp_enabled = p.afp_enabled !== undefined ? Boolean(p.afp_enabled) : true;
    profileForm.ccf_enabled = p.ccf_enabled !== undefined ? Boolean(p.ccf_enabled) : true;
    profileForm.emergency_contact_name = String(p.emergency_contact_name ?? '');
    profileForm.emergency_contact_phone = String(p.emergency_contact_phone ?? '');
    profileForm.emergency_contact_cell = String(p.emergency_contact_cell ?? '');
    profileForm.job_title = String(p.job_title ?? local.active_companies[0]?.job_title ?? '');
    profileForm.notes = String(p.notes ?? '');

    if (profileForm.department_code) {
        void loadCities(profileForm.department_code);
    }
}

async function savePilaProfile(): Promise<void> {
    if (!lookupResult.value?.local) return;

    savingProfile.value = true;
    try {
        const res = await samuelApi.updateClientProfile(lookupResult.value.local.id, {
            first_name: profileForm.first_name || null,
            second_name: profileForm.second_name || null,
            first_last_name: profileForm.first_last_name || null,
            second_last_name: profileForm.second_last_name || null,
            birth_date: profileForm.birth_date || null,
            document_expedition_date: profileForm.document_expedition_date || null,
            sex_code: profileForm.sex_code || null,
            address: profileForm.address || null,
            neighborhood: profileForm.neighborhood || null,
            phone: profileForm.phone || null,
            landline_phone: profileForm.landline_phone || null,
            email: profileForm.email || null,
            department_code: profileForm.department_code || null,
            city_code: profileForm.city_code || null,
            samuel_plan_id: profileForm.samuel_plan_id ? Number(profileForm.samuel_plan_id) : null,
            samuel_planilla_company_id: profileForm.samuel_planilla_company_id
                ? Number(profileForm.samuel_planilla_company_id)
                : null,
            samuel_client_tercero_id: profileForm.samuel_client_tercero_id
                ? Number(profileForm.samuel_client_tercero_id)
                : null,
            samuel_advisor_tercero_id: profileForm.samuel_advisor_tercero_id
                ? Number(profileForm.samuel_advisor_tercero_id)
                : null,
            arl_risk_class:
                profileForm.arl_risk_class !== '' ? Number(profileForm.arl_risk_class) : null,
            pila_cotizante_type: profileForm.pila_cotizante_type || null,
            pila_subtipo_cotizante: profileForm.pila_subtipo_cotizante || null,
            ibc_cop: profileForm.ibc_cop !== '' ? Number(profileForm.ibc_cop) : null,
            admin_fee_cop:
                profileForm.admin_fee_cop !== '' ? Number(profileForm.admin_fee_cop) : null,
            billing_period_type: profileForm.billing_period_type || null,
            eps_enabled: profileForm.eps_enabled,
            afp_enabled: profileForm.afp_enabled,
            ccf_enabled: profileForm.ccf_enabled,
            emergency_contact_name: profileForm.emergency_contact_name || null,
            emergency_contact_phone: profileForm.emergency_contact_phone || null,
            emergency_contact_cell: profileForm.emergency_contact_cell || null,
            job_title: profileForm.job_title || null,
            notes: profileForm.notes || null,
        });

        lookupResult.value.readiness = res.readiness.affiliation;
        toast.success(res.message);
        await runLookup();
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'Error al guardar el perfil PILA.');
    } finally {
        savingProfile.value = false;
    }
}

async function importFromSamuel(): Promise<void> {
    if (!lookupResult.value?.samuel?.summary) return;

    importBusy.value = true;
    try {
        const res = await samuelApi.importClient(lookupResult.value.samuel.summary);
        toast.success(res.message);
        await Promise.all([runLookup(), loadOverview()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudo importar el cliente.');
    } finally {
        importBusy.value = false;
    }
}

async function loadClientQueue(): Promise<void> {
    queueLoading.value = true;
    try {
        const res = await samuelApi.clientQueue({
            search: queueSearch.value.trim() || undefined,
            filter: queueFilter.value,
        });
        clientQueue.value = res.clients;
    } catch {
        clientQueue.value = [];
    } finally {
        queueLoading.value = false;
    }
}

function openClientInLookup(client: SamuelClientQueueItem): void {
    lookupForm.document_type = client.document_type;
    lookupForm.document_number = client.document_number;
    activeTab.value = 'consulta';
    void runLookup();
}

async function runAlignment(): Promise<void> {
    aligning.value = true;
    alignSummary.value = null;
    try {
        const res = await samuelApi.align({ include_retired: true, sync_operations: true, days_back: 90 });
        alignSummary.value = res.alignment;
        toast.success(res.message);
        await Promise.all([loadOverview(), loadClientQueue(), loadMappings()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudo completar la alineación.');
    } finally {
        aligning.value = false;
    }
}

async function loadDelinquents(): Promise<void> {
    if (!delinquentPeriod.value) return;
    delinquentLoading.value = true;
    try {
        const res = await samuelApi.delinquentAffiliates(delinquentPeriod.value);
        delinquentRows.value = res.affiliates;
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'Error consultando morosos en Samuel.');
    } finally {
        delinquentLoading.value = false;
    }
}

function formatDelinquentName(row: Record<string, unknown>): string {
    const parts = [
        row.afda_primernombre,
        row.afda_segundonombre,
        row.afda_primerapellido,
        row.afda_segundoapellido,
    ]
        .map((v) => String(v ?? '').trim())
        .filter(Boolean);

    if (parts.length > 0) return parts.join(' ');

    return String(row.nombre ?? row.afiliado ?? '—');
}

async function saveSettings(): Promise<void> {
    savingSettings.value = true;
    try {
        const payload: {
            base_url?: string;
            username?: string;
            password?: string;
            aliada_id?: number | null;
        } = {
            base_url: settingsForm.base_url.trim(),
            aliada_id: settingsForm.aliada_id ? Number(settingsForm.aliada_id) : null,
        };
        if (settingsForm.username.trim()) payload.username = settingsForm.username.trim();
        if (settingsForm.password.trim()) payload.password = settingsForm.password.trim();

        const res = await samuelApi.updateSettings(payload);
        settingsForm.password = '';
        toast.success(res.message);
        await loadOverview();
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudieron guardar las credenciales.');
    } finally {
        savingSettings.value = false;
    }
}

async function runConnectionTest(): Promise<void> {
    testingConnection.value = true;
    connectionTestError.value = null;
    connectionTestResult.value = null;

    try {
        connectionTestResult.value = await samuelApi.testConnection();
        toast.success('Conexión con Samuel Empresarial verificada correctamente.');
        await loadOverview();
    } catch (cause) {
        connectionTestError.value =
            cause instanceof ApiError ? cause.message : 'No se pudo conectar con Samuel Empresarial.';
    } finally {
        testingConnection.value = false;
    }
}

async function runCatalogSync(): Promise<void> {
    syncingCatalogs.value = true;
    syncResult.value = null;
    try {
        const res = await samuelApi.syncCatalogs();
        syncResult.value = res.sync;
        toast.success(res.message);
        await Promise.all([loadOverview(), loadCatalogs()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'Falló la sincronización de catálogos.');
    } finally {
        syncingCatalogs.value = false;
    }
}

async function loadMappings(): Promise<void> {
    loadingMappings.value = true;
    try {
        mappingsData.value = await samuelApi.mappings();
    } catch {
        mappingsData.value = null;
    } finally {
        loadingMappings.value = false;
    }
}

async function saveMapping(): Promise<void> {
    if (!mappingForm.local_id || !mappingForm.samuel_id) {
        toast.error('Selecciona el registro local y su equivalente en Samuel.');
        return;
    }

    savingMapping.value = true;
    const selectedSamuel = samuelMappingOptions.value.find((o) => o.id === mappingForm.samuel_id);

    try {
        const res = await samuelApi.upsertMapping({
            local_type: mappingForm.local_type,
            local_id: Number(mappingForm.local_id),
            samuel_entity: mappingForm.samuel_entity,
            samuel_id: mappingForm.samuel_id,
            samuel_code: selectedSamuel?.code ?? null,
            samuel_label: selectedSamuel?.label ?? null,
        });
        toast.success(res.message);
        mappingForm.local_id = '';
        mappingForm.samuel_id = '';
        await Promise.all([loadMappings(), loadOverview()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudo guardar la equivalencia.');
    } finally {
        savingMapping.value = false;
    }
}

async function removeMapping(id: number): Promise<void> {
    try {
        await samuelApi.deleteMapping(id);
        toast.success('Equivalencia eliminada.');
        await Promise.all([loadMappings(), loadOverview()]);
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudo eliminar.');
    }
}

watch(activeTab, (tab) => {
    if (tab === 'afiliaciones' && clientQueue.value.length === 0) {
        void loadClientQueue();
    }
    if (tab === 'parametrizacion' && !mappingsData.value) {
        void loadMappings();
    }
});

watch(
    () => profileForm.department_code,
    (dept) => {
        if (dept) {
            void loadCities(dept);
        } else {
            cities.value = [];
        }
    },
);

watch(
    () => mappingForm.local_type,
    (type) => {
        mappingForm.local_id = '';
        mappingForm.samuel_id = '';
        mappingForm.samuel_entity = type === 'company' ? 'empresa_planilla' : 'eps';
    },
);

onMounted(async () => {
    await Promise.all([loadOverview(), loadCatalogs()]);

    const docQuery = typeof route.query.doc === 'string' ? route.query.doc.trim() : '';
    const typeQuery = typeof route.query.type === 'string' ? route.query.type.trim() : '';
    if (docQuery) {
        lookupForm.document_number = docQuery;
        if (typeQuery) lookupForm.document_type = typeQuery;
        await runLookup();
    }
});
</script>

<template>
    <div class="container-fluid py-3 px-3 px-md-4 samuel-hub">
        <!-- Header with connection pill + non-invasive contextual AI help -->
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3">
            <div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h1 class="h4 mb-0 fw-semibold">Samuel Empresarial</h1>
                    <span
                        v-if="overview"
                        class="badge rounded-pill"
                        :class="overview.connection.configured ? 'text-bg-success' : 'text-bg-warning'"
                    >
                        <i
                            class="bi me-1"
                            :class="overview.connection.configured ? 'bi-plug-fill' : 'bi-exclamation-circle'"
                            aria-hidden="true"
                        />
                        {{ overview.connection.configured ? 'Conectado (API Directa)' : 'Sin configurar' }}
                    </span>
                    <span
                        v-if="overview && overview.catalogs.total_items > 0"
                        class="badge text-bg-light border text-body-secondary"
                    >
                        {{ overview.catalogs.total_items }} catálogos en caché
                    </span>
                </div>
                <p class="text-body-secondary small mb-0 mt-1">
                    Integración directa con Samuel: consulta dual por cédula, preparación PILA, afiliaciones, recaudo y planillas.
                </p>
            </div>

            <SamuelContextualHelp :section="activeTab" />
        </div>

        <AppAlert v-if="overviewError" variant="danger" class="mb-3">
            {{ overviewError }}
        </AppAlert>

        <!-- KPI Summary Strip -->
        <div v-if="overview" class="row g-2 mb-3">
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <div class="text-body-secondary small">Clientes activos DH</div>
                        <div class="fs-5 fw-semibold">{{ overview.portfolio.active_clients }}</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <div class="text-body-secondary small">Con perfil PILA</div>
                        <div class="fs-5 fw-semibold text-primary">
                            {{ overview.portfolio.clients_with_pila_profile }}
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <div class="text-body-secondary small">Vinculados a Samuel</div>
                        <div class="fs-5 fw-semibold text-success">
                            {{ overview.portfolio.clients_linked_to_samuel }}
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body py-2 px-3">
                        <div class="text-body-secondary small">Equivalencias mapeadas</div>
                        <div class="fs-5 fw-semibold">{{ overview.mappings.total }}</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recognizable Samuel-style Navigation Tabs (horizontal scroll on mobile/tablet) -->
        <div class="samuel-tabs-scroll mb-3">
            <ul class="nav nav-tabs flex-nowrap text-nowrap" role="tablist">
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link"
                        :class="{ active: activeTab === 'consulta' }"
                        @click="activeTab = 'consulta'"
                    >
                        <i class="bi bi-search me-1" aria-hidden="true" />
                        Consulta por Cédula (360°)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link"
                        :class="{ active: activeTab === 'afiliaciones' }"
                        @click="activeTab = 'afiliaciones'"
                    >
                        <i class="bi bi-person-vcard me-1" aria-hidden="true" />
                        Afiliaciones y Alineación
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link"
                        :class="{ active: activeTab === 'recaudo' }"
                        @click="activeTab = 'recaudo'"
                    >
                        <i class="bi bi-cash-coin me-1" aria-hidden="true" />
                        Recaudo / Pagos
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link"
                        :class="{ active: activeTab === 'planillas' }"
                        @click="activeTab = 'planillas'"
                    >
                        <i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true" />
                        Planillas PILA
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link"
                        :class="{ active: activeTab === 'parametrizacion' }"
                        @click="activeTab = 'parametrizacion'"
                    >
                        <i class="bi bi-sliders me-1" aria-hidden="true" />
                        Trámites y Parametrización
                    </button>
                </li>
            </ul>
        </div>

        <AppLoading v-if="loadingOverview" label="Cargando módulo Samuel..." />

        <!-- ==================== TAB 1: CONSULTA POR CEDULA (360) ==================== -->
        <section v-else-if="activeTab === 'consulta'">
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body">
                    <form class="row g-2 align-items-end" @submit.prevent="runLookup">
                        <div class="col-12 col-sm-3 col-lg-2">
                            <label for="samuel-doc-type" class="form-label small fw-semibold mb-1">
                                Tipo de documento
                            </label>
                            <select id="samuel-doc-type" v-model="lookupForm.document_type" class="form-select">
                                <option value="CC">CC — Cédula</option>
                                <option value="CE">CE — Extranjería</option>
                                <option value="TI">TI — Tarjeta Identidad</option>
                                <option value="PPT">PPT — Permiso Temporal</option>
                                <option value="PASSPORT">PA — Pasaporte</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-5 col-lg-4">
                            <label for="samuel-doc-number" class="form-label small fw-semibold mb-1">
                                Número de identificación
                            </label>
                            <input
                                id="samuel-doc-number"
                                v-model="lookupForm.document_number"
                                type="text"
                                class="form-control"
                                placeholder="Ej. 1020304050 (sin puntos ni guiones)"
                                autocomplete="off"
                            />
                        </div>
                        <div class="col-12 col-sm-4 col-lg-3">
                            <div class="form-check mb-2">
                                <input
                                    id="samuel-include-bdua"
                                    v-model="lookupForm.include_bdua"
                                    class="form-check-input"
                                    type="checkbox"
                                />
                                <label class="form-check-label small" for="samuel-include-bdua">
                                    Consultar también BDUA / RUAF y Subtipo
                                </label>
                            </div>
                        </div>
                        <div class="col-12 col-lg-3 text-lg-end">
                            <AppButton type="submit" :loading="lookupBusy" class="w-100 w-lg-auto">
                                <i class="bi bi-search me-1" aria-hidden="true" />
                                Consultar en DH y Samuel
                            </AppButton>
                        </div>
                    </form>
                </div>
            </div>

            <AppAlert v-if="lookupError" variant="danger" class="mb-3">{{ lookupError }}</AppAlert>

            <div v-if="lookupResult">
                <AppAlert v-if="lookupResult.samuel_error" variant="warning" class="mb-3">
                    <strong>Samuel no respondió:</strong> {{ lookupResult.samuel_error }}
                </AppAlert>

                <!-- 4-State Match Banner -->
                <div
                    class="alert d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"
                    :class="{
                        'alert-success': lookupResult.match_state === 'both',
                        'alert-info': lookupResult.match_state === 'dh_only',
                        'alert-primary': lookupResult.match_state === 'samuel_only',
                        'alert-secondary': lookupResult.match_state === 'none',
                    }"
                >
                    <div>
                        <strong v-if="lookupResult.match_state === 'both'">
                            <i class="bi bi-check-circle-fill me-1" />
                            Encontrado en Consultora DH y en Samuel ({{ lookupResult.samuel?.status }})
                        </strong>
                        <strong v-else-if="lookupResult.match_state === 'dh_only'">
                            <i class="bi bi-person-check-fill me-1" />
                            Existe en Consultora DH — aún no registrado en Samuel Empresarial
                        </strong>
                        <strong v-else-if="lookupResult.match_state === 'samuel_only'">
                            <i class="bi bi-cloud-arrow-down-fill me-1" />
                            Existe en Samuel ({{ lookupResult.samuel?.status }}) — aún no está en Consultora DH
                        </strong>
                        <strong v-else>
                            <i class="bi bi-person-plus me-1" />
                            Documento nuevo — no registrado en Consultora DH ni en Samuel
                        </strong>
                    </div>

                    <div class="d-flex flex-wrap gap-2">
                        <AppButton
                            v-if="lookupResult.match_state === 'samuel_only' && canOperate"
                            size="sm"
                            :loading="importBusy"
                            @click="importFromSamuel"
                        >
                            <i class="bi bi-download me-1" />
                            Importar a Consultora DH en 1 clic
                        </AppButton>
                        <AppButton
                            v-if="lookupResult.match_state === 'both' && lookupResult.diff.length > 0 && canOperate"
                            size="sm"
                            variant="secondary"
                            :loading="importBusy"
                            @click="importFromSamuel"
                        >
                            <i class="bi bi-arrow-repeat me-1" />
                            Sincronizar desde Samuel
                        </AppButton>
                        <RouterLink
                            v-if="lookupResult.local"
                            :to="{ name: 'clients.show', params: { id: lookupResult.local.id } }"
                            class="btn btn-sm btn-outline-dark"
                        >
                            Ver ficha en DH
                        </RouterLink>
                        <RouterLink
                            v-if="lookupResult.match_state === 'none'"
                            :to="{ name: 'clients.create' }"
                            class="btn btn-sm btn-primary"
                        >
                            Crear cliente en Consultora DH
                        </RouterLink>
                    </div>
                </div>

                <!-- Side-by-side comparison cards -->
                <div class="row g-3 mb-3">
                    <div class="col-12 col-lg-6">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-header bg-transparent d-flex align-items-center justify-content-between">
                                <span class="fw-semibold">
                                    <i class="bi bi-building me-1 text-primary" />
                                    Consultora DH
                                </span>
                                <span v-if="lookupResult.readiness" class="badge" :class="lookupResult.readiness.ready ? 'text-bg-success' : 'text-bg-warning'">
                                    Preparación Samuel: {{ lookupResult.readiness.completion_pct }}%
                                </span>
                            </div>
                            <div class="card-body small">
                                <template v-if="lookupResult.local">
                                    <dl class="row mb-2">
                                        <dt class="col-4 text-body-secondary">Nombre</dt>
                                        <dd class="col-8 fw-semibold mb-1">{{ lookupResult.local.full_name }}</dd>
                                        <dt class="col-4 text-body-secondary">Documento</dt>
                                        <dd class="col-8 mb-1">
                                            {{ lookupResult.local.document_type }} {{ lookupResult.local.document_number }}
                                        </dd>
                                        <dt class="col-4 text-body-secondary">Celular / Correo</dt>
                                        <dd class="col-8 mb-1">
                                            {{ lookupResult.local.phone || '—' }} · {{ lookupResult.local.email || '—' }}
                                        </dd>
                                        <dt class="col-4 text-body-secondary">Dirección</dt>
                                        <dd class="col-8 mb-1">{{ lookupResult.local.address || '—' }}</dd>
                                        <dt class="col-4 text-body-secondary">Afiliaciones activas</dt>
                                        <dd class="col-8 mb-1">
                                            <span
                                                v-for="af in lookupResult.local.active_affiliations"
                                                :key="af.id"
                                                class="badge text-bg-light border me-1 mb-1"
                                            >
                                                {{ af.type }}: {{ af.entity_name }}
                                                <template v-if="af.arl_risk_class"> (R{{ af.arl_risk_class }})</template>
                                            </span>
                                            <span v-if="lookupResult.local.active_affiliations.length === 0" class="text-body-secondary">
                                                Sin afiliaciones activas
                                            </span>
                                        </dd>
                                    </dl>

                                    <div v-if="lookupResult.readiness && lookupResult.readiness.missing.length > 0" class="alert alert-warning py-2 px-3 mb-2">
                                        <div class="fw-semibold mb-1">
                                            Faltan {{ lookupResult.readiness.missing.length }} campos obligatorios para afiliar en Samuel:
                                        </div>
                                        <div class="d-flex flex-wrap gap-1">
                                            <span
                                                v-for="m in lookupResult.readiness.missing"
                                                :key="m.field"
                                                class="badge text-bg-warning"
                                            >
                                                {{ m.label }}
                                            </span>
                                        </div>
                                    </div>

                                    <div
                                        v-for="(w, idx) in lookupResult.readiness?.warnings ?? []"
                                        :key="idx"
                                        class="text-warning-emphasis mb-1"
                                    >
                                        <i class="bi bi-exclamation-triangle me-1" />{{ w.message }}
                                    </div>

                                    <div v-if="canOperate" class="mt-2">
                                        <button
                                            type="button"
                                            class="btn btn-sm btn-outline-primary"
                                            @click="showProfileEditor = !showProfileEditor"
                                        >
                                            <i class="bi bi-pencil-square me-1" />
                                            {{ showProfileEditor ? 'Ocultar editor PILA / Samuel' : 'Completar / Editar datos PILA para Samuel' }}
                                        </button>
                                    </div>
                                </template>
                                <AppEmptyState
                                    v-else
                                    icon="bi-person-x"
                                    title="No existe en Consultora DH"
                                    description="Puedes importarlo desde Samuel en un clic o crearlo como cliente nuevo."
                                />
                            </div>
                        </div>
                    </div>

                    <div class="col-12 col-lg-6">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-header bg-transparent d-flex align-items-center justify-content-between">
                                <span class="fw-semibold">
                                    <i class="bi bi-diagram-3 me-1 text-success" />
                                    Samuel Empresarial (En vivo · Solo lectura)
                                </span>
                                <span v-if="lookupResult.samuel" class="badge text-bg-primary">
                                    {{ lookupResult.samuel.status }}
                                </span>
                            </div>
                            <div class="card-body small">
                                <template v-if="lookupResult.samuel">
                                    <dl class="row mb-2">
                                        <dt class="col-4 text-body-secondary">ID Samuel</dt>
                                        <dd class="col-8 mb-1">{{ lookupResult.samuel.summary.samuel_afda_id || '—' }}</dd>
                                        <dt class="col-4 text-body-secondary">Nombre</dt>
                                        <dd class="col-8 fw-semibold mb-1">{{ lookupResult.samuel.summary.full_name || '—' }}</dd>
                                        <dt class="col-4 text-body-secondary">Celular / Correo</dt>
                                        <dd class="col-8 mb-1">
                                            {{ lookupResult.samuel.summary.cell_phone || '—' }} · {{ lookupResult.samuel.summary.email || '—' }}
                                        </dd>
                                        <dt class="col-4 text-body-secondary">Dirección</dt>
                                        <dd class="col-8 mb-1">{{ lookupResult.samuel.summary.address || '—' }}</dd>
                                        <dt class="col-4 text-body-secondary">IBC / Admin</dt>
                                        <dd class="col-8 mb-1">
                                            IBC: {{ lookupResult.samuel.summary.ibc_cop || '—' }} · Admin: {{ lookupResult.samuel.summary.admin_fee_cop || '—' }}
                                        </dd>
                                        <dt class="col-4 text-body-secondary">Tipo / Subtipo PILA</dt>
                                        <dd class="col-8 mb-1">
                                            Cotizante {{ lookupResult.samuel.summary.pila_cotizante_type || '—' }} · Subtipo {{ lookupResult.samuel.summary.pila_subtipo_cotizante || '—' }} · Riesgo {{ lookupResult.samuel.summary.arl_risk_class ?? '—' }}
                                        </dd>
                                        <dt class="col-4 text-body-secondary">Recibos / Soportes</dt>
                                        <dd class="col-8 mb-1">
                                            <div>{{ lookupResult.samuel.receipts_count }} recibo(s) histórico(s)</div>
                                            <div v-if="lookupResult.samuel.document_slots" class="d-flex flex-wrap gap-1 mt-1">
                                                <span class="badge text-bg-light border">
                                                    PDFs: {{ lookupResult.samuel.document_slots.uploaded_count }}/{{ lookupResult.samuel.document_slots.total_slots }}
                                                </span>
                                                <span
                                                    v-for="slot in [
                                                        { key: 'cc', label: 'CC' },
                                                        { key: 'eps', label: 'EPS' },
                                                        { key: 'arl', label: 'ARL' },
                                                        { key: 'ccf', label: 'CCF' },
                                                        { key: 'afp', label: 'AFP' },
                                                    ] as const"
                                                    :key="slot.key"
                                                    class="badge"
                                                    :class="lookupResult.samuel.document_slots.slots[slot.key] ? 'text-bg-success' : 'text-bg-secondary bg-opacity-50'"
                                                >
                                                    {{ slot.label }}
                                                </span>
                                                <span
                                                    v-if="lookupResult.samuel.document_slots.arl_sent"
                                                    class="badge text-bg-info"
                                                >
                                                    ARL enviada
                                                </span>
                                            </div>
                                        </dd>
                                    </dl>
                                </template>
                                <AppEmptyState
                                    v-else
                                    icon="bi-cloud-slash"
                                    title="Sin registro en Samuel"
                                    :description="
                                        lookupResult.samuel_connected
                                            ? 'La cédula no aparece como Activa, Pre-afiliada ni Retirada en tu aliada de Samuel.'
                                            : 'Configura las credenciales de Samuel en la pestaña Parametrización para consultar en vivo.'
                                    "
                                />
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Field-by-field Differences -->
                <div v-if="lookupResult.diff.length > 0" class="card border-warning mb-3">
                    <div class="card-header bg-warning-subtle py-2 small fw-semibold">
                        <i class="bi bi-arrows-angle-contract me-1" />
                        Diferencias detectadas entre Consultora DH y Samuel ({{ lookupResult.diff.length }})
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 small">
                            <thead>
                                <tr>
                                    <th>Campo</th>
                                    <th>Consultora DH</th>
                                    <th>Samuel Empresarial</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="d in lookupResult.diff" :key="d.field">
                                    <td class="fw-semibold">{{ d.label }}</td>
                                    <td>{{ d.local || '—' }}</td>
                                    <td>{{ d.samuel || '—' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- BDUA / RUAF Panel -->
                <div v-if="lookupResult.bdua" class="card border-0 shadow-sm mb-3">
                    <div class="card-header bg-transparent py-2 small fw-semibold">
                        <i class="bi bi-shield-check text-info me-1" />
                        Resultado BDUA / RUAF
                    </div>
                    <div class="card-body small">
                        <div v-if="lookupResult.bdua.error" class="text-warning-emphasis">
                            {{ lookupResult.bdua.error }}
                        </div>
                        <div v-else class="row g-2">
                            <div class="col-md-4"><strong>EPS (BDUA):</strong> {{ lookupResult.bdua.NombreEps || lookupResult.bdua.administradoraBDUA || 'No reportado' }}</div>
                            <div class="col-md-4"><strong>AFP (RUAF):</strong> {{ lookupResult.bdua.NombreAfp || lookupResult.bdua.administradoraRUAF || 'No reportado' }}</div>
                            <div class="col-md-4"><strong>Mensaje:</strong> {{ lookupResult.bdua.message || 'Consulta completada' }}</div>
                        </div>
                    </div>
                </div>

                <!-- Fase 2 Operational Actions (Pre-Afiliación, Afiliación, 5 PDFs, ARL, Inactivar) -->
                <SamuelAffiliationActions
                    v-if="lookupResult.local"
                    :client-id="lookupResult.local.id"
                    :client-name="lookupResult.local.full_name"
                    :can-operate="canOperate"
                    :is-linked-in-samuel="lookupResult.samuel?.status === 'AFILIADO'"
                    :readiness="lookupResult.readiness"
                    :payment-methods="catalogs.domain_15 ?? []"
                    @updated="runLookup"
                />

                <!-- Inline PILA Profile Editor (Completes Samuel mandatory fields right inside DH) -->
                <div v-if="showProfileEditor && lookupResult.local && canOperate" class="card border-primary shadow-sm mb-3">
                    <div class="card-header bg-primary text-white py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-semibold small">
                            <i class="bi bi-person-lines-fill me-1" />
                            Perfil PILA / Datos requeridos por Samuel — {{ lookupResult.local.full_name }}
                        </span>
                        <span class="badge text-bg-light text-primary">* Obligatorio para afiliar en Samuel</span>
                    </div>
                    <form class="card-body" @submit.prevent="savePilaProfile">
                        <div class="row g-3 small">
                            <div class="col-md-3">
                                <label class="form-label mb-1">Primer nombre *</label>
                                <input v-model="profileForm.first_name" type="text" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Segundo nombre</label>
                                <input v-model="profileForm.second_name" type="text" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Primer apellido *</label>
                                <input v-model="profileForm.first_last_name" type="text" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Segundo apellido</label>
                                <input v-model="profileForm.second_last_name" type="text" class="form-control form-control-sm" />
                            </div>

                            <div class="col-md-3">
                                <label class="form-label mb-1">Fecha nacimiento *</label>
                                <input v-model="profileForm.birth_date" type="date" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Fecha expedición doc. *</label>
                                <input v-model="profileForm.document_expedition_date" type="date" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Sexo *</label>
                                <select v-model="profileForm.sex_code" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option v-for="s in catalogs.domain_3 ?? []" :key="s.id" :value="s.id">
                                        {{ s.label }}
                                    </option>
                                    <option v-if="(catalogs.domain_3 ?? []).length === 0" value="14">FEMENINO</option>
                                    <option v-if="(catalogs.domain_3 ?? []).length === 0" value="15">MASCULINO</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Celular *</label>
                                <input v-model="profileForm.phone" type="tel" class="form-control form-control-sm" />
                            </div>

                            <div class="col-md-4">
                                <label class="form-label mb-1">Dirección (sin # ni -) *</label>
                                <input v-model="profileForm.address" type="text" class="form-control form-control-sm" />
                                <div v-if="addressHasForbiddenChars" class="form-text text-warning-emphasis">
                                    Se enviará a Samuel como: <strong>{{ sanitizedAddressPreview }}</strong>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label mb-1">Barrio</label>
                                <input v-model="profileForm.neighborhood" type="text" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Departamento (Samuel) *</label>
                                <select v-model="profileForm.department_code" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option v-for="d in catalogs.departments ?? []" :key="d.id" :value="d.id">
                                        {{ d.label }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Ciudad (Samuel) *</label>
                                <select v-model="profileForm.city_code" class="form-select form-select-sm" :disabled="loadingCities">
                                    <option value="">{{ loadingCities ? 'Cargando...' : 'Seleccione...' }}</option>
                                    <option v-for="c in cities" :key="c.external_id" :value="c.external_id">
                                        {{ c.label }}
                                    </option>
                                </select>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label mb-1">Tipo de Plan Samuel *</label>
                                <select v-model="profileForm.samuel_plan_id" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option v-for="p in catalogs.plans ?? []" :key="p.id" :value="p.id">
                                        {{ p.label }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Empresa Planilla *</label>
                                <select v-model="profileForm.samuel_planilla_company_id" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option v-for="ep in catalogs.planilla_companies ?? []" :key="ep.id" :value="ep.id">
                                        {{ ep.label }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Tipo cotizante PILA *</label>
                                <select v-model="profileForm.pila_cotizante_type" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option v-for="c in cotizanteTypeOptions" :key="c.id" :value="c.code || c.id">
                                        {{ c.code ? `${c.code} - ` : '' }}{{ c.label }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Subtipo cotizante PILA *</label>
                                <select v-model="profileForm.pila_subtipo_cotizante" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option v-for="s in subtipoCotizanteOptions" :key="s.id" :value="s.code || s.id">
                                        {{ s.code ? `${s.code} - ` : '' }}{{ s.label }}
                                    </option>
                                </select>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label mb-1">Empresa Cliente (Tercero)</label>
                                <select v-model="profileForm.samuel_client_tercero_id" class="form-select form-select-sm">
                                    <option value="">Sin empresa cliente</option>
                                    <option v-for="tc in catalogs.client_terceros ?? []" :key="tc.id" :value="tc.id">
                                        {{ tc.label }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Asesor Samuel</label>
                                <select v-model="profileForm.samuel_advisor_tercero_id" class="form-select form-select-sm">
                                    <option value="">Sin asesor</option>
                                    <option v-for="adv in catalogs.advisors ?? []" :key="adv.id" :value="adv.id">
                                        {{ adv.label }}
                                    </option>
                                </select>
                            </div>

                            <div class="col-md-2">
                                <label class="form-label mb-1">Riesgo ARL (0–5) *</label>
                                <select v-model="profileForm.arl_risk_class" class="form-select form-select-sm">
                                    <option value="">Seleccione...</option>
                                    <option value="0">0 (0.000%)</option>
                                    <option value="1">1 (0.522%)</option>
                                    <option value="2">2 (1.044%)</option>
                                    <option value="3">3 (2.436%)</option>
                                    <option value="4">4 (4.350%)</option>
                                    <option value="5">5 (6.960%)</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label mb-1">Valor IBC (COP) *</label>
                                <input v-model="profileForm.ibc_cop" type="number" min="0" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-2">
                                <label class="form-label mb-1">Vr. Administración *</label>
                                <input v-model="profileForm.admin_fee_cop" type="number" min="0" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Tipo periodo cobro</label>
                                <select v-model="profileForm.billing_period_type" class="form-select form-select-sm">
                                    <option value="100">VIGENTE (Mes actual)</option>
                                    <option value="101">VENCIDO (Mes vencido)</option>
                                </select>
                            </div>
                            <div class="col-md-3 d-flex align-items-end gap-3 pb-1">
                                <div class="form-check form-switch mb-0">
                                    <input id="pila-eps" v-model="profileForm.eps_enabled" class="form-check-input" type="checkbox" />
                                    <label class="form-check-label" for="pila-eps">EPS</label>
                                </div>
                                <div class="form-check form-switch mb-0">
                                    <input id="pila-afp" v-model="profileForm.afp_enabled" class="form-check-input" type="checkbox" />
                                    <label class="form-check-label" for="pila-afp">AFP</label>
                                </div>
                                <div class="form-check form-switch mb-0">
                                    <input id="pila-ccf" v-model="profileForm.ccf_enabled" class="form-check-input" type="checkbox" />
                                    <label class="form-check-label" for="pila-ccf">CCF</label>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <label class="form-label mb-1">Teléfono fijo</label>
                                <input v-model="profileForm.landline_phone" type="tel" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Contacto emergencia (Nombre)</label>
                                <input v-model="profileForm.emergency_contact_name" type="text" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Contacto emergencia (Tel.)</label>
                                <input v-model="profileForm.emergency_contact_phone" type="tel" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label mb-1">Contacto emergencia (Cel.)</label>
                                <input v-model="profileForm.emergency_contact_cell" type="tel" class="form-control form-control-sm" />
                            </div>

                            <div class="col-md-4">
                                <label class="form-label mb-1">Cargo a desempeñar</label>
                                <input v-model="profileForm.job_title" type="text" class="form-control form-control-sm" />
                            </div>
                            <div class="col-md-8">
                                <label class="form-label mb-1">Observaciones (máx. 200 caracteres)</label>
                                <input v-model="profileForm.notes" type="text" maxlength="200" class="form-control form-control-sm" />
                            </div>
                        </div>

                        <div class="d-flex justify-content-end gap-2 mt-3">
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="showProfileEditor = false">
                                Cancelar
                            </button>
                            <AppButton type="submit" size="sm" :loading="savingProfile">
                                Guardar perfil PILA en Consultora DH
                            </AppButton>
                        </div>
                    </form>
                </div>
            </div>
        </section>

        <!-- ==================== TAB 2: AFILIACIONES Y ALINEACION ==================== -->
        <section v-else-if="activeTab === 'afiliaciones'">
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                    <div>
                        <div class="fw-semibold">
                            <i class="bi bi-arrow-repeat text-primary me-1" />
                            Alineación Total Automática: Consultora DH ↔ Samuel (Solo lectura en Samuel)
                        </div>
                        <div class="text-body-secondary">
                            Alinea clientes activos, empresas, afiliaciones EPS/ARL/CCF/AFP, periodos, obligaciones, pagos (90 días) y planillas sin tocar ni borrar clientes históricos.
                        </div>
                    </div>
                    <AppButton
                        v-if="canOperate"
                        size="sm"
                        class="w-100 w-sm-auto"
                        :loading="aligning"
                        @click="runAlignment"
                    >
                        <i class="bi bi-diagram-3 me-1" />
                        Alinear Todo (DH ↔ Samuel)
                    </AppButton>
                </div>
                <div v-if="alignSummary" class="card-footer bg-success-subtle py-2 px-3 small">
                    <strong>Alineación total completada ({{ alignSummary.duration_ms }} ms):</strong>
                    {{ alignSummary.clients_matched }}/{{ alignSummary.clients_total }} clientes vinculados
                    <template v-if="alignSummary.clients_created"> (+{{ alignSummary.clients_created }} activos importados)</template> ·
                    {{ alignSummary.companies_matched }} empresas ·
                    {{ alignSummary.entities_matched }} entidades SS ·
                    {{ alignSummary.assignments_synced ?? 0 }} relaciones empresa ·
                    {{ alignSummary.affiliations_synced ?? 0 }} afiliaciones SS
                    <template v-if="alignSummary.operations">
                        · <strong>{{ alignSummary.operations.payments_synced }} pagos</strong> ·
                        <strong>{{ alignSummary.operations.allocations_created }} imputaciones</strong> ·
                        <strong>{{ alignSummary.operations.pending_obligations_created }} pendientes mes actual</strong> ·
                        <strong>{{ alignSummary.operations.planillas_synced }} planillas</strong>
                    </template>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span class="fw-semibold">Preparación de Clientes para Samuel Empresarial</span>
                    <div class="d-flex flex-wrap gap-2">
                        <input
                            v-model="queueSearch"
                            type="search"
                            class="form-control form-control-sm"
                            style="width: 220px"
                            placeholder="Buscar cédula o nombre..."
                            @keyup.enter="loadClientQueue"
                        />
                        <select v-model="queueFilter" class="form-select form-select-sm" style="width: 170px" @change="loadClientQueue">
                            <option value="all">Todos</option>
                            <option value="linked">Vinculados a Samuel</option>
                            <option value="unlinked">Sin vincular</option>
                            <option value="ready">Listos (100%)</option>
                            <option value="incomplete">Con campos faltantes</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-outline-primary" @click="loadClientQueue">
                            Filtrar
                        </button>
                    </div>
                </div>
                <AppLoading v-if="queueLoading" label="Cargando clientes..." />
                <div v-else class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th>Documento</th>
                                <th>Cliente</th>
                                <th>Empresa DH</th>
                                <th>Estado Samuel</th>
                                <th>Preparación PILA</th>
                                <th class="text-end">Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in clientQueue" :key="c.id">
                                <td class="font-monospace">{{ c.document_type }} {{ c.document_number }}</td>
                                <td class="fw-semibold">{{ c.full_name }}</td>
                                <td>{{ c.company_name || '—' }}</td>
                                <td>
                                    <span class="badge" :class="c.linked ? 'text-bg-success' : 'text-bg-secondary'">
                                        {{ c.linked ? `Vinculado (#${c.samuel_id})` : 'No vinculado' }}
                                    </span>
                                </td>
                                <td style="min-width: 150px">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" style="height: 6px">
                                            <div
                                                class="progress-bar"
                                                :class="c.ready ? 'bg-success' : 'bg-warning'"
                                                :style="{ width: `${c.completion_pct}%` }"
                                            />
                                        </div>
                                        <span>{{ c.completion_pct }}%</span>
                                    </div>
                                </td>
                                <td class="text-end">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-primary"
                                        @click="openClientInLookup(c)"
                                    >
                                        Revisar 360°
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="clientQueue.length === 0">
                                <td colspan="6" class="text-center text-body-secondary py-4">
                                    No se encontraron clientes con ese filtro.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- ==================== TAB 3: RECAUDO / PAGOS ==================== -->
        <section v-else-if="activeTab === 'recaudo'">
            <SamuelRecaudoPanel
                :can-operate="canOperate"
                :periods="catalogs.periods ?? []"
                :payment-methods="catalogs.domain_15 ?? []"
                :void-reasons="catalogs.void_reasons ?? []"
            />
        </section>

        <!-- ==================== TAB 4: PLANILLAS PILA ==================== -->
        <section v-else-if="activeTab === 'planillas'">
            <SamuelPlanillasPanel
                :can-operate="canOperate"
                :can-manage="canManage"
                :planilla-companies="catalogs.planilla_companies ?? []"
                :periods="catalogs.periods ?? []"
                :samuel-base-url="overview?.connection.base_url ?? 'http://64.79.71.234/Samuel/'"
            />
        </section>

        <!-- ==================== TAB 4: PARAMETRIZACION Y MAPEOS ==================== -->
        <section v-else-if="activeTab === 'parametrizacion'">
            <div class="row g-3">
                <!-- Connection Credentials & Test -->
                <div class="col-12 col-lg-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-transparent fw-semibold">
                            <i class="bi bi-key me-1 text-primary" />
                            Conexión y Credenciales Cifradas
                        </div>
                        <div class="card-body small">
                            <form class="row g-2" @submit.prevent="saveSettings">
                                <div class="col-12">
                                    <label class="form-label mb-1">URL base de Samuel</label>
                                    <input
                                        v-model="settingsForm.base_url"
                                        type="url"
                                        class="form-control form-control-sm"
                                        :disabled="!canManage"
                                    />
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label mb-1">
                                        Usuario
                                        <span v-if="overview?.connection.username_masked" class="text-body-secondary">
                                            (actual: {{ overview.connection.username_masked }})
                                        </span>
                                    </label>
                                    <input
                                        v-model="settingsForm.username"
                                        type="text"
                                        class="form-control form-control-sm"
                                        placeholder="Dejar vacío para conservar"
                                        :disabled="!canManage"
                                    />
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label mb-1">Clave (cifrada en BD)</label>
                                    <input
                                        v-model="settingsForm.password"
                                        type="password"
                                        class="form-control form-control-sm"
                                        placeholder="••••••••"
                                        autocomplete="new-password"
                                        :disabled="!canManage"
                                    />
                                </div>
                                <div v-if="canManage" class="col-12 d-flex flex-wrap gap-2 mt-2">
                                    <AppButton type="submit" size="sm" :loading="savingSettings">
                                        Guardar credenciales
                                    </AppButton>
                                    <AppButton
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        :loading="testingConnection"
                                        @click="runConnectionTest"
                                    >
                                        Probar conexión LIVE
                                    </AppButton>
                                    <AppButton
                                        type="button"
                                        size="sm"
                                        variant="primary"
                                        :loading="syncingCatalogs"
                                        @click="runCatalogSync"
                                    >
                                        Sincronizar catálogos
                                    </AppButton>
                                </div>
                            </form>

                            <AppAlert v-if="connectionTestError" variant="danger" class="mt-3 mb-0">
                                {{ connectionTestError }}
                            </AppAlert>

                            <div v-if="connectionTestResult?.ok" class="alert alert-success mt-3 mb-0">
                                <div class="fw-semibold">
                                    Conectado a {{ connectionTestResult.aliado.razon_social }}
                                    ({{ connectionTestResult.latency_ms }} ms)
                                </div>
                                <div>
                                    Aliada ID: <strong>{{ connectionTestResult.session.aliada_id }}</strong> ·
                                    Prefijo recibo: <strong>{{ connectionTestResult.aliado.prefijo_recibo || 'RC' }}</strong> ·
                                    Confirmación recibo obligatoria:
                                    <strong>{{ connectionTestResult.aliado.requiere_confirmacion_pago ? 'SÍ' : 'NO' }}</strong>
                                </div>
                            </div>

                            <div v-if="syncResult" class="alert alert-info mt-3 mb-0">
                                <strong>Catálogos sincronizados:</strong> {{ syncResult.total_items }} registros
                                ({{ Object.keys(syncResult.catalogs).length }} catálogos).
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Entity Mappings -->
                <div class="col-12 col-lg-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-transparent fw-semibold">
                            <i class="bi bi-link-45deg me-1 text-success" />
                            Equivalencias Consultora DH ↔ Samuel
                        </div>
                        <div class="card-body small">
                            <form v-if="canManage && mappingsData" class="row g-2 mb-3" @submit.prevent="saveMapping">
                                <div class="col-md-4">
                                    <select v-model="mappingForm.local_type" class="form-select form-select-sm">
                                        <option value="company">Empresa DH</option>
                                        <option value="social_security_entity">Entidad SS DH</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <select v-model="mappingForm.samuel_entity" class="form-select form-select-sm">
                                        <template v-if="mappingForm.local_type === 'company'">
                                            <option value="empresa_planilla">Empresa Planilla</option>
                                            <option value="tercero_cliente">Tercero Cliente</option>
                                        </template>
                                        <template v-else>
                                            <option value="eps">EPS Samuel</option>
                                            <option value="arl">ARL Samuel</option>
                                            <option value="ccf">CCF Samuel</option>
                                            <option value="afp">AFP Samuel</option>
                                        </template>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <select v-model="mappingForm.local_id" class="form-select form-select-sm">
                                        <option value="">Registro local...</option>
                                        <template v-if="mappingForm.local_type === 'company'">
                                            <option v-for="c in mappingsData.local_companies" :key="c.id" :value="String(c.id)">
                                                {{ c.name }}
                                            </option>
                                        </template>
                                        <template v-else>
                                            <option v-for="e in mappingsData.local_entities" :key="e.id" :value="String(e.id)">
                                                [{{ e.type }}] {{ e.name }}
                                            </option>
                                        </template>
                                    </select>
                                </div>
                                <div class="col-md-8">
                                    <select v-model="mappingForm.samuel_id" class="form-select form-select-sm">
                                        <option value="">Equivalente en Samuel...</option>
                                        <option v-for="opt in samuelMappingOptions" :key="opt.id" :value="opt.id">
                                            {{ opt.label }} (#{{ opt.id }})
                                        </option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <AppButton type="submit" size="sm" class="w-100" :loading="savingMapping">
                                        Vincular
                                    </AppButton>
                                </div>
                            </form>

                            <AppLoading v-if="loadingMappings" label="Cargando equivalencias..." />
                            <div v-else-if="mappingsData && mappingsData.mappings.length > 0" class="table-responsive" style="max-height: 220px">
                                <table class="table table-sm mb-0">
                                    <thead>
                                        <tr>
                                            <th>Origen DH</th>
                                            <th>Entidad Samuel</th>
                                            <th />
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="m in mappingsData.mappings" :key="m.id">
                                            <td>{{ m.local_type }} #{{ m.local_id }}</td>
                                            <td>{{ m.samuel_entity }}: {{ m.samuel_label || m.samuel_id }}</td>
                                            <td class="text-end">
                                                <button
                                                    v-if="canManage"
                                                    type="button"
                                                    class="btn btn-sm btn-link text-danger p-0"
                                                    @click="removeMapping(m.id)"
                                                >
                                                    Quitar
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p v-else class="text-body-secondary mb-0">
                                Aún no hay equivalencias configuradas.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Fase 5: Morosos Sin Recaudo & Incapacidades -->
                <div class="col-12">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                            <span class="fw-semibold">
                                <i class="bi bi-exclamation-diamond text-warning me-1" />
                                Afiliados Sin Recaudo (Morosos Samuel)
                            </span>
                            <div class="d-flex flex-wrap gap-1">
                                <select v-model="delinquentPeriod" class="form-select form-select-sm" style="width: 140px">
                                    <option value="">Periodo...</option>
                                    <option v-for="p in catalogs.periods ?? []" :key="p.id" :value="p.id">{{ p.label }}</option>
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-primary" :disabled="delinquentLoading || !delinquentPeriod" @click="loadDelinquents">
                                    Consultar
                                </button>
                            </div>
                        </div>
                        <div class="card-body small" style="max-height: 220px; overflow-y: auto">
                            <div v-if="delinquentRows.length > 0">
                                <div class="text-body-secondary mb-2">{{ delinquentRows.length }} afiliados sin recaudo en {{ delinquentPeriod }}:</div>
                                <ul class="list-group list-group-flush">
                                    <li v-for="(d, idx) in delinquentRows.slice(0, 25)" :key="idx" class="list-group-item px-0 py-1 d-flex flex-wrap justify-content-between gap-2">
                                        <span>
                                            <strong>{{ formatDelinquentName(d) }}</strong>
                                            <span v-if="d.empplanilla" class="text-body-secondary"> · {{ d.empplanilla }}</span>
                                        </span>
                                        <span class="font-monospace text-body-secondary">
                                            {{ d.afda_numeroidentificacion || d.identificacion || '—' }}
                                            <template v-if="d.v_cuenta"> · ${{ Number(d.v_cuenta).toLocaleString('es-CO') }}</template>
                                        </span>
                                    </li>
                                </ul>
                            </div>
                            <p v-else class="text-body-secondary mb-0">
                                Selecciona un periodo para consultar afiliados pendientes de recaudo en Samuel.
                            </p>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <SamuelIncapacidadesPanel
                        :can-operate="canOperate"
                        :incapacity-types="catalogs.domain_6 ?? []"
                        :external-causes="catalogs.domain_24 ?? []"
                        :incapacity-statuses="catalogs.domain_25 ?? []"
                    />
                </div>

                <!-- Recent Sync Logs -->
                <div class="col-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-transparent fw-semibold small">
                            <i class="bi bi-journal-text me-1" />
                            Últimas operaciones con Samuel Empresarial
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Operación</th>
                                        <th>Método</th>
                                        <th>Estado</th>
                                        <th>Latencia</th>
                                        <th>Usuario</th>
                                        <th>Fecha</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="log in overview?.recent_logs ?? []" :key="log.id">
                                        <td class="font-monospace">{{ log.operation }}</td>
                                        <td>{{ log.http_method }}</td>
                                        <td>
                                            <span
                                                class="badge"
                                                :class="log.status === 'success' ? 'text-bg-success' : 'text-bg-danger'"
                                            >
                                                {{ log.status }} ({{ log.http_status ?? '—' }})
                                            </span>
                                        </td>
                                        <td>{{ log.latency_ms ?? 0 }} ms</td>
                                        <td>{{ log.user_name || 'Sistema' }}</td>
                                        <td class="text-body-secondary">{{ log.created_at || '—' }}</td>
                                    </tr>
                                    <tr v-if="(overview?.recent_logs ?? []).length === 0">
                                        <td colspan="6" class="text-center text-body-secondary py-3">
                                            Sin registros recientes.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>

<style scoped>
.samuel-tabs-scroll {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
}

.samuel-tabs-scroll::-webkit-scrollbar {
    display: none;
}

.samuel-tabs-scroll .nav-link {
    min-height: 42px;
    display: inline-flex;
    align-items: center;
}

.samuel-hub :deep(select.form-select) {
    appearance: none;
    -webkit-appearance: none;
    -moz-appearance: none;
}

@media (max-width: 767.98px) {
    .samuel-hub :deep(.btn-sm) {
        min-height: 38px;
    }

    .samuel-hub :deep(.form-control-sm),
    .samuel-hub :deep(.form-select-sm) {
        min-height: 38px;
        font-size: 0.9375rem;
    }
}
</style>
