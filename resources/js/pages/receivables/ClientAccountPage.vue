<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { onBeforeRouteUpdate } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { etiquetaMes, fecha, pesos } from '@/composables/useFormatters';
import { useContextualSuggestion } from '@/composables/useContextualSuggestion';
import SuggestionHint from '@/components/assistant/SuggestionHint.vue';
import { businessApi } from '@/services/api';
import { ApiError } from '@/services/http';

import type { ClientAccountPayload } from '@/types/api';

/**
 * La cuenta de un cliente: what they owe, what they paid, and when.
 *
 * A statement without a PDF. It answers the three questions somebody actually has
 * about a debt — how much, since when, and which months — because "you are three
 * months behind" cannot be acted on, while "you owe October, November and December"
 * can.
 *
 * The months are listed by name rather than summarised as a count for the same
 * reason.
 */

const props = defineProps<{ id: string }>();

const asOf = ref('');
const account = ref<ClientAccountPayload | null>(null);
const loading = ref(true);
const error = ref<string | null>(null);

let requestId = 0;

async function load(targetId: number = Number(props.id)): Promise<void> {
    const current = ++requestId;

    loading.value = true;
    error.value = null;

    try {
        const payload = await businessApi.receivables.clientAccount(
            targetId,
            asOf.value === '' ? null : asOf.value,
        );

        if (current !== requestId) {
            return;
        }

        account.value = payload;
    } catch (cause) {
        if (current !== requestId) {
            return;
        }

        account.value = null;
        error.value =
            cause instanceof ApiError ? cause.message : 'No fue posible cargar la cuenta.';
    } finally {
        if (current === requestId) {
            loading.value = false;
        }
    }
}

onMounted(() => void load());
onBeforeRouteUpdate((to) => void load(Number(to.params.id)));
watch(asOf, () => void load());

const stateBadge: Record<string, string> = {
    paid: 'cdh-badge--success',
    partial: 'cdh-badge--warning',
    pending: 'cdh-badge--neutral',
};

const hasDebt = computed(() => (account.value?.summary.outstanding_balance_cop ?? 0) > 0);

// The proactive hint for this screen.
//
// `null` when the screen has no context, which is the case the backend then
// answers with nothing and no banner is drawn. The key is the data that could
// change the signal, so a reload re-asks once instead of polling.
const hint = useContextualSuggestion('clients.account', () => account.value?.client?.id ?? null, () => account.value?.client?.id ?? null);
</script>


