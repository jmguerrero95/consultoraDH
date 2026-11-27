<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';

import AppWordmark from '@/components/brand/AppWordmark.vue';
import { useAuthStore } from '@/stores/auth';
import { puedeEntrar } from '@/router/permissions';

import type { RouteRecordNormalized } from 'vue-router';

/**
 * Primary navigation grouped by office workflow.
 *
 * Entries are derived from the router's own metadata, filtered by RBAC
 * permissions, and organised into 5 clear groups so non-technical office staff
 * can find any module at a glance without scrolling through a flat wall of links.
 */
const props = withDefaults(
    defineProps<{
        collapsed?: boolean;
    }>(),
    {
        collapsed: false,
    },
);

const emit = defineEmits<{
    close: [];
    'toggle-collapse': [];
}>();

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

const appVersion = computed(
    () => document.querySelector<HTMLMetaElement>('meta[name="app-version"]')?.content ?? '0.0.0',
);

type NavGroupKey = 'principal' | 'directorio' | 'finanzas' | 'gestion' | 'sistema';

const GROUP_ORDER: { key: NavGroupKey; label: string }[] = [
    { key: 'principal', label: 'Principal' },
    { key: 'directorio', label: 'Clientes y empresas' },
    { key: 'finanzas', label: 'Cartera y pagos' },
    { key: 'gestion', label: 'Gestión diaria' },
    { key: 'sistema', label: 'Sistema' },
];

const entries = computed(() => {
    const layout = router
        .getRoutes()
        .find((record) => record.children.length > 0 && record.meta.requiresAuth === true);

    const children = (layout?.children ?? []) as RouteRecordNormalized[];

    if (auth.user === null) {
        return [];
    }

    return children
        .filter((record) => record.meta.nav !== undefined)
        .filter((record) =>
            puedeEntrar(record.meta, (permission) => auth.can(permission)),
        )
        .sort((a, b) => (a.meta.nav?.order ?? 0) - (b.meta.nav?.order ?? 0));
});

const groupedEntries = computed(() => {
    return GROUP_ORDER.map((group) => ({
        key: group.key,
        label: group.label,
        items: entries.value.filter((entry) => (entry.meta.nav?.group ?? 'principal') === group.key),
    })).filter((group) => group.items.length > 0);
});

/** Highlight both the exact route and any nested detail/form/settings child route. */
function isActive(name: RouteRecordNormalized['name']): boolean {
    if (route.name === name) {
        return true;
    }

    return typeof route.meta.navParent === 'string' && route.meta.navParent === String(name);
}
</script>

<template>
    <div class="cdh-sidebar__header">
        <RouterLink
            to="/"
            class="cdh-wordmark cdh-wordmark--light cdh-wordmark--sm"
            :title="props.collapsed ? 'Consultora DH · Inicio' : undefined"
        >
            <AppWordmark light compact hide-descriptor />
        </RouterLink>

        <button
            type="button"
            class="cdh-sidebar__close"
            aria-label="Cerrar menú"
            @click="emit('close')"
        >
            <i class="bi bi-x-lg" aria-hidden="true" />
        </button>

        <button
            type="button"
            class="cdh-sidebar__collapse"
            :aria-label="props.collapsed ? 'Expandir menú lateral' : 'Contraer menú lateral'"
            :title="props.collapsed ? 'Expandir menú' : 'Contraer menú'"
            @click="emit('toggle-collapse')"
        >
            <i
                class="bi"
                :class="props.collapsed ? 'bi-layout-sidebar-inset' : 'bi-layout-sidebar'"
                aria-hidden="true"
            />
        </button>
    </div>

    <nav class="cdh-sidebar__nav" aria-label="Navegación principal">
        <div
            v-for="group in groupedEntries"
            :key="group.key"
            class="cdh-sidebar__group"
        >
            <p class="cdh-sidebar__section-label">{{ group.label }}</p>

            <RouterLink
                v-for="entry in group.items"
                :key="String(entry.name)"
                :to="{ name: entry.name }"
                class="cdh-nav-link"
                :class="{
                    'cdh-nav-link--active': isActive(entry.name),
                    'cdh-nav-link--featured': entry.name === 'asistente',
                }"
                :aria-current="isActive(entry.name) ? 'page' : undefined"
                :title="props.collapsed ? entry.meta.nav?.label : undefined"
            >
                <i class="bi" :class="entry.meta.nav?.icon" aria-hidden="true" />
                <span class="cdh-nav-link__label">{{ entry.meta.nav?.label }}</span>
            </RouterLink>
        </div>
    </nav>

    <div class="cdh-sidebar__footer">
        <p class="mb-0 cdh-sidebar__version">Consultora DH · v{{ appVersion }}</p>
    </div>
</template>
