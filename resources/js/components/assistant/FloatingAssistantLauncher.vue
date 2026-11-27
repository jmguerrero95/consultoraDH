<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();
const route = useRoute();

const canUse = computed(() => auth.can('ai.use'));
const isOnAssistantPage = computed(() => route.name === 'asistente');
const showLauncher = computed(() => canUse.value && !isOnAssistantPage.value);

const STORAGE_OPEN = 'cdh.assistant.open';

const open = ref(false);
const loaded = ref(false);

const panel = defineAsyncComponent(() => import('./FloatingAssistant.vue'));

function storedOpen(): boolean {
    try {
        return window.localStorage.getItem(STORAGE_OPEN) === '1';
    } catch {
        return false;
    }
}

function persistOpen(value: boolean): void {
    try {
        window.localStorage.setItem(STORAGE_OPEN, value ? '1' : '0');
    } catch {
        // Storage can be unavailable (private mode, policy). The panel still
        // works for this session; it just will not reopen on the next load.
    }
}

function toggle(): void {
    loaded.value = true;
    open.value = !open.value;
    persistOpen(open.value);
}

function close(): void {
    open.value = false;
    persistOpen(false);
}

function openStored(): void {
    loaded.value = true;
    open.value = true;
}

onMounted(() => {
    if (canUse.value && storedOpen()) {
        openStored();
    }
});

// BUG-019. The permission list can arrive after mount while the session is
// restored; the launcher appears as soon as it does, without loading the panel.
watch(canUse, (value) => {
    if (value && storedOpen()) {
        openStored();
    }
});
</script>

<template>
    <div v-if="showLauncher" class="cdh-assistant">
        <!-- Shown on desktop/tablet when outside /asistente; on phones (< 768px)
             the bottom navigation bar opens /asistente directly without covering controls. -->
        <button
            v-if="!open"
            type="button"
            class="cdh-assistant__fab"
            :aria-expanded="open"
            aria-controls="cdh-assistant-panel"
            aria-label="Abrir el asistente de IA"
            title="Asistente IA"
            @click="toggle"
        >
            <i class="bi bi-stars" aria-hidden="true" />
        </button>

        <component :is="panel" v-if="loaded" v-show="open" :active="open" @close="close" />
    </div>
</template>

<style scoped>
.cdh-assistant {
    position: fixed;
    right: 1.25rem;
    bottom: 1.25rem;
    z-index: 1080;
}

.cdh-assistant__fab {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 3.25rem;
    height: 3.25rem;
    border: 0;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--cdh-primary-interactive, #0273c7) 0%, var(--cdh-primary, #1094d6) 100%);
    color: #fff;
    font-size: 1.35rem;
    box-shadow: 0 8px 24px rgba(2, 115, 199, 0.32);
    cursor: pointer;
    transition: transform var(--cdh-transition-fast), box-shadow var(--cdh-transition-fast);
}

.cdh-assistant__fab:hover {
    transform: translateY(-2px);
    box-shadow: 0 12px 28px rgba(2, 115, 199, 0.4);
}

@media (max-width: 767.98px) {
    .cdh-assistant__fab {
        display: none;
    }
}
</style>
