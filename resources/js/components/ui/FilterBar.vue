<script setup lang="ts">
import { ref } from 'vue';

/**
 * Responsive filter toolbar for list screens.
 *
 * On desktop and tablet, all controls stay visible in a clean flex grid. On
 * phones (< 768px), only the primary search slot + a "Filtros" button with an
 * active-count badge stay above the list so users immediately see records
 * instead of scrolling past 400px of filter inputs.
 */
withDefaults(
    defineProps<{
        /** Number of secondary filters currently active (excluding primary search). */
        activeCount?: number;
        /** Whether any filter (including search) is active and can be cleared. */
        hasFilters?: boolean;
        /** Accessible label for the search landmark. */
        label?: string;
    }>(),
    {
        activeCount: 0,
        hasFilters: false,
        label: 'Filtros de búsqueda',
    },
);

const emit = defineEmits<{ clear: [] }>();
const expanded = ref(false);
</script>

<template>
    <div class="cdh-filters-shell" role="search" :aria-label="label">
        <div class="cdh-filters-shell__primary">
            <div class="cdh-filters-shell__search">
                <slot name="search" />
            </div>

            <div class="cdh-filters-shell__mobile-actions">
                <button
                    v-if="$slots.default"
                    type="button"
                    class="cdh-btn cdh-btn--secondary btn cdh-filters-shell__toggle"
                    :aria-expanded="expanded"
                    @click="expanded = !expanded"
                >
                    <i class="bi bi-funnel" aria-hidden="true" />
                    <span>Filtros</span>
                    <span v-if="activeCount > 0" class="cdh-filters-shell__badge">{{ activeCount }}</span>
                </button>

                <button
                    v-if="hasFilters"
                    type="button"
                    class="cdh-btn cdh-btn--ghost btn cdh-filters-shell__clear"
                    @click="emit('clear')"
                >
                    <i class="bi bi-x-circle" aria-hidden="true" />
                    <span>Limpiar</span>
                </button>
            </div>
        </div>

        <div
            v-if="$slots.default"
            class="cdh-filters-shell__panel"
            :class="{ 'cdh-filters-shell__panel--open': expanded }"
        >
            <slot />
        </div>
    </div>
</template>
