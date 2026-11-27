<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { pesosConSimbolo } from '@/composables/useFormatters';
import { a05 } from '@/services/a05';
import { ApiError } from '@/services/http';

import type { PortalHome as PortalHomePayload } from '@/types/api';

/**
 * La portada del portal.
 *
 * §42: sólo información de **este** cliente. El resumen financiero viene del servicio
 * de A03 a través de un endpoint con propiedad —no recalculado aquí— y no se muestran
 * novedades internas, notas del personal ni tareas de otros: no pertenecen al portal.
 */

const home = ref<PortalHomePayload | null>(null);
const cuenta = ref<{ summary?: { outstanding_balance_cop?: number; overdue_balance_cop?: number } } | null>(
    null,
);
const cargando = ref(true);
const errorMessage = ref<string | null>(null);

const outstandingCop = computed(() => cuenta.value?.summary?.outstanding_balance_cop ?? 0);
const overdueCop = computed(() => cuenta.value?.summary?.overdue_balance_cop ?? 0);

onMounted(async () => {
    try {
        const [resumen, financiero] = await Promise.all([
            a05.portal.home(),
            a05.portal.financialAccount().catch(() => null),
        ]);

        home.value = resumen;
        cuenta.value = financiero;
    } catch (e) {
        errorMessage.value = e instanceof ApiError ? e.message : 'No se pudo cargar el portal.';
    } finally {
        cargando.value = false;
    }
});
</script>

<template>
    <div class="cdh-stack-4">
        <div class="cdh-page-header mb-0">
            <div>
                <h1 class="cdh-page-header__title">
                    {{ home?.client_name ? `Hola, ${home.client_name}` : 'Hola' }}
                </h1>
                <p class="cdh-page-header__subtitle">
                    Consulte su estado de cuenta, documentos disponibles y solicitudes de soporte.
                </p>
            </div>
        </div>

        <AppAlert v-if="errorMessage" variant="danger" :message="errorMessage" />
        <AppLoading v-if="cargando" label="Cargando su resumen..." />

        <template v-else-if="home">
            <section aria-label="Accesos rápidos">
                <div class="cdh-quick-actions">
                    <RouterLink to="/portal/cuenta" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon"><i class="bi bi-wallet2" aria-hidden="true" /></span>
                        <span class="cdh-quick-action__text">
                            <strong>Mi estado de cuenta</strong>
                            <small>Obligaciones y pagos</small>
                        </span>
                    </RouterLink>
                    <RouterLink to="/portal/documentos" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon"><i class="bi bi-folder2-open" aria-hidden="true" /></span>
                        <span class="cdh-quick-action__text">
                            <strong>Mis documentos</strong>
                            <small>{{ home.visible_documents }} disponibles</small>
                        </span>
                    </RouterLink>
                    <RouterLink to="/portal/soporte" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon"><i class="bi bi-headset" aria-hidden="true" /></span>
                        <span class="cdh-quick-action__text">
                            <strong>Soporte</strong>
                            <small>Conversaciones con el equipo</small>
                        </span>
                    </RouterLink>
                    <RouterLink to="/portal/perfil" class="cdh-quick-action">
                        <span class="cdh-quick-action__icon"><i class="bi bi-person-circle" aria-hidden="true" /></span>
                        <span class="cdh-quick-action__text">
                            <strong>Mi perfil</strong>
                            <small>Ver o actualizar mis datos</small>
                        </span>
                    </RouterLink>
                </div>
            </section>

            <section class="cdh-grid-stats" aria-label="Resumen principal">
                <article class="cdh-stat">
                    <div class="cdh-stat__head">
                        <span class="cdh-stat__label">Saldo pendiente</span>
                        <span class="cdh-stat__icon"><i class="bi bi-receipt" aria-hidden="true" /></span>
                    </div>
                    <p class="cdh-stat__value cdh-num">{{ pesosConSimbolo(outstandingCop) }}</p>
                    <RouterLink to="/portal/cuenta" class="cdh-stat__hint">Ver detalle de cuenta</RouterLink>
                </article>

                <article class="cdh-stat">
                    <div class="cdh-stat__head">
                        <span class="cdh-stat__label">Saldo vencido</span>
                        <span
                            class="cdh-stat__icon"
                            :class="overdueCop > 0 ? 'cdh-stat__icon--danger' : 'cdh-stat__icon--success'"
                        >
                            <i
                                class="bi"
                                :class="overdueCop > 0 ? 'bi-exclamation-triangle' : 'bi-check-circle'"
                                aria-hidden="true"
                            />
                        </span>
                    </div>
                    <p class="cdh-stat__value cdh-num" :class="overdueCop > 0 ? 'cdh-danger' : 'cdh-success'">
                        {{ pesosConSimbolo(overdueCop) }}
                    </p>
                    <span class="cdh-stat__hint">{{ overdueCop > 0 ? 'Requiere atención' : 'Al día' }}</span>
                </article>

                <article class="cdh-stat">
                    <div class="cdh-stat__head">
                        <span class="cdh-stat__label">Documentos disponibles</span>
                        <span class="cdh-stat__icon"><i class="bi bi-file-earmark-check" aria-hidden="true" /></span>
                    </div>
                    <p class="cdh-stat__value cdh-num">{{ home.visible_documents }}</p>
                    <RouterLink to="/portal/documentos" class="cdh-stat__hint">Ir a documentos</RouterLink>
                </article>

                <article class="cdh-stat">
                    <div class="cdh-stat__head">
                        <span class="cdh-stat__label">Solicitudes pendientes</span>
                        <span
                            class="cdh-stat__icon"
                            :class="home.pending_document_requests + home.open_update_requests > 0 ? 'cdh-stat__icon--warning' : ''"
                        >
                            <i class="bi bi-inbox" aria-hidden="true" />
                        </span>
                    </div>
                    <p class="cdh-stat__value cdh-num">
                        {{ home.pending_document_requests + home.open_update_requests }}
                    </p>
                    <span class="cdh-stat__hint">
                        {{ home.pending_document_requests }} de documentos · {{ home.open_update_requests }} de perfil
                    </span>
                </article>
            </section>
        </template>
    </div>
</template>