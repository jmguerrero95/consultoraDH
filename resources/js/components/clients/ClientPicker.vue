<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, useTemplateRef, watch } from 'vue'
import { businessApi } from '@/services/api'

/**
 * Search a client by name or document and choose one.
 *
 * ## Why this exists
 *
 * Three screens asked an operator to type a client's **internal id** into a number field:
 * "Registrar novedad" wanted `Cliente (id)`, "Crear tarea" wanted `Cliente (id, opcional)`, and
 * "Adjuntar documento" popped `prompt('Id del cliente:')`. Nobody can look up a person's
 * payroll row from a number, so these forms were unusable for anybody who did not have the
 * database open.
 *
 * The backend contract is unchanged — it still wants an id — so this resolves a name or a
 * document into that id and hands back the same `v-model`.
 *
 * ## What it shows
 *
 * Both the name **and** the document, because "Julieth Santiago" is rarely unique and picking
 * the wrong one records a novelty or a task against the wrong person. When a search returns
 * nothing it says so, rather than leaving an empty list that looks like a broken form.
 *
 * ## Why the list loads on open
 *
 * An empty list until the operator typed is the behaviour this replaces elsewhere in the
 * application (see `PaymentListPage`): the field looked broken before it was ever used. The
 * first page is loaded when the picker is shown, and `per_page` is one of the sizes the list
 * endpoint accepts, so this never pulls the whole client table and never answers 422.
 */
// `defineProps` without an assignment: the template reads the props directly, so binding them
// to a local would only produce an unused variable.
const props = withDefaults(
    defineProps<{
        // Widened on purpose: an empty `<select>` or a number input left blank hands back `''`,
        // which is not `null` and used to render "Cliente seleccionado (id )".
        modelValue: number | string | null
        label?: string
        optional?: boolean
        /** Pre-selected client, shown before any search — used for the task form. */
        selectedLabel?: string | null
    }>(),
    {
        label: 'Cliente',
        optional: false,
        selectedLabel: null,
    },
)

const emit = defineEmits<{ 'update:modelValue': [value: number | null] }>()

interface ClientOption {
    id: number
    label: string
    document: string
}

const search = ref('')
const options = ref<ClientOption[]>([])
const loading = ref(false)
const error = ref<string | null>(null)
/** Only once the operator has typed does "no matches" mean anything. */
const typed = ref(false)

interface ClientSummary {
    id: number
    full_name?: string
    first_names?: string
    last_names?: string
    document_number?: string
    document_type?: string
}

/** The real selection, normalised: `''`, `undefined` and `null` all mean "none". */
const selectedId = computed<number | null>(() => {
    const raw = props.modelValue

    if (raw === null || raw === undefined || raw === '') {
        return null
    }

    const value = Number(raw)

    return Number.isFinite(value) ? value : null
})

/**
 * A selection resolved from the server when it is not in the current results.
 *
 * Editing an existing record preselects an id without a label, and the old
 * fallback printed `Cliente #12` — an internal number, not a person. Asking the
 * server for that one client gives the name and document the operator needs to
 * confirm they are editing the right person.
 */
const resolvedSelection = ref<{ id: number; label: string } | null>(null)

/** What to name the current selection, preferring the caller's own label when it has one. */
const selectedName = computed(() => {
    if (props.selectedLabel) {
        return props.selectedLabel
    }

    const chosen = options.value.find((option) => option.id === selectedId.value)

    if (chosen) {
        return chosen.label
    }

    if (resolvedSelection.value?.id === selectedId.value) {
        return resolvedSelection.value.label
    }

    return selectedId.value === null ? '' : 'Cliente seleccionado'
})

/** "Nombre — CC 12345678": both halves, because a name alone is rarely unique. */
function describe(client: ClientSummary): string {
    const name = client.full_name ?? [client.first_names, client.last_names].filter(Boolean).join(' ')

    return [name, client.document_type ? `${client.document_type} ${client.document_number ?? ''}`.trim() : client.document_number]
        .filter(Boolean)
        .join(' — ')
}

// Only the newest answer may write to the list: a slow first keystroke must not
// overwrite the results of the second one.
let requestId = 0

async function runSearch(): Promise<void> {
    const current = ++requestId
    loading.value = true
    error.value = null

    try {
        // A bounded page: the list is a picker, not a table, and loading every client to fill
        // a dropdown would be slower and leak more than it helps. `25` is one of the three
        // page sizes the endpoint accepts; `15` answered 422.
        const payload = await businessApi.clients.list({ search: search.value.trim(), per_page: 25 })

        if (current !== requestId) {
            return
        }

        options.value = payload.clients.map((client: ClientSummary) => ({
            id: client.id,
            label: describe(client),
            document: `${client.document_type ?? ''} ${client.document_number ?? ''}`.trim(),
        }))
    } catch {
        if (current !== requestId) {
            return
        }

        // An empty list here would be indistinguishable from "no matches", so the failure is
        // stated. Picking a client is never guessable from an error.
        options.value = []
        error.value = 'No fue posible buscar clientes. Intente de nuevo.'
    } finally {
        if (current === requestId) {
            loading.value = false
        }
    }
}

let debounce: ReturnType<typeof setTimeout> | null = null
// Set while `search` is changed by the component itself (choosing or clearing), so the
// watcher does not fire a redundant request for a value the user did not type.
let skipNextWatch = false

function scheduleSearch(delay: number): void {
    if (debounce !== null) {
        clearTimeout(debounce)
    }

    debounce = setTimeout(() => {
        debounce = null
        void runSearch()
    }, delay)
}

