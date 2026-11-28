<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';

import SamuelAffiliationActions from '@/components/samuel/SamuelAffiliationActions.vue';
import SamuelContextualHelp, { type SamuelSectionKey } from '@/components/samuel/SamuelContextualHelp.vue';
import SamuelIncapacidadesPanel from '@/components/samuel/SamuelIncapacidadesPanel.vue';
import SamuelPlanillasPanel from '@/components/samuel/SamuelPlanillasPanel.vue';
import SamuelRecaudoPanel from '@/components/samuel/SamuelRecaudoPanel.vue';
import SamuelUnifiedRegisterWizard from '@/components/samuel/SamuelUnifiedRegisterWizard.vue';
import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import FilterBar from '@/components/ui/FilterBar.vue';
import { useDebouncedRef } from '@/composables/useDebouncedRef';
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

const MAIN_TABS: { id: SamuelSectionKey; label: string; icon: string }[] = [
    { id: 'consulta', label: 'Consulta 360°', icon: 'bi-search' },
    { id: 'afiliaciones', label: 'Afiliados', icon: 'bi-people' },
    { id: 'recaudo', label: 'Recaudo y Pagos', icon: 'bi-cash-coin' },
    { id: 'planillas', label: 'Planillas PILA', icon: 'bi-file-earmark-spreadsheet' },
    { id: 'incapacidades', label: 'Incapacidades y Mora', icon: 'bi-heart-pulse' },
    { id: 'parametrizacion', label: 'Configuración', icon: 'bi-sliders' },
];

const activeTab = ref<SamuelSectionKey>('consulta');

type LookupSubTab = 'resumen' | 'pila' | 'tramite' | 'documentos';
const activeSubTab = ref<LookupSubTab>('resumen');

const loadingOverview = ref(true);
const overview = ref<SamuelOverviewPayload | null>(null);
const overviewError = ref<string | null>(null);

// Cached catalogs
const catalogs = ref<Record<string, SamuelCatalogItem[]>>({});
const cities = ref<{ external_id: string; code: string | null; label: string }[]>([]);
const loadingCities = ref(false);

// ==================== TAB 1: CONSULTA 360° + LIVE ON-THE-FLY SUGGESTIONS ====================
const lookupForm = reactive({
    document_type: 'CC',
    document_number: '',
    include_bdua: false,
});
const lookupQueryRef = computed({
    get: () => lookupForm.document_number,
    set: (v: string) => {
        lookupForm.document_number = v;
    },
});
const settledLookupQuery = useDebouncedRef(lookupQueryRef, 250);
const lookupSuggestions = ref<SamuelClientQueueItem[]>([]);
const suggestionsOpen = ref(false);
let suggestionsController: AbortController | null = null;

const lookupBusy = ref(false);
const lookupError = ref<string | null>(null);
const lookupResult = ref<SamuelLookupPayload | null>(null);
const importBusy = ref(false);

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

// ==================== TAB 2: AFILIADOS (LIVE FILTERING ON THE FLY) ====================
const queueLoading = ref(false);
const queueSearch = ref('');
const settledQueueSearch = useDebouncedRef(queueSearch, 300);
const queueFilter = ref('all');
const clientQueue = ref<SamuelClientQueueItem[]>([]);
const aligning = ref(false);
const alignSummary = ref<SamuelAlignmentPayload['alignment'] | null>(null);
let queueController: AbortController | null = null;
let queueRequestId = 0;

const queueHasFilters = computed(() => queueSearch.value.trim() !== '' || queueFilter.value !== 'all');
const queueActiveCount = computed(() => (queueFilter.value !== 'all' ? 1 : 0));

function clearQueueFilters(): void {
    queueSearch.value = '';
    queueFilter.value = 'all';
}

// ==================== TAB 5: INCAPACIDADES Y MORA ====================
const delinquentPeriod = ref('');
const delinquentLoading = ref(false);
const delinquentRows = ref<Record<string, unknown>[]>([]);
const delinquentSearch = ref('');

const filteredDelinquentRows = computed(() => {
    const term = delinquentSearch.value.trim().toLowerCase();
    if (!term) return delinquentRows.value;
    return delinquentRows.value.filter((row) => {
        const doc = String(row.afda_numeroidentificacion ?? row.identificacion ?? '').toLowerCase();
        const name = formatDelinquentName(row).toLowerCase();
        const emp = String(row.empplanilla ?? '').toLowerCase();
        return doc.includes(term) || name.includes(term) || emp.includes(term);
    });
});

// ==================== CATALOG HELPERS ====================
const cotizanteTypeOptions = computed<SamuelCatalogItem[]>(() =>
    (catalogs.value.domain_18 ?? []).filter((item) => /^\d+$/.test((item.code ?? '').trim())),
);

const subtipoCotizanteOptions = computed<SamuelCatalogItem[]>(() =>
    (catalogs.value.domain_19 ?? []).filter((item) => /^\d+$/.test((item.code ?? '').trim())),
);

const sanitizedAddressPreview = computed(() =>
    (profileForm.address || '').replace(/#/g, ' No ').replace(/[-–—]/g, ' ').replace(/\s+/g, ' ').trim(),
);

const addressHasForbiddenChars = computed(
    () => profileForm.address.includes('#') || profileForm.address.includes('-'),
);

// ==================== TAB 6: CONFIGURACION & MAPEOS ====================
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

const samuelMappingOptions = computed<SamuelCatalogItem[]>(() => {
    if (mappingForm.samuel_entity === 'empresa_planilla') return catalogs.value.planilla_companies ?? [];
    if (mappingForm.samuel_entity === 'tercero_cliente') return catalogs.value.client_terceros ?? [];
    if (mappingForm.samuel_entity === 'tercero_asesor') return catalogs.value.advisors ?? [];
    if (['eps', 'arl', 'ccf', 'afp'].includes(mappingForm.samuel_entity)) {
        return catalogs.value[mappingForm.samuel_entity] ?? [];
    }
    return [];
});

const lookupDisplayName = computed(() => {
    if (lookupResult.value?.local?.full_name) return lookupResult.value.local.full_name;
    const summary = lookupResult.value?.samuel?.summary;
    if (summary && typeof summary.full_name === 'string' && summary.full_name.trim() !== '') {
        return summary.full_name;
    }
    return `Documento ${lookupResult.value?.query.document_number ?? ''}`;
});

const lookupDocumentNumber = computed(
    () => lookupResult.value?.local?.document_number || lookupResult.value?.query.document_number || '',
);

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
            cause instanceof ApiError ? cause.message : 'No se pudo cargar el estado del módulo.';
    } finally {
        loadingOverview.value = false;
    }
}

