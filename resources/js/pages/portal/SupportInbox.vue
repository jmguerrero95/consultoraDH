<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import AppAlert from '@/components/ui/AppAlert.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import { api } from '@/services/api';

interface Conversation {
  id: number;
  subject: string;
  status: string;
  priority: string;
  origin_channel: string;
  queue: { id: number; name: string };
  last_message_at: string;
  unread_count: number;
}

interface InboxFilters {
  status?: string;
  page: number;
  per_page: number;
}

const _router = useRouter();

const conversations = ref<Conversation[]>([]);
const loading = ref(false);
const error = ref<string | null>(null);
const pagination = ref({ current_page: 1, last_page: 1, total: 0, per_page: 25 });

const filters = ref<InboxFilters>({
  status: undefined,
  page: 1,
  per_page: 25,
});

const statusOptions = [
  { value: 'open', label: 'Abierta' },
  { value: 'waiting_staff', label: 'En revisión' },
  { value: 'waiting_client', label: 'Esperando tu respuesta' },
  { value: 'resolved', label: 'Resuelta' },
  { value: 'closed', label: 'Cerrada' },
];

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
  loadConversations();
});

async function loadConversations() {
  loading.value = true;
  error.value = null;

  try {
    const params: Record<string, string | number | boolean | null | undefined> = {
      page: filters.value.page,
      per_page: filters.value.per_page,
    };

    if (filters.value.status) params.status = filters.value.status;

    // The portal's own endpoint, not the staff inbox: the staff route is guarded
    // by permissions a client does not hold, so asking it answered 403 and the
    // list rendered as empty.
    const response = await api.portal.inbox<Conversation>(params);
    conversations.value = response.data;
    pagination.value = {
      current_page: response.current_page,
      last_page: response.last_page,
      total: response.total,
      per_page: response.per_page,
    };
  } catch (e) {
    error.value = 'Error al cargar conversaciones';
    console.error(e);
  } finally {
    loading.value = false;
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

function openConversation(conversation: Conversation) {
  _router.push(`/portal/soporte/${conversation.id}`);
}

const STATUS_LABELS: Record<string, string> = {
  open: 'Abierta',
  waiting_staff: 'En revisión',
  waiting_client: 'Esperando tu respuesta',
  resolved: 'Resuelta',
  closed: 'Cerrada',
};

const PRIORITY_LABELS: Record<string, string> = {
  normal: 'Normal',
  high: 'Alta',
  urgent: 'Urgente',
};

/**
 * A status never renders as an empty badge.
 *
 * `labels[status] || status` returned `''` when the value was missing or unknown, and an
 * empty pill on a support list reads as a broken layout rather than as a missing value.
 */
const statusLabel = (status?: string | null) =>
  (status ? STATUS_LABELS[status] ?? status : '') || 'Sin estado';

const priorityLabel = (priority?: string | null) =>
  (priority ? PRIORITY_LABELS[priority] ?? priority : '') || 'Sin prioridad';

/**
 * Badge colours that actually exist.
 */
const statusBadgeClass = (status?: string | null) => {
  const classes: Record<string, string> = {
    open: 'cdh-badge--neutral',
    waiting_staff: 'cdh-badge--warning',
    waiting_client: 'cdh-badge--info',
    resolved: 'cdh-badge--success',
    closed: 'cdh-badge--neutral',
  };

  return (status && classes[status]) || 'cdh-badge--neutral';
};

const priorityBadgeClass = (priority?: string | null) => {
  const classes: Record<string, string> = {
    normal: 'cdh-badge--neutral',
    high: 'cdh-badge--warning',
    urgent: 'cdh-badge--danger',
  };

  return (priority && classes[priority]) || 'cdh-badge--neutral';
};

const formatRelativeTime = (dateString?: string | null) => {
  if (!dateString) return '—';

  const date = new Date(dateString);
  const timestamp = date.getTime();

  if (Number.isNaN(timestamp)) return '—';

  const diffMins = Math.floor((Date.now() - timestamp) / 60000);
  const diffHours = Math.floor(diffMins / 60);
  const diffDays = Math.floor(diffHours / 24);

  if (diffMins < 1) return 'Ahora';
  if (diffMins < 60) return `hace ${diffMins} min`;
  if (diffHours < 24) return `hace ${diffHours} h`;
  if (diffDays < 7) return `hace ${diffDays} d`;

  return date.toLocaleDateString('es-CO');
};
</script>

<template>
  <div class="portal-support-inbox cdh-stack-4">
    <div class="cdh-page-header mb-0">
      <div>
        <h1 class="cdh-page-header__title">Mis conversaciones de soporte</h1>
        <p class="cdh-page-header__subtitle">Consulte sus tickets o inicie una nueva consulta con nuestro equipo.</p>
      </div>
      <div>
        <button type="button" class="btn btn-primary" @click="_router.push('/portal/soporte/nueva')">
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Nueva conversación
        </button>
      </div>
    </div>

    <!-- Filtros -->
    <div class="cdh-card">
      <div class="cdh-card__body">
        <div class="row g-3 align-items-end">
          <div class="col-12 col-sm-6 col-md-4">
            <label class="form-label" for="portal-support-status">Estado</label>
            <select
              id="portal-support-status"
              class="form-select"
              v-model="filters.status"
              @change="onFilterChange"
            >
              <option value="">Todos</option>
              <option v-for="s in statusOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
            </select>
          </div>
        </div>
      </div>
    </div>

    <!-- Lista de conversaciones -->
    <AppLoading v-if="loading" label="Cargando conversaciones..." />

    <AppAlert v-else-if="error" variant="danger" :message="error" />

    <AppEmptyState
      v-else-if="conversations.length === 0"
      icon="bi-chat-dots"
      title="No hay conversaciones"
      description="No encontramos conversaciones que coincidan con el filtro seleccionado."
      action-label="Nueva conversación"
      action-to="/portal/soporte/nueva"
    />

    <div v-else class="cdh-card">
      <div class="cdh-table-wrap">
        <table class="cdh-table">
          <thead>
            <tr>
              <th scope="col">Asunto</th>
              <th scope="col">Cola</th>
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
                <RouterLink :to="`/portal/soporte/${c.id}`" class="cdh-link fw-semibold" @click.stop>
                  {{ c.subject }}
                </RouterLink>
              </td>
              <td data-label="Cola">{{ c.queue?.name || '—' }}</td>
              <td data-label="Estado">
                <span class="cdh-badge" :class="statusBadgeClass(c.status)">
                  {{ statusLabel(c.status) }}
                </span>
              </td>
              <td data-label="Prioridad">
                <span class="cdh-badge" :class="priorityBadgeClass(c.priority)">
                  {{ priorityLabel(c.priority) }}
                </span>
              </td>
              <td data-label="Último mensaje" class="cdh-muted">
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