function choose(option: ClientOption): void {
    emit('update:modelValue', option.id)
    skipNextWatch = true
    search.value = option.label
    options.value = []
    typed.value = false
}

function clear(): void {
    emit('update:modelValue', null)
    skipNextWatch = true
    search.value = ''
    typed.value = false
    scheduleSearch(0)
}

watch(search, () => {
    if (skipNextWatch) {
        skipNextWatch = false

        return
    }

    typed.value = true
    // Debounced: typing "Santiago" is one request, not eight.
    scheduleSearch(300)
})

// Resolve a preselected id that is not among the search results, so the
// confirmation line shows a name rather than an internal number.
watch(selectedId, async (id) => {
    resolvedSelection.value = null

    if (id === null || props.selectedLabel) {
        return
    }

    if (options.value.some((option) => option.id === id)) {
        return
    }

    try {
        const payload = await businessApi.clients.show(id)

        // The selection may have changed while the request was in flight.
        if (selectedId.value === id) {
            resolvedSelection.value = { id, label: describe(payload.client) }
        }
    } catch {
        // The selection stays usable; the line falls back to a neutral label
        // rather than inventing a name.
    }
}, { immediate: true })

const pickerId = useId()
const inputId = computed(() => `client-picker-${pickerId}`)
const listboxId = computed(() => `client-picker-list-${pickerId}`)
const rootEl = useTemplateRef<HTMLDivElement>('rootEl')
const dropdownOpen = ref(false)
let initialLoaded = false

function ensureInitialLoad(): void {
    if (!initialLoaded && options.value.length === 0 && !loading.value) {
        initialLoaded = true
        void runSearch()
    }
}

function onDocumentPointerDown(event: PointerEvent): void {
    const target = event.target as Node | null

    if (dropdownOpen.value && target !== null && !rootEl.value?.contains(target)) {
        dropdownOpen.value = false
    }
}

onMounted(() => {
    document.addEventListener('pointerdown', onDocumentPointerDown)
})

onBeforeUnmount(() => {
    if (debounce !== null) {
        clearTimeout(debounce)
    }

    document.removeEventListener('pointerdown', onDocumentPointerDown)

    // Any in-flight answer is ignored: the component is gone.
    requestId++
})

defineExpose({ reload: runSearch })
</script>

<template>
    <div ref="rootEl" class="cdh-client-picker">
        <label class="cdh-form-label" :for="inputId">
            {{ label }}
            <span v-if="optional" class="cdh-text-xs cdh-text-muted fw-normal">(opcional)</span>
        </label>

        <input
            :id="inputId"
            v-model="search"
            type="search"
            class="form-control form-control-sm"
            placeholder="Buscar por nombre o documento…"
            autocomplete="off"
            role="combobox"
            :aria-expanded="dropdownOpen && options.length > 0"
            :aria-controls="listboxId"
            @focus="dropdownOpen = true; ensureInitialLoad()"
            @input="dropdownOpen = true; ensureInitialLoad()"
            @keydown.escape="dropdownOpen = false"
        />

        <p v-if="loading" class="cdh-form-hint mb-0" role="status">Buscando…</p>
        <p v-else-if="error" class="cdh-form-error mb-0" role="alert">{{ error }}</p>
        <p v-else-if="dropdownOpen && typed && options.length === 0" class="cdh-form-hint mb-0" role="status">
            No se encontraron clientes con «{{ search }}».
        </p>

        <ul
            v-if="dropdownOpen && options.length > 0"
            :id="listboxId"
            role="listbox"
            class="list-group list-group-flush mt-1 client-picker__results"
        >
            <li
                v-for="option in options"
                :key="option.id"
                role="option"
                :aria-selected="option.id === selectedId"
                class="list-group-item list-group-item-action client-picker__option"
                :class="{ active: option.id === selectedId }"
                tabindex="0"
                @click="choose(option); dropdownOpen = false"
                @keydown.enter.prevent="choose(option); dropdownOpen = false"
                @keydown.space.prevent="choose(option); dropdownOpen = false"
            >
                {{ option.label }}
            </li>
        </ul>

        <div v-if="selectedId !== null" class="client-picker__selected mt-1">
            <span>Seleccionado: <strong>{{ selectedName }}</strong></span>
            <button
                type="button"
                class="cdh-btn cdh-btn--ghost cdh-btn--sm btn btn-sm"
                @click="clear(); dropdownOpen = true"
            >
                Cambiar
            </button>
        </div>
    </div>
</template>

<style scoped>
.cdh-client-picker {
    position: relative;
}

.client-picker__results {
    max-height: 13rem;
    overflow-y: auto;
    border: 1px solid var(--cdh-border-strong, #c5d0dc);
    border-radius: var(--cdh-radius, 8px);
    box-shadow: var(--cdh-shadow-sm);
    background: var(--cdh-surface, #fff);
}

.client-picker__option {
    min-height: 2.5rem;
    display: flex;
    align-items: center;
    cursor: pointer;
    font-size: var(--cdh-font-size-sm, 0.8125rem);
}

.client-picker__selected {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding: 0.35rem 0.65rem;
    border-radius: var(--cdh-radius, 8px);
    background: var(--cdh-primary-subtle, #eaf7ff);
    border: 1px solid var(--cdh-primary-border, #bfe3f7);
    font-size: var(--cdh-font-size-xs, 0.75rem);
}
</style>