async function loadCatalogs(): Promise<void> {
    try {
        const res = await samuelApi.catalogs();
        catalogs.value = res.catalogs;
    } catch {
        // Non-blocking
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

async function loadLookupSuggestions(term: string): Promise<void> {
    const cleaned = term.trim();
    if (cleaned.length < 2) {
        lookupSuggestions.value = [];
        suggestionsOpen.value = false;
        return;
    }

    suggestionsController?.abort();
    const controller = new AbortController();
    suggestionsController = controller;

    try {
        const res = await samuelApi.clientQueue({ search: cleaned, limit: 8 }, controller.signal);
        lookupSuggestions.value = res.clients;
        suggestionsOpen.value = res.clients.length > 0;
    } catch (cause) {
        if (cause instanceof DOMException && cause.name === 'AbortError') return;
        lookupSuggestions.value = [];
    }
}

function pickLookupSuggestion(client: SamuelClientQueueItem): void {
    lookupForm.document_type = client.document_type;
    lookupForm.document_number = client.document_number;
    suggestionsOpen.value = false;
    lookupSuggestions.value = [];
    void runLookup();
}

function hideSuggestionsDeferred(): void {
    window.setTimeout(() => {
        suggestionsOpen.value = false;
    }, 180);
}

async function runLookup(): Promise<void> {
    const raw = lookupForm.document_number.trim();
    // If the user typed a name and there is an exact suggestion, use its document number
    const digitsOnly = raw.replace(/\D+/g, '');
    if (digitsOnly.length < 4 && lookupSuggestions.value.length === 1) {
        pickLookupSuggestion(lookupSuggestions.value[0]);
        return;
    }

    if (raw.length < 4) {
        lookupError.value = 'Ingresa un número de documento o selecciona un afiliado de la lista.';
        return;
    }

    suggestionsOpen.value = false;
    lookupBusy.value = true;
    lookupError.value = null;

    try {
        const res = await samuelApi.lookup({
            document_number: raw,
            document_type: lookupForm.document_type,
            include_bdua: lookupForm.include_bdua,
        });
        lookupResult.value = res;
        activeSubTab.value = 'resumen';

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

function handleUnifiedRegistered(payload: { document_type: string; document_number: string }): void {
    lookupForm.document_type = payload.document_type;
    lookupForm.document_number = payload.document_number;
    void Promise.all([runLookup(), loadOverview()]);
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
    profileForm.billing_period_type = String(p.billing_period_type ?? '101');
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
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudo sincronizar el cliente.');
    } finally {
        importBusy.value = false;
    }
}

async function loadClientQueue(): Promise<void> {
    const current = ++queueRequestId;
    queueController?.abort();
    const controller = new AbortController();
    queueController = controller;

    queueLoading.value = true;
    try {
        const res = await samuelApi.clientQueue(
            {
                search: settledQueueSearch.value.trim() || undefined,
                filter: queueFilter.value,
            },
            controller.signal,
        );
        if (current !== queueRequestId) return;
        clientQueue.value = res.clients;
    } catch (cause) {
        if (cause instanceof DOMException && cause.name === 'AbortError') return;
        if (current !== queueRequestId) return;
        clientQueue.value = [];
    } finally {
        if (current === queueRequestId) {
            queueLoading.value = false;
            queueController = null;
        }
    }
}

function openClientInLookup(client: SamuelClientQueueItem): void {
    lookupForm.document_type = client.document_type;
    lookupForm.document_number = client.document_number;
    activeTab.value = 'consulta';
    void runLookup();
}

function openDelinquentInLookup(row: Record<string, unknown>): void {
    const doc = String(row.afda_numeroidentificacion ?? row.identificacion ?? '').trim();
    if (!doc) return;
    lookupForm.document_type = 'CC';
    lookupForm.document_number = doc;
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
        toast.error(cause instanceof ApiError ? cause.message : 'No se pudo completar la sincronización.');
    } finally {
        aligning.value = false;
    }
}

async function loadDelinquents(): Promise<void> {
    if (!delinquentPeriod.value) {
        delinquentRows.value = [];
        return;
    }
    delinquentLoading.value = true;
    try {
        const res = await samuelApi.delinquentAffiliates(delinquentPeriod.value);
        delinquentRows.value = res.affiliates;
    } catch (cause) {
        toast.error(cause instanceof ApiError ? cause.message : 'Error consultando afiliados sin recaudo.');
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
        toast.success('Conexión verificada correctamente.');
        await loadOverview();
    } catch (cause) {
        connectionTestError.value =
            cause instanceof ApiError ? cause.message : 'No se pudo verificar la conexión.';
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
        toast.error('Selecciona el registro local y su equivalencia.');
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

// Live watchers
watch(settledLookupQuery, (val) => {
    void loadLookupSuggestions(val);
});

watch([settledQueueSearch, queueFilter], () => {
    if (activeTab.value === 'afiliaciones') {
        void loadClientQueue();
    }
});

watch(delinquentPeriod, (period) => {
    if (period) {
        void loadDelinquents();
    } else {
        delinquentRows.value = [];
    }
});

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
    () => profileForm.afp_enabled,
    (enabled) => {
        if (!enabled && profileForm.pila_subtipo_cotizante === '00') {
            profileForm.pila_subtipo_cotizante = '99';
        } else if (enabled && profileForm.pila_subtipo_cotizante === '99') {
            profileForm.pila_subtipo_cotizante = '00';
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

onBeforeUnmount(() => {
    queueController?.abort();
    suggestionsController?.abort();
});
</script>

<template>
    <section class="cdh-content samuel-hub">
        <!-- Native Consultora DH Page Header -->
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Seguridad Social</h1>
                <p class="cdh-page-header__subtitle">
                    Afiliaciones, consulta 360°, recaudo, planillas PILA e incapacidades.
                </p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <AppButton
                    v-if="canOperate && overview?.connection.configured"
                    variant="secondary"
                    size="sm"
                    icon="bi-arrow-repeat"
                    :loading="aligning"
                    @click="runAlignment"
                >
                    Sincronizar todo
                </AppButton>
                <SamuelContextualHelp :section="activeTab" />
            </div>
        </header>

        <AppAlert v-if="overviewError" variant="danger" class="mb-3">
            {{ overviewError }}
        </AppAlert>

        <AppAlert v-if="overview && !overview.connection.configured" variant="warning" class="mb-3">
            Faltan credenciales de conexión en la pestaña <strong>Configuración</strong> para operar consultas en vivo.
        </AppAlert>

        <AppAlert v-if="alignSummary" variant="success" class="mb-3 small">
            <strong>Sincronización completada ({{ alignSummary.duration_ms }} ms):</strong>
            {{ alignSummary.clients_matched }}/{{ alignSummary.clients_total }} afiliados alineados
            <template v-if="alignSummary.clients_created"> (+{{ alignSummary.clients_created }} nuevos)</template> ·
            {{ alignSummary.companies_matched }} empresas ·
            {{ alignSummary.entities_matched }} entidades SS
            <template v-if="alignSummary.operations">
                · {{ alignSummary.operations.payments_synced }} pagos ·
                {{ alignSummary.operations.planillas_synced }} planillas
            </template>
        </AppAlert>

        <!-- Native KPI Summary Strip -->
        <div v-if="overview" class="row g-3 mb-3">
            <div class="col-6 col-md-3">
                <div class="cdh-card p-3 h-100">
                    <div class="text-body-secondary small">Clientes activos</div>
                    <div class="fs-4 fw-semibold mt-1">{{ overview.portfolio.active_clients }}</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="cdh-card p-3 h-100">
                    <div class="text-body-secondary small">Afiliados vinculados</div>
                    <div class="fs-4 fw-semibold text-success mt-1">
                        {{ overview.portfolio.clients_linked_to_samuel }}
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="cdh-card p-3 h-100">
                    <div class="text-body-secondary small">Con perfil PILA</div>
                    <div class="fs-4 fw-semibold text-primary mt-1">
                        {{ overview.portfolio.clients_with_pila_profile }}
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="cdh-card p-3 h-100">
                    <div class="text-body-secondary small">Equivalencias activas</div>
                    <div class="fs-4 fw-semibold mt-1">{{ overview.mappings.total }}</div>
                </div>
            </div>
        </div>

        <!-- Native Consultora DH Underline Tabs -->
        <div class="cdh-tabs mb-4" role="tablist" aria-label="Secciones de Seguridad Social">
            <button
                v-for="tabItem in MAIN_TABS"
                :key="tabItem.id"
                type="button"
                role="tab"
                class="cdh-tab"
                :aria-selected="activeTab === tabItem.id"
                @click="activeTab = tabItem.id"
            >
                <i class="bi me-1" :class="tabItem.icon" aria-hidden="true" />
                {{ tabItem.label }}
            </button>
        </div>

        <AppLoading v-if="loadingOverview" label="Cargando módulo de Seguridad Social..." />

        <!-- ==================== TAB 1: CONSULTA 360° ==================== -->
        <section v-else-if="activeTab === 'consulta'">
            <article class="cdh-card mb-4">
                <div class="cdh-card__body">
                    <form class="row g-2 align-items-end" @submit.prevent="runLookup">
                        <div class="col-12 col-sm-3 col-lg-2">
                            <label for="samuel-doc-type" class="cdh-form-label">Tipo doc.</label>
                            <select id="samuel-doc-type" v-model="lookupForm.document_type" class="form-select form-select-sm">
                                <option value="CC">CC — Cédula</option>
                                <option value="CE">CE — Extranjería</option>
                                <option value="TI">TI — Tarjeta</option>
                                <option value="PPT">PPT — Permiso</option>
                                <option value="PASSPORT">PA — Pasaporte</option>
                            </select>
                        </div>

                        <div class="col-12 col-sm-9 col-lg-5 position-relative">
                            <label for="samuel-doc-number" class="cdh-form-label">
                                Buscar por nombre o documento
                            </label>
                            <input
                                id="samuel-doc-number"
                                v-model="lookupForm.document_number"
                                type="search"
                                class="form-control form-control-sm"
                                placeholder="Escribe cédula o nombre para filtrar al vuelo…"
                                autocomplete="off"
                                @focus="suggestionsOpen = lookupSuggestions.length > 0"
                                @blur="hideSuggestionsDeferred"
                            />

                            <!-- Live on-the-fly suggestions dropdown -->
                            <div
                                v-if="suggestionsOpen && lookupSuggestions.length > 0"
                                class="samuel-suggestions shadow-sm"
                                role="listbox"
                                aria-label="Sugerencias de afiliados"
                            >
                                <button
                                    v-for="item in lookupSuggestions"
                                    :key="item.id"
                                    type="button"
                                    class="samuel-suggestions__item"
                                    @mousedown.prevent="pickLookupSuggestion(item)"
                                >
                                    <div class="min-w-0">
                                        <div class="fw-semibold text-truncate">{{ item.full_name }}</div>
                                        <div class="text-body-secondary small text-truncate">
                                            {{ item.document_type }} {{ item.document_number }}
                                            <template v-if="item.company_name"> · {{ item.company_name }}</template>
                                        </div>
                                    </div>
                                    <span
                                        class="cdh-badge flex-shrink-0"
                                        :class="item.linked ? 'cdh-badge--success' : 'cdh-badge--neutral'"
                                    >
                                        {{ item.linked ? 'Vinculado' : 'Local' }}
                                    </span>
                                </button>
                            </div>
                        </div>

                        <div class="col-12 col-sm-6 col-lg-3">
                            <div class="form-check mb-1">
                                <input
                                    id="samuel-include-bdua"
                                    v-model="lookupForm.include_bdua"
                                    class="form-check-input"
                                    type="checkbox"
                                />
                                <label class="form-check-label small" for="samuel-include-bdua">
                                    Incluir consulta BDUA / RUAF
                                </label>
                            </div>
                        </div>

                        <div class="col-12 col-sm-6 col-lg-2 text-lg-end">
                            <AppButton type="submit" size="sm" :loading="lookupBusy" class="w-100">
                                <i class="bi bi-search me-1" aria-hidden="true" />
                                Consultar 360°
                            </AppButton>
                        </div>
                    </form>
                </div>
            </article>

            <AppAlert v-if="lookupError" variant="danger" class="mb-3">{{ lookupError }}</AppAlert>

            <div v-if="lookupResult">
                <AppAlert v-if="lookupResult.samuel_error" variant="warning" class="mb-3">
                    {{ lookupResult.samuel_error }}
                </AppAlert>

                <!-- CASE 1: NOT FOUND IN EITHER PLATFORM -> UNIFIED REGISTRATION WIZARD -->
                <template v-if="lookupResult.match_state === 'none'">
                    <SamuelUnifiedRegisterWizard
                        :initial-document-type="lookupResult.query.document_type"
                        :initial-document-number="lookupResult.query.document_number"
                        :catalogs="catalogs"
                        :can-operate="canOperate"
                        @registered="handleUnifiedRegistered"
                    />
                </template>

                <!-- CASE 2: FOUND IN DH, SAMUEL, OR BOTH -> CLEAN RECORD HEADER + SUB-TABS -->
                <template v-else>
                    <div class="cdh-record-header mb-3">
                        <div class="cdh-record-header__identity">
                            <h2 class="h4 mb-0 fw-semibold">{{ lookupDisplayName }}</h2>
                            <p class="cdh-record-header__meta">
                                <span class="cdh-mono">
                                    {{ lookupResult.query.document_type }} {{ lookupDocumentNumber }}
                                </span>
                                <span
                                    class="cdh-badge"
                                    :class="
                                        lookupResult.match_state === 'both'
                                            ? 'cdh-badge--success'
                                            : lookupResult.match_state === 'samuel_only'
                                              ? 'cdh-badge--info'
                                              : 'cdh-badge--warning'
                                    "
                                >
                                    {{
                                        lookupResult.match_state === 'both'
                                            ? `Vinculado (${lookupResult.samuel?.status || 'AFILIADO'})`
                                            : lookupResult.match_state === 'samuel_only'
                                              ? `Existe en Samuel (${lookupResult.samuel?.status || 'AFILIADO'})`
                                              : 'Solo en Consultora DH'
                                    }}
                                </span>
                                <span
                                    v-if="lookupResult.readiness"
                                    class="cdh-badge"
                                    :class="lookupResult.readiness.ready ? 'cdh-badge--success' : 'cdh-badge--warning'"
                                >
                                    PILA {{ lookupResult.readiness.completion_pct }}%
                                </span>
                            </p>
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <AppButton
                                v-if="lookupResult.match_state === 'samuel_only' && canOperate"
                                size="sm"
                                :loading="importBusy"
                                @click="importFromSamuel"
                            >
                                <i class="bi bi-download me-1" />Importar a Consultora DH
                            </AppButton>
                            <AppButton
                                v-else-if="lookupResult.match_state === 'both' && lookupResult.diff.length > 0 && canOperate"
                                size="sm"
                                variant="secondary"
                                :loading="importBusy"
                                @click="importFromSamuel"
                            >
                                <i class="bi bi-arrow-repeat me-1" />Sincronizar datos
                            </AppButton>
                            <RouterLink
                                v-if="lookupResult.local"
                                :to="{ name: 'clients.show', params: { id: lookupResult.local.id } }"
                                class="cdh-btn cdh-btn--secondary btn btn-sm"
                            >
                                Abrir ficha completa
                            </RouterLink>
                        </div>
                    </div>

                    <!-- Clean Sub-Tabs inside Consulta 360° (Zero button clutter!) -->
                    <div class="cdh-tabs mb-3" role="tablist" aria-label="Detalle del afiliado">
                        <button
                            type="button"
                            role="tab"
                            class="cdh-tab"
                            :aria-selected="activeSubTab === 'resumen'"
                            @click="activeSubTab = 'resumen'"
                        >
                            Resumen
                        </button>
                        <button
                            v-if="lookupResult.local"
                            type="button"
                            role="tab"
                            class="cdh-tab"
                            :aria-selected="activeSubTab === 'pila'"
                            @click="activeSubTab = 'pila'"
                        >
                            Datos PILA
                            <span
                                v-if="lookupResult.readiness && !lookupResult.readiness.ready"
                                class="cdh-badge cdh-badge--warning ms-1"
                            >
                                {{ lookupResult.readiness.missing.length }}
                            </span>
                        </button>
                        <button
                            v-if="lookupResult.local"
                            type="button"
                            role="tab"
                            class="cdh-tab"
                            :aria-selected="activeSubTab === 'tramite'"
                            @click="activeSubTab = 'tramite'"
                        >
                            Trámite y ARL
                        </button>
                        <button
                            type="button"
                            role="tab"
                            class="cdh-tab"
                            :aria-selected="activeSubTab === 'documentos'"
                            @click="activeSubTab = 'documentos'"
                        >
                            Documentos PDF
                            <span
                                v-if="lookupResult.samuel?.document_slots"
                                class="cdh-badge cdh-badge--neutral ms-1"
                            >
                                {{ lookupResult.samuel.document_slots.uploaded_count }}/{{ lookupResult.samuel.document_slots.total_slots }}
                            </span>
                        </button>
                    </div>

                    <!-- SUB-TAB 1: RESUMEN -->
                    <div v-if="activeSubTab === 'resumen'">
                        <div class="row g-3 mb-3">
                            <div class="col-12 col-lg-6">
                                <article class="cdh-card h-100">
                                    <header class="cdh-card__header d-flex align-items-center justify-content-between">
                                        <h3 class="cdh-card__title mb-0">Consultora DH</h3>
                                        <span v-if="lookupResult.local" class="cdh-badge cdh-badge--neutral">
                                            {{ lookupResult.local.status === 'active' ? 'Activo' : 'Inactivo' }}
                                        </span>
                                    </header>
                                    <div class="cdh-card__body small">
                                        <template v-if="lookupResult.local">
                                            <dl class="row mb-2">
                                                <dt class="col-4 text-body-secondary">Celular / Correo</dt>
                                                <dd class="col-8 mb-1">
                                                    {{ lookupResult.local.phone || '—' }} · {{ lookupResult.local.email || '—' }}
                                                </dd>
                                                <dt class="col-4 text-body-secondary">Dirección</dt>
                                                <dd class="col-8 mb-1">{{ lookupResult.local.address || '—' }}</dd>
                                                <dt class="col-4 text-body-secondary">Empresa activa</dt>
                                                <dd class="col-8 mb-1">
                                                    {{ lookupResult.local.active_companies[0]?.company_name || 'Sin empresa asignada' }}
                                                </dd>
                                                <dt class="col-4 text-body-secondary">Afiliaciones</dt>
                                                <dd class="col-8 mb-1">
                                                    <span
                                                        v-for="af in lookupResult.local.active_affiliations"
                                                        :key="af.id"
                                                        class="cdh-badge cdh-badge--neutral me-1 mb-1"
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
                                                    Faltan {{ lookupResult.readiness.missing.length }} dato(s) en Datos PILA:
                                                </div>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <span
                                                        v-for="m in lookupResult.readiness.missing"
                                                        :key="m.field"
                                                        class="cdh-badge cdh-badge--warning"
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
                                        </template>
                                        <AppEmptyState
                                            v-else
                                            icon="bi-person-x"
                                            title="Aún no está en Consultora DH"
                                            description="Impórtalo con un clic arriba para incorporarlo al directorio."
                                        />
                                    </div>
                                </article>
                            </div>

                            <div class="col-12 col-lg-6">
                                <article class="cdh-card h-100">
                                    <header class="cdh-card__header d-flex align-items-center justify-content-between">
                                        <h3 class="cdh-card__title mb-0">Registro de Afiliación (Samuel)</h3>
                                        <span v-if="lookupResult.samuel" class="cdh-badge cdh-badge--info">
                                            {{ lookupResult.samuel.status }}
                                        </span>
                                    </header>
                                    <div class="cdh-card__body small">
                                        <template v-if="lookupResult.samuel">
                                            <dl class="row mb-2">
                                                <dt class="col-4 text-body-secondary">ID Registro</dt>
                                                <dd class="col-8 cdh-mono mb-1">{{ lookupResult.samuel.summary.samuel_afda_id || '—' }}</dd>
                                                <dt class="col-4 text-body-secondary">Celular / Correo</dt>
                                                <dd class="col-8 mb-1">
                                                    {{ lookupResult.samuel.summary.cell_phone || '—' }} · {{ lookupResult.samuel.summary.email || '—' }}
                                                </dd>
                                                <dt class="col-4 text-body-secondary">Dirección</dt>
                                                <dd class="col-8 mb-1">{{ lookupResult.samuel.summary.address || '—' }}</dd>
                                                <dt class="col-4 text-body-secondary">IBC / Admin</dt>
                                                <dd class="col-8 mb-1">
                                                    IBC: {{ lookupResult.samuel.summary.ibc_cop ? `$${Number(lookupResult.samuel.summary.ibc_cop).toLocaleString('es-CO')}` : '—' }}
                                                    · Admin: {{ lookupResult.samuel.summary.admin_fee_cop ? `$${Number(lookupResult.samuel.summary.admin_fee_cop).toLocaleString('es-CO')}` : '—' }}
                                                </dd>
                                                <dt class="col-4 text-body-secondary">Cotizante PILA</dt>
                                                <dd class="col-8 mb-1">
                                                    Tipo {{ lookupResult.samuel.summary.pila_cotizante_type || '—' }}
                                                    · Subtipo {{ lookupResult.samuel.summary.pila_subtipo_cotizante || '—' }}
                                                    · Riesgo {{ lookupResult.samuel.summary.arl_risk_class ?? '—' }}
                                                </dd>
                                                <dt class="col-4 text-body-secondary">Recibos / PDFs</dt>
                                                <dd class="col-8 mb-1">
                                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                                        <span>{{ lookupResult.samuel.receipts_count }} recibo(s)</span>
                                                        <button
                                                            v-if="lookupResult.samuel.document_slots"
                                                            type="button"
                                                            class="btn btn-link btn-sm p-0 text-decoration-none"
                                                            @click="activeSubTab = 'documentos'"
                                                        >
                                                            Ver {{ lookupResult.samuel.document_slots.uploaded_count }}/{{ lookupResult.samuel.document_slots.total_slots }} PDFs →
                                                        </button>
                                                    </div>
                                                </dd>
                                            </dl>
                                        </template>
                                        <AppEmptyState
                                            v-else
                                            icon="bi-person-vcard"
                                            title="Aún sin afiliación radicada"
                                            description="Completa los Datos PILA y radica desde la pestaña Trámite y ARL."
                                        />
                                    </div>
                                </article>
                            </div>
                        </div>

                        <!-- Field Differences (only when drift exists) -->
                        <article v-if="lookupResult.diff.length > 0" class="cdh-card border-warning mb-3">
                            <header class="cdh-card__header d-flex align-items-center justify-content-between">
                                <h3 class="cdh-card__title mb-0">
                                    Diferencias detectadas ({{ lookupResult.diff.length }})
                                </h3>
                                <AppButton v-if="canOperate" size="sm" variant="secondary" :loading="importBusy" @click="importFromSamuel">
                                    Alinear con Samuel
                                </AppButton>
                            </header>
                            <div class="cdh-table-wrap border-0 rounded-0">
                                <table class="cdh-table">
                                    <thead>
                                        <tr>
                                            <th>Campo</th>
                                            <th>Consultora DH</th>
                                            <th>Registro de Afiliación</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="d in lookupResult.diff" :key="d.field">
                                            <td data-label="Campo" class="fw-semibold">{{ d.label }}</td>
                                            <td data-label="Consultora DH">{{ d.local || '—' }}</td>
                                            <td data-label="Registro de Afiliación">{{ d.samuel || '—' }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </article>

                        <!-- BDUA / RUAF -->
                        <article v-if="lookupResult.bdua" class="cdh-card mb-3">
                            <header class="cdh-card__header">
                                <h3 class="cdh-card__title mb-0">Resultado BDUA / RUAF</h3>
                            </header>
                            <div class="cdh-card__body small">
                                <div v-if="lookupResult.bdua.error" class="text-warning-emphasis">
                                    {{ lookupResult.bdua.error }}
                                </div>
                                <div v-else class="row g-2">
                                    <div class="col-md-4"><strong>EPS (BDUA):</strong> {{ lookupResult.bdua.NombreEps || lookupResult.bdua.administradoraBDUA || 'No reportado' }}</div>
                                    <div class="col-md-4"><strong>AFP (RUAF):</strong> {{ lookupResult.bdua.NombreAfp || lookupResult.bdua.administradoraRUAF || 'No reportado' }}</div>
                                    <div class="col-md-4"><strong>Detalle:</strong> {{ lookupResult.bdua.message || 'Consulta completada' }}</div>
                                </div>
                            </div>
                        </article>
                    </div>

                    <!-- SUB-TAB 2: DATOS PILA -->
                    <article v-else-if="activeSubTab === 'pila' && lookupResult.local" class="cdh-card">
                        <header class="cdh-card__header d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div>
                                <h3 class="cdh-card__title mb-0">Perfil PILA y Seguridad Social</h3>
                                <p class="cdh-card__subtitle mb-0">
                                    Completa o actualiza los datos obligatorios para radicación y planillas.
                                </p>
                            </div>
                            <span
                                v-if="lookupResult.readiness"
                                class="cdh-badge"
                                :class="lookupResult.readiness.ready ? 'cdh-badge--success' : 'cdh-badge--warning'"
                            >
                                {{ lookupResult.readiness.ready ? 'Completo (100%)' : `Completado ${lookupResult.readiness.completion_pct}%` }}
                            </span>
                        </header>

                        <form class="cdh-card__body small" @submit.prevent="savePilaProfile">
                            <div class="row g-3">
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Primer nombre *</label>
                                    <input v-model="profileForm.first_name" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Segundo nombre</label>
                                    <input v-model="profileForm.second_name" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Primer apellido *</label>
                                    <input v-model="profileForm.first_last_name" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Segundo apellido</label>
                                    <input v-model="profileForm.second_last_name" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>

                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Fecha nacimiento *</label>
                                    <input v-model="profileForm.birth_date" type="date" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Fecha expedición doc. *</label>
                                    <input v-model="profileForm.document_expedition_date" type="date" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Sexo *</label>
                                    <select v-model="profileForm.sex_code" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option v-for="s in catalogs.domain_3 ?? []" :key="s.id" :value="s.id">{{ s.label }}</option>
                                        <option v-if="(catalogs.domain_3 ?? []).length === 0" value="14">FEMENINO</option>
                                        <option v-if="(catalogs.domain_3 ?? []).length === 0" value="15">MASCULINO</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Celular *</label>
                                    <input v-model="profileForm.phone" type="tel" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>

                                <div class="col-12 col-md-4">
                                    <label class="cdh-form-label">Dirección (sin # ni -) *</label>
                                    <input v-model="profileForm.address" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                    <div v-if="addressHasForbiddenChars" class="form-text text-warning-emphasis">
                                        Se normalizará como: <strong>{{ sanitizedAddressPreview }}</strong>
                                    </div>
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="cdh-form-label">Barrio</label>
                                    <input v-model="profileForm.neighborhood" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Departamento *</label>
                                    <select v-model="profileForm.department_code" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option v-for="d in catalogs.departments ?? []" :key="d.id" :value="d.id">{{ d.label }}</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Ciudad *</label>
                                    <select v-model="profileForm.city_code" class="form-select form-select-sm" :disabled="loadingCities || !canOperate">
                                        <option value="">{{ loadingCities ? 'Cargando…' : 'Seleccione…' }}</option>
                                        <option v-for="c in cities" :key="c.external_id" :value="c.external_id">{{ c.label }}</option>
                                    </select>
                                </div>

                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Plan comercial *</label>
                                    <select v-model="profileForm.samuel_plan_id" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option v-for="p in catalogs.plans ?? []" :key="p.id" :value="p.id">{{ p.label }}</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Empresa Planilla *</label>
                                    <select v-model="profileForm.samuel_planilla_company_id" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option v-for="ep in catalogs.planilla_companies ?? []" :key="ep.id" :value="ep.id">{{ ep.label }}</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Tipo cotizante PILA *</label>
                                    <select v-model="profileForm.pila_cotizante_type" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option v-for="c in cotizanteTypeOptions" :key="c.id" :value="c.code || c.id">
                                            {{ c.code ? `${c.code} - ` : '' }}{{ c.label }}
                                        </option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Subtipo cotizante PILA *</label>
                                    <select v-model="profileForm.pila_subtipo_cotizante" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option v-for="s in subtipoCotizanteOptions" :key="s.id" :value="s.code || s.id">
                                            {{ s.code ? `${s.code} - ` : '' }}{{ s.label }}
                                        </option>
                                    </select>
                                </div>

                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Empresa Cliente</label>
                                    <select v-model="profileForm.samuel_client_tercero_id" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Sin empresa cliente</option>
                                        <option v-for="tc in catalogs.client_terceros ?? []" :key="tc.id" :value="tc.id">{{ tc.label }}</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Asesor</label>
                                    <select v-model="profileForm.samuel_advisor_tercero_id" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Sin asesor</option>
                                        <option v-for="adv in catalogs.advisors ?? []" :key="adv.id" :value="adv.id">{{ adv.label }}</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="cdh-form-label">Riesgo ARL *</label>
                                    <select v-model="profileForm.arl_risk_class" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="">Seleccione…</option>
                                        <option value="0">0 (0.000%)</option>
                                        <option value="1">1 (0.522%)</option>
                                        <option value="2">2 (1.044%)</option>
                                        <option value="3">3 (2.436%)</option>
                                        <option value="4">4 (4.350%)</option>
                                        <option value="5">5 (6.960%)</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="cdh-form-label">IBC (COP) *</label>
                                    <input v-model="profileForm.ibc_cop" type="number" min="0" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="cdh-form-label">Admin (COP) *</label>
                                    <input v-model="profileForm.admin_fee_cop" type="number" min="0" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>

                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Periodo cobro</label>
                                    <select v-model="profileForm.billing_period_type" class="form-select form-select-sm" :disabled="!canOperate">
                                        <option value="100">VIGENTE (Mes actual)</option>
                                        <option value="101">VENCIDO (Mes vencido)</option>
                                    </select>
                                </div>
                                <div class="col-12 col-md-5 d-flex align-items-end gap-4 pb-1">
                                    <div class="form-check form-switch mb-0">
                                        <input id="pila-eps" v-model="profileForm.eps_enabled" class="form-check-input" type="checkbox" :disabled="!canOperate" />
                                        <label class="form-check-label" for="pila-eps">EPS</label>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input id="pila-afp" v-model="profileForm.afp_enabled" class="form-check-input" type="checkbox" :disabled="!canOperate" />
                                        <label class="form-check-label" for="pila-afp">AFP (Pensión)</label>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input id="pila-ccf" v-model="profileForm.ccf_enabled" class="form-check-input" type="checkbox" :disabled="!canOperate" />
                                        <label class="form-check-label" for="pila-ccf">CCF (Caja)</label>
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <label class="cdh-form-label">Cargo</label>
                                    <input v-model="profileForm.job_title" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>

                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Correo electrónico</label>
                                    <input v-model="profileForm.email" type="email" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="cdh-form-label">Contacto emergencia</label>
                                    <input v-model="profileForm.emergency_contact_name" type="text" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="cdh-form-label">Observaciones (máx. 200)</label>
                                    <input v-model="profileForm.notes" type="text" maxlength="200" class="form-control form-control-sm" :disabled="!canOperate" />
                                </div>
                            </div>

                            <div v-if="canOperate" class="d-flex justify-content-end gap-2 mt-3 pt-3 border-top">
                                <AppButton type="submit" size="sm" :loading="savingProfile">
                                    Guardar datos PILA
                                </AppButton>
                            </div>
                        </form>
                    </article>

                    <!-- SUB-TAB 3: TRAMITE Y ARL -->
                    <SamuelAffiliationActions
                        v-else-if="activeSubTab === 'tramite' && lookupResult.local"
                        mode="tramite"
                        :client-id="lookupResult.local.id"
                        :client-name="lookupDisplayName"
                        :document-number="lookupDocumentNumber"
                        :can-operate="canOperate"
                        :is-linked-in-samuel="lookupResult.samuel?.status === 'AFILIADO'"
                        :readiness="lookupResult.readiness"
                        :payment-methods="catalogs.domain_15 ?? []"
                        :document-slots="lookupResult.samuel?.document_slots ?? null"
                        @updated="runLookup"
                    />

                    <!-- SUB-TAB 4: DOCUMENTOS PDF -->
                    <SamuelAffiliationActions
                        v-else-if="activeSubTab === 'documentos'"
                        mode="documentos"
                        :client-id="lookupResult.local?.id ?? null"
                        :client-name="lookupDisplayName"
                        :document-number="lookupDocumentNumber"
                        :can-operate="canOperate"
                        :is-linked-in-samuel="lookupResult.samuel?.status === 'AFILIADO'"
                        :readiness="lookupResult.readiness"
                        :payment-methods="catalogs.domain_15 ?? []"
                        :document-slots="lookupResult.samuel?.document_slots ?? null"
                        @updated="runLookup"
                    />
                </template>
            </div>
        </section>

        <!-- ==================== TAB 2: AFILIADOS (LIVE FILTERBAR) ==================== -->
        <section v-else-if="activeTab === 'afiliaciones'">
            <FilterBar
                label="Filtrar afiliados"
                :active-count="queueActiveCount"
                :has-filters="queueHasFilters"
                class="mb-3"
                @clear="clearQueueFilters"
            >
                <template #search>
                    <label class="cdh-form-label" for="samuel-queue-search">Buscar afiliado</label>
                    <input
                        id="samuel-queue-search"
                        v-model="queueSearch"
                        type="search"
                        class="form-control form-control-sm"
                        placeholder="Filtra al vuelo por cédula o nombre…"
                        autocomplete="off"
                    />
                </template>

                <div class="cdh-filters__field">
                    <label class="cdh-form-label" for="samuel-queue-filter">Estado de afiliación</label>
                    <select id="samuel-queue-filter" v-model="queueFilter" class="form-select form-select-sm">
                        <option value="all">Todos</option>
                        <option value="linked">Vinculados</option>
                        <option value="unlinked">Sin vincular</option>
                        <option value="ready">Listos para afiliar (100%)</option>
                        <option value="incomplete">Con campos faltantes</option>
                    </select>
                </div>
            </FilterBar>

            <AppLoading v-if="queueLoading && clientQueue.length === 0" label="Cargando afiliados..." />

            <AppEmptyState
                v-else-if="clientQueue.length === 0"
                icon="bi-people"
                title="Sin coincidencias"
                description="Prueba con otro nombre o número de documento, o limpia el filtro."
                :action-label="queueHasFilters ? 'Limpiar filtros' : undefined"
                @action="clearQueueFilters"
            />

            <div v-else class="cdh-table-wrap">
                <table class="cdh-table">
                    <thead>
                        <tr>
                            <th>Documento</th>
                            <th>Afiliado</th>
                            <th>Empresa</th>
                            <th>Estado</th>
                            <th>Preparación PILA</th>
                            <th class="text-end">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in clientQueue" :key="c.id">
                            <td data-label="Documento">
                                <span class="cdh-mono">{{ c.document_type }} {{ c.document_number }}</span>
                            </td>
                            <td data-label="Afiliado">
                                <button
                                    type="button"
                                    class="btn btn-link p-0 text-start fw-semibold text-decoration-none"
                                    @click="openClientInLookup(c)"
                                >
                                    {{ c.full_name }}
                                </button>
                            </td>
                            <td data-label="Empresa">{{ c.company_name || '—' }}</td>
                            <td data-label="Estado">
                                <span
                                    class="cdh-badge"
                                    :class="c.linked ? 'cdh-badge--success' : 'cdh-badge--neutral'"
                                >
                                    {{ c.linked ? `Vinculado (#${c.samuel_id})` : 'Sin vincular' }}
                                </span>
                            </td>
                            <td data-label="Preparación PILA" style="min-width: 150px">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="progress flex-grow-1" style="height: 6px">
                                        <div
                                            class="progress-bar"
                                            :class="c.ready ? 'bg-success' : 'bg-warning'"
                                            :style="{ width: `${c.completion_pct}%` }"
                                        />
                                    </div>
                                    <span class="small">{{ c.completion_pct }}%</span>
                                </div>
                            </td>
                            <td data-label="Acción" class="text-end">
                                <button
                                    type="button"
                                    class="cdh-link btn btn-link btn-sm p-0 text-decoration-none"
                                    @click="openClientInLookup(c)"
                                >
                                    Ver 360° →
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ==================== TAB 3: RECAUDO Y PAGOS ==================== -->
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

        <!-- ==================== TAB 5: INCAPACIDADES Y MORA ==================== -->
        <section v-else-if="activeTab === 'incapacidades'" class="d-flex flex-column gap-3">
            <article class="cdh-card">
                <header class="cdh-card__header d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h3 class="cdh-card__title mb-0">Afiliados sin recaudo (Mora)</h3>
                        <p class="cdh-card__subtitle mb-0">
                            Selecciona un periodo para listar automáticamente y filtrar al vuelo.
                        </p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <input
                            v-if="delinquentRows.length > 0"
                            v-model="delinquentSearch"
                            type="search"
                            class="form-control form-control-sm"
                            style="width: 210px"
                            placeholder="Filtrar nombre, cédula o empresa…"
                        />
                        <select v-model="delinquentPeriod" class="form-select form-select-sm" style="width: 160px">
                            <option value="">Periodo…</option>
                            <option v-for="p in catalogs.periods ?? []" :key="p.id" :value="p.id">{{ p.label }}</option>
                        </select>
                    </div>
                </header>
                <div class="cdh-card__body small">
                    <AppLoading v-if="delinquentLoading" label="Consultando mora del periodo..." />
                    <div v-else-if="filteredDelinquentRows.length > 0" class="cdh-table-wrap" style="max-height: 280px; overflow-y: auto">
                        <table class="cdh-table">
                            <thead>
                                <tr>
                                    <th>Afiliado</th>
                                    <th>Documento</th>
                                    <th>Empresa</th>
                                    <th class="text-end">Cuota</th>
                                    <th class="text-end">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(d, idx) in filteredDelinquentRows.slice(0, 50)" :key="idx">
                                    <td data-label="Afiliado" class="fw-semibold">{{ formatDelinquentName(d) }}</td>
                                    <td data-label="Documento" class="cdh-mono">{{ d.afda_numeroidentificacion || d.identificacion || '—' }}</td>
                                    <td data-label="Empresa">{{ d.empplanilla || '—' }}</td>
                                    <td data-label="Cuota" class="text-end">
                                        {{ d.v_cuenta ? `$${Number(d.v_cuenta).toLocaleString('es-CO')}` : '—' }}
                                    </td>
                                    <td data-label="Acción" class="text-end">
                                        <button
                                            type="button"
                                            class="btn btn-link btn-sm p-0 text-decoration-none"
                                            @click="openDelinquentInLookup(d)"
                                        >
                                            Ver 360° →
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="text-body-secondary mb-0">
                        {{ delinquentPeriod ? 'Sin afiliados pendientes de recaudo con ese filtro.' : 'Selecciona un periodo arriba para ver la cartera pendiente.' }}
                    </p>
                </div>
            </article>

            <SamuelIncapacidadesPanel
                :can-operate="canOperate"
                :incapacity-types="catalogs.domain_6 ?? []"
                :external-causes="catalogs.domain_24 ?? []"
                :incapacity-statuses="catalogs.domain_25 ?? []"
            />
        </section>

        <!-- ==================== TAB 6: CONFIGURACION Y MAPEOS ==================== -->
        <section v-else-if="activeTab === 'parametrizacion'">
            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <article class="cdh-card h-100">
                        <header class="cdh-card__header d-flex align-items-center justify-content-between">
                            <div>
                                <h3 class="cdh-card__title mb-0">Conexión y Catálogos</h3>
                                <p class="cdh-card__subtitle mb-0">
                                    Credenciales cifradas y actualización de catálogos oficiales.
                                </p>
                            </div>
                            <span
                                v-if="overview"
                                class="cdh-badge"
                                :class="overview.connection.configured ? 'cdh-badge--success' : 'cdh-badge--warning'"
                            >
                                {{ overview.connection.configured ? 'Configurada' : 'Pendiente' }}
                            </span>
                        </header>
                        <div class="cdh-card__body small">
                            <form class="row g-2" @submit.prevent="saveSettings">
                                <div class="col-12">
                                    <label class="cdh-form-label">URL base</label>
                                    <input
                                        v-model="settingsForm.base_url"
                                        type="url"
                                        class="form-control form-control-sm"
                                        :disabled="!canManage"
                                    />
                                </div>
                                <div class="col-md-6">
                                    <label class="cdh-form-label">
                                        Usuario
                                        <span v-if="overview?.connection.username_masked" class="text-body-secondary">
                                            ({{ overview.connection.username_masked }})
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
                                    <label class="cdh-form-label">Clave</label>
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
                                        Probar conexión
                                    </AppButton>
                                    <AppButton
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        :loading="syncingCatalogs"
                                        @click="runCatalogSync"
                                    >
                                        Actualizar catálogos ({{ overview?.catalogs.total_items ?? 0 }})
                                    </AppButton>
                                </div>
                            </form>

                            <AppAlert v-if="connectionTestError" variant="danger" class="mt-3 mb-0">
                                {{ connectionTestError }}
                            </AppAlert>

                            <div v-if="connectionTestResult?.ok" class="alert alert-success mt-3 mb-0">
                                <div class="fw-semibold">
                                    {{ connectionTestResult.aliado.razon_social }} ({{ connectionTestResult.latency_ms }} ms)
                                </div>
                                <div>
                                    Aliada #{{ connectionTestResult.session.aliada_id }} ·
                                    Prefijo: <strong>{{ connectionTestResult.aliado.prefijo_recibo || 'RC' }}</strong> ·
                                    Confirmación recibo:
                                    <strong>{{ connectionTestResult.aliado.requiere_confirmacion_pago ? 'SÍ' : 'NO' }}</strong>
                                </div>
                            </div>

                            <div v-if="syncResult" class="alert alert-info mt-3 mb-0">
                                <strong>Catálogos actualizados:</strong> {{ syncResult.total_items }} registros.
                            </div>
                        </div>
                    </article>
                </div>

                <div class="col-12 col-lg-6">
                    <article class="cdh-card h-100">
                        <header class="cdh-card__header">
                            <h3 class="cdh-card__title mb-0">Equivalencias de Empresas y Entidades</h3>
                            <p class="cdh-card__subtitle mb-0">Vincula empresas y entidades locales con sus códigos oficiales.</p>
                        </header>
                        <div class="cdh-card__body small">
                            <form v-if="canManage && mappingsData" class="row g-2 mb-3" @submit.prevent="saveMapping">
                                <div class="col-md-4">
                                    <select v-model="mappingForm.local_type" class="form-select form-select-sm">
                                        <option value="company">Empresa</option>
                                        <option value="social_security_entity">Entidad SS</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <select v-model="mappingForm.samuel_entity" class="form-select form-select-sm">
                                        <template v-if="mappingForm.local_type === 'company'">
                                            <option value="empresa_planilla">Empresa Planilla</option>
                                            <option value="tercero_cliente">Tercero Cliente</option>
                                        </template>
                                        <template v-else>
                                            <option value="eps">EPS</option>
                                            <option value="arl">ARL</option>
                                            <option value="ccf">CCF</option>
                                            <option value="afp">AFP</option>
                                        </template>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <select v-model="mappingForm.local_id" class="form-select form-select-sm">
                                        <option value="">Registro local…</option>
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
                                        <option value="">Equivalencia oficial…</option>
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
                            <div v-else-if="mappingsData && mappingsData.mappings.length > 0" class="cdh-table-wrap" style="max-height: 220px; overflow-y: auto">
                                <table class="cdh-table">
                                    <thead>
                                        <tr>
                                            <th>Origen DH</th>
                                            <th>Equivalencia</th>
                                            <th />
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="m in mappingsData.mappings" :key="m.id">
                                            <td data-label="Origen DH">{{ m.local_type }} #{{ m.local_id }}</td>
                                            <td data-label="Equivalencia">{{ m.samuel_entity }}: {{ m.samuel_label || m.samuel_id }}</td>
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
                    </article>
                </div>

                <!-- Operational Audit Log -->
                <div class="col-12">
                    <article class="cdh-card">
                        <header class="cdh-card__header">
                            <h3 class="cdh-card__title mb-0">Bitácora de operaciones recientes</h3>
                        </header>
                        <div class="cdh-table-wrap border-0 rounded-0">
                            <table class="cdh-table">
                                <thead>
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
                                        <td data-label="Operación" class="cdh-mono">{{ log.operation }}</td>
                                        <td data-label="Método">{{ log.http_method }}</td>
                                        <td data-label="Estado">
                                            <span
                                                class="cdh-badge"
                                                :class="log.status === 'success' ? 'cdh-badge--success' : 'cdh-badge--danger'"
                                            >
                                                {{ log.status }} ({{ log.http_status ?? '—' }})
                                            </span>
                                        </td>
                                        <td data-label="Latencia">{{ log.latency_ms ?? 0 }} ms</td>
                                        <td data-label="Usuario">{{ log.user_name || 'Sistema' }}</td>
                                        <td data-label="Fecha" class="text-body-secondary">{{ log.created_at || '—' }}</td>
                                    </tr>
                                    <tr v-if="(overview?.recent_logs ?? []).length === 0">
                                        <td colspan="6" class="text-center text-body-secondary py-3">
                                            Sin registros recientes.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </article>
                </div>
            </div>
        </section>
    </section>
</template>

<style scoped>
.samuel-suggestions {
    position: absolute;
    left: 0.25rem;
    right: 0.25rem;
    top: calc(100% + 2px);
    z-index: 1050;
    background: var(--cdh-surface, #fff);
    border: 1px solid var(--cdh-border, #e2e8f0);
    border-radius: 0.5rem;
    max-height: 280px;
    overflow-y: auto;
}

.samuel-suggestions__item {
    width: 100%;
    border: 0;
    background: transparent;
    padding: 0.55rem 0.75rem;
    text-align: left;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    border-bottom: 1px solid var(--cdh-border, #f1f5f9);
    cursor: pointer;
}

.samuel-suggestions__item:last-child {
    border-bottom: 0;
}

.samuel-suggestions__item:hover {
    background: var(--cdh-surface-subtle, #f8fafc);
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
