<script setup lang="ts">
import { computed, ref } from 'vue';
import { RouterLink } from 'vue-router';

import { ai, newClientTurnId } from '@/services/ai';
import { ApiError } from '@/services/http';
import { useAuthStore } from '@/stores/auth';

export type SamuelSectionKey =
    | 'consulta'
    | 'afiliaciones'
    | 'recaudo'
    | 'planillas'
    | 'incapacidades'
    | 'parametrizacion';

const props = defineProps<{
    section: SamuelSectionKey;
}>();

interface SectionGuide {
    title: string;
    purpose: string;
    mandatoryRules: string[];
    commonErrors: string[];
    quickPrompts: string[];
}

const GUIDES: Record<SamuelSectionKey, SectionGuide> = {
    consulta: {
        title: 'Consulta 360°',
        purpose:
            'Busca por nombre o cédula para ver en un solo lugar el perfil en Consultora DH, el estado en Seguridad Social, documentos PDF, preparación PILA y trámite de afiliación.',
        mandatoryRules: [
            'Direcciones: evita "#" y "-". Escribe por ejemplo "Calle 45 No 12 23" (el sistema normaliza automáticamente).',
            'Cédulas y teléfonos: solo dígitos, sin puntos ni espacios.',
            'Coherencia PILA: con Pensión (AFP=SÍ) usa subtipo "00"; sin Pensión (AFP=NO) usa subtipo "99" (o "03"/"04").',
            'Si la persona no existe aún, regístrala desde el asistente integrado en esta misma pantalla.',
        ],
        commonErrors: [
            'Intentar afiliar sin fecha de expedición, fecha de nacimiento o departamento/ciudad completos.',
            'Dejar el subtipo PILA en "00" cuando el afiliado no cotiza pensión.',
        ],
        quickPrompts: [
            '¿Qué datos obligatorios se requieren para afiliar a un cliente nuevo y cómo validar el subtipo PILA?',
            'Explícame qué hacer si una cédula aparece como RETIRADO pero está activa en Consultora DH.',
        ],
    },
    afiliaciones: {
        title: 'Directorio de Afiliados',
        purpose:
            'Filtra en vivo por nombre, cédula o estado de preparación PILA y sincroniza clientes, empresas, entidades, pagos y planillas en un clic.',
        mandatoryRules: [
            'La sincronización actualiza clientes activos, pagos y periodos sin borrar clientes históricos.',
            'Pre-Afiliación exige: Plan, Empresa Planilla, documento, primer nombre/apellido, dirección, celular, sexo, riesgo ARL e IBC.',
            'Afiliación Completa suma: departamento/ciudad, fechas de nacimiento y expedición, tipo y subtipo de cotizante PILA y valor de administración.',
        ],
        commonErrors: [
            'No asignar primero la Empresa Planilla y el Plan comercial.',
            'Olvidar generar la afiliación ARL (AXA/SURA) después de radicar.',
        ],
        quickPrompts: [
            '¿Cuál es la diferencia entre Pre-Afiliación y Afiliación Completa?',
            '¿Qué soportes PDF se requieren en la carpeta del afiliado?',
        ],
    },
    recaudo: {
        title: 'Recaudo y Pagos',
        purpose:
            'Consulta afiliados pendientes de pago en un periodo, liquida en vivo los subsistemas (EPS, ARL, CCF, AFP, administración), emite o confirma recibos y gestiona anulaciones.',
        mandatoryRules: [
            'Liquida siempre antes de emitir el recibo para asegurar el desglose exacto de subsistemas.',
            'Si la aliada exige Confirmación de Recibo, el afiliado no aparecerá para Planilla hasta confirmarlo.',
            'Toda emisión, confirmación o anulación requiere confirmación explícita.',
        ],
        commonErrors: [
            'Intentar anular un recibo de retiro cuando el afiliado ya fue creado nuevamente.',
            'Omitir la referencia de pago o elegir el medio de pago incorrecto.',
        ],
        quickPrompts: [
            '¿Cómo funciona la liquidación por días parciales y la confirmación de recibos?',
            '¿Por qué se bloquea la anulación de un recibo de retiro?',
        ],
    },
    planillas: {
        title: 'Planillas PILA',
        purpose:
            'Sigue el flujo operativo: Afiliación → Recaudo → Confirmación → Generación de Plano PILA → Validación (ARUS / SIMPLE) → Reporte y pago PSE.',
        mandatoryRules: [
            'Sin recibo de recaudo (y confirmado si aplica), el afiliado no aparecerá listo para planilla.',
            'Para eliminar una planilla ligada a recibos, primero se deben desvincular los registros asociados.',
            'Los pagos por PSE siempre los confirma el operador en la pasarela bancaria.',
        ],
        commonErrors: [
            'Elegir el tipo de planilla incorrecto (ej. TIPO K para riesgo ARL 1–3 vs TIPO Y para riesgo 4–5).',
            'Reportar una planilla sin revisar previamente el listado de afiliados incluidos.',
        ],
        quickPrompts: [
            'Explícame el orden exacto entre Afiliación, Recaudo, Confirmación y Planilla PILA.',
            '¿Cuándo se usa Planilla Integral, Plan 5, Tipo K y Tipo Y?',
        ],
    },
    incapacidades: {
        title: 'Incapacidades y Mora',
        purpose:
            'Consulta afiliados pendientes de recaudo por periodo, radica incapacidades con búsqueda CIE-10 y actualiza su estado de trámite.',
        mandatoryRules: [
            'Busca primero al afiliado para cargar automáticamente su empresa planilla, EPS y ARL.',
            'Verifica el código CIE-10 y los días exactos entre fecha de inicio y fecha final.',
        ],
        commonErrors: [
            'Radicar prórrogas sin marcar el indicador de prórroga.',
            'No actualizar el estado cuando la EPS o ARL aprueba o paga la incapacidad.',
        ],
        quickPrompts: [
            '¿Qué documentos y datos exige la radicación de una incapacidad CIE-10?',
            '¿Cómo dar seguimiento a los estados de una incapacidad (Radicado, Aprobado, Pagada)?',
        ],
    },
    parametrizacion: {
        title: 'Configuración y Equivalencias',
        purpose:
            'Administra las credenciales cifradas, actualiza los catálogos oficiales, gestiona las equivalencias de empresas y entidades, y revisa la bitácora operativa.',
        mandatoryRules: [
            'Prueba la conexión y actualiza catálogos si se agregan nuevos planes, empresas o periodos.',
            'Verifica que las entidades locales (EPS, ARL, CCF, AFP) tengan su equivalencia asignada.',
        ],
        commonErrors: [
            'Cambiar credenciales sin validar la conexión.',
            'Dejar una nueva entidad sin equivalencia antes de afiliar clientes en ella.',
        ],
        quickPrompts: [
            '¿Qué catálogos conviene actualizar primero para evitar rechazos en afiliaciones?',
            '¿Cómo funcionan las equivalencias entre empresas planilla y empresas cliente?',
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
        `[Ayuda contextual del módulo Seguridad Social / Samuel — Sección: ${guide.value.title}]`,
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
            class="cdh-btn cdh-btn--secondary btn btn-sm d-inline-flex align-items-center gap-1"
            :aria-expanded="open"
            aria-controls="samuel-contextual-help-panel"
            @click="toggle"
        >
            <i class="bi bi-question-circle" aria-hidden="true" />
            <span>{{ open ? 'Ocultar ayuda' : '¿Necesitas ayuda?' }}</span>
        </button>

        <div
            v-if="open"
            id="samuel-contextual-help-panel"
            class="cdh-card shadow-lg mt-2 samuel-help__panel"
            role="region"
            aria-label="Ayuda contextual de la sección"
        >
            <div class="cdh-card__header d-flex align-items-center justify-content-between gap-2 py-2">
                <div class="fw-semibold small">
                    <i class="bi bi-compass me-1 text-primary" aria-hidden="true" />
                    Guía rápida: {{ guide.title }}
                </div>
                <button
                    type="button"
                    class="btn-close btn-sm"
                    aria-label="Cerrar ayuda"
                    @click="open = false"
                />
            </div>

            <div class="cdh-card__body p-3 small">
                <p class="mb-2 text-body">{{ guide.purpose }}</p>

                <div class="mb-2">
                    <div class="fw-semibold text-success-emphasis mb-1">
                        <i class="bi bi-check2-circle me-1" aria-hidden="true" />
                        Reglas clave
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
                            Consultar al asistente IA
                        </span>
                        <RouterLink :to="{ name: 'asistente' }" class="small text-decoration-none">
                            Abrir chat →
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
    width: min(calc(100vw - 2rem), 520px);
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
