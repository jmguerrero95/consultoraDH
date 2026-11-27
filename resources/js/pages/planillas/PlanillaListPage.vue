<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import FilterBar from '@/components/ui/FilterBar.vue';
import { useDebouncedRef } from '@/composables/useDebouncedRef';
import { etiquetaMes, pesos } from '@/composables/useFormatters';
import { useAuthStore } from '@/stores/auth';
import { a05 } from '@/services/a05';
import { businessApi } from '@/services/api';
import { ApiError } from '@/services/http';

import type { PlanillaSummary, VocabularyOption } from '@/types/api';

/**
 * La lista de planillas.
 *
 * Filtros por periodo, empresa, operador, estado y una búsqueda sobre la referencia
 * o el número. La lista dice cuál es el filtro aplicado, no cuál se tisgó al elegir
 * otra pestaña.
 *
 * §27: los números que se muestran (total liquidado, número de personas) los calcula
 * el servidor. Esta pantalla no suma nada.
 */

const auth = useAuthStore();

const rows = ref<PlanillaSummary[]>([]);
const loading = ref(true);
const errorMessage = ref<string | null>(null);

const search = ref('');
const periodId = ref('');
const companyId = ref('');
const operator = ref('');
const status = ref('');

const periods = ref<{ id: number; period_month: string }[]>([]);
const companies = ref<{ id: number; legal_name: string }[]>([]);
const operators = ref<VocabularyOption[]>([]);
const statuses = ref<VocabularyOption[]>([]);

const settledSearch = useDebouncedRef(search, 300);

/** Guards against a slow list overwriting a newer one after a second submit. */
let requestId = 0;
let inFlight: AbortController | null = null;

async function cargar(): Promise<void> {
    const current = ++requestId;

    inFlight?.abort();
    const controller = new AbortController();
    inFlight = controller;

    loading.value = true;
    errorMessage.value = null;

    try {
        const respuesta = await a05.planillas.list({
            search: settledSearch.value || undefined,
            period_id: periodId.value || undefined,
            company_id: companyId.value || undefined,
            operator: operator.value || undefined,
            status: status.value || undefined,
        }, controller.signal);

        if (current !== requestId) {
            return;
        }

        rows.value = respuesta.data;
    } catch (e) {
        if (e instanceof DOMException && e.name === 'AbortError') {
            return;
        }

        if (current !== requestId) {
            return;
        }

        // §60: un error no es una lista vacía. Se distingue, no se traga la excepción
        // y se muestra "no hay planillas" cuando lo que ocurrió fue otra cosa.
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudieron cargar las planillas.';
    } finally {
        if (current === requestId) {
            loading.value = false;
            inFlight = null;
        }
    }
}

/**
 * The filters and the list are independent requests.
 *
 * They used to be awaited one after the other, so the list could not start until
 * the vocabulary had arrived even though it does not use it. Both are sent now,
 * and neither failure hides the other: an empty operator select does not mean
 * there are no planillas.
 */
onMounted(() => {
    void cargarVocabulario();
    void cargar();
});

async function cargarVocabulario(): Promise<void> {
    try {
        const [vocabulario, listaPeriodos, listaEmpresas] = await Promise.all([
            a05.planillas.vocabulary(),
            businessApi.periods.list().catch(() => null),
            businessApi.companies.list().catch(() => null),
        ]);

        operators.value = vocabulario.operators;
        statuses.value = vocabulario.statuses;
        periods.value = (listaPeriodos?.items ?? []) as { id: number; period_month: string }[];
        companies.value = (listaEmpresas?.companies ?? []) as { id: number; legal_name: string }[];
    } catch {
        errorMessage.value = 'No se pudo cargar el vocabulario de planillas.';
    }
}

onBeforeUnmount(() => {
    inFlight?.abort();
});

const hayFiltros = computed(
    () =>
        search.value !== '' ||
        periodId.value !== '' ||
        companyId.value !== '' ||
        operator.value !== '' ||
        status.value !== '',
);

const secondaryFilterCount = computed(
    () =>
        (periodId.value !== '' ? 1 : 0) +
        (companyId.value !== '' ? 1 : 0) +
        (operator.value !== '' ? 1 : 0) +
        (status.value !== '' ? 1 : 0),
);

function limpiarFiltros(): void {
    search.value = '';
    periodId.value = '';
    companyId.value = '';
    operator.value = '';
    status.value = '';
    void cargar();
}

function statusBadge(value: string): string {
    return {
        draft: 'cdh-badge--neutral',
        ready: 'cdh-badge--info',
        submitted: 'cdh-badge--warning',
        paid: 'cdh-badge--success',
        cancelled: 'cdh-badge--danger',
    }[value] ?? 'cdh-badge--neutral';
}
</script>

