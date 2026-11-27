<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';

import AppWordmark from '@/components/brand/AppWordmark.vue';
import NotificationBell from '@/components/layout/NotificationBell.vue';
import UserMenu from '@/components/layout/UserMenu.vue';
import { useAuthStore } from '@/stores/auth';

/**
 * Top navigation bar: mobile/tablet menu trigger, brand lockup when sidebar is
 * hidden, contextual breadcrumb trail, notifications and account menu.
 */
const emit = defineEmits<{ 'toggle-sidebar': [] }>();

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

const parentCrumb = computed<{ name: string; label: string } | null>(() => {
    const parentName = typeof route.meta.navParent === 'string' ? route.meta.navParent : null;

    if (parentName === null || parentName === String(route.name)) {
        return null;
    }

    const parentRecord = router.getRoutes().find((record) => record.name === parentName);
    const label = parentRecord?.meta.nav?.label ?? parentRecord?.meta.title;

    if (!label) {
        return null;
    }

    return { name: parentName, label };
});
</script>

<template>
    <header class="cdh-topbar">
        <button
            type="button"
            class="cdh-icon-btn cdh-topbar__toggle"
            aria-label="Abrir menú de navegación"
            @click="emit('toggle-sidebar')"
        >
            <i class="bi bi-list fs-5" aria-hidden="true" />
        </button>

        <!-- Visible whenever the sidebar collapses off-canvas (< 992px, both mobile and tablet). -->
        <RouterLink to="/" class="cdh-wordmark d-lg-none cdh-topbar__brand" aria-label="Consultora DH · Inicio">
            <AppWordmark compact hide-descriptor />
        </RouterLink>

        <!-- Contextual breadcrumb on desktop/tablet, compact title on narrow screens. -->
        <nav class="cdh-topbar__context" aria-label="Ubicación actual">
            <template v-if="parentCrumb">
                <RouterLink :to="{ name: parentCrumb.name }" class="cdh-topbar__crumb">
                    {{ parentCrumb.label }}
                </RouterLink>
                <i class="bi bi-chevron-right cdh-topbar__sep" aria-hidden="true" />
            </template>
            <span class="cdh-topbar__title">{{ route.meta.title }}</span>
        </nav>

        <span class="cdh-topbar__spacer" />

        <NotificationBell />

        <UserMenu v-if="auth.user" />
    </header>
</template>
