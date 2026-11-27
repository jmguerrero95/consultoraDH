<script setup lang="ts">
import { ref, onMounted, onBeforeUnmount, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import AppAlert from '@/components/ui/AppAlert.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import FilterBar from '@/components/ui/FilterBar.vue';
import { api } from '@/services/api';
import { useAuthStore } from '@/stores/auth';

interface Conversation {
  id: number;
  subject: string;
  status: string;
  priority: string;
  origin_channel: string;
  client: { id: number; first_names: string; last_names: string; document_number: string };
  queue: { id: number; name: string };
  assignee?: { id: number; name: string };
  last_message_at: string;
  unread_count: number;
}

interface InboxFilters {
  queue?: number | '';
  assigned_to_me?: boolean;
  unassigned?: boolean;
  assignee?: number | '';
  status?: string;
  priority?: string;
  sla_state?: string;
  unread?: boolean;
  client_search?: string;
  page: number;
  per_page: number;
}

const router = useRouter();
const auth = useAuthStore();
const canReply = computed(() => auth.can('support.reply'));
const canAssign = computed(() => auth.can('support.assign'));

const conversations = ref<Conversation[]>([]);
const loading = ref(false);
const error = ref<string | null>(null);
const pagination = ref({ current_page: 1, last_page: 1, total: 0, per_page: 25 });

/** Bumped on every list request so only the newest answer is rendered. */
let requestId = 0;

const filters = ref<InboxFilters>({
  queue: '',
  assigned_to_me: false,
  unassigned: false,
  assignee: '',
  status: '',
  priority: '',
  sla_state: '',
  unread: false,
  client_search: '',
  page: 1,
  per_page: 25,
});

const queues = ref<{ id: number; name: string }[]>([]);
const assignees = ref<{ id: number; name: string }[]>([]);

const statusOptions = [
  { value: 'open', label: 'Abierta' },
  { value: 'waiting_staff', label: 'Esperando equipo' },
  { value: 'waiting_client', label: 'Esperando cliente' },
  { value: 'resolved', label: 'Resuelta' },
  { value: 'closed', label: 'Cerrada' },
];

const priorityOptions = [
  { value: 'normal', label: 'Normal' },
  { value: 'high', label: 'Alta' },
  { value: 'urgent', label: 'Urgente' },
];

const activeSecondaryFilterCount = computed(() => {
  let n = 0;
  if (filters.value.queue) n++;
  if (filters.value.assignee) n++;
  if (filters.value.status) n++;
  if (filters.value.priority) n++;
  if (filters.value.assigned_to_me) n++;
  if (filters.value.unassigned) n++;
  if (filters.value.unread) n++;
  return n;
});

const hasAnyFilters = computed(
  () => activeSecondaryFilterCount.value > 0 || Boolean(filters.value.client_search?.trim()),
);

function clearFilters() {
  filters.value.queue = '';
  filters.value.assignee = '';
  filters.value.status = '';
  filters.value.priority = '';
  filters.value.assigned_to_me = false;
  filters.value.unassigned = false;
  filters.value.unread = false;
  filters.value.client_search = '';
  onFilterChange();
}

const paginationRange = computed(() => {
  const last = pagination.value.last_page;
  const range: number[] = [];

  let start = Math.max(1, pagination.value.current_page - 2);
  let end = Math.min(last, pagination.value.current_page + 2);

  if (end - start < 4) {
    if (start === 1) end = Math.min(5, last);
    if (end === last) start = Math.max(1, last - 4);
  }

  for (let i = start; i <= end; i++) {
    range.push(i);
  }

  return range;
});

onMounted(() => {
  loadQueues();
  if (canAssign.value) {
    loadAssignees();
  }
  loadConversations();
});

async function loadQueues() {
  try {
    const response = await api.support.queues();
    queues.value = Array.isArray(response) ? response : (response.data ?? []);
  } catch (e) {
    console.error('Error loading queues:', e);
  }
}

async function loadAssignees() {
  try {
    const response = await api.support.agents();
    assignees.value = response.data.map((u) => ({ id: u.id, name: u.name }));
  } catch (e) {
    console.error('Error loading assignees:', e);
  }
}

async function loadConversations() {
  const current = ++requestId;

  loading.value = true;
  error.value = null;

  try {
    const params: Record<string, string | number | boolean | null | undefined> = {
      page: filters.value.page,
      per_page: filters.value.per_page,
    };

    if (filters.value.queue) params.queue = filters.value.queue;
    if (filters.value.assigned_to_me) params.assigned_to_me = true;
    if (filters.value.unassigned) params.unassigned = true;
    if (filters.value.assignee) params.assignee = filters.value.assignee;
    if (filters.value.status) params.status = filters.value.status;
    if (filters.value.priority) params.priority = filters.value.priority;
    if (filters.value.unread) params.unread = true;
    if (filters.value.client_search) params.client_search = filters.value.client_search;

    const response = await api.support.inbox<Conversation>(params);

    // Typing quickly or paging twice can leave two requests in flight; only the
    // last one may write, otherwise an older page replaces the one on screen.
    if (current !== requestId) {
      return;
    }

    conversations.value = response.data;
    pagination.value = {
      current_page: response.current_page,
      last_page: response.last_page,
      total: response.total,
      per_page: response.per_page,
    };
  } catch (e) {
    if (current !== requestId) {
      return;
    }

    error.value = 'Error al cargar conversaciones';
    console.error(e);
  } finally {
    if (current === requestId) {
      loading.value = false;
    }
  }
}

function onPageChange(page: number) {
  filters.value.page = page;
  loadConversations();
}

function onFilterChange() {
  filters.value.page = 1;
  loadConversations();
}

// Vue 3 has no `@input.debounce` modifier (Vue 2 did); it silently attached no
// listener, so typing in the client search filtered nothing. The debounce is
// explicit here, on the model, so it cannot be lost to a template modifier.
let clientSearchTimer: ReturnType<typeof setTimeout> | null = null;

watch(() => filters.value.client_search, () => {
  if (clientSearchTimer !== null) {
    clearTimeout(clientSearchTimer);
  }

  clientSearchTimer = setTimeout(() => {
    clientSearchTimer = null;
    onFilterChange();
  }, 300);
});

onBeforeUnmount(() => {
  if (clientSearchTimer !== null) {
    clearTimeout(clientSearchTimer);
  }
});

function openConversation(conversation: Conversation) {
  router.push(`/soporte/${conversation.id}`);
}

const statusLabel = (status?: string | null) => {
  const labels: Record<string, string> = {
    open: 'Abierta',
    waiting_staff: 'Esperando equipo',
    waiting_client: 'Esperando cliente',
    resolved: 'Resuelta',
    closed: 'Cerrada',
  };

  // `labels[status] || status` rendered an **empty badge** whenever `status` was missing or
  // unmapped: an absent value produced nothing at all rather than something readable. The
  // fallback says what is true — the application does not know — instead of showing a blank.
  return (status && labels[status]) || status || 'Sin estado';
};

const priorityLabel = (priority?: string | null) => {
  const labels: Record<string, string> = {
    normal: 'Normal',
    high: 'Alta',
    urgent: 'Urgente',
  };

  return (priority && labels[priority]) || priority || 'Sin prioridad';
};

/**
 * Badge colours that exist.
 *
 * These maps returned Tailwind class names (`bg-gray-100`, `text-gray-800`) in a Bootstrap
 * project with no Tailwind build, so every status and priority pill rendered with no
 * background at all.
 */
const statusBadgeClass = (status?: string | null) => {
  const classes: Record<string, string> = {
    open: 'bg-secondary text-white',
    waiting_staff: 'bg-warning text-dark',
    waiting_client: 'bg-info text-white',
    resolved: 'bg-success text-white',
    closed: 'bg-light text-dark border',
  };

  return (status && classes[status]) || 'bg-secondary text-white';
};

const priorityBadgeClass = (priority?: string | null) => {
  const classes: Record<string, string> = {
    normal: 'bg-light text-dark border',
    high: 'bg-warning text-dark',
    urgent: 'bg-danger text-white',
  };

  return (priority && classes[priority]) || 'bg-light text-dark border';
};

/**
 * When the last message arrived, or a readable stand-in.
 *
 * `new Date(null)` is the Unix epoch, not "now" — the constructor coerces `null` to `0`, so a
 * conversation with no messages rendered as `31/12/1969`, which is neither true nor obviously
 * wrong to a reader. The absence is the useful information here: nobody has answered it yet.
 */
const formatRelativeTime = (dateString?: string | null) => {
  if (!dateString) return 'Sin mensajes';

  const date = new Date(dateString);

  // An unparseable stamp is not silently the epoch either.
  if (Number.isNaN(date.getTime())) return 'Sin fecha';

  const now = new Date();
  const diffMs = now.getTime() - date.getTime();
  const diffMins = Math.floor(diffMs / 60000);
  const diffHours = Math.floor(diffMs / 3600000);
  const diffDays = Math.floor(diffMs / 86400000);

  if (diffMins < 1) return 'Ahora';
  if (diffMins < 60) return `hace ${diffMins} min`;
  if (diffHours < 24) return `hace ${diffHours} h`;
  if (diffDays < 7) return `hace ${diffDays} d`;
  return date.toLocaleDateString('es-CO');
};
</script>

<template>
  <div class="support-inbox cdh-stack-4">
    <div class="cdh-page-header mb-0">
      <div>
        <h1 class="cdh-page-header__title">Bandeja de soporte</h1>
        <p class="cdh-page-header__subtitle">Atienda conversaciones de clientes, colas y asignaciones del equipo.</p>
      </div>
      <div>
        <button v-if="canReply" type="button" class="btn btn-primary" @click="router.push('/soporte/nueva')">
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Nueva conversación
        </button>
      </div>
    </div>

    <!-- Filtros -->
    <FilterBar
      label="Filtros de soporte"
      :active-count="activeSecondaryFilterCount"
      :has-filters="hasAnyFilters"
      @clear="clearFilters"
    >
      <template #search>
        <div class="input-group">
          <span class="input-group-text bg-white"><i class="bi bi-search" aria-hidden="true" /></span>
          <input
            type="search"
            class="form-control"
            placeholder="Buscar cliente por nombre o documento..."
            v-model="filters.client_search"
          >
        </div>
      </template>

      <div class="row g-3 w-100">
        <div class="col-12 col-sm-6 col-md-3">
          <label class="form-label" for="support-filter-queue">Cola</label>
          <select id="support-filter-queue" class="form-select" v-model="filters.queue" @change="onFilterChange">
            <option value="">Todas</option>
            <option v-for="q in queues" :key="q.id" :value="q.id">{{ q.name }}</option>
          </select>
        </div>

        <div v-if="canAssign" class="col-12 col-sm-6 col-md-3">
          <label class="form-label" for="support-filter-assignee">Asignado</label>
          <select id="support-filter-assignee" class="form-select" v-model="filters.assignee" @change="onFilterChange">
            <option value="">Todos</option>
            <option v-for="a in assignees" :key="a.id" :value="a.id">{{ a.name }}</option>
          </select>
        </div>

        <div class="col-6 col-md-3">
          <label class="form-label" for="support-filter-status">Estado</label>
          <select id="support-filter-status" class="form-select" v-model="filters.status" @change="onFilterChange">
            <option value="">Todos</option>
            <option v-for="s in statusOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
          </select>
        </div>

        <div class="col-6 col-md-3">
          <label class="form-label" for="support-filter-priority">Prioridad</label>
          <select id="support-filter-priority" class="form-select" v-model="filters.priority" @change="onFilterChange">
            <option value="">Todas</option>
            <option v-for="p in priorityOptions" :key="p.value" :value="p.value">{{ p.label }}</option>
          </select>
        </div>

        <div class="col-12 d-flex flex-wrap gap-3 pt-1">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" v-model="filters.assigned_to_me" id="filter-assigned" @change="onFilterChange">
            <label class="form-check-label" for="filter-assigned">Mis asignadas</label>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" v-model="filters.unassigned" id="filter-unassigned" @change="onFilterChange">
            <label class="form-check-label" for="filter-unassigned">Sin asignar</label>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" v-model="filters.unread" id="filter-unread" @change="onFilterChange">
            <label class="form-check-label" for="filter-unread">No leídas</label>
          </div>
        </div>
      </div>
    </FilterBar>

    <!-- Lista de conversaciones -->
    <AppLoading v-if="loading" label="Cargando conversaciones..." />

    <AppAlert v-else-if="error" variant="danger" :message="error" />

    <AppEmptyState
      v-else-if="conversations.length === 0"
      icon="bi-inbox"
      title="No hay conversaciones"
      description="No hay conversaciones que coincidan con los filtros seleccionados."
      :action-label="canReply ? 'Nueva conversación' : undefined"
      :action-to="canReply ? '/soporte/nueva' : undefined"
    />

    <div v-else class="cdh-card">
      <div class="cdh-table-wrap">
        <table class="cdh-table">
          <thead>
            <tr>
              <th scope="col">Asunto / Cliente</th>
              <th scope="col">Cola</th>
              <th scope="col">Asignado</th>
              <th scope="col">Estado</th>
              <th scope="col">Prioridad</th>
              <th scope="col">Último mensaje</th>
              <th scope="col" class="cdh-num">No leídos</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="c in conversations"
              :key="c.id"
              class="cursor-pointer"
              :class="{ 'is-unread': c.unread_count > 0 }"
              @click="openConversation(c)"
            >
              <td data-label="Asunto">
                <div>
                  <RouterLink :to="`/soporte/${c.id}`" class="cdh-link fw-semibold" @click.stop>
                    {{ c.subject }}
                  </RouterLink>
                  <div class="cdh-muted small">
                    <template v-if="c.client">
                      {{ c.client.first_names }} {{ c.client.last_names }}
                      <template v-if="c.client.document_number">({{ c.client.document_number }})</template>
                    </template>
                    <template v-else>Sin cliente asociado</template>
                  </div>
                </div>
              </td>
              <td data-label="Cola">{{ c.queue?.name || '—' }}</td>
              <td data-label="Asignado">
                <span v-if="c.assignee">{{ c.assignee.name }}</span>
                <span v-else class="cdh-muted">Sin asignar</span>
              </td>
              <td data-label="Estado">
                <span :class="statusBadgeClass(c.status)" class="badge px-2 py-1">
                  {{ statusLabel(c.status) }}
                </span>
              </td>
              <td data-label="Prioridad">
                <span :class="priorityBadgeClass(c.priority)" class="badge px-2 py-1">
                  {{ priorityLabel(c.priority) }}
                </span>
              </td>
              <td data-label="Último mensaje" class="cdh-muted small">
                {{ formatRelativeTime(c.last_message_at) }}
              </td>
              <td data-label="No leídos" class="cdh-num">
                <span v-if="c.unread_count > 0" class="cdh-badge cdh-badge--info">{{ c.unread_count }}</span>
                <span v-else class="cdh-muted">0</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Paginación -->
    <nav v-if="pagination.last_page > 1" aria-label="Paginación">
      <ul class="pagination justify-content-center mb-0">
        <li class="page-item" :class="{ disabled: pagination.current_page === 1 }">
          <button type="button" class="page-link" @click="onPageChange(pagination.current_page - 1)" :disabled="pagination.current_page === 1">&laquo;</button>
        </li>
        <li v-for="p in paginationRange" :key="p" :class="{ 'page-item': true, active: pagination.current_page === p }">
          <button type="button" class="page-link" @click="onPageChange(p)">{{ p }}</button>
        </li>
        <li class="page-item" :class="{ disabled: pagination.current_page === pagination.last_page }">
          <button type="button" class="page-link" @click="onPageChange(pagination.current_page + 1)" :disabled="pagination.current_page === pagination.last_page">&raquo;</button>
        </li>
      </ul>
    </nav>
  </div>
</template>

<style scoped>
.cursor-pointer {
  cursor: pointer;
}

.is-unread td {
  background-color: var(--cdh-primary-soft);
}
</style>