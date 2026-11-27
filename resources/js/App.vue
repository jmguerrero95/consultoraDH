<script setup lang="ts">
import { RouterView } from 'vue-router';

import PwaStatusBanner from '@/components/pwa/PwaStatusBanner.vue';
import AppToasts from '@/components/ui/AppToasts.vue';
import { useNavigationProgress } from '@/composables/useNavigationProgress';

/**
 * Root component. Authentication screens render without a shell, so the
 * top level only has to choose between the routed screen and nothing else.
 *
 * The progress bar and toast region belong here rather than inside AdminLayout
 * so authentication screens and the client portal receive the same feedback.
 */
const { navigating } = useNavigationProgress();
</script>

<template>
    <div
        v-if="navigating"
        class="cdh-nav-progress"
        role="progressbar"
        aria-label="Cargando la página"
        aria-busy="true"
    />

    <RouterView />

    <PwaStatusBanner />
    <AppToasts />
</template>
