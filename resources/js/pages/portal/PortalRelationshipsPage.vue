<script setup lang="ts">
import { onMounted, ref } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { fecha } from '@/composables/useFormatters';
import { a05 } from '@/services/a05';
import { ApiError } from '@/services/http';

import type { PortalAffiliation, PortalRelationship } from '@/types/api';

/**
 * Mis relaciones y afiliaciones.
 *
 * §45: reutiliza la representación de A02, pero por una consulta con propiedad. No se
 * llama a un endpoint interno ni se concede un permiso interno para verlo: la propiedad
 * sustituye al permiso, y por eso no aparecen notas internas ni otros clientes.
 */

const relaciones = ref<PortalRelationship[]>([]);
const afiliaciones = ref<PortalAffiliation[]>([]);
const cargando = ref(true);
const errorMessage = ref<string | null>(null);

onMounted(async () => {
    try {
        const payload = await a05.portal.relationships();

        relaciones.value = payload.relationships;
        afiliaciones.value = payload.affiliations;
    } catch (e) {
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudieron cargar sus relaciones.';
    } finally {
        cargando.value = false;
    }
});
function affiliationLabel(type: string): string {
    return {
        EPS: 'EPS (Salud)',
        AFP: 'AFP (Pensión)',
        ARL: 'ARL (Riesgos laborales)',
        CCF: 'Caja de Compensación Familiar',
    }[type] ?? type;
}
</script>

<template>
    <div>
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Mis empresas y afiliaciones</h1>
                <p class="cdh-page-header__subtitle">
                    Vínculos laborales y entidades de seguridad social registrados en su perfil.
                </p>
            </div>
        </header>

        <AppAlert v-if="errorMessage" variant="danger" :message="errorMessage" class="mb-3" />
        <AppLoading v-if="cargando" label="Cargando información…" />

        <div v-else-if="!errorMessage" class="cdh-stack-4">
            <section class="cdh-card">
                <div class="cdh-card__header">
                    <h2 class="cdh-card__title">Empresas</h2>
                </div>
                <div v-if="relaciones.length === 0" class="cdh-card__body">
                    <AppEmptyState title="Sin relaciones" description="No hay empresas registradas." />
                </div>
                <div v-else class="cdh-table-wrap border-0">
                    <table class="cdh-table">
                        <caption class="cdh-visually-hidden">Relaciones con empresas</caption>
                        <thead>
                            <tr>
                                <th scope="col">Empresa</th>
                                <th scope="col">NIT</th>
                                <th scope="col">Cargo</th>
                                <th scope="col">Desde</th>
                                <th scope="col">Estado / Hasta</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in relaciones" :key="r.id">
                                <td data-label="Empresa" class="fw-semibold">{{ r.company_name ?? '—' }}</td>
                                <td data-label="NIT" class="cdh-table__numeric">{{ r.company_tax_id_label ?? r.company_tax_id ?? '—' }}</td>
                                <td data-label="Cargo">{{ r.job_title ?? '—' }}</td>
                                <td data-label="Desde" class="cdh-table__numeric">{{ fecha(r.started_on) }}</td>
                                <td data-label="Estado / Hasta">
                                    <span v-if="!r.ended_on" class="cdh-badge cdh-badge--success">Vigente</span>
                                    <span v-else>{{ fecha(r.ended_on) }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="cdh-card">
                <div class="cdh-card__header">
                    <h2 class="cdh-card__title">Afiliaciones</h2>
                </div>
                <div v-if="afiliaciones.length === 0" class="cdh-card__body">
                    <AppEmptyState
                        title="Sin afiliaciones"
                        description="No hay afiliaciones registradas."
                    />
                </div>
                <div v-else class="cdh-table-wrap border-0">
                    <table class="cdh-table">
                        <caption class="cdh-visually-hidden">Afiliaciones</caption>
                        <thead>
                            <tr>
                                <th scope="col">Tipo</th>
                                <th scope="col">Entidad</th>
                                <th scope="col">Desde</th>
                                <th scope="col">Estado / Hasta</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="a in afiliaciones" :key="a.id">
                                <td data-label="Tipo" class="fw-semibold">{{ affiliationLabel(a.type) }}</td>
                                <td data-label="Entidad">{{ a.entity_name ?? '—' }}</td>
                                <td data-label="Desde" class="cdh-table__numeric">{{ fecha(a.started_on) }}</td>
                                <td data-label="Estado / Hasta">
                                    <span v-if="!a.ended_on" class="cdh-badge cdh-badge--success">Vigente</span>
                                    <span v-else>{{ fecha(a.ended_on) }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</template>