<script setup lang="ts">
import { usePwaLifecycle } from '@/composables/usePwaLifecycle';

const { isOffline, updateAvailable, applyUpdate, dismissUpdate } = usePwaLifecycle();
</script>

<template>
    <div v-if="isOffline || updateAvailable" class="cdh-pwa-banners" role="region" aria-label="Estado de la aplicación">
        <div v-if="isOffline" class="cdh-pwa-banner cdh-pwa-banner--offline" role="status" aria-live="polite">
            <i class="bi bi-wifi-off" aria-hidden="true" />
            <span>Sin conexión a internet. Algunas consultas requerirán reconectarse.</span>
        </div>

        <div v-if="updateAvailable" class="cdh-pwa-banner cdh-pwa-banner--update" role="status" aria-live="polite">
            <i class="bi bi-arrow-repeat" aria-hidden="true" />
            <span>Hay una nueva versión de Consultora DH disponible.</span>
            <div class="cdh-pwa-banner__actions">
                <button type="button" class="cdh-pwa-banner__btn" @click="applyUpdate">
                    Actualizar ahora
                </button>
                <button
                    type="button"
                    class="cdh-pwa-banner__close"
                    aria-label="Cerrar aviso"
                    @click="dismissUpdate"
                >
                    <i class="bi bi-x-lg" aria-hidden="true" />
                </button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.cdh-pwa-banners {
    position: fixed;
    left: 50%;
    bottom: calc(1rem + env(safe-area-inset-bottom, 0px));
    transform: translateX(-50%);
    z-index: 1085;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    width: min(34rem, calc(100vw - 1.5rem));
    pointer-events: none;
}

.cdh-pwa-banner {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    padding: 0.7rem 0.95rem;
    border-radius: var(--cdh-radius-lg, 12px);
    font-size: var(--cdh-font-size-sm, 0.875rem);
    box-shadow: var(--cdh-shadow-lg, 0 12px 28px rgba(12, 39, 66, 0.18));
    pointer-events: auto;
}

.cdh-pwa-banner--offline {
    background: #fff8e6;
    border: 1px solid #f0c36d;
    color: #6b4500;
}

.cdh-pwa-banner--update {
    background: #0c2742;
    border: 1px solid rgba(56, 189, 248, 0.35);
    color: #fff;
}

.cdh-pwa-banner__actions {
    margin-left: auto;
    display: flex;
    align-items: center;
    gap: 0.4rem;
    flex-shrink: 0;
}

.cdh-pwa-banner__btn {
    border: 0;
    border-radius: var(--cdh-radius-sm, 6px);
    background: #38bdf8;
    color: #081c30;
    font-size: 0.8rem;
    font-weight: 600;
    padding: 0.35rem 0.7rem;
    cursor: pointer;
}

.cdh-pwa-banner__close {
    border: 0;
    background: transparent;
    color: rgba(255, 255, 255, 0.8);
    padding: 0.25rem;
    cursor: pointer;
}

@media (max-width: 767.98px) {
    .cdh-pwa-banners {
        bottom: calc(var(--cdh-bottom-nav-height, 4rem) + 0.75rem + env(safe-area-inset-bottom, 0px));
    }
}
</style>
