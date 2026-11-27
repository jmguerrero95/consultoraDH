<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { pesos } from '@/composables/useFormatters';
import { api } from '@/services/api';
import { ApiError } from '@/services/http';
import { useAuthStore } from '@/stores/auth';

import type { DashboardPayload, ServiceCheck } from '@/types/api';

const auth = useAuthStore();

/**
 * Whether the payments screen is reachable for this account.
 *
 * §41. The financial section is shown to anybody who may read the portfolio, but one of its
 * cards pointed at `/payments`, whose own guard requires `payments.view`. A receivables-only
 * role was given a link that led straight to a red "forbidden" screen, which teaches
 * people that the dashboard lies. The card is rendered as a plain stat instead.
 */
const puedeVerPagos = computed(() => auth.can('payments.view'));
const puedeVerEstado = computed(() => auth.can('settings.view'));

interface QuickAction {
    label: string;
    description: string;
    icon: string;
    tone: 'primary' | 'success' | 'warning';
    to: { name: string };
}

const quickActions = computed<QuickAction[]>(() => {
    const items: QuickAction[] = [];

    if (auth.can('clients.create')) {
        items.push({
            label: 'Nuevo cliente',
            description: 'Registrar persona y datos de contacto',
            icon: 'bi-person-plus',
            tone: 'primary',
            to: { name: 'clients.create' },
        });
    } else if (auth.can('clients.view')) {
        items.push({
            label: 'Directorio de clientes',
            description: 'Buscar fichas y afiliaciones',
            icon: 'bi-people',
            tone: 'primary',
            to: { name: 'clients' },
        });
    }

    if (auth.can('payments.view')) {
        items.push({
            label: 'Pagos y conciliación',
            description: 'Registrar o aplicar pagos recibidos',
            icon: 'bi-cash-coin',
            tone: 'success',
            to: { name: 'payments' },
        });
    }

    if (auth.can('receivables.view')) {
        items.push({
            label: 'Revisar cartera',
            description: 'Saldos pendientes y vencimientos',
            icon: 'bi-wallet2',
            tone: 'warning',
            to: { name: 'receivables' },
        });
    }

    if (auth.can('ai.use')) {
        items.push({
            label: 'Asistente IA',
            description: 'Consultar datos o generar informes',
            icon: 'bi-stars',
            tone: 'primary',
            to: { name: 'asistente' },
        });
    } else if (auth.can('tasks.view') || auth.can('novelties.view')) {
        items.push({
            label: 'Operación diaria',
            description: 'Tareas, novedades y calendario',
            icon: 'bi-check2-square',
            tone: 'primary',
            to: { name: 'operacion' },
        });
    }

    return items.slice(0, 4);
});

/**
 * A01 dashboard.
 *
 * Shows what is genuinely known: who is signed in, which role it holds, the
 * running configuration, and whether PostgreSQL and Redis answer. It invents no
 * business figures, because none exist yet.
 */
const data = ref<DashboardPayload | null>(null);
const loading = ref(true);
const error = ref<string | null>(null);

function badgeFor(check: ServiceCheck): { variant: 'success' | 'danger'; label: string } {
    return check.status === 'operational'
        ? { variant: 'success', label: 'Operativo' }
        : { variant: 'danger', label: 'No disponible' };
}

