<script setup lang="ts">
import { computed, ref } from 'vue';
import { RouterLink } from 'vue-router';

import { ai, newClientTurnId } from '@/services/ai';
import { ApiError } from '@/services/http';
import { useAuthStore } from '@/stores/auth';

export type SamuelSectionKey = 'consulta' | 'afiliaciones' | 'recaudo' | 'planillas' | 'parametrizacion';

const props = defineProps<{
    section: SamuelSectionKey;
}>();

interface SectionGuide {
    title: string;
    samuelEquivalent: string;
    purpose: string;
    mandatoryRules: string[];
    commonErrors: string[];
    quickPrompts: string[];
}

const GUIDES: Record<SamuelSectionKey, SectionGuide> = {
    consulta: {
        title: 'Consulta por Cédula (360°)',
        samuelEquivalent: 'Afiliaciones → Consulta Afiliado / Afiliación / Pre-Afiliación',
        purpose:
            'Al digitar la cédula, consultamos al mismo tiempo Consultora DH, Samuel Empresarial (Activo, Pre-afiliado o Retirado) y opcionalmente BDUA/RUAF. Así evitas duplicados y sabes exactamente qué datos faltan.',
        mandatoryRules: [
            'Direcciones: Samuel rechaza "#" y "-". Escribe por ejemplo "Calle 45 No 12 23" (el sistema sanitiza automáticamente).',
            'Cédulas y teléfonos: solo dígitos, sin puntos ni espacios.',
            'Coherencia PILA: si cotiza Pensión (AFP=SÍ) usa subtipo "00"; sin Pensión (AFP=NO) usa subtipo "99" (o "03"/"04").',
            'Observaciones: máximo 200 caracteres.',
        ],
        commonErrors: [
            'Intentar afiliar un cliente sin fecha de expedición, fecha de nacimiento o departamento/ciudad DANE de Samuel.',
            'Dejar el subtipo PILA en "00" cuando el cliente no paga pensión.',
        ],
        quickPrompts: [
            '¿Qué datos obligatorios exige Samuel para afiliar a un cliente nuevo y cómo validar el subtipo PILA?',
            'Explícame qué hacer si una cédula aparece en Samuel como RETIRADO pero está activa en Consultora DH.',
        ],
    },
    afiliaciones: {
        title: 'Afiliaciones y Alineación Masiva',
        samuelEquivalent: 'Afiliaciones → Listado Afiliados / Cargar Dctos / Generar ARL',
        purpose:
            'Alinea en un clic tus clientes, empresas y entidades locales contra Samuel (solo lectura en Samuel) y revisa el porcentaje de preparación PILA de cada persona antes de afiliar.',
        mandatoryRules: [
            'Usa "Alinear DH ↔ Samuel" periódicamente para vincular automáticamente cédulas existentes y completar perfiles PILA vacíos sin sobrescribir cambios locales.',
            'Pre-Afiliación exige: Plan, Empresa Planilla, documento, primer nombre/apellido, dirección, celular, sexo, riesgo ARL e IBC.',
            'Afiliación Completa suma: departamento/ciudad, fechas de nacimiento y expedición, tipo y subtipo de cotizante PILA y valor de administración.',
        ],
        commonErrors: [
            'No asignar primero la Empresa Planilla y el Plan comercial del aliado.',
            'Olvidar generar la afiliación ARL (AXA/SURA) después de radicar en Samuel.',
        ],
        quickPrompts: [
            '¿Cuál es la diferencia entre Pre-Afiliación y Afiliación Completa en Samuel?',
            '¿Qué documentos PDF pide Samuel en Cargar Dctos Afiliado?',
        ],
    },
    recaudo: {
        title: 'Recaudo, Liquidación y Confirmación',
        samuelEquivalent: 'Recaudo → Pagos / Confirmación Recibo / Anulación Pagos',
        purpose:
            'Consulta afiliados pendientes de pago en un periodo, liquida en vivo los subsistemas (EPS, ARL, CCF, AFP, administración), emite o confirma recibos y gestiona anulaciones.',
        mandatoryRules: [
            'Liquida siempre antes de emitir el recibo para asegurar el desglose exacto de subsistemas.',
            'Si tu aliada exige Confirmación de Recibo, el afiliado no aparecerá para Planilla hasta confirmar el recibo.',
            'Toda escritura a Samuel producción exige confirmación humana explícita e idempotencia.',
        ],
        commonErrors: [
            'Intentar anular un recibo de retiro cuando el afiliado ya fue creado nuevamente (Samuel responde ACTIVO).',
            'Omitir la referencia de pago o elegir el medio de pago incorrecto.',
        ],
        quickPrompts: [
            '¿Cómo funciona la liquidación por días parciales y la confirmación de recibos en Samuel?',
            '¿Por qué Samuel bloquea la anulación de un recibo de retiro?',
        ],
    },
    planillas: {
        title: 'Recaudo y Planillas PILA',
        samuelEquivalent: 'Recaudo → Pagos / Confirmación → Planillas → Generar / Reportar / Pagar',
        purpose:
            'Samuel exige una secuencia estricta: primero Afiliación, luego Recaudo (recibo de pago), luego Confirmación de Recibo (si está activa en tu aliada) y finalmente Generación y Validación de Planilla (ARUS / SIMPLE).',
        mandatoryRules: [
            'Sin recibo de recaudo (y confirmado si tu aliada lo requiere), el afiliado no aparecerá para generar planilla.',
            'Para eliminar una planilla ligada a recibos, primero se debe anular o desvincular el recibo correspondiente.',
            'Los pagos por PSE siempre los confirma el operador humano en la pasarela bancaria.',
        ],
        commonErrors: [
            'Elegir el tipo de planilla incorrecto (ej. TIPO K para riesgo ARL 1–3 vs TIPO Y para riesgo 4–5).',
            'Intentar anular un recibo de retiro cuando el afiliado ya fue creado nuevamente.',
        ],
        quickPrompts: [
            'Explícame el orden exacto entre Afiliación, Recaudo, Confirmación y Planilla en Samuel.',
            '¿Cuándo se usa Planilla Integral, Plan 5, Tipo K y Tipo Y en Samuel?',
        ],
    },
    parametrizacion: {
        title: 'Parametrización, Catálogos y Mapeos',
        samuelEquivalent: 'Parametrización → Configuración / Terceros / Bancos',
        purpose:
            'Conecta de forma cifrada Consultora DH con tu aliada de Samuel, sincroniza los catálogos oficiales (Planes, Empresas Planilla, EPS/ARL/CCF/AFP, Periodos) y enlaza tus empresas y entidades locales con los IDs de Samuel.',
        mandatoryRules: [
            'Ejecuta "Probar conexión" y "Sincronizar catálogos" antes de operar afiliaciones para tener todos los listados actualizados.',
            'Distingue en los mapeos si una empresa local actúa como Empresa Planilla (agrupadora) o Empresa Cliente (tercero).',
        ],
        commonErrors: [
            'Cambiar credenciales sin volver a probar la conexión.',
            'No mapear las entidades EPS/AFP/ARL/CCF locales con los IDs de Samuel.',
        ],
        quickPrompts: [
            '¿Qué catálogos debo sincronizar y mapear primero para evitar errores en Samuel?',
            '¿Cómo funciona el almacenamiento seguro de credenciales de Samuel en Consultora DH?',
        ],
    },
};

