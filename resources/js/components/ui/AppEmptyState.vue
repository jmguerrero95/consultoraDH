<script setup lang="ts">
import { computed, useSlots } from 'vue';
import type { RouteLocationRaw } from 'vue-router';

import AppButton from '@/components/ui/AppButton.vue';

/**
 * Placeholder shown where a module or search has no items to show.
 *
 * Supports both a `description` prop (used across list and portal screens) and
 * the default slot so callers can pass plain text or rich guidance cleanly.
 */
const props = withDefaults(
    defineProps<{
        title: string;
        description?: string | null;
        icon?: string;
        /** Optional call to action. */
        actionLabel?: string | null;
        /** Optional route target for the call to action. */
        actionTo?: RouteLocationRaw | null;
    }>(),
    {
        description: null,
        icon: 'bi-inbox',
        actionLabel: null,
        actionTo: null,
    },
);

const emit = defineEmits<{ action: [] }>();
const slots = useSlots();

const hasSlot = computed(() => Boolean(slots.default));
const hasDescription = computed(() => Boolean(props.description?.trim()) || hasSlot.value);
</script>

<template>
    <div class="cdh-empty">
        <span class="cdh-empty__icon">
            <i class="bi" :class="icon" aria-hidden="true" />
        </span>

        <p class="cdh-empty__title">{{ title }}</p>

        <p v-if="hasDescription" class="cdh-empty__text">
            <slot>{{ description }}</slot>
        </p>

        <AppButton
            v-if="actionLabel"
            variant="secondary"
            size="sm"
            class="mt-3"
            :to="actionTo"
            @click="emit('action')"
        >
            {{ actionLabel }}
        </AppButton>
    </div>
</template>