<template>
    <section class="cdh-content">
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Cuenta del cliente</h1>
                <p class="cdh-page-header__subtitle">
                    <template v-if="account">
                        {{ account.client.full_name }} — {{ account.client.document_label }}
                    </template>
                    <template v-else>Cargando…</template>
                </p>
            </div>

            <div class="cdh-stack-2">
                <!--
                    §9 of R3. "Corte de la consulta" told a screen-reader user the date was a
                    statement cutoff. It is not: the paragraph at the foot of the page is
                    explicit that today's payments and adjustments still participate, and a
                    label that says otherwise makes the screen mean two different things to
                    two people on the same page. The label names the real measurement, which is
                    the same wording the visible paragraph uses.
                -->
                <label class="cdh-visually-hidden" for="account-as-of">
                    Mora evaluada al
                </label>
                <input
                    id="account-as-of"
                    v-model="asOf"
                    class="form-control form-control-sm"
                    type="date"
                />
                <AppButton
                    variant="secondary"
                    :to="{ name: 'clients.show', params: { id } }"
                    icon="bi-person-vcard"
                >
                    Ficha del cliente
                </AppButton>
            </div>
        </header>

        <AppAlert v-if="error" variant="danger" :title="error" class="mb-4" />

        <!--
            The proactive hint. Drawn only when the backend returned a real,
            authorised suggestion for *this* screen; `hasSuggestion` is false
            otherwise, and nothing is rendered. Nothing here performs work:
            accepting confirms with the server and opens the assistant with the
            suggested action as a draft to read.
        -->
        <SuggestionHint
            v-if="hint.hasSuggestion.value && hint.suggestion.value"
            class="mb-4"
            :suggestion="hint.suggestion.value"
            :busy="hint.busy.value"
            @accept="hint.accept"
            @dismiss="hint.dismiss"
        />

        <AppLoading v-if="loading && account === null" label="Cargando la cuenta" />

        <template v-else-if="account">
            <div class="cdh-grid-stats mb-4">
                <article class="cdh-stat">
                    <p class="cdh-stat__label">
                        <i class="bi bi-cash-coin" aria-hidden="true" />
                        <span>Saldo pendiente</span>
                    </p>
                    <p
                        class="cdh-stat__value"
                        :class="{ 'cdh-danger': hasDebt }"
                    >
                        {{ pesos(account.summary.outstanding_balance_cop) }}
                    </p>
                    <p class="cdh-stat__hint">
                        {{ account.summary.open_obligations_count }} obligaciones abiertas
                    </p>
                </article>

                <article class="cdh-stat">
                    <p class="cdh-stat__label">
                        <i class="bi bi-exclamation-triangle" aria-hidden="true" />
                        <span>Vencido</span>
                    </p>
                    <p
                        class="cdh-stat__value"
                        :class="{ 'cdh-danger': account.summary.overdue_balance_cop > 0 }"
                    >
                        {{ pesos(account.summary.overdue_balance_cop) }}
                    </p>
                    <!--
                        §2 of R3. This hint said "N obligaciones" while the server was
                        publishing the count of late **months** in that field: one client owing
                        two employers in one March was told "1 obligación" when two debts were
                        late. Both figures are now published under the name that matches them,
                        and the sentence states both, because the difference is the difference
                        between one problem and two.
                    -->
                    <p class="cdh-stat__hint">
                        {{ account.summary.overdue_obligations_count }} obligaciones ·
                        {{ account.summary.overdue_periods_count }}
                        {{ account.summary.overdue_periods_count === 1 ? 'periodo' : 'periodos' }}
                        vencido{{ account.summary.overdue_periods_count === 1 ? '' : 's' }}
                    </p>
                </article>

                <article class="cdh-stat">
                    <p class="cdh-stat__label">
                        <i class="bi bi-check2-circle" aria-hidden="true" />
                        <span>Pagado</span>
                    </p>
                    <p class="cdh-stat__value">{{ pesos(account.summary.total_paid_cop) }}</p>
                    <p class="cdh-stat__hint">
                        Facturado {{ pesos(account.summary.total_effective_obligations_cop) }}
                    </p>
                </article>

                <article class="cdh-stat">
                    <p class="cdh-stat__label">
                        <i class="bi bi-wallet2" aria-hidden="true" />
                        <span>Anticipo sin aplicar</span>
                    </p>
                    <p class="cdh-stat__value">
                        {{ pesos(account.summary.unallocated_credit_cop) }}
                    </p>
                    <p class="cdh-form-hint">
                        Dinero recibido que todavía no se ha aplicado a una obligación.
                    </p>
                </article>
            </div>

            <AppAlert
                v-if="account.summary.owed_periods.length > 0"
                variant="info"
                title="Periodos que debe"
                :description="account.summary.owed_periods.map(etiquetaMes).join(', ')"
                class="mb-4"
            />

            <AppEmptyState
                v-if="account.obligations.length === 0"
                title="Sin obligaciones"
                description="Este cliente no tiene obligaciones generadas."
            />

            <div v-else class="cdh-table-wrap">
                <table class="cdh-table">
                    <caption class="cdh-visually-hidden">
                        Obligaciones del cliente
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">Periodo</th>
                            <th scope="col" class="cdh-table__wide">Empresa</th>
                            <th scope="col">Valor base</th>
                            <th scope="col">Ajustes</th>
                            <th scope="col">Total</th>
                            <th scope="col">Pagado</th>
                            <th scope="col">Saldo</th>
                            <th scope="col">Vence</th>
                            <th scope="col">Estado</th>
                    <!--
                        §13. "Antigüedad" said how old the obligation was; what this column
                        holds is how many days past **its due date** it is. A debt that is not
                        due yet read "Antigüedad: No vencida", which is a sentence about age
                        that then denies having one. The label now names the measurement.
                    -->
                            <th scope="col">Días de mora</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="obligation in account.obligations" :key="obligation.id">
                            <td data-label="Periodo">
                                <span class="cdh-table__primary">{{ obligation.period_label }}</span>
                            </td>
                            <td data-label="Empresa" class="cdh-table__wide">
                                {{ obligation.company_name }}
                            </td>
                            <td data-label="Valor base" class="cdh-table__numeric">
                                {{ pesos(obligation.base_amount_cop) }}
                            </td>
                            <td data-label="Ajustes" class="cdh-table__numeric">
                                <span v-if="obligation.adjustments_cop === 0" class="cdh-table__secondary">
                                    —
                                </span>
                                <span
                                    v-else
                                    :class="obligation.adjustments_cop < 0 ? 'cdh-danger' : 'cdh-success'"
                                >
                                    {{ pesos(obligation.adjustments_cop) }}
                                </span>
                            </td>
                            <td data-label="Total" class="cdh-table__numeric">
                                {{ pesos(obligation.effective_amount_cop) }}
                            </td>
                            <td data-label="Pagado" class="cdh-table__numeric">
                                {{ pesos(obligation.paid_amount_cop) }}
                            </td>
                            <td data-label="Saldo" class="cdh-table__numeric">
                                {{ pesos(obligation.balance_cop) }}
                            </td>
                            <td data-label="Vence">
                                <span :class="{ 'cdh-danger': obligation.is_overdue }">
                                    {{ fecha(obligation.due_on) }}
                                </span>
                            </td>
                            <td data-label="Estado">
                                <span
                                    class="cdh-badge"
                                    :class="stateBadge[obligation.settlement_state] ?? 'cdh-badge--neutral'"
                                >
                                    {{ obligation.settlement_state_label }}
                                </span>
                            </td>
                            <td data-label="Días de mora">
                                <span v-if="obligation.balance_cop === 0" class="cdh-table__secondary">
                                    —
                                </span>
                                <template v-else>
                                    {{ obligation.aging_bucket_label }}
                                    <span v-if="obligation.days_late > 0" class="cdh-table__secondary">
                                        {{ obligation.days_late }} días
                                    </span>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="cdh-form-hint mt-3">
                <!--
                    §26. This date changes which obligations count as overdue and how old
                    they are. It does **not** reconstruct the account as it stood then: a
                    payment, an adjustment or a reversal made today still participates
                    whatever this date says.

                    So the label names what it is. "Consulta al día de" reads like a statement
                    closed on that date, and an auditor comparing two of these would draw a
                    conclusion the numbers do not support.
                -->
                Mora evaluada al {{ fecha(account.as_of) }}. Los saldos, los pagos y los
                ajustes de hoy están incluidos en todo caso; esta fecha sólo cambia qué se
                cuenta como vencido y cuántos días de mora se le calculan.
            </p>
        </template>
    </section>
</template>
