<script setup lang="ts">
import { onMounted, ref } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { fecha, pesos, pesosConSimbolo } from '@/composables/useFormatters';
import { a05 } from '@/services/a05';
import { ApiError } from '@/services/http';

import type { ClientAccountPayload } from '@/types/api';

/**
 * La cuenta del cliente en el portal.
 *
 * §46: estas cifras **son** las de A03. No se recalculan aquí; el endpoint del portal
 * llama al mismo servicio que la pantalla interna de cartera, y por eso las dos no
 * pueden discrepar. Tampoco se guarda ninguna columna de saldo en el cliente (§9.4).
 */

const cuenta = ref<ClientAccountPayload | null>(null);
const cargando = ref(true);
const errorMessage = ref<string | null>(null);

onMounted(async () => {
    try {
        cuenta.value = await a05.portal.financialAccount();
    } catch (e) {
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudo cargar su cuenta.';
    } finally {
        cargando.value = false;
    }
});
</script>

<template>
    <div>
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Mi cuenta</h1>
                <p class="cdh-page-header__subtitle">
                    Estado actualizado de sus obligaciones y pagos registrados.
                </p>
            </div>
        </header>

        <AppAlert v-if="errorMessage" variant="danger" :message="errorMessage" class="mb-3" />
        <AppLoading v-if="cargando" label="Cargando estado de cuenta…" />

        <div v-else-if="cuenta" class="cdh-stack-4">
            <div class="cdh-grid-stats">
                <article class="cdh-stat">
                    <p class="cdh-stat__label">
                        <i class="bi bi-cash-stack" aria-hidden="true" />
                        <span>Saldo pendiente</span>
                    </p>
                    <p class="cdh-stat__value">{{ pesosConSimbolo(cuenta.summary.outstanding_balance_cop) }}</p>
                </article>

                <article
                    class="cdh-stat"
                    :class="{ 'cdh-stat--danger': (cuenta.summary.overdue_balance_cop ?? 0) > 0 }"
                >
                    <p class="cdh-stat__label">
                        <i class="bi bi-exclamation-triangle" aria-hidden="true" />
                        <span>Saldo vencido</span>
                    </p>
                    <p
                        class="cdh-stat__value"
                        :class="{ 'cdh-danger': (cuenta.summary.overdue_balance_cop ?? 0) > 0 }"
                    >
                        {{ pesosConSimbolo(cuenta.summary.overdue_balance_cop) }}
                    </p>
                </article>

                <article
                    class="cdh-stat"
                    :class="{ 'cdh-stat--success': (cuenta.summary.unallocated_credit_cop ?? 0) > 0 }"
                >
                    <p class="cdh-stat__label">
                        <i class="bi bi-wallet2" aria-hidden="true" />
                        <span>Saldo a favor</span>
                    </p>
                    <p class="cdh-stat__value">{{ pesosConSimbolo(cuenta.summary.unallocated_credit_cop) }}</p>
                </article>
            </div>

            <section class="cdh-card">
                <div class="cdh-card__header">
                    <h2 class="cdh-card__title">Detalle por periodo</h2>
                </div>

                <div v-if="(cuenta.obligations ?? []).length === 0" class="cdh-card__body">
                    <AppEmptyState
                        title="Sin obligaciones registradas"
                        description="Cuando existan periodos facturados aparecerán aquí con su detalle."
                        icon="bi-receipt"
                    />
                </div>

                <div v-else class="cdh-table-wrap border-0">
                    <table class="cdh-table">
                        <caption class="cdh-visually-hidden">Obligaciones por periodo</caption>
                        <thead>
                            <tr>
                                <th scope="col">Periodo</th>
                                <th scope="col">Empresa</th>
                                <th scope="col" class="text-end">Valor</th>
                                <th scope="col" class="text-end">Pagado</th>
                                <th scope="col" class="text-end">Saldo</th>
                                <th scope="col">Vence</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="fila in cuenta.obligations ?? []" :key="fila.id">
                                <td data-label="Periodo" class="fw-semibold">{{ fila.period_label ?? fila.period_key ?? '—' }}</td>
                                <td data-label="Empresa">{{ fila.company_name ?? '—' }}</td>
                                <td data-label="Valor" class="text-end cdh-table__numeric">${{ pesos(fila.effective_amount_cop) }}</td>
                                <td data-label="Pagado" class="text-end cdh-table__numeric">${{ pesos(fila.paid_amount_cop) }}</td>
                                <td
                                    data-label="Saldo"
                                    class="text-end cdh-table__numeric fw-semibold"
                                    :class="{ 'cdh-danger': fila.balance_cop > 0 }"
                                >
                                    ${{ pesos(fila.balance_cop) }}
                                </td>
                                <td data-label="Vence" class="cdh-table__numeric">{{ fecha(fila.due_on) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</template>