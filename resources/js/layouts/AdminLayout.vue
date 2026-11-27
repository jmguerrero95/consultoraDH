<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

import AdminBottomNav from '@/components/layout/AdminBottomNav.vue';
import AdminSidebar from '@/components/layout/AdminSidebar.vue';
import AdminTopbar from '@/components/layout/AdminTopbar.vue';
import FloatingAssistantLauncher from '@/components/assistant/FloatingAssistantLauncher.vue';

/**
 * Application shell for every authenticated screen.
 *
 * On desktop the sidebar is permanent (and optionally collapsible to icons);
 * below 992px it becomes an off-canvas drawer that closes on navigation, on
 * Escape and when the backdrop or close button is pressed. Below 768px a fixed
 * bottom bar provides 1-tap thumb access to key workflows.
 */
const STORAGE_COLLAPSED = 'cdh.sidebar.collapsed';
const route = useRoute();

const sidebarOpen = ref(false);
const sidebarCollapsed = ref(readCollapsed());

function readCollapsed(): boolean {
    try {
        return window.localStorage.getItem(STORAGE_COLLAPSED) === '1';
    } catch {
        return false;
    }
}

function toggleCollapse(): void {
    sidebarCollapsed.value = !sidebarCollapsed.value;

    try {
        window.localStorage.setItem(STORAGE_COLLAPSED, sidebarCollapsed.value ? '1' : '0');
    } catch {
        // Storage unavailable; toggle still works for this session.
    }
}

function closeSidebar(): void {
    sidebarOpen.value = false;
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        closeSidebar();
    }
}

watch(
    () => route.fullPath,
    () => closeSidebar(),
);

watch(sidebarOpen, (open) => {
    document.body.classList.toggle('cdh-no-scroll', open);
});

document.addEventListener('keydown', onKeydown);

onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown);
    document.body.classList.remove('cdh-no-scroll');
});
</script>

<template>
    <div class="cdh-shell" :class="{ 'cdh-shell--collapsed': sidebarCollapsed }">
        <a class="cdh-skip-link" href="#cdh-main-content">Saltar al contenido principal</a>

        <aside
            id="cdh-sidebar"
            class="cdh-sidebar"
            :class="{
                'cdh-sidebar--open': sidebarOpen,
                'cdh-sidebar--collapsed': sidebarCollapsed,
            }"
            :aria-hidden="undefined"
        >
            <AdminSidebar
                :collapsed="sidebarCollapsed"
                @close="closeSidebar"
                @toggle-collapse="toggleCollapse"
            />
        </aside>

        <button
            v-if="sidebarOpen"
            type="button"
            class="cdh-sidebar__scrim"
            aria-label="Cerrar menú de navegación"
            @click="closeSidebar"
        />

        <div class="cdh-main">
            <AdminTopbar @toggle-sidebar="sidebarOpen = !sidebarOpen" />

            <main id="cdh-main-content" class="cdh-content" tabindex="-1">
                <RouterView />
            </main>
        </div>

        <AdminBottomNav @toggle-sidebar="sidebarOpen = !sidebarOpen" />

        <!-- Desktop/tablet floating assistant; hidden on /asistente and on phones (where bottom nav opens AI directly). -->
        <FloatingAssistantLauncher />
    </div>
</template>

<style>
/* Prevent the page behind the off-canvas sidebar from scrolling. */
.cdh-no-scroll {
    overflow: hidden;
}
</style>
