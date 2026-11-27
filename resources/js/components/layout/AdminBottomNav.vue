<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink, useRoute } from 'vue-router';

import { useAuthStore } from '@/stores/auth';

/**
 * Fixed bottom navigation bar for phones (< 768px).
 *
 * Gives non-technical office staff direct thumb access to the 4 most-used areas
 * plus the full grouped menu drawer, respecting RBAC permissions. Because the
 * AI assistant is right here on mobile, the floating FAB is hidden on phones
 * and never covers table actions or form buttons.
 */
const emit = defineEmits<{ 'toggle-sidebar': [] }>();

const auth = useAuthStore();
const route = useRoute();

interface BottomNavItem {
    name: string;
    label: string;
    icon: string;
    activeMatches: string[];
}

const primaryItems = computed<BottomNavItem[]>(() => {
    const items: BottomNavItem[] = [
        {
            name: 'dashboard',
            label: 'Inicio',
            icon: 'bi-house-door',
            activeMatches: ['dashboard', 'home'],
        },
    ];

    if (auth.can('clients.view')) {
        items.push({
            name: 'clients',
            label: 'Clientes',
            icon: 'bi-people',
            activeMatches: ['clients'],
        });
    } else if (auth.can('companies.view')) {
        items.push({
            name: 'companies',
            label: 'Empresas',
            icon: 'bi-building',
            activeMatches: ['companies'],
        });
    }

    if (auth.can('receivables.view')) {
        items.push({
            name: 'receivables',
            label: 'Cartera',
            icon: 'bi-wallet2',
            activeMatches: ['receivables'],
        });
    } else if (auth.can('payments.view')) {
        items.push({
            name: 'payments',
            label: 'Pagos',
            icon: 'bi-cash-coin',
            activeMatches: ['payments'],
        });
    } else if (auth.can('novelties.view') || auth.can('tasks.view')) {
        items.push({
            name: 'operacion',
            label: 'Operación',
            icon: 'bi-check2-square',
            activeMatches: ['operacion'],
        });
    }

    if (auth.can('ai.use')) {
        items.push({
            name: 'asistente',
            label: 'Asistente',
            icon: 'bi-stars',
            activeMatches: ['asistente'],
        });
    } else if (auth.can('support.view')) {
        items.push({
            name: 'support',
            label: 'Soporte',
            icon: 'bi-headset',
            activeMatches: ['support'],
        });
    }

    return items.slice(0, 4);
});

function isActive(item: BottomNavItem): boolean {
    const current = String(route.name ?? '');
    const parent = typeof route.meta.navParent === 'string' ? route.meta.navParent : '';

    return item.activeMatches.includes(current) || item.activeMatches.includes(parent);
}
</script>

<template>
    <nav class="cdh-bottom-nav" aria-label="Accesos rápidos">
        <RouterLink
            v-for="item in primaryItems"
            :key="item.name"
            :to="{ name: item.name }"
            class="cdh-bottom-nav__item"
            :class="{ 'cdh-bottom-nav__item--active': isActive(item) }"
            :aria-current="isActive(item) ? 'page' : undefined"
        >
            <i class="bi" :class="item.icon" aria-hidden="true" />
            <span>{{ item.label }}</span>
        </RouterLink>

        <button
            type="button"
            class="cdh-bottom-nav__item"
            aria-label="Abrir menú completo"
            @click="emit('toggle-sidebar')"
        >
            <i class="bi bi-grid" aria-hidden="true" />
            <span>Menú</span>
        </button>
    </nav>
</template>