const auth = useAuthStore();
const canUseAi = computed(() => auth.can('ai.use'));
const guide = computed(() => GUIDES[props.section]);

const open = ref(false);
const question = ref('');
const asking = ref(false);
const answer = ref<string | null>(null);
const aiError = ref<string | null>(null);

function toggle(): void {
    open.value = !open.value;
}

async function askAi(promptText?: string): Promise<void> {
    const text = (promptText ?? question.value).trim();
    if (!text || !canUseAi.value || asking.value) {
        return;
    }

    asking.value = true;
    aiError.value = null;
    answer.value = null;

    const contextualPrompt = [
        `[Ayuda contextual del módulo Samuel Empresarial — Sección: ${guide.value.title} (${guide.value.samuelEquivalent})]`,
        'Responde de forma breve, clara y práctica para un operador de Consultora DH:',
        text,
    ].join('\n');

    try {
        const created = await ai.ask(contextualPrompt, null, newClientTurnId());
        answer.value = created.reply || 'El asistente no devolvió contenido.';
        question.value = '';
    } catch (cause) {
        aiError.value =
            cause instanceof ApiError
                ? cause.message
                : 'No se pudo consultar al asistente IA en este momento.';
    } finally {
        asking.value = false;
    }
}
</script>

<template>
    <div class="samuel-help position-relative">
        <button
            type="button"
            class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1"
            :aria-expanded="open"
            aria-controls="samuel-contextual-help-panel"
            @click="toggle"
        >
            <i class="bi bi-stars" aria-hidden="true" />
            <span>{{ open ? 'Ocultar ayuda' : '¿Necesitas ayuda?' }}</span>
        </button>

        <div
            v-if="open"
            id="samuel-contextual-help-panel"
            class="card shadow-lg border-primary-subtle mt-2 samuel-help__panel"
            role="region"
            aria-label="Ayuda contextual de la sección"
        >
            <div class="card-header bg-primary-subtle bg-opacity-25 d-flex align-items-center justify-content-between gap-2 py-2">
                <div>
                    <div class="fw-semibold small text-primary-emphasis">
                        <i class="bi bi-compass me-1" aria-hidden="true" />
                        Guía rápida: {{ guide.title }}
                    </div>
                    <div class="text-body-secondary" style="font-size: 0.75rem">
                        Equivalente en Samuel: <strong>{{ guide.samuelEquivalent }}</strong>
                    </div>
                </div>
                <button
                    type="button"
                    class="btn-close btn-sm"
                    aria-label="Cerrar ayuda"
                    @click="open = false"
                />
            </div>

            <div class="card-body p-3 small">
                <p class="mb-2 text-body">{{ guide.purpose }}</p>

                <div class="mb-2">
                    <div class="fw-semibold text-success-emphasis mb-1">
                        <i class="bi bi-check2-circle me-1" aria-hidden="true" />
                        Reglas obligatorias en Samuel
                    </div>
                    <ul class="mb-0 ps-3">
                        <li v-for="(rule, idx) in guide.mandatoryRules" :key="idx" class="mb-1">
                            {{ rule }}
                        </li>
                    </ul>
                </div>

                <div class="mb-3">
                    <div class="fw-semibold text-warning-emphasis mb-1">
                        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true" />
                        Errores frecuentes a evitar
                    </div>
                    <ul class="mb-0 ps-3 text-body-secondary">
                        <li v-for="(err, idx) in guide.commonErrors" :key="idx" class="mb-1">
                            {{ err }}
                        </li>
                    </ul>
                </div>

                <div v-if="canUseAi" class="border-top pt-2">
                    <div class="fw-semibold mb-2 d-flex align-items-center justify-content-between">
                        <span>
                            <i class="bi bi-stars text-primary me-1" aria-hidden="true" />
                            Preguntar a la IA sobre esta pantalla
                        </span>
                        <RouterLink :to="{ name: 'asistente' }" class="small text-decoration-none">
                            Abrir chat completo →
                        </RouterLink>
                    </div>

                    <div class="d-flex flex-wrap gap-1 mb-2">
                        <button
                            v-for="(q, idx) in guide.quickPrompts"
                            :key="idx"
                            type="button"
                            class="btn btn-sm btn-light border text-start"
                            style="font-size: 0.76rem"
                            :disabled="asking"
                            @click="askAi(q)"
                        >
                            {{ q }}
                        </button>
                    </div>

                    <form class="input-group input-group-sm" @submit.prevent="askAi()">
                        <input
                            v-model="question"
                            type="text"
                            class="form-control"
                            placeholder="Escribe tu duda sobre esta sección..."
                            :disabled="asking"
                        />
                        <button class="btn btn-primary" type="submit" :disabled="asking || !question.trim()">
                            <span v-if="asking" class="spinner-border spinner-border-sm" role="status" />
                            <span v-else>Consultar</span>
                        </button>
                    </form>

                    <div v-if="aiError" class="alert alert-danger py-2 px-2 mt-2 mb-0 small">
                        {{ aiError }}
                    </div>

                    <div
                        v-if="answer"
                        class="bg-body-tertiary border rounded p-2 mt-2 small"
                        style="white-space: pre-wrap; max-height: 220px; overflow-y: auto"
                    >
                        {{ answer }}
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.samuel-help__panel {
    width: min(calc(100vw - 2rem), 540px);
    position: absolute;
    right: 0;
    z-index: 1040;
}

@media (max-width: 991.98px) {
    .samuel-help {
        width: 100%;
    }

    .samuel-help__panel {
        position: static;
        width: 100%;
    }
}
</style>
