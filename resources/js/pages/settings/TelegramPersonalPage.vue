<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import AppModal from '@/components/ui/AppModal.vue';
import { api } from '@/services/api';
import { ApiError } from '@/services/http';
import { useToastStore } from '@/stores/toast';

import type { TelegramBindingCodePayload, TelegramPersonalPayload } from '@/types/api';

const toast = useToastStore();

const data = ref<TelegramPersonalPayload | null>(null);
const issuedCode = ref<TelegramBindingCodePayload | null>(null);
const loading = ref(true);
const error = ref<string | null>(null);
const busy = ref(false);
const testing = ref(false);
const savingPrefs = ref(false);
const copied = ref(false);
const unlinkConfirmOpen = ref(false);

const prefs = reactive({
    telegram_task_reminders: false,
    telegram_report_ready: false,
});

const BOT_EXAMPLES = [
    { command: '/resumen', desc: 'Resumen ejecutivo de hoy (tareas, soporte, cartera y planillas).' },
    { command: '/tareas', desc: 'Sus tareas pendientes con botones para completar o posponer.' },
    { command: '/soporte', desc: 'Conversaciones de soporte abiertas con enlace directo.' },
    { command: '/cartera', desc: 'Resumen de cartera vencida y mayores saldos.' },
    { command: '/planillas', desc: 'Estado de las planillas del mes.' },
    { command: '/clientes <nombre>', desc: 'Buscar clientes o preguntar «¿cuánto debe Juan Pérez?».' },
    { command: '/documentos <cliente>', desc: 'Listar y descargar archivos privados con un toque.' },
    { command: '/recordar <texto> mañana a las 9', desc: 'Proponer un recordatorio con confirmación.' },
    { command: '/nuevo', desc: 'Reiniciar el hilo con el Asistente IA.' },
];

async function load(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        const res = await api.telegramPersonal.show();
        data.value = res;
        prefs.telegram_task_reminders = Boolean(res.preferences?.telegram_task_reminders);
        prefs.telegram_report_ready = Boolean(res.preferences?.telegram_report_ready);
    } catch (caught) {
        error.value = caught instanceof ApiError
            ? caught.message
            : 'No fue posible consultar el estado de su chat de Telegram.';
    } finally {
        loading.value = false;
    }
}

async function issueCode(): Promise<void> {
    busy.value = true;
    copied.value = false;

    try {
        issuedCode.value = await api.telegramPersonal.issueCode();
        toast.success('Código de vinculación generado.');
        await load();
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible generar el código.');
    } finally {
        busy.value = false;
    }
}

async function copyStartCommand(): Promise<void> {
    if (!issuedCode.value?.start_command) {
        return;
    }

    try {
        await navigator.clipboard.writeText(issuedCode.value.start_command);
        copied.value = true;
        toast.success('Comando copiado al portapapeles.');
        window.setTimeout(() => {
            copied.value = false;
        }, 2500);
    } catch {
        toast.error('No se pudo copiar automáticamente; seleccione y copie el texto.');
    }
}

async function sendPersonalTest(): Promise<void> {
    testing.value = true;

    try {
        const res = await api.telegramPersonal.test();
        toast.success(res.message || 'Mensaje de prueba enviado a su Telegram.');
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible enviar la prueba.');
    } finally {
        testing.value = false;
    }
}

async function savePreference(key: 'telegram_task_reminders' | 'telegram_report_ready'): Promise<void> {
    savingPrefs.value = true;

    try {
        await api.notificationPreferences.update({ [key]: prefs[key] });
        toast.success('Preferencia de Telegram actualizada.');
    } catch (caught) {
        prefs[key] = !prefs[key];
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible guardar la preferencia.');
    } finally {
        savingPrefs.value = false;
    }
}

async function confirmUnlink(): Promise<void> {
    busy.value = true;

    try {
        const result = await api.telegramPersonal.unlink();
        issuedCode.value = null;
        unlinkConfirmOpen.value = false;
        toast.success(result.message || 'Chat personal desvinculado.');
        await load();
    } catch (caught) {
        toast.error(caught instanceof ApiError ? caught.message : 'No fue posible desvincular Telegram.');
    } finally {
        busy.value = false;
    }
}

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }
    const parsed = new Date(value);

    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('es-CO');
}

onMounted(load);
</script>