async function load(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        data.value = await api.dashboard();
    } catch (caught) {
        error.value =
            caught instanceof ApiError
                ? caught.message
                : 'No fue posible cargar la información del sistema.';
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div>
        <div class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">
                    {{ data ? `Hola, ${data.greeting.first_name}` : 'Inicio' }}
                </h1>
                <p class="cdh-page-header__subtitle">
                    {{ data?.greeting.date ?? 'Resumen del estado de la plataforma' }}
                </p>
            </div>

            <button type="button" class="cdh-btn cdh-btn--secondary btn btn-sm" @click="load">
                <i class="bi bi-arrow-clockwise" aria-hidden="true" />
                <span>Actualizar</span>
            </button>
        </div>

        <AppLoading v-if="loading" label="Cargando información del sistema…" />

        <AppAlert v-else-if="error" variant="danger" title="No se pudo cargar el resumen">
            {{ error }}
        </AppAlert>

        <div v-else-if="data" class="cdh-stack-5">
            <!-- Accesos rápidos del día (según permisos reales). -->
            <section v-if="quickActions.length > 0" aria-labelledby="quick-actions-heading">
                <h2 id="quick-actions-heading" class="cdh-visually-hidden">Accesos rápidos</h2>

                <div class="cdh-quick-actions">
                    <RouterLink
                        v-for="action in quickActions"
                        :key="action.label"
                        :to="action.to"
                        class="cdh-quick-action"
                    >
                        <span
                            class="cdh-quick-action__icon"
                            :class="{
                                'cdh-quick-action__icon--success': action.tone === 'success',
                                'cdh-quick-action__icon--warning': action.tone === 'warning',
                            }"
                            aria-hidden="true"
                        >
                            <i class="bi" :class="action.icon" />
                        </span>
                        <span class="cdh-quick-action__body">
                            <span class="cdh-quick-action__title">{{ action.label }}</span>
                            <span class="cdh-quick-action__desc">{{ action.description }}</span>
                        </span>
                        <i class="bi bi-arrow-right cdh-quick-action__arrow" aria-hidden="true" />
                    </RouterLink>
                </div>
            </section>

            <!-- Posición financiera primero: es la vista prioritaria de oficina. -->
            <section
                v-if="data.portfolio.financial"
                class="cdh-card"
                aria-labelledby="financial-heading"
            >
                <div class="cdh-card__header">
                    <div>
                        <h2 id="financial-heading" class="cdh-card__title">Posición financiera</h2>
                        <p class="cdh-card__subtitle">
                            Saldos calculados en tiempo real sobre obligaciones y pagos registrados.
                        </p>
                    </div>
                </div>

                <div class="cdh-card__body">
                    <div class="cdh-grid-stats">
                        <RouterLink
                            :to="{ name: 'receivables' }"
                            class="cdh-stat cdh-stat--link"
                            aria-label="Ver la cartera"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-cash-stack" aria-hidden="true" />
                                <span>Saldo por cobrar</span>
                            </p>
                            <p class="cdh-stat__value">
                                ${{ pesos(data.portfolio.financial.outstanding_balance_cop) }}
                            </p>
                            <p class="cdh-stat__hint">
                                {{ data.portfolio.financial.clients_with_debt }} clientes con saldo
                            </p>
                        </RouterLink>

                        <RouterLink
                            :to="{ name: 'receivables' }"
                            class="cdh-stat cdh-stat--link"
                            :class="{ 'cdh-stat--danger': data.portfolio.financial.overdue_balance_cop > 0 }"
                            aria-label="Ver la cartera vencida"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-exclamation-triangle" aria-hidden="true" />
                                <span>Vencido</span>
                            </p>
                            <p
                                class="cdh-stat__value"
                                :class="{ 'cdh-danger': data.portfolio.financial.overdue_balance_cop > 0 }"
                            >
                                ${{ pesos(data.portfolio.financial.overdue_balance_cop) }}
                            </p>
                            <p class="cdh-stat__hint">Obligaciones que ya pasaron su vencimiento</p>
                        </RouterLink>

                        <RouterLink
                            v-if="puedeVerPagos"
                            :to="{ name: 'payments' }"
                            class="cdh-stat cdh-stat--link cdh-stat--success"
                            aria-label="Ver los pagos"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-wallet2" aria-hidden="true" />
                                <span>Recibido</span>
                            </p>
                            <p class="cdh-stat__value">
                                ${{ pesos(data.portfolio.financial.total_received_cop) }}
                            </p>
                            <p class="cdh-stat__hint">
                                Dinero que ha llegado, aplicado o sin aplicar
                            </p>
                        </RouterLink>

                        <article v-else class="cdh-stat cdh-stat--success">
                            <p class="cdh-stat__label">
                                <i class="bi bi-wallet2" aria-hidden="true" />
                                <span>Recibido</span>
                            </p>
                            <p class="cdh-stat__value">
                                ${{ pesos(data.portfolio.financial.total_received_cop) }}
                            </p>
                            <p class="cdh-stat__hint">Dinero que ha llegado</p>
                        </article>

                        <article class="cdh-stat">
                            <p class="cdh-stat__label">
                                <i class="bi bi-check2-circle" aria-hidden="true" />
                                <span>Aplicado a obligaciones</span>
                            </p>
                            <p class="cdh-stat__value">
                                ${{ pesos(data.portfolio.financial.total_applied_cop) }}
                            </p>
                            <p class="cdh-stat__hint">
                                {{ data.portfolio.financial.payments_requiring_reconciliation }} pagos por conciliar
                            </p>
                        </article>

                        <article
                            class="cdh-stat"
                            :class="{ 'cdh-stat--warning': data.portfolio.financial.unallocated_credit_cop > 0 }"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-hourglass-split" aria-hidden="true" />
                                <span>Anticipos sin aplicar</span>
                            </p>
                            <p class="cdh-stat__value">
                                ${{ pesos(data.portfolio.financial.unallocated_credit_cop) }}
                            </p>
                            <p class="cdh-stat__hint">
                                Dinero recibido pendiente de asignar a una deuda
                            </p>
                        </article>
                    </div>
                </div>
            </section>

            <!-- Portafolio de clientes, empresas y afiliaciones. -->
            <section
                v-if="data.portfolio.visible && data.portfolio.counts"
                class="cdh-card"
                aria-labelledby="portfolio-heading"
            >
                <div class="cdh-card__header">
                    <div>
                        <h2 id="portfolio-heading" class="cdh-card__title">Portafolio</h2>
                        <p class="cdh-card__subtitle">
                            Cifras calculadas sobre los registros activos actuales.
                        </p>
                    </div>
                </div>

                <div class="cdh-card__body">
                    <div class="cdh-grid-stats">
                        <RouterLink
                            v-if="data.portfolio.counts.active_clients !== undefined"
                            :to="{ name: 'clients' }"
                            class="cdh-stat cdh-stat--link"
                            aria-label="Ver clientes"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-people" aria-hidden="true" />
                                <span>Clientes activos</span>
                            </p>
                            <p class="cdh-stat__value">{{ data.portfolio.counts.active_clients }}</p>
                            <p v-if="data.portfolio.counts.inactive_clients !== undefined" class="cdh-stat__hint">
                                {{ data.portfolio.counts.inactive_clients }} inactivos
                            </p>
                        </RouterLink>

                        <RouterLink
                            v-if="data.portfolio.counts.active_companies !== undefined"
                            :to="{ name: 'companies' }"
                            class="cdh-stat cdh-stat--link"
                            aria-label="Ver empresas"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-building" aria-hidden="true" />
                                <span>Empresas activas</span>
                            </p>
                            <p class="cdh-stat__value">{{ data.portfolio.counts.active_companies }}</p>
                            <p v-if="data.portfolio.counts.catalogue_entities !== undefined" class="cdh-stat__hint">
                                {{ data.portfolio.counts.catalogue_entities }} entidades de seguridad social
                            </p>
                        </RouterLink>

                        <article v-if="data.portfolio.counts.active_relationships !== undefined" class="cdh-stat">
                            <p class="cdh-stat__label">
                                <i class="bi bi-briefcase" aria-hidden="true" />
                                <span>Relaciones activas</span>
                            </p>
                            <p class="cdh-stat__value">{{ data.portfolio.counts.active_relationships }}</p>
                            <p class="cdh-stat__hint">
                                {{ data.portfolio.multiple_companies ?? 0 }} con más de una empresa
                            </p>
                        </article>

                        <article v-if="data.portfolio.counts.active_affiliations !== undefined" class="cdh-stat">
                            <p class="cdh-stat__label">
                                <i class="bi bi-hospital" aria-hidden="true" />
                                <span>Afiliaciones activas</span>
                            </p>
                            <p class="cdh-stat__value">{{ data.portfolio.counts.active_affiliations }}</p>
                            <p class="cdh-stat__hint">EPS, AFP, ARL y Cajas</p>
                        </article>

                        <article
                            v-if="data.portfolio.counts.data_quality_issues !== undefined"
                            class="cdh-stat"
                            :class="{ 'cdh-stat--warning': data.portfolio.counts.data_quality_issues > 0 }"
                        >
                            <p class="cdh-stat__label">
                                <i class="bi bi-exclamation-triangle" aria-hidden="true" />
                                <span>Alertas de calidad</span>
                            </p>
                            <p class="cdh-stat__value">
                                {{ data.portfolio.counts.data_quality_issues }}
                            </p>
                            <p
                                v-if="data.portfolio.counts.data_quality_warnings !== undefined"
                                class="cdh-stat__hint"
                            >
                                {{ data.portfolio.counts.data_quality_warnings }} advertencias
                            </p>
                        </article>
                    </div>
                </div>
            </section>

            <!-- Información secundaria de sesión y estado (discreta al final). -->
            <div class="cdh-grid-2">
                <section class="cdh-card" aria-labelledby="summary-heading">
                    <div class="cdh-card__header">
                        <h2 id="summary-heading" class="cdh-card__title">Tu sesión</h2>
                        <RouterLink :to="{ name: 'profile' }" class="cdh-link cdh-text-sm">
                            Mi perfil
                        </RouterLink>
                    </div>
                    <div class="cdh-card__body">
                        <div class="cdh-status-list">
                            <div class="cdh-status-row">
                                <span class="cdh-status-row__label">Usuario</span>
                                <span class="cdh-status-row__value">{{ data.user.email }}</span>
                            </div>
                            <div class="cdh-status-row">
                                <span class="cdh-status-row__label">Rol</span>
                                <span class="cdh-status-row__value">
                                    {{ data.user.primary_role ?? 'Sin rol' }}
                                    <span class="cdh-badge cdh-badge--info ms-1">
                                        {{ data.user.status === 'active' ? 'Activo' : 'Inactivo' }}
                                    </span>
                                </span>
                            </div>
                            <div class="cdh-status-row">
                                <span class="cdh-status-row__label">Último ingreso</span>
                                <span class="cdh-status-row__value">{{ data.user.last_login_at ?? 'Primer ingreso' }}</span>
                            </div>
                        </div>
                    </div>
                </section>

                <section v-if="puedeVerEstado" class="cdh-card" aria-labelledby="services-heading">
                    <div class="cdh-card__header">
                        <h2 id="services-heading" class="cdh-card__title">Estado del sistema</h2>
                        <RouterLink :to="{ name: 'system-status' }" class="cdh-link cdh-text-sm">
                            Ver diagnóstico
                        </RouterLink>
                    </div>

                    <div class="cdh-card__body">
                        <div class="cdh-status-list">
                            <div class="cdh-status-row">
                                <span class="cdh-status-row__label">Base de datos</span>
                                <span class="cdh-status-row__value">
                                    <span
                                        class="cdh-badge"
                                        :class="`cdh-badge--${badgeFor(data.services.database).variant}`"
                                    >
                                        {{ badgeFor(data.services.database).label }}
                                    </span>
                                </span>
                            </div>

                            <div class="cdh-status-row">
                                <span class="cdh-status-row__label">Caché y colas</span>
                                <span class="cdh-status-row__value">
                                    <span
                                        class="cdh-badge"
                                        :class="`cdh-badge--${badgeFor(data.services.redis).variant}`"
                                    >
                                        {{ badgeFor(data.services.redis).label }}
                                    </span>
                                </span>
                            </div>

                            <div class="cdh-status-row">
                                <span class="cdh-status-row__label">Versión</span>
                                <span class="cdh-status-row__value">
                                    v{{ data.application.version }} · {{ data.application.timezone }}
                                </span>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</template>
