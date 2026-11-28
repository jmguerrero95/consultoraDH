<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppLoading from '@/components/ui/AppLoading.vue';

const props = defineProps<{
    open: boolean;
    title: string;
    subtitle?: string;
    url: string | null;
}>();

const emit = defineEmits<{
    (e: 'close'): void;
}>();

const loading = ref(false);
const loadError = ref<string | null>(null);
const resolvedBlobUrl = ref<string | null>(null);
let activeController: AbortController | null = null;

function revokeOwnedBlob(): void {
    if (resolvedBlobUrl.value && resolvedBlobUrl.value.startsWith('blob:') && resolvedBlobUrl.value !== props.url) {
        URL.revokeObjectURL(resolvedBlobUrl.value);
    }
    resolvedBlobUrl.value = null;
}

async function fetchPdfForPreview(targetUrl: string): Promise<void> {
    activeController?.abort();
    revokeOwnedBlob();
    loadError.value = null;

    if (targetUrl.startsWith('blob:')) {
        resolvedBlobUrl.value = targetUrl;
        return;
    }

    const controller = new AbortController();
    activeController = controller;
    loading.value = true;

    try {
        const res = await fetch(targetUrl, {
            method: 'GET',
            credentials: 'include',
            signal: controller.signal,
        });

        if (!res.ok) {
            let msg = 'El archivo PDF no está disponible en el servidor para este soporte.';
            try {
                const body = (await res.json()) as { message?: string };
                if (typeof body.message === 'string' && body.message.trim() !== '') {
                    msg = body.message;
                }
            } catch {
                // Non-JSON error body
            }
            loadError.value = msg;
            return;
        }

        const blob = await res.blob();
        if (blob.size === 0) {
            loadError.value = 'El documento recibido está vacío.';
            return;
        }

        resolvedBlobUrl.value = URL.createObjectURL(blob);
    } catch (cause) {
        if (cause instanceof DOMException && cause.name === 'AbortError') return;
        loadError.value = 'No se pudo cargar la vista previa del documento PDF.';
    } finally {
        loading.value = false;
    }
}

watch(
    () => [props.open, props.url] as const,
    ([isOpen, url]) => {
        if (isOpen && url) {
            void fetchPdfForPreview(url);
        } else {
            activeController?.abort();
            revokeOwnedBlob();
            loadError.value = null;
        }
    },
    { immediate: true },
);

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        emit('close');
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleKeydown);
    activeController?.abort();
    revokeOwnedBlob();
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open && url"
            class="samuel-pdf-backdrop"
            role="dialog"
            aria-modal="true"
            :aria-label="`Vista previa: ${title}`"
            @click.self="emit('close')"
        >
            <div class="samuel-pdf-dialog">
                <header class="samuel-pdf-header">
                    <div class="samuel-pdf-title-wrap">
                        <i class="bi bi-file-earmark-pdf text-danger fs-5" aria-hidden="true" />
                        <div class="min-w-0">
                            <h2 class="samuel-pdf-title text-truncate">{{ title }}</h2>
                            <p v-if="subtitle" class="samuel-pdf-subtitle text-truncate">{{ subtitle }}</p>
                        </div>
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                        <a
                            v-if="resolvedBlobUrl"
                            :href="resolvedBlobUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="cdh-btn cdh-btn--secondary btn btn-sm"
                        >
                            <i class="bi bi-box-arrow-up-right" aria-hidden="true" />
                            <span class="d-none d-sm-inline">Abrir aparte</span>
                        </a>
                        <a
                            v-if="resolvedBlobUrl"
                            :href="resolvedBlobUrl"
                            :download="`${title.replace(/[^a-zA-Z0-9_-]+/g, '_')}.pdf`"
                            class="cdh-btn cdh-btn--ghost btn btn-sm"
                        >
                            <i class="bi bi-download" aria-hidden="true" />
                            <span class="d-none d-sm-inline">Descargar</span>
                        </a>
                        <button
                            type="button"
                            class="btn-close ms-1"
                            aria-label="Cerrar vista previa"
                            @click="emit('close')"
                        />
                    </div>
                </header>

                <div class="samuel-pdf-body">
                    <div v-if="loading" class="d-flex align-items-center justify-content-center h-100 bg-body">
                        <AppLoading label="Cargando documento PDF..." />
                    </div>
                    <div v-else-if="loadError" class="p-4 bg-body h-100 d-flex align-items-center justify-content-center">
                        <AppAlert variant="warning" class="mb-0" style="max-width: 520px">
                            {{ loadError }}
                        </AppAlert>
                    </div>
                    <iframe
                        v-else-if="resolvedBlobUrl"
                        :src="resolvedBlobUrl"
                        class="samuel-pdf-frame"
                        :title="`Vista previa de ${title}`"
                    />
                </div>
            </div>
        </div>
    </Teleport>
</template>

<style scoped>
.samuel-pdf-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1080;
    background: rgba(15, 23, 42, 0.62);
    backdrop-filter: blur(3px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 1rem;
}

.samuel-pdf-dialog {
    width: min(1040px, 100%);
    height: min(88vh, 860px);
    background: var(--cdh-surface, #fff);
    border-radius: 0.75rem;
    box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28);
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

.samuel-pdf-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.85rem 1.15rem;
    border-bottom: 1px solid var(--cdh-border, #e2e8f0);
}

.samuel-pdf-title-wrap {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    min-width: 0;
}

.samuel-pdf-title {
    margin: 0;
    font-size: 0.95rem;
    font-weight: 600;
}

.samuel-pdf-subtitle {
    margin: 0;
    font-size: 0.78rem;
    color: var(--cdh-muted, #64748b);
}

.samuel-pdf-body {
    flex: 1 1 auto;
    background: #1e293b;
}

.samuel-pdf-frame {
    width: 100%;
    height: 100%;
    border: 0;
    display: block;
}

@media (max-width: 767.98px) {
    .samuel-pdf-backdrop {
        padding: 0.35rem;
    }

    .samuel-pdf-dialog {
        height: 94vh;
        border-radius: 0.5rem;
    }
}
</style>