<template>
    <div>
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Planillas</h1>
                <p class="cdh-page-header__subtitle">
                    Liquidación mensual de aportes de seguridad social por empresa.
                </p>
            </div>

            <AppButton
                v-if="auth.can('planillas.create')"
                icon="bi-plus-lg"
                to="/planillas/nueva"
            >
                Generar planilla
            </AppButton>
        </header>

        <AppAlert v-if="errorMessage" variant="danger" :message="errorMessage" class="mb-3" />

        <form @submit.prevent="cargar">
            <FilterBar
                label="Filtrar planillas"
                :active-count="secondaryFilterCount"
                :has-filters="hayFiltros"
                @clear="limpiarFiltros"
            >
                <template #search>
                    <label class="cdh-form-label" for="buscar">Referencia o número</label>
                    <input
                        id="buscar"
                        v-model="search"
                        type="search"
                        class="form-control form-control-sm"
                        placeholder="Buscar por referencia o número…"
                    />
                </template>

                <div class="cdh-filters__field">
                    <label class="cdh-form-label" for="periodo">Periodo</label>
                    <select id="periodo" v-model="periodId" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option v-for="p in periods" :key="p.id" :value="p.id">
                            {{ etiquetaMes(p.period_month.slice(0, 7)) }}
                        </option>
                    </select>
                </div>

                <div class="cdh-filters__field">
                    <label class="cdh-form-label" for="empresa">Empresa</label>
                    <select id="empresa" v-model="companyId" class="form-select form-select-sm">
                        <option value="">Todas</option>
                        <option v-for="c in companies" :key="c.id" :value="c.id">
                            {{ c.legal_name }}
                        </option>
                    </select>
                </div>

                <div class="cdh-filters__field">
                    <label class="cdh-form-label" for="operador">Operador</label>
                    <select id="operador" v-model="operator" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option v-for="o in operators" :key="o.value" :value="o.value">
                            {{ o.label }}
                        </option>
                    </select>
                </div>

                <div class="cdh-filters__field">
                    <label class="cdh-form-label" for="estado">Estado</label>
                    <select id="estado" v-model="status" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option v-for="s in statuses" :key="s.value" :value="s.value">
                            {{ s.label }}
                        </option>
                    </select>
                </div>

                <div class="cdh-filters__field">
                    <AppButton type="submit" variant="primary" size="sm" :loading="loading">
                        Aplicar
                    </AppButton>
                </div>
            </FilterBar>
        </form>

        <AppLoading v-if="loading" label="Cargando planillas…" />

        <AppEmptyState
            v-else-if="!errorMessage && rows.length === 0"
            title="Sin planillas"
            description="No hay planillas que coincidan con los filtros aplicados."
            icon="bi-table"
            :action-label="hayFiltros ? 'Limpiar filtros' : auth.can('planillas.create') ? 'Generar planilla' : null"
            :action-to="hayFiltros ? null : '/planillas/nueva'"
            @action="hayFiltros ? limpiarFiltros() : undefined"
        />

        <div v-else-if="rows.length > 0" class="cdh-table-wrap">
            <table class="cdh-table">
                <caption class="cdh-visually-hidden">Planillas</caption>
                <thead>
                    <tr>
                        <th scope="col">Empresa</th>
                        <th scope="col">Periodo</th>
                        <th scope="col">Operador</th>
                        <th scope="col">Referencia</th>
                        <th scope="col">Estado</th>
                        <th scope="col" class="text-end">Personas</th>
                        <th scope="col" class="text-end">Total liquidado</th>
                        <th scope="col"><span class="cdh-visually-hidden">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="fila in rows" :key="fila.id">
                        <td data-label="Empresa">
                            <RouterLink :to="`/planillas/${fila.id}`" class="cdh-table__link">
                                {{ fila.company_name }}
                            </RouterLink>
                        </td>
                        <td data-label="Periodo">
                            {{ fila.period_month ? etiquetaMes(fila.period_month.slice(0, 7)) : '—' }}
                        </td>
                        <td data-label="Operador">{{ fila.operator_label ?? '—' }}</td>
                        <td data-label="Referencia">
                            <span v-if="fila.reference" class="cdh-mono">{{ fila.reference }}</span>
                            <span v-else-if="fila.sheet_number" class="cdh-mono">{{ fila.sheet_number }}</span>
                            <span v-else class="cdh-text-muted">—</span>
                        </td>
                        <td data-label="Estado">
                            <span class="cdh-badge" :class="statusBadge(fila.status ?? '')">
                                {{ fila.status_label }}
                            </span>
                        </td>
                        <td data-label="Personas" class="text-end cdh-table__numeric">
                            {{ fila.included_line_count }}
                        </td>
                        <td data-label="Total liquidado" class="text-end cdh-table__numeric">
                            ${{ pesos(fila.total_liquidated_cop) }}
                        </td>
                        <td data-label="Acciones" class="cdh-table__actions">
                            <RouterLink :to="`/planillas/${fila.id}`" class="cdh-link">
                                Ver planilla
                            </RouterLink>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>