<template>
    <section class="cdh-content">
        <header class="cdh-page-header">
            <div>
                <h1 class="cdh-page-header__title">Mi Telegram</h1>
                <p class="cdh-page-header__subtitle">
                    Vincule su chat personal para recibir recordatorios interactivos, reportes y consultar datos de la oficina.
                </p>
            </div>

            <div class="d-flex flex-wrap gap-2">
                <RouterLink :to="{ name: 'notification-preferences' }" class="btn btn-outline-secondary btn-sm">
                    Mis notificaciones
                </RouterLink>
                <RouterLink :to="{ name: 'settings' }" class="btn btn-outline-secondary btn-sm">
                    Volver a configuración
                </RouterLink>
            </div>
        </header>

        <AppLoading v-if="loading" label="Cargando estado de Telegram…" />

        <AppAlert v-else-if="error" variant="danger" :title="error" class="mb-4" />

        <template v-else-if="data">
            <AppAlert
                v-if="!data.bot.configured"
                variant="warning"
                title="El bot de Telegram no está configurado en este entorno."
                class="mb-4"
            >
                Un administrador debe registrar el Bot Token y el webhook en <strong>Notificaciones por Telegram</strong> antes de poder vincular chats personales.
            </AppAlert>

            <div class="row g-4">
                <div class="col-12 col-lg-7 d-flex flex-column gap-4">
                    <article class="cdh-card">
                        <div class="cdh-card__header d-flex justify-content-between align-items-center gap-2 flex-wrap">
                            <h2 class="cdh-card__title mb-0">Estado de vinculación</h2>
                            <span
                                class="cdh-badge"
                                :class="data.linked ? 'cdh-badge--success' : 'cdh-badge--neutral'"
                            >
                                {{ data.linked ? 'Vinculado' : 'Sin vincular' }}
                            </span>
                        </div>
                        <div class="cdh-card__body">
                            <template v-if="data.linked && data.endpoint">
                                <p class="mb-2 small">
                                    Chat privado: <code>{{ data.endpoint.chat_id }}</code>
                                    <span v-if="data.bot.username" class="text-body-secondary ms-2">
                                        · Bot <strong>@{{ data.bot.username }}</strong>
                                    </span>
                                </p>
                                <p class="small text-body-secondary mb-3">
                                    Vinculado el {{ formatDate(data.endpoint.linked_at) }}.
                                </p>
                                <div class="d-flex flex-wrap gap-2">
                                    <AppButton
                                        variant="primary"
                                        size="sm"
                                        :loading="testing"
                                        :disabled="!data.bot.configured"
                                        @click="sendPersonalTest"
                                    >
                                        <i class="bi bi-send me-1" aria-hidden="true" />
                                        Enviar mensaje de prueba
                                    </AppButton>
                                    <a
                                        v-if="data.bot.deep_link"
                                        :href="data.bot.deep_link"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="btn btn-outline-primary btn-sm"
                                    >
                                        <i class="bi bi-telegram me-1" aria-hidden="true" />
                                        Abrir chat con el bot
                                    </a>
                                    <AppButton
                                        variant="danger"
                                        size="sm"
                                        :loading="busy"
                                        @click="unlinkConfirmOpen = true"
                                    >
                                        Desvincular mi Telegram
                                    </AppButton>
                                </div>
                            </template>

                            <template v-else>
                                <p class="text-body-secondary small mb-3">
                                    Su cuenta aún no tiene un chat personal de Telegram vinculado. Genere un código temporal de un solo uso (válido 10 minutos) y envíelo al bot en un chat privado.
                                </p>
                                <div class="d-flex flex-wrap gap-2">
                                    <AppButton
                                        :disabled="!data.bot.configured"
                                        :loading="busy"
                                        @click="issueCode"
                                    >
                                        <i class="bi bi-key me-1" aria-hidden="true" />
                                        Generar código de vinculación
                                    </AppButton>
                                    <AppButton
                                        v-if="data.pending_token || issuedCode"
                                        variant="ghost"
                                        size="sm"
                                        :loading="loading"
                                        @click="load"
                                    >
                                        Ya envié el código, actualizar
                                    </AppButton>
                                </div>
                            </template>
                        </div>
                    </article>

                    <article v-if="issuedCode && !data.linked" class="cdh-card">
                        <div class="cdh-card__header">
                            <h2 class="cdh-card__title mb-0">Código de un solo uso</h2>
                        </div>
                        <div class="cdh-card__body">
                            <p class="small text-body-secondary mb-2">
                                Envíe este comando al bot antes del <strong>{{ formatDate(issuedCode.expires_at) }}</strong>:
                            </p>
                            <pre class="bg-light border rounded p-3 mb-3 text-break"><code>{{ issuedCode.start_command }}</code></pre>
                            <div class="d-flex flex-wrap gap-2">
                                <AppButton variant="secondary" size="sm" @click="copyStartCommand">
                                    <i :class="copied ? 'bi bi-check2 me-1' : 'bi bi-clipboard me-1'" aria-hidden="true" />
                                    {{ copied ? 'Comando copiado' : 'Copiar comando' }}
                                </AppButton>
                                <a
                                    v-if="issuedCode.deep_link"
                                    :href="issuedCode.deep_link"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="btn btn-primary btn-sm"
                                >
                                    <i class="bi bi-telegram me-1" aria-hidden="true" />
                                    Abrir en Telegram
                                </a>
                            </div>
                        </div>
                    </article>

                    <article v-if="data.linked" class="cdh-card">
                        <div class="cdh-card__header">
                            <h2 class="cdh-card__title mb-0">Mis alertas por Telegram</h2>
                        </div>
                        <div class="cdh-card__body">
                            <div class="form-check form-switch mb-3">
                                <input
                                    id="tg-pref-tasks"
                                    v-model="prefs.telegram_task_reminders"
                                    class="form-check-input"
                                    type="checkbox"
                                    role="switch"
                                    :disabled="savingPrefs"
                                    @change="savePreference('telegram_task_reminders')"
                                />
                                <label class="form-check-label small" for="tg-pref-tasks">
                                    <strong>Recordatorios de tareas</strong>
                                    <span class="d-block text-body-secondary">
                                        Reciba una copia con botones de <em>Completar</em> y <em>Posponer</em> cuando llegue la hora de una tarea.
                                    </span>
                                </label>
                            </div>

                            <div class="form-check form-switch mb-2">
                                <input
                                    id="tg-pref-reports"
                                    v-model="prefs.telegram_report_ready"
                                    class="form-check-input"
                                    type="checkbox"
                                    role="switch"
                                    :disabled="savingPrefs"
                                    @change="savePreference('telegram_report_ready')"
                                />
                                <label class="form-check-label small" for="tg-pref-reports">
                                    <strong>Reportes programados listos</strong>
                                    <span class="d-block text-body-secondary">
                                        Avisar en Telegram cuando termine de generarse un reporte programado suyo.
                                    </span>
                                </label>
                            </div>

                            <p class="cdh-text-xs text-body-secondary mb-0 mt-3">
                                Si activó el <strong>Horario silencioso</strong> en <RouterLink :to="{ name: 'notification-preferences' }">Mis notificaciones</RouterLink>, estos avisos personales también lo respetarán automáticamente.
                            </p>
                        </div>
                    </article>
                </div>

                <div class="col-12 col-lg-5">
                    <article class="cdh-card h-100">
                        <div class="cdh-card__header">
                            <h2 class="cdh-card__title mb-0">
                                <i class="bi bi-chat-dots me-2 text-primary" aria-hidden="true" />
                                ¿Qué puede pedirle al bot?
                            </h2>
                        </div>
                        <div class="cdh-card__body">
                            <p class="cdh-text-sm cdh-text-muted mb-3">
                                Todas las respuestas respetan sus permisos reales y los datos privados solo se envían en su chat privado.
                            </p>
                            <ul class="list-unstyled small mb-0 d-flex flex-column gap-2">
                                <li v-for="item in BOT_EXAMPLES" :key="item.command" class="pb-2 border-bottom">
                                    <code class="fw-semibold">{{ item.command }}</code>
                                    <div class="text-body-secondary">{{ item.desc }}</div>
                                </li>
                            </ul>
                        </div>
                    </article>
                </div>
            </div>
        </template>

        <AppModal
            :open="unlinkConfirmOpen"
            title="Desvincular mi Telegram"
            confirm-label="Sí, desvincular"
            confirm-variant="danger"
            :busy="busy"
            @confirm="confirmUnlink"
            @cancel="unlinkConfirmOpen = false"
        >
            <p class="mb-0">
                Su chat dejará de recibir recordatorios, alertas y respuestas del asistente inmediatamente. Podrá volver a vincularlo cuando quiera con un nuevo código.
            </p>
        </AppModal>
    </section>
</template>
