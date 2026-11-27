<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppEmptyState from '@/components/ui/AppEmptyState.vue';
import SafeMarkdown from '@/components/ui/SafeMarkdown.vue';
import ArtifactCard from '@/components/assistant/ArtifactCard.vue';
import AttachmentPicker from '@/components/assistant/AttachmentPicker.vue';
import MicButton from '@/components/assistant/MicButton.vue';
import SpeakButton from '@/components/assistant/SpeakButton.vue';
import SuggestionHint from '@/components/assistant/SuggestionHint.vue';
import TaskPanel from '@/components/assistant/TaskPanel.vue';
import { useSuggestion } from '@/composables/useSuggestion';
import { useAiProgress } from '@/composables/useAiProgress';
import { useAiTasks } from '@/composables/useTasks';
import { useSuggestionContext } from '@/composables/useSuggestionContext';
import { useVoice } from '@/composables/useVoice';
import { useRoute } from 'vue-router';
import { ai, groupArtifactsByMessage, groupProposalsByMessage, newClientTurnId } from '@/services/ai';
import { useAuthStore } from '@/stores/auth';
import { humanizeToolName, proposalEntries } from '@/utils/aiLabels';
import { readDraft, writeDraft } from '@/utils/drafts';

import type { AiArtifact, AiAttachmentSummary, AiCapabilityAvailability, AiConversationSummary, AiMessagePayload, AiProposal, AiStatusPayload } from '@/services/ai';
import type { AiTaskPayload } from '@/composables/useTasks';

/**
 * The assistant screen.
 *
 * Two contracts this page depends on, both learned the hard way:
 *
 * - `request<T>` resolves with the decoded body, so a turn is `{ reply, ... }`
 *   and not `{ data: { reply } }`. Reading `.data` here is what left the
 *   transcript empty with nothing logged.
 * - The controller answers errors as `{ error: '...' }`. The shared error
 *   object carries that text, so it is surfaced verbatim rather than replaced
 *   with a generic apology that hides the actual cause.
 */

const conversations = ref<AiConversationSummary[]>([]);
const selectedId = ref<number | null>(null);
const messages = ref<AiMessagePayload[]>([]);
/** Proposals with no message to sit beside (created before this migration). */
const orphanProposals = ref<AiProposal[]>([]);
/** Files this conversation has produced, shown in the thread that asked for them. */
const artifacts = ref<AiArtifact[]>([]);
/** Files the person attached to this thread, rebuilt from the server on reload. */
const attachments = ref<AiAttachmentSummary[]>([]);
/** Whether the conversation drawer is open. Meaningful on mobile only. */
const drawerOpen = ref(false);
const sources = ref<{ title: string; url: string; domain: string }[]>([]);
const draft = ref('');
const sending = ref(false);
const loading = ref(true);
const status = ref<AiStatusPayload | null>(null);
const error = ref<string | null>(null);
/** The server's own account of a confirmed write, shown in green. */
const confirmation = ref<string | null>(null);

/** The conversation being renamed inline, and the title being typed. */
const editingId = ref<number | null>(null);
const editTitle = ref('');

/** The transcript element, so a new turn can be brought into view. */
const transcriptEl = ref<HTMLElement | null>(null);

/**
 * Whether the person has deliberately scrolled up.
 *
 * While they read an earlier answer, a new message must not drag them back to
 * the bottom. The flag is reset the moment they return to the latest turn.
 */
const pinnedUp = ref(false);

const auth = useAuthStore();

// Every keystroke is kept for this person and this thread, so an F5 — or an
// accidental navigation — does not throw away what was typed. Scoped to the
// user id and the conversation id, so nothing crosses accounts or threads.
watch(draft, (value) => {
    writeDraft(currentUserId(), selectedId.value, value);
});

// --- Background work -------------------------------------------------------
//
// One set of task states for the whole screen. The picker, the research and
// generate controls and the panel all report into `tasks`, so a file uploaded
// here is the same row the panel lists and the same one a push notification is
// about.
const tasks = useAiTasks();

const uploading = ref(false);

const uploadError = ref<string | null>(null);

const longRunningError = ref<string | null>(null);

const briefOpen = ref(false);

const briefFormat = ref('pdf');

const briefFilename = ref('documento');

const briefText = ref('');

/**
 * The background work that belongs to the thread on screen.
 *
 * A task remembers the conversation it was started from, so research asked for
 * here reports here, next to the question, rather than only in the panel at the
 * top of the page. Work with no conversation is shown too: it is this person's
 * work and it is still running.
 */
const inlineTasks = computed(() =>
    tasks.pending().filter((task) => (task.conversation_id ?? null) === (selectedId.value ?? null)),
);

const TASK_KIND_LABELS: Record<string, string> = {
    research: 'Investigando',
    document_generate: 'Generando documento',
    document_ingest: 'Procesando archivo',
};

/** A one-line, human description of what a task is doing right now. */
function taskLabel(task: AiTaskPayload): string {
    const base = task.stage && task.stage.trim() !== '' ? task.stage : (TASK_KIND_LABELS[task.kind] ?? 'Procesando');
    return task.name ? `${base}: ${task.name}` : base;
}

/**
 * Upload a document and queue its indexing.
 *
 * Sent without a conversation when none is selected yet: the work is queued and
 * persistent, so it does not need a thread to exist first, and refusing the
 * upload until somebody had asked a question would be an arbitrary rule. The
 * attachment can be read from any conversation afterwards.
 */
async function attachFile(file: File): Promise<void> {
    uploading.value = true;
    uploadError.value = null;

    try {
        // A conversation is opened first if there is none, so the attachment
        // belongs to a thread from the start. Uploading without one produced a
        // document no conversation could reach, which is the difference between
        // "the assistant read my file" and "it answered from its own memory".
        let conversationId = selectedId.value;

        if (conversationId === null) {
            const opened = await ai.openConversation();
            conversationId = opened.conversation_id;
            selectedId.value = conversationId;
        }

        await ai.uploadTask(file, conversationId);
        // The panel owns the list; refreshing it here is what makes the new row
        // appear without waiting for the next poll.
        await tasks.refresh();
    } catch (e) {
        // Said plainly and shown. A silent failure here is the worst outcome:
        // the person chose a file, watched nothing happen, and has no idea
        // whether it arrived.
        uploadError.value = readError(e, 'No fue posible adjuntar el archivo.');
    } finally {
        uploading.value = false;
    }
}

async function startResearch(): Promise<void> {
    const question = draft.value.trim();

    if (question === '') {
        longRunningError.value = 'Escribe la pregunta que quieres investigar.';

        return;
    }

    longRunningError.value = null;

    try {
        await ai.researchTask(question, selectedId.value);
        draft.value = '';
        await tasks.refresh();
    } catch (e) {
        longRunningError.value = readError(e, 'No fue posible iniciar la investigación.');
    }
}

async function startGeneration(): Promise<void> {
    longRunningError.value = null;

    try {
        await ai.generateTask(
            { format: briefFormat.value, filename: briefFilename.value, brief: briefText.value },
            selectedId.value,
        );
        briefOpen.value = false;
        briefText.value = '';
        await tasks.refresh();
    } catch (e) {
        longRunningError.value = readError(e, 'No fue posible iniciar la generación.');
    }
}

// Where an acceptance from another screen arrives.
//
// The suggested action is put in the composer and nothing more. Accepting a
// suggestion is a decision to *talk about* something; sending is a separate,
// deliberate act, and no administrative write happens on the way here.
const route = useRoute();

function applySuggestedAction(value: unknown): void {
    if (typeof value !== 'string' || value.trim() === '') {
        return;
    }

    draft.value = value.trim();
    focusComposer();
}

/**
 * Move the caret to the composer, so the prepared action is ready to be read,
 * corrected and sent rather than fired off unseen.
 */
function focusComposer(): void {
    if (typeof document === 'undefined') {
        return;
    }

    requestAnimationFrame(() => {
        document.getElementById('cdh-ai-input')?.focus();
    });
}

// Read on arrival and on any change, so a link that swaps the query while the
// screen is open still lands.
//
// `route` is optional: this page is mounted in tests without a router, and
// `useRoute()` returns nothing there. Reading `route.query` unguarded threw a
// TypeError before anything was rendered, which took every assertion on the
// screen down with it.
watch(() => route?.query?.suggested, applySuggestedAction, { immediate: true });

/**
 * The conversation an incoming link asked to open, or null.
 *
 * The widget's "open full page" link carries the active thread id, so arriving
 * here selects that same thread instead of starting an unrelated one.
 */
function conversationFromQuery(): number | null {
    const raw = route?.query?.conversation;
    const value = Array.isArray(raw) ? raw[0] : raw;

    if (typeof value !== 'string' || value.trim() === '') {
        return null;
    }

    const id = Number(value);

    return Number.isInteger(id) && id > 0 ? id : null;
}

// A link that swaps to another conversation while this screen is already open
// must land too, not only the first arrival.
watch(() => route?.query?.conversation, () => {
    const id = conversationFromQuery();

    if (id !== null && id !== selectedId.value) {
        void selectConversation(id);
    }
});

// Voice is optional everywhere: neither control appears where the browser
// cannot provide it, and the composer works exactly the same without them.
const { dictation, playback } = useVoice();

// The proactive side. Fetched once when the screen opens rather than on a
// timer: the cost and the interruption both belong to a person who is here.
const hint = useSuggestion();

// The assistant screen spans every module, so it has no single context of its
// own and therefore raises nothing by itself. It waits to be told what the
// person is actually doing, which the surrounding screens decide.
const { context: suggestionContext } = useSuggestionContext();

const enabled = computed(() => status.value?.ai_enabled === true);
const model = computed(() => status.value?.active_model ?? '—');

/**
 * What the assistant can do right now, per kind of operation.
 *
 * The single `state` cannot answer "can it read my spreadsheet?", which needs a
 * tool-capable provider *and* one authorised for private data. When the server
 * sends the per-operation report, this is the sentence the header shows.
 */
const capabilityRows = computed(() => Object.values(status.value?.capabilities ?? {}));

/** Operations the person should be warned about, if any. */
const limitedOperations = computed(() =>
    capabilityRows.value.filter((row) => !row.available),
);

/**
 * When the assistant works again.
 *
 * The server reports the *earliest* moment some eligible provider comes back,
 * and the worst case as the other end of the range. Both are shown when they
 * differ: a single number would be a promise the server cannot keep, and the
 * old worst-case number was a promise it should never make.
 */
function recoveryPhrase(row: AiCapabilityAvailability | undefined): string {
    const earliest = row?.retry_after_seconds ?? null;
    const latest = row?.retry_after_max_seconds ?? null;

    if (earliest === null || earliest <= 0) {
        return '';
    }

    if (latest !== null && latest > earliest) {
        return ` Vuelve a estar disponible entre ${formatRecovery(earliest)} y ${formatRecovery(latest)}.`;
    }

    return ` Vuelve a estar disponible en ${formatRecovery(earliest)}.`;
}

/** A short, human duration: "45 s" or "3 min". */
function formatRecovery(seconds: number): string {
    if (seconds < 60) {
        return `${seconds} s`;
    }

    const minutes = Math.round(seconds / 60);

    if (minutes < 60) {
        return `${minutes} min`;
    }

    return `${Math.round(minutes / 60)} h`;
}

/** An unconfigured provider is reported plainly rather than as a failure. */
const availability = computed(() => {
    if (!status.value) {
        return 'Comprobando el servicio…';
    }

    if (!status.value.ai_enabled) {
        return 'Asistente desactivado en este entorno.';
    }

    if (status.value.state === 'none') {
        return 'No hay ningún proveedor de IA configurado.';
    }

    // When the server reports availability per operation, that is more truthful
    // than the pool-wide state: it says whether the thing the person is about to
    // ask can actually be done.
    if (capabilityRows.value.length > 0) {
        const privateReady = status.value.capabilities?.internal_data;

        if (privateReady && !privateReady.available) {
            const reason = privateReady.reason
                ?? 'La consulta de datos internos está limitada en este momento.';

            return reason + recoveryPhrase(privateReady);
        }

        const degraded = limitedOperations.value.length > 0;

        if (status.value.state === 'quota_limited' || status.value.state === 'unavailable') {
            const recovery = recoveryPhrase(status.value.capabilities?.internal_data);

            return (status.value.state === 'quota_limited'
                ? 'El servicio de inteligencia artificial alcanzó temporalmente su límite de uso. Puedes reintentar cuando vuelva a estar disponible.'
                : 'No hay un proveedor de inteligencia artificial disponible en este momento; se reintentará automáticamente.') + recovery;
        }

        if (status.value.state === 'unchecked') {
            return degraded
                ? 'Servicio disponible para conversación; algunas operaciones están limitadas temporalmente.'
                : 'Servicio configurado; comprobando su disponibilidad con la primera consulta.';
        }

        const providers = status.value.independent_providers ?? 0;
        const backup = providers > 1 ? ' con respaldo automático' : '';

        return `Disponible${model.value !== '—' ? ` con ${model.value}` : ''}${backup}.`;
    }

    // Fallback for a server that does not yet send the capability report.
    switch (status.value.state) {
        case 'unavailable':
            return 'No hay un proveedor de inteligencia artificial disponible en este momento; se reintentará automáticamente.';
        case 'quota_limited':
            return 'El servicio de inteligencia artificial alcanzó temporalmente su límite de uso. Puedes reintentar cuando vuelva a estar disponible.';
        case 'fallback':
            return `Operativo con el proveedor de respaldo${model.value !== '—' ? ` (${model.value})` : ''}.`;
        case 'available':
            // Only a recent, observed answer is "disponible".
            return `Disponible${model.value !== '—' ? ` con ${model.value}` : ''}.`;
        default:
            // `unchecked`: configured, but with no recent proof it answers, so the
            // screen does not claim it is working.
            return 'Disponibilidad del servicio sin comprobar todavía.';
    }
});

onMounted(async () => {
    await Promise.all([loadStatus(), loadConversations()]);

    // A link from the widget names the conversation to open; otherwise reopen
    // the thread this person was last reading, so an F5 does not lose it.
    const target = conversationFromQuery() ?? storedSelected();

    if (target !== null && target !== selectedId.value) {
        await selectConversation(target);
    } else {
        // No thread named: restore whatever was typed for "new conversation".
        loadDraft();
    }

    loading.value = false;

    // After the page has settled, and independently of it: a suggestion that
    // failed to load must never keep the screen from opening.
    //
    // The assistant page is cross-module, so it asks with whatever context the
    // screen underneath it reports - and with none at all when there is none,
    // in which case nothing is fetched. That is the general shape every
    // integrated screen uses; this one only happens to sit on top of them.
    const context = suggestionContext();

    if (context !== null) {
        await hint.refresh(context.module, context.operation);
    }
});

/**
 * Take up a suggestion.
 *
 * Accepting does not open anything by itself - the server has recorded that the
 * person chose to talk about this. What follows is an ordinary first turn, so
 * the transcript, the proposals and the confirm flow all behave exactly as they
 * would if the person had typed the question themselves.
 *
 * The turn is sent **only** once the server has confirmed. Sending it
 * otherwise is the bug this guards: a rejected acceptance left the UI behaving
 * as though it had been accepted, so the assistant opened a conversation about a
 * problem the server still believed had never been raised.
 */
async function acceptHint(id: number): Promise<void> {
    const context = hint.suggestion.value;

    const confirmed = await hint.accept(id);

    if (!confirmed || context === null) {
        error.value = 'No fue posible registrar la sugerencia. Inténtalo de nuevo.';

        return;
    }

    draft.value = context.suggested_action;
    await send();
}

async function dismissHint(id: number): Promise<void> {
    await hint.dismiss(id);
}

async function loadStatus(): Promise<void> {
    try {
        status.value = await ai.status();
    } catch {
        status.value = null;
    }
}

async function loadConversations(): Promise<void> {
    try {
        const payload = await ai.conversations();
        conversations.value = payload.conversations;
    } catch (e) {
        error.value = readError(e, 'No fue posible cargar las conversaciones.');
    }
}

/** This person's id, for scoping a draft to them. */
function currentUserId(): number | null {
    return auth.user?.id ?? null;
}

/**
 * The thread this person was reading, kept across a reload.
 *
 * Only the id is stored; the messages are always re-read from the server. The
 * key carries the user id, so two accounts on one browser never reopen each
 * other's thread. It is cleared when the thread is deleted or cannot be loaded.
 */
const STORAGE_CONVERSATION = 'cdh.asistente.conversation';

function conversationStorageKey(): string {
    return `${STORAGE_CONVERSATION}.${currentUserId() ?? 'anon'}`;
}

function persistSelected(): void {
    try {
        if (selectedId.value === null) {
            window.localStorage.removeItem(conversationStorageKey());
        } else {
            window.localStorage.setItem(conversationStorageKey(), String(selectedId.value));
        }
    } catch {
        // Storage can be unavailable (private mode, policy). The page still
        // works for this session; it just will not reopen the thread.
    }
}

function storedSelected(): number | null {
    try {
        const raw = window.localStorage.getItem(conversationStorageKey());
        const value = raw === null ? Number.NaN : Number(raw);

        return Number.isInteger(value) && value > 0 ? value : null;
    } catch {
        return null;
    }
}

/**
 * Bring the latest turn into view, unless the person has scrolled up to read.
 *
 * `force` is used when the person themselves acted (sent a message), because
 * then following the newest turn is what they asked for.
 */
async function scrollToLatest(force = false): Promise<void> {
    await nextTick();

    const el = transcriptEl.value;

    if (el === null) {
        return;
    }

    if (force || !pinnedUp.value) {
        el.scrollTop = el.scrollHeight;
        pinnedUp.value = false;
    }
}

/** Remember whether the person is reading earlier in the transcript. */
function onTranscriptScroll(): void {
    const el = transcriptEl.value;

    if (el === null) {
        return;
    }

    pinnedUp.value = el.scrollHeight - el.scrollTop - el.clientHeight > 48;
}

/** Load the draft this person had for the thread now selected. */
function loadDraft(): void {
    draft.value = readDraft(currentUserId(), selectedId.value);
}

/** Persist the composer for the thread now selected, or clear it when empty. */
function persistDraft(): void {
    writeDraft(currentUserId(), selectedId.value, draft.value);
}

/**
 * Begin renaming a conversation in place.
 *
 * Renaming is presentation only: it changes no message and no proposal.
 */
function startRename(conversation: AiConversationSummary): void {
    editingId.value = conversation.id;
    editTitle.value = conversation.title ?? '';
}

function cancelRename(): void {
    editingId.value = null;
    editTitle.value = '';
}

async function saveRename(conversation: AiConversationSummary): Promise<void> {
    const title = editTitle.value.trim();

    if (title === '') {
        error.value = 'El título no puede estar vacío.';
        return;
    }

    try {
        const result = await ai.renameConversation(conversation.id, title);
        conversations.value = conversations.value.map((entry) =>
            entry.id === conversation.id ? { ...entry, title: result.title } : entry,
        );
        cancelRename();
    } catch (e) {
        error.value = readError(e, 'No fue posible renombrar la conversación.');
    }
}

/**
 * Delete a conversation after an explicit confirmation.
 *
 * The confirmation names the thread so it is unambiguous which one goes, and
 * the deletion is the server's: it removes this thread's files and nothing that
 * belongs to a business record.
 */
async function removeConversation(conversation: AiConversationSummary): Promise<void> {
    const label = conversation.title || 'esta conversación';

    if (!window.confirm(`¿Eliminar «${label}»? Esta acción no se puede deshacer.`)) {
        return;
    }

    try {
        await ai.deleteConversation(conversation.id);

        writeDraft(currentUserId(), conversation.id, '');
        conversations.value = conversations.value.filter((entry) => entry.id !== conversation.id);

        if (selectedId.value === conversation.id) {
            startNewConversation();
        }
    } catch (e) {
        error.value = readError(e, 'No fue posible eliminar la conversación.');
    }
}

let selectSeq = 0;

async function selectConversation(id: number): Promise<void> {
    const seq = ++selectSeq;

    // A draft typed for the thread being left is saved before it is replaced.
    persistDraft();

    selectedId.value = id;
    persistSelected();
    orphanProposals.value = [];
    sources.value = [];
    artifacts.value = [];
    attachments.value = [];
    error.value = null;
    confirmation.value = null;
    drawerOpen.value = false;

    // Dictation belongs to the turn being abandoned, not to the page. Recording
    // continues in the background otherwise, and the next thing captured is
    // typed into a conversation the person never chose.
    dictation.abandon();

    try {
        const payload = await ai.history(id);

        if (seq !== selectSeq) {
            return;
        }

        const { byMessage, orphan } = groupArtifactsByMessage(payload.artifacts ?? []);
        const { byMessage: proposalsByMessage, orphan: orphanProposalsLoaded } = groupProposalsByMessage(payload.proposals ?? []);

        messages.value = payload.messages
            // The transcript is the conversation between the person and the
            // assistant; tool rows are internal machinery, not turns.
            .filter((message) => message.role === 'user' || message.role === 'assistant')
            .map((message) => ({
                ...message,
                // §10: an older server omits `status`; treat it as completed.
                status: message.status ?? 'completed',
                // Files this reply produced, so they render under it rather than
                // at the foot of the page.
                artifacts: typeof message.id === 'number' ? (byMessage.get(message.id) ?? []) : [],
                // Proposals this question asked for, inline with it.
                proposals: typeof message.id === 'number' ? (proposalsByMessage.get(message.id) ?? []) : [],
            }));

        // Files with no reply to sit beside go to the collapsed section.
        artifacts.value = orphan;
        // Proposals with no message to sit beside (created before this migration)
        // go to the secondary section.
        orphanProposals.value = orphanProposalsLoaded;
        attachments.value = payload.attachments ?? [];
    } catch (e) {
        if (seq !== selectSeq) {
            return;
        }

        messages.value = [];
        artifacts.value = [];
        orphanProposals.value = [];
        attachments.value = [];
        // The thread is gone (deleted here or elsewhere) or unreadable. Forget
        // the pointer instead of reopening a dead id on every reload.
        selectedId.value = null;
        persistSelected();
        error.value = readError(e, 'No fue posible cargar la conversación.');
    }

    if (seq !== selectSeq) {
        return;
    }

    // The draft this person had for this thread, and the latest turn in view.
    loadDraft();
    void scrollToLatest();
}

function startNewConversation(): void {
    // Keep the text typed for the thread being left.
    persistDraft();

    selectedId.value = null;
    // Forget the thread pointer too: reopening the page after "Nueva" must not
    // jump back into the conversation the person just left.
    persistSelected();
    messages.value = [];
    orphanProposals.value = [];
    sources.value = [];
    artifacts.value = [];
    attachments.value = [];
    error.value = null;
    confirmation.value = null;
    drawerOpen.value = false;

    dictation.abandon();
    loadDraft();
}

/**
 * Ask. The backend creates the conversation when none is selected, so the id
 * comes back on the first turn rather than from a separate create call.
 *
 * `retry` sends a question that already failed, reusing its `client_turn_id`.
 * That is what makes the retry the same attempt rather than a second one: the
 * server updates the failed row in place, and if the first attempt had in fact
 * completed it replays the stored answer instead of running the turn again.
 */
async function send(retry?: AiMessagePayload): Promise<void> {
    const question = (retry?.content ?? draft.value).trim();

    if (question === '' || sending.value) {
        return;
    }

    // Every attempt carries an id the server can recognise. A retry keeps the
    // one it was first sent with; a new question gets a fresh one.
    const clientTurnId = retry?.client_turn_id ?? newClientTurnId();

    const isThisTurn = (message: AiMessagePayload): boolean =>
        message.role === 'user' && message.client_turn_id === clientTurnId;

    sending.value = true;
    error.value = null;
    confirmation.value = null;

    if (retry === undefined) {
        draft.value = '';
        // The question is on its way, so the stored draft is no longer pending.
        // The previous thread's key is cleared too: the id may change below.
        persistDraft();
        writeDraft(currentUserId(), selectedId.value, '');

        // Rendered immediately so the question stays on screen while the model
        // works. Its state is part of the bubble, so a failure survives a reload
        // and can be retried from the transcript.
        messages.value = [
            ...messages.value,
            {
                role: 'user',
                content: question,
                provider: null,
                model: null,
                created_at: null,
                proposals: [],
                status: 'processing',
                client_turn_id: clientTurnId,
            },
        ];
    } else {
        // A retry reuses the bubble that failed rather than adding a duplicate.
        messages.value = messages.value.map((message) =>
            message === retry ? { ...message, status: 'processing', client_turn_id: clientTurnId, error: null } : message,
        );
    }

    void scrollToLatest(true);

    try {
        const turn = await ai.ask(question, selectedId.value, clientTurnId);

        selectedId.value = turn.conversation_id;
        persistSelected();
        collectSources(turn.tools);

        // The attempt is now history: its state is what a reload will show.
        messages.value = messages.value.map((message) =>
            isThisTurn(message) ? { ...message, status: 'completed', error: null } : message,
        );

        const turnArtifacts = turn.artifacts ?? [];
        const hasReply = Boolean(turn.reply && turn.reply.trim() !== '');

        if (hasReply) {
            messages.value = [
                ...messages.value,
                {
                    role: 'assistant',
                    content: turn.reply,
                    provider: turn.provider,
                    model: turn.model,
                    created_at: null,
                    // The files this answer produced sit with it.
                    artifacts: turnArtifacts,
                },
            ];
        }

        // Attach any proposals to the user message that asked for them,
        // whether or not the turn produced a textual reply.
        if (turn.proposals.length > 0) {
            messages.value = messages.value.map((message) =>
                isThisTurn(message) ? { ...message, proposals: turn.proposals } : message,
            );
        }

        // Only move artifacts to the orphan section when there was no reply
        // bubble to attach them to (prevents duplicating reply artifacts).
        if (!hasReply && turnArtifacts.length > 0) {
            mergeArtifacts(turnArtifacts);
        }

        await loadConversations();
        void scrollToLatest();
    } catch (e) {
        // The question stays on screen, marked failed, with its own id. That is
        // the retry the person can act on: it survives a reload and does not
        // cost them the text they typed.
        const failure = readError(e, 'No fue posible completar la consulta.');

        // A first question creates its conversation before the provider is
        // asked. Adopting that id on failure is what lets an F5 show the failed
        // turn and makes the retry land in the same thread, not a new one.
        const failedId = conversationIdFromError(e);

        if (failedId !== null && selectedId.value === null) {
            selectedId.value = failedId;
            persistSelected();
            void loadConversations();
        }

        messages.value = messages.value.map((message) =>
            isThisTurn(message) ? { ...message, status: 'failed', error: failure } : message,
        );

        error.value = failure;
    } finally {
        sending.value = false;
    }
}

/**
 * Pull source links out of the turn's tool results so the answer can show what
 * it was based on. Only `web_search` results carry URLs; anything else is
 * internal data and is not rendered as a citation.
 */
function collectSources(tools: { tool: string; output: unknown }[] | undefined): void {
    if (!tools) {
        sources.value = [];
        return;
    }

    const found: { title: string; url: string; domain: string }[] = [];

    for (const entry of tools) {
        if (entry.tool !== 'web_search' || typeof entry.output !== 'object' || entry.output === null) {
            continue;
        }

        const results = (entry.output as { results?: unknown }).results;

        if (!Array.isArray(results)) {
            continue;
        }

        for (const item of results) {
            if (item && typeof item === 'object' && typeof (item as { url?: unknown }).url === 'string') {
                const row = item as { title?: string; url: string; domain?: string };
                found.push({ title: row.title || row.url, url: row.url, domain: row.domain ?? '' });
            }
        }
    }

    sources.value = found;
}

async function confirmProposal(id: number): Promise<void> {
    error.value = null;
    confirmation.value = null;

    try {
        const result = await ai.confirmProposal(id);

        // Remove from orphan proposals
        orphanProposals.value = orphanProposals.value.filter((proposal) => proposal.id !== id);
        // Also remove from inline proposals on messages
        messages.value = messages.value.map((message) => ({
            ...message,
            proposals: (message.proposals ?? []).filter((proposal) => proposal.id !== id),
        }));

        confirmation.value = describeResult(result.tool, result.result);

        // Deliberately no history reload here (PERF-01 B15). The proposal was
        // removed from the transcript above and the server's own sentence is
        // shown; re-downloading every message, artifact and attachment to
        // reflect one already-known change replaced the list the reader was
        // looking at and could move their scroll position. A reload still shows
        // the real thread because the server is the only store.
    } catch (e) {
        error.value = readError(e, 'No fue posible confirmar la propuesta.');
    }
}

async function rejectProposal(id: number): Promise<void> {
    error.value = null;

    try {
        await ai.rejectProposal(id);

        // Remove from orphan proposals
        orphanProposals.value = orphanProposals.value.filter((proposal) => proposal.id !== id);
        // Also remove from inline proposals on messages
        messages.value = messages.value.map((message) => ({
            ...message,
            proposals: (message.proposals ?? []).filter((proposal) => proposal.id !== id),
        }));
    } catch (e) {
        error.value = readError(e, 'No fue posible rechazar la propuesta.');
    }
}

/**
 * A key that survives appending a reply.
 *
 * The server assigns an id to a message that has been stored; an optimistic
 * turn only has its `client_turn_id`. Falling back to the row index keyed the
 * whole transcript by position, so appending a reply re-used the last key and
 * Vue patched the wrong nodes. A local reply belongs to the turn that produced
 * it, which is stable until the thread is reloaded.
 */
function messageKey(message: AiMessagePayload, index: number): string {
    if (typeof message.id === 'number') {
        return `server-${message.id}`;
    }

    if (message.client_turn_id !== null && message.client_turn_id !== undefined) {
        return `turn-${message.client_turn_id}-${message.role}`;
    }

    return `local-${index}`;
}

/**
 * Merge new artifacts into the ones already shown.
 *
 * Keyed by id, so a turn or a reload that reports a file already on screen does
 * not produce a second identical card.
 */
function mergeArtifacts(incoming: AiArtifact[]): void {
    if (incoming.length === 0) {
        return;
    }

    const seen = new Set(artifacts.value.map((artifact) => artifact.id));

    for (const artifact of incoming) {
        if (!seen.has(artifact.id)) {
            artifacts.value = [...artifacts.value, artifact];
            seen.add(artifact.id);
        }
    }
}

/** The server's own words about a confirmed write, or a plain acknowledgement. */
function describeResult(tool: string, result: unknown): string {
    if (result !== null && typeof result === 'object') {
        const message = (result as { message?: unknown }).message;

        if (typeof message === 'string' && message.trim() !== '') {
            return message;
        }
    }

    return `Acción aplicada: ${tool}.`;
}

/** Surface the server's own words; they are already free of internals. */
function readError(e: unknown, fallback: string): string {
    const message = (e as { message?: string } | null)?.message;
    return message !== undefined && message !== '' ? message : fallback;
}

/**
 * The conversation a failed turn belongs to, when the server reported it.
 *
 * Only used when no thread is selected yet: the backend creates the conversation
 * before asking the provider, so a failure on the first question would otherwise
 * leave that failed row unreachable from the page.
 */
function conversationIdFromError(e: unknown): number | null {
    const payload = (e as { payload?: { conversation_id?: unknown } } | null)?.payload;
    const id = payload?.conversation_id;

    return typeof id === 'number' && Number.isInteger(id) && id > 0 ? id : null;
}

/**
 * Append dictated speech to the draft.
 *
 * The transcript goes into the composer rather than being submitted: speech
 * recognition mishears names, numbers and accents, and sending an unedited
 * guess would put a wrong figure into a conversation about money.
 */
function appendDictation(text: string): void {
    const spoken = text.trim();

    if (spoken === '') {
        return;
    }

    draft.value = draft.value === '' ? spoken : `${draft.value} ${spoken}`;
}

/** Whether the background tasks popover/panel is open. Kept closed by default so
 *  old completed jobs never push the composer below the fold. */
const tasksOpen = ref(false);
/** Whether the secondary composer tools menu (+ Adjuntar / Investigar / Generar) is open on mobile. */
const toolsMenuOpen = ref(false);
/** Tracks which specific message is currently being read aloud by SpeakButton. */
const speakingMessageKey = ref<string | null>(null);

const progress = useAiProgress();

const activeTaskCount = computed(() =>
    tasks.tasks.value.filter((task) => !task.finished).length,
);

interface StarterPrompt {
    title: string;
    subtitle: string;
    icon: string;
    prompt: string;
}

const starterPrompts = computed<StarterPrompt[]>(() => {
    const items: StarterPrompt[] = [];

    if (auth.can('receivables.view')) {
        items.push({
            title: 'Revisar cartera vencida',
            subtitle: 'Saldos pendientes y clientes prioritarios',
            icon: 'bi-wallet2',
            prompt: '¿Qué clientes tienen saldo vencido actualmente y cuánto suma el total?',
        });
    }

    if (auth.can('payments.view')) {
        items.push({
            title: 'Pagos por conciliar',
            subtitle: 'Anticipos o pagos sin aplicar a deudas',
            icon: 'bi-cash-coin',
            prompt: 'Resúmeme los pagos recientes pendientes por aplicar o conciliar.',
        });
    }

    if (auth.can('clients.view')) {
        items.push({
            title: 'Resumen del portafolio',
            subtitle: 'Clientes activos, empresas y alertas',
            icon: 'bi-people',
            prompt: 'Dame un resumen claro del portafolio actual de clientes y empresas activas.',
        });
    }

    if (auth.can('tasks.create')) {
        items.push({
            title: 'Crear tarea operativa',
            subtitle: 'El asistente propone y tú confirmas',
            icon: 'bi-check2-square',
            prompt: 'Ayúdame a crear una tarea operativa de seguimiento para revisar la cartera esta semana.',
        });
    }

    if (items.length < 3) {
        items.push({
            title: 'Redactar un comunicado',
            subtitle: 'Correo formal o circular para clientes',
            icon: 'bi-file-earmark-text',
            prompt: 'Redacta un correo claro y amable recordando a un cliente la fecha de corte del mes.',
        });
    }

    return items.slice(0, 4);
});

function useStarterPrompt(prompt: string): void {
    draft.value = prompt;
    focusComposer();
}

watch(sending, (isSending) => {
    if (isSending) {
        progress.reset();
        void progress.subscribe();
    }
});

function onComposerEnter(): void {
    if (draft.value.trim() !== '' && !sending.value && !loading.value) {
        void send();
    }
}

/** Read one reply aloud and scope SpeakButton active state to that message. */
function readAloud(content: string, key: string): void {
    speakingMessageKey.value = key;
    playback.speak(content);
}

function formatDate(value: string | null): string {
    if (!value) {
        return '';
    }

    const parsed = new Date(value);
    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('es-CO');
}
</script>

<template>
    <div class="cdh-ai">
        <header class="cdh-ai__header">
            <div class="cdh-ai__header-title">
                <h1 class="cdh-ai__title">Asistente de IA</h1>
                <p class="cdh-ai__status" :class="{ 'cdh-ai__status--off': !enabled }">
                    <span class="cdh-ai__status-dot" :class="{ 'cdh-ai__status-dot--off': !enabled }" aria-hidden="true" />
                    {{ availability }}
                </p>
            </div>

            <div class="cdh-ai__header-actions">
                <button
                    type="button"
                    class="cdh-ai__action-pill"
                    :aria-expanded="tasksOpen"
                    @click="tasksOpen = !tasksOpen"
                >
                    <i class="bi bi-clock-history" aria-hidden="true" />
                    <span>Trabajos</span>
                    <span v-if="activeTaskCount > 0" class="cdh-ai__pill-badge">{{ activeTaskCount }}</span>
                </button>

                <!-- Mobile/tablet drawer trigger for conversation history. -->
                <button
                    type="button"
                    class="cdh-ai__drawer-toggle"
                    :aria-expanded="drawerOpen"
                    aria-controls="cdh-ai-conversations"
                    @click="drawerOpen = !drawerOpen"
                >
                    <i class="bi bi-chat-square-text" aria-hidden="true" />
                    <span>Conversaciones</span>
                </button>
            </div>
        </header>

        <AppAlert v-if="error" variant="danger" :title="error" class="mb-3" />

        <AppAlert
            v-if="confirmation"
            variant="success"
            :message="confirmation"
            class="mb-3"
            data-testid="confirmation"
        />

        <div v-if="uploadError" class="mb-3" data-testid="upload-error">
            <AppAlert variant="danger" :title="uploadError" />
        </div>

        <div v-if="longRunningError" class="mb-3" data-testid="long-running-error">
            <AppAlert variant="danger" :title="longRunningError" />
        </div>

        <div v-show="tasksOpen" class="cdh-ai__tasks-drawer mb-3">
            <TaskPanel :controller="tasks" :conversation-id="selectedId" />
        </div>

        <form
            v-if="briefOpen"
            class="cdh-ai__brief-card mb-3"
            data-testid="generate-form"
            @submit.prevent="startGeneration"
        >
            <div class="cdh-ai__brief-row">
                <label class="cdh-ai__brief-field">
                    <span class="cdh-form-label">Formato</span>
                    <select v-model="briefFormat" class="form-select form-select-sm" data-testid="generate-format">
                        <option value="pdf">PDF</option>
                        <option value="docx">Word (DOCX)</option>
                        <option value="xlsx">Excel (XLSX)</option>
                        <option value="csv">CSV</option>
                        <option value="md">Markdown</option>
                        <option value="txt">Texto</option>
                    </select>
                </label>

                <label class="cdh-ai__brief-field cdh-ai__brief-field--grow">
                    <span class="cdh-form-label">Nombre del archivo</span>
                    <input
                        v-model="briefFilename"
                        type="text"
                        class="form-control form-control-sm"
                        data-testid="generate-filename"
                    />
                </label>
            </div>

            <label class="visually-hidden" for="cdh-generate-brief">Qué debe contener el documento</label>
            <textarea
                id="cdh-generate-brief"
                v-model="briefText"
                rows="3"
                class="form-control form-control-sm"
                placeholder="Describe qué debe contener el documento…"
                data-testid="generate-brief"
            />

            <div class="mt-2 d-flex flex-wrap gap-2">
                <AppButton type="submit" size="sm" data-testid="generate-submit">Generar documento</AppButton>
                <AppButton type="button" variant="secondary" size="sm" @click="briefOpen = false">Cancelar</AppButton>
            </div>
        </form>

        <SuggestionHint
            v-if="hint.hasSuggestion.value && hint.suggestion.value"
            class="mb-3"
            :suggestion="hint.suggestion.value"
            :busy="hint.busy.value"
            @accept="acceptHint"
            @dismiss="dismissHint"
        />

        <button
            v-if="drawerOpen"
            type="button"
            class="cdh-ai__scrim"
            aria-label="Cerrar historial de conversaciones"
            @click="drawerOpen = false"
        />

        <div class="cdh-ai__body">
            <aside
                id="cdh-ai-conversations"
                class="cdh-ai__sidebar"
                :class="{ 'cdh-ai__sidebar--open': drawerOpen }"
                aria-label="Conversaciones"
            >
                <div class="cdh-ai__sidebar-head">
                    <h2 class="cdh-ai__sidebar-title">Conversaciones</h2>
                    <div class="d-flex align-items-center gap-1">
                        <AppButton variant="secondary" size="sm" icon="bi-plus-lg" @click="startNewConversation">
                            Nueva
                        </AppButton>
                        <button
                            type="button"
                            class="cdh-ai__sidebar-close"
                            aria-label="Cerrar conversaciones"
                            @click="drawerOpen = false"
                        >
                            <i class="bi bi-x-lg" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <AppEmptyState
                    v-if="conversations.length === 0"
                    title="Sin conversaciones"
                    description="Tus consultas aparecerán aquí para retomarlas cuando quieras."
                    icon="bi-chat-square-text"
                />

                <ul v-else class="cdh-ai__conversations">
                    <li v-for="conversation in conversations" :key="conversation.id" class="cdh-ai__conversation-row">
                        <form
                            v-if="editingId === conversation.id"
                            class="cdh-ai__conversation-edit"
                            @submit.prevent="saveRename(conversation)"
                        >
                            <input
                                v-model="editTitle"
                                type="text"
                                class="form-control form-control-sm"
                                :aria-label="`Nuevo título para ${conversation.title || 'la conversación'}`"
                                data-test="conversation-title-input"
                                @keydown.esc="cancelRename"
                            />
                            <div class="d-flex gap-1 mt-1">
                                <AppButton type="submit" size="sm" variant="primary" data-test="conversation-save">Guardar</AppButton>
                                <AppButton type="button" size="sm" variant="secondary" @click="cancelRename">Cancelar</AppButton>
                            </div>
                        </form>

                        <div v-else class="cdh-ai__conversation-item">
                            <button
                                type="button"
                                class="cdh-ai__conversation"
                                :class="{ 'cdh-ai__conversation--active': conversation.id === selectedId }"
                                :aria-current="conversation.id === selectedId ? 'true' : undefined"
                                @click="selectConversation(conversation.id)"
                            >
                                <span class="cdh-ai__conversation-title">{{ conversation.title || 'Sin título' }}</span>
                                <span class="cdh-ai__conversation-date">{{ formatDate(conversation.created_at) }}</span>
                            </button>

                            <div class="cdh-ai__conversation-actions">
                                <button
                                    type="button"
                                    class="cdh-ai__conversation-action"
                                    :aria-label="`Renombrar ${conversation.title || 'la conversación'}`"
                                    title="Renombrar"
                                    data-test="conversation-rename"
                                    @click="startRename(conversation)"
                                >
                                    <i class="bi bi-pencil" aria-hidden="true" />
                                </button>
                                <button
                                    type="button"
                                    class="cdh-ai__conversation-action cdh-ai__conversation-action--danger"
                                    :aria-label="`Eliminar ${conversation.title || 'la conversación'}`"
                                    title="Eliminar"
                                    data-test="conversation-delete"
                                    @click="removeConversation(conversation)"
                                >
                                    <i class="bi bi-trash" aria-hidden="true" />
                                </button>
                            </div>
                        </div>
                    </li>
                </ul>
            </aside>

            <section class="cdh-ai__main" aria-label="Conversación">
                <div
                    ref="transcriptEl"
                    class="cdh-ai__transcript"
                    role="log"
                    aria-live="polite"
                    @scroll="onTranscriptScroll"
                >
                    <div v-if="messages.length === 0" class="cdh-ai__welcome">
                        <span class="cdh-ai__welcome-icon" aria-hidden="true">
                            <i class="bi bi-stars" />
                        </span>
                        <h2 class="cdh-ai__welcome-title">¿En qué te ayudo hoy?</h2>
                        <p class="cdh-ai__welcome-text">
                            Pregunta por clientes, cartera, pagos o genera informes y documentos. Cualquier cambio en el sistema te pedirá confirmación antes de aplicarse.
                        </p>

                        <div class="cdh-ai__starters">
                            <button
                                v-for="item in starterPrompts"
                                :key="item.title"
                                type="button"
                                class="cdh-ai__starter"
                                @click="useStarterPrompt(item.prompt)"
                            >
                                <span class="cdh-ai__starter-icon" aria-hidden="true">
                                    <i class="bi" :class="item.icon" />
                                </span>
                                <span class="cdh-ai__starter-body">
                                    <span class="cdh-ai__starter-title">{{ item.title }}</span>
                                    <span class="cdh-ai__starter-sub">{{ item.subtitle }}</span>
                                </span>
                            </button>
                        </div>
                    </div>

                    <div
                        v-for="(message, index) in messages"
                        :key="messageKey(message, index)"
                        class="cdh-ai__message"
                        :class="message.role === 'user' ? 'cdh-ai__message--user' : 'cdh-ai__message--assistant'"
                    >
                        <SafeMarkdown v-if="message.role === 'assistant'" :content="message.content" />
                        <p v-else class="cdh-ai__message-body">{{ message.content }}</p>

                        <div
                            v-if="message.role === 'user' && message.status === 'failed'"
                            class="cdh-ai__message-failed"
                            data-testid="failed-turn"
                        >
                            <p class="cdh-ai__message-error">{{ message.error || 'No se completó esta consulta.' }}</p>
                            <AppButton
                                type="button"
                                size="sm"
                                variant="secondary"
                                :disabled="sending"
                                @click="send(message)"
                            >
                                Reintentar
                            </AppButton>
                        </div>

                        <div class="cdh-ai__message-tools">
                            <SpeakButton
                                v-if="message.role === 'assistant'"
                                :playback="playback"
                                :active="speakingMessageKey === messageKey(message, index)"
                                @speak="readAloud(message.content, messageKey(message, index))"
                            />
                            <p v-if="message.created_at" class="cdh-ai__message-meta">
                                {{ formatDate(message.created_at) }}
                            </p>
                        </div>

                        <div
                            v-if="message.role === 'assistant' && message.artifacts && message.artifacts.length"
                            class="cdh-ai__message-artifacts"
                        >
                            <ArtifactCard v-for="artifact in message.artifacts" :key="artifact.id" :artifact="artifact" />
                        </div>

                        <!-- Human-friendly confirmation card for proposed writes. -->
                        <div
                            v-if="message.role === 'user' && message.proposals && message.proposals.length"
                            class="cdh-ai__message-proposals"
                        >
                            <div
                                v-for="proposal in message.proposals"
                                :key="proposal.id"
                                class="cdh-ai__proposal cdh-ai__proposal--inline"
                            >
                                <p class="cdh-ai__proposal-tool">
                                    <i class="bi bi-shield-check" aria-hidden="true" />
                                    <span>{{ humanizeToolName(proposal.tool) }}</span>
                                </p>
                                <p class="cdh-ai__proposal-hint">
                                    Todavía no se ha realizado ningún cambio. Revisa los datos y confirma si deseas aplicarlo.
                                </p>
                                <dl v-if="proposalEntries(proposal.arguments).length" class="cdh-ai__proposal-fields">
                                    <div v-for="entry in proposalEntries(proposal.arguments)" :key="entry.key" class="cdh-ai__proposal-field">
                                        <dt>{{ entry.label }}</dt>
                                        <dd>{{ entry.value }}</dd>
                                    </div>
                                </dl>
                                <details class="cdh-ai__proposal-tech">
                                    <summary>Ver detalle técnico</summary>
                                    <p class="cdh-mono mb-1">{{ proposal.tool }}</p>
                                    <pre class="cdh-ai__proposal-args">{{ JSON.stringify(proposal.arguments, null, 2) }}</pre>
                                </details>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <AppButton size="sm" @click="confirmProposal(proposal.id)">Confirmar</AppButton>
                                    <AppButton size="sm" variant="secondary" @click="rejectProposal(proposal.id)">Descartar</AppButton>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Live step-by-step Reverb progress card while waiting. -->
                    <div v-if="sending" class="cdh-ai__progress-card" role="status" aria-live="polite">
                        <div class="cdh-ai__progress-head">
                            <span class="cdh-spinner" aria-hidden="true" />
                            <span>{{ progress.steps.value[progress.steps.value.length - 1]?.label ?? 'Consultando…' }}</span>
                        </div>
                        <ul v-if="progress.steps.value.length > 1" class="cdh-ai__progress-steps">
                            <li
                                v-for="(step, idx) in progress.steps.value.slice(0, -1)"
                                :key="`${step.step}-${idx}`"
                            >
                                <i class="bi bi-check2" aria-hidden="true" />
                                <span>{{ step.label }}</span>
                            </li>
                        </ul>
                    </div>

                    <div v-if="inlineTasks.length" class="cdh-ai__inline-tasks" data-testid="inline-tasks">
                        <div v-for="task in inlineTasks" :key="task.id" class="cdh-ai__inline-task">
                            <span class="cdh-spinner" aria-hidden="true" />
                            <span class="cdh-ai__inline-task-label">{{ taskLabel(task) }}</span>
                            <span class="cdh-ai__inline-task-progress">{{ task.progress }}%</span>
                        </div>
                    </div>
                </div>

                <details v-if="artifacts.length > 0" class="cdh-ai__artifacts" data-testid="artifacts">
                    <summary class="cdh-ai__artifacts-title">Archivos anteriores ({{ artifacts.length }})</summary>
                    <ArtifactCard v-for="artifact in artifacts" :key="artifact.id" :artifact="artifact" />
                </details>

                <details v-if="orphanProposals.length > 0" class="cdh-ai__proposals" data-testid="orphan-proposals">
                    <summary class="cdh-ai__proposals-title">Propuestas pendientes ({{ orphanProposals.length }})</summary>
                    <div
                        v-for="proposal in orphanProposals"
                        :key="proposal.id"
                        class="cdh-ai__proposal"
                    >
                        <p class="cdh-ai__proposal-tool">
                            <i class="bi bi-shield-check" aria-hidden="true" />
                            <span>{{ humanizeToolName(proposal.tool) }}</span>
                        </p>
                        <dl v-if="proposalEntries(proposal.arguments).length" class="cdh-ai__proposal-fields">
                            <div v-for="entry in proposalEntries(proposal.arguments)" :key="entry.key" class="cdh-ai__proposal-field">
                                <dt>{{ entry.label }}</dt>
                                <dd>{{ entry.value }}</dd>
                            </div>
                        </dl>
                        <details class="cdh-ai__proposal-tech">
                            <summary>Ver detalle técnico</summary>
                            <p class="cdh-mono mb-1">{{ proposal.tool }}</p>
                            <pre class="cdh-ai__proposal-args">{{ JSON.stringify(proposal.arguments, null, 2) }}</pre>
                        </details>
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <AppButton size="sm" @click="confirmProposal(proposal.id)">Confirmar</AppButton>
                            <AppButton size="sm" variant="secondary" @click="rejectProposal(proposal.id)">Descartar</AppButton>
                        </div>
                    </div>
                </details>

                <div v-if="attachments.length > 0" class="cdh-ai__attachments" data-testid="attachments">
                    <h3 class="cdh-ai__artifacts-title">Adjuntos</h3>
                    <ul>
                        <li v-for="attachment in attachments" :key="attachment.id" class="cdh-ai__attachment">
                            <i class="bi bi-paperclip" aria-hidden="true" />
                            <span class="cdh-ai__attachment-name">{{ attachment.name }}</span>
                            <span v-if="attachment.status === 'unreadable'" class="cdh-ai__attachment-note">No se pudo procesar</span>
                            <span v-else-if="attachment.status !== 'processed'" class="cdh-ai__attachment-note">Procesando…</span>
                        </li>
                    </ul>
                </div>

                <div v-if="sources.length > 0" class="cdh-ai__sources">
                    <h3 class="cdh-ai__sources-title">Fuentes</h3>
                    <ul>
                        <li v-for="source in sources" :key="source.url">
                            <a :href="source.url" target="_blank" rel="noopener noreferrer">{{ source.title }}</a>
                            <span v-if="source.domain" class="cdh-ai__source-domain">{{ source.domain }}</span>
                        </li>
                    </ul>
                </div>

                <form class="cdh-ai__composer" @submit.prevent="send()">
                    <div class="cdh-ai__composer-row">
                        <AttachmentPicker
                            :busy="uploading"
                            :disabled="sending || loading"
                            @choose="attachFile"
                        />

                        <label for="cdh-ai-input" class="visually-hidden">Mensaje para el asistente</label>
                        <textarea
                            id="cdh-ai-input"
                            v-model="draft"
                            class="cdh-ai__input"
                            rows="1"
                            placeholder="Escribe tu consulta…"
                            :disabled="sending || loading"
                            @keydown.enter.exact.prevent="onComposerEnter"
                        />

                        <MicButton :dictation="dictation" @send="appendDictation" />

                        <AppButton
                            type="submit"
                            :busy="sending"
                            :disabled="draft.trim() === ''"
                            class="cdh-ai__send"
                        >
                            Enviar
                        </AppButton>
                    </div>

                    <div class="cdh-ai__composer-tools" :class="{ 'cdh-ai__composer-tools--open': toolsMenuOpen }">
                        <AppButton
                            type="button"
                            variant="ghost"
                            size="sm"
                            icon="bi-search"
                            :disabled="sending || loading"
                            data-testid="research-button"
                            @click="startResearch"
                        >
                            Investigar
                        </AppButton>

                        <AppButton
                            type="button"
                            variant="ghost"
                            size="sm"
                            icon="bi-file-earmark-plus"
                            :disabled="sending || loading"
                            data-testid="generate-button"
                            @click="briefOpen = !briefOpen"
                        >
                            Generar documento
                        </AppButton>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>

<style scoped>
.cdh-ai {
    display: flex;
    flex-direction: column;
    min-height: calc(100dvh - var(--cdh-topbar-height) - 3.5rem);
    overflow-x: hidden;
}

.cdh-ai__header {
    flex: none;
    margin-bottom: var(--cdh-space-3);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--cdh-space-3);
    flex-wrap: wrap;
}

.cdh-ai__header-title {
    min-width: 0;
}

.cdh-ai__header-actions {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
}

.cdh-ai__action-pill,
.cdh-ai__drawer-toggle {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    min-height: 2.375rem;
    padding: 0.4rem 0.8rem;
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius);
    background: var(--cdh-surface);
    color: var(--cdh-text);
    font: inherit;
    font-size: var(--cdh-font-size-sm);
    font-weight: var(--cdh-font-weight-medium);
    cursor: pointer;
    box-shadow: var(--cdh-shadow-xs);
    transition: border-color var(--cdh-transition-fast), background-color var(--cdh-transition-fast);
}

.cdh-ai__action-pill:hover,
.cdh-ai__drawer-toggle:hover {
    border-color: var(--cdh-primary-border);
    background: var(--cdh-surface-muted);
}

.cdh-ai__pill-badge {
    display: inline-grid;
    place-items: center;
    min-width: 1.25rem;
    height: 1.25rem;
    padding: 0 0.35rem;
    font-size: 0.7rem;
    font-weight: 600;
    color: #fff;
    background: var(--cdh-primary-interactive);
    border-radius: 999px;
}

.cdh-ai__title {
    font-size: var(--cdh-font-size-xl);
    font-weight: var(--cdh-font-weight-semibold);
    margin: 0;
}

.cdh-ai__status {
    display: flex;
    align-items: center;
    gap: 0.45rem;
    color: var(--cdh-text-muted);
    font-size: var(--cdh-font-size-sm);
    margin: 0.2rem 0 0;
}

.cdh-ai__status-dot {
    width: 0.5rem;
    height: 0.5rem;
    border-radius: 50%;
    background: var(--cdh-success);
    flex: none;
}

.cdh-ai__status-dot--off {
    background: var(--cdh-warning);
}

.cdh-ai__status--off {
    color: var(--cdh-warning);
}

.cdh-ai__tasks-drawer {
    max-height: 22rem;
    overflow-y: auto;
    border-radius: var(--cdh-radius-lg);
}

.cdh-ai__brief-card {
    background: var(--cdh-surface);
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius-lg);
    padding: var(--cdh-space-4);
    box-shadow: var(--cdh-shadow-xs);
}

.cdh-ai__brief-row {
    display: flex;
    flex-wrap: wrap;
    gap: 0.75rem;
    margin-bottom: 0.75rem;
}

.cdh-ai__brief-field {
    display: flex;
    flex-direction: column;
    min-width: 9rem;
    margin: 0;
}

.cdh-ai__brief-field--grow {
    flex: 1 1 14rem;
}

.cdh-ai__scrim {
    position: fixed;
    inset: 0;
    z-index: 1050;
    background: rgba(8, 28, 48, 0.5);
    backdrop-filter: blur(2px);
    border: 0;
}

.cdh-ai__body {
    flex: 1 1 auto;
    display: grid;
    gap: var(--cdh-space-4);
    grid-template-columns: 1fr;
    min-height: 0;
}

.cdh-ai__sidebar-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding-bottom: 0.75rem;
    margin-bottom: 0.75rem;
    border-bottom: 1px solid var(--cdh-border);
}

.cdh-ai__sidebar-close {
    display: inline-grid;
    place-items: center;
    width: 2.25rem;
    height: 2.25rem;
    border: 0;
    border-radius: var(--cdh-radius);
    background: transparent;
    color: var(--cdh-text-muted);
    cursor: pointer;
}

.cdh-ai__sidebar-close:hover {
    background: var(--cdh-surface-sunken);
    color: var(--cdh-text);
}

.cdh-ai__sidebar-title,
.cdh-ai__sources-title,
.cdh-ai__artifacts-title,
.cdh-ai__proposals-title {
    font-size: var(--cdh-font-size-xs);
    font-weight: var(--cdh-font-weight-semibold);
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--cdh-text-muted);
    margin: 0;
}

.cdh-ai__conversations {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}

.cdh-ai__conversation-item {
    display: flex;
    align-items: stretch;
    gap: 0.25rem;
}

.cdh-ai__conversation {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
    text-align: left;
    padding: 0.55rem 0.75rem;
    border: 1px solid transparent;
    border-radius: var(--cdh-radius);
    background: transparent;
    color: inherit;
    cursor: pointer;
    transition: background-color var(--cdh-transition-fast), border-color var(--cdh-transition-fast);
}

.cdh-ai__conversation:hover {
    background: var(--cdh-surface-muted);
    border-color: var(--cdh-border);
}

.cdh-ai__conversation--active {
    border-color: var(--cdh-primary-border);
    background: var(--cdh-primary-subtle);
}

.cdh-ai__conversation-title {
    font-size: var(--cdh-font-size-sm);
    font-weight: var(--cdh-font-weight-medium);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cdh-ai__conversation-date {
    font-size: 0.7rem;
    color: var(--cdh-text-muted);
}

.cdh-ai__conversation-actions {
    display: flex;
    align-items: center;
    gap: 0.125rem;
}

.cdh-ai__conversation-action {
    display: inline-grid;
    place-items: center;
    width: 2rem;
    height: 2rem;
    border: 0;
    border-radius: var(--cdh-radius-sm);
    background: transparent;
    color: var(--cdh-text-subtle);
    cursor: pointer;
}

.cdh-ai__conversation-action:hover {
    background: var(--cdh-surface-sunken);
    color: var(--cdh-text);
}

.cdh-ai__conversation-action--danger:hover {
    background: var(--cdh-danger-subtle);
    color: var(--cdh-danger);
}

/* Mobile/tablet slide-over drawer for conversations. */
.cdh-ai__sidebar {
    display: none;
    background: var(--cdh-surface);
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius-lg);
    padding: var(--cdh-space-4);
}

.cdh-ai__sidebar--open {
    display: flex;
    flex-direction: column;
    position: fixed;
    inset: 0 auto 0 0;
    z-index: 1055;
    width: min(20rem, 88vw);
    border-radius: 0;
    border: 0;
    box-shadow: var(--cdh-shadow-lg);
    overflow-y: auto;
    padding-top: calc(var(--cdh-space-4) + env(safe-area-inset-top, 0px));
    padding-bottom: calc(var(--cdh-space-4) + env(safe-area-inset-bottom, 0px));
}

.cdh-ai__main {
    display: flex;
    flex-direction: column;
    gap: var(--cdh-space-3);
    min-width: 0;
    min-height: 0;
}

.cdh-ai__transcript {
    flex: 1 1 auto;
    min-height: 18rem;
    max-height: calc(100dvh - var(--cdh-topbar-height) - 15rem);
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius-lg);
    background: var(--cdh-surface);
    box-shadow: var(--cdh-shadow-xs);
    padding: var(--cdh-space-5);
    display: flex;
    flex-direction: column;
    gap: var(--cdh-space-3);
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
}

.cdh-ai__welcome {
    margin: auto;
    max-width: 40rem;
    width: 100%;
    text-align: center;
    padding: var(--cdh-space-4) var(--cdh-space-2);
}

.cdh-ai__welcome-icon {
    display: inline-grid;
    place-items: center;
    width: 3.25rem;
    height: 3.25rem;
    margin-bottom: 0.75rem;
    border-radius: 50%;
    background: var(--cdh-primary-subtle);
    border: 1px solid var(--cdh-primary-border);
    color: var(--cdh-primary-interactive);
    font-size: 1.4rem;
}

.cdh-ai__welcome-title {
    font-size: var(--cdh-font-size-xl);
    font-weight: var(--cdh-font-weight-semibold);
    margin: 0 0 0.4rem;
}

.cdh-ai__welcome-text {
    font-size: var(--cdh-font-size-sm);
    color: var(--cdh-text-muted);
    margin: 0 auto 1.25rem;
    max-width: 32rem;
}

.cdh-ai__starters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
    gap: 0.75rem;
    text-align: left;
}

.cdh-ai__starter {
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
    padding: 0.85rem 1rem;
    background: var(--cdh-surface-muted);
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius-lg);
    color: var(--cdh-text);
    cursor: pointer;
    transition: border-color var(--cdh-transition-fast), background-color var(--cdh-transition-fast), transform var(--cdh-transition-fast);
}

.cdh-ai__starter:hover,
.cdh-ai__starter:focus-visible {
    background: var(--cdh-primary-subtle);
    border-color: var(--cdh-primary-border);
    transform: translateY(-1px);
}

.cdh-ai__starter-icon {
    flex: none;
    display: grid;
    place-items: center;
    width: 2.15rem;
    height: 2.15rem;
    border-radius: var(--cdh-radius);
    background: var(--cdh-surface);
    color: var(--cdh-primary-interactive);
    border: 1px solid var(--cdh-border);
    font-size: 1rem;
}

.cdh-ai__starter-body {
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
    min-width: 0;
}

.cdh-ai__starter-title {
    font-size: var(--cdh-font-size-sm);
    font-weight: var(--cdh-font-weight-semibold);
}

.cdh-ai__starter-sub {
    font-size: var(--cdh-font-size-xs);
    color: var(--cdh-text-muted);
}

.cdh-ai__message {
    max-width: 82%;
    min-width: 0;
    padding: 0.75rem 1rem;
    border-radius: var(--cdh-radius-lg);
    overflow-wrap: anywhere;
}

.cdh-ai__message--user {
    align-self: flex-end;
    background: var(--cdh-primary-interactive);
    color: #fff;
    border-bottom-right-radius: 4px;
}

.cdh-ai__message--assistant {
    align-self: flex-start;
    background: var(--cdh-surface-muted);
    border: 1px solid var(--cdh-border);
    border-bottom-left-radius: 4px;
}

.cdh-ai__message-body {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.cdh-ai__message-meta {
    margin: 0.25rem 0 0;
    font-size: 0.7rem;
    opacity: 0.75;
}

.cdh-ai__message-artifacts {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
    margin-top: 0.5rem;
}

.cdh-ai__progress-card {
    align-self: flex-start;
    max-width: 24rem;
    padding: 0.75rem 1rem;
    border-radius: var(--cdh-radius-lg);
    background: var(--cdh-primary-subtle);
    border: 1px solid var(--cdh-primary-border);
    color: var(--cdh-text);
    font-size: var(--cdh-font-size-sm);
}

.cdh-ai__progress-head {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    font-weight: var(--cdh-font-weight-medium);
    color: var(--cdh-primary-active);
}

.cdh-ai__progress-steps {
    list-style: none;
    margin: 0.5rem 0 0;
    padding: 0.4rem 0 0;
    border-top: 1px dashed var(--cdh-primary-border);
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    font-size: var(--cdh-font-size-xs);
    color: var(--cdh-text-muted);
}

.cdh-ai__progress-steps li {
    display: flex;
    align-items: center;
    gap: 0.35rem;
}

.cdh-ai__progress-steps i {
    color: var(--cdh-success);
}

.cdh-ai__sources,
.cdh-ai__artifacts,
.cdh-ai__attachments,
.cdh-ai__proposals {
    background: var(--cdh-surface);
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius-lg);
    padding: var(--cdh-space-3);
}

.cdh-ai__artifacts > summary,
.cdh-ai__proposals > summary {
    cursor: pointer;
}

.cdh-ai__attachments ul {
    list-style: none;
    margin: 0.5rem 0 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}

.cdh-ai__attachment {
    display: flex;
    align-items: center;
    gap: 0.4rem;
    min-width: 0;
    font-size: 0.875rem;
}

.cdh-ai__attachment-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cdh-ai__attachment-note {
    flex: 0 0 auto;
    color: var(--cdh-text-muted);
    font-size: 0.75rem;
}

.cdh-ai__inline-tasks {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
    border-top: 1px dashed var(--cdh-border);
    padding-top: var(--cdh-space-2);
}

.cdh-ai__inline-task {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    min-width: 0;
    font-size: 0.8125rem;
    color: var(--cdh-text-muted);
}

.cdh-ai__inline-task-label {
    flex: 1 1 auto;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cdh-ai__inline-task-progress {
    flex: 0 0 auto;
}

.cdh-ai__sources ul {
    list-style: none;
    margin: 0.5rem 0 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    font-size: 0.875rem;
}

.cdh-ai__source-domain {
    color: var(--cdh-text-muted);
    margin-left: 0.375rem;
    font-size: 0.75rem;
}

.cdh-ai__proposal {
    margin-top: 0.5rem;
    border: 1px solid #f0c36d;
    background: var(--cdh-warning-subtle);
    color: var(--cdh-text);
    border-radius: var(--cdh-radius-lg);
    padding: 0.85rem 1rem;
    text-align: left;
}

.cdh-ai__proposal-tool {
    display: flex;
    align-items: center;
    gap: 0.45rem;
    margin: 0 0 0.25rem;
    font-weight: var(--cdh-font-weight-semibold);
    font-size: var(--cdh-font-size-base);
    color: var(--cdh-warning);
}

.cdh-ai__proposal-hint {
    margin: 0 0 0.6rem;
    font-size: var(--cdh-font-size-xs);
    color: var(--cdh-text-muted);
}

.cdh-ai__proposal-fields {
    margin: 0 0 0.6rem;
    padding: 0.5rem 0.75rem;
    background: var(--cdh-surface);
    border: 1px solid rgba(154, 103, 0, 0.18);
    border-radius: var(--cdh-radius);
    display: grid;
    gap: 0.35rem;
}

.cdh-ai__proposal-field {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem 0.5rem;
    font-size: var(--cdh-font-size-xs);
}

.cdh-ai__proposal-field dt {
    font-weight: var(--cdh-font-weight-semibold);
    color: var(--cdh-text-muted);
    margin: 0;
}

.cdh-ai__proposal-field dd {
    margin: 0;
    color: var(--cdh-text);
}

.cdh-ai__proposal-tech {
    font-size: var(--cdh-font-size-xs);
    color: var(--cdh-text-muted);
    margin-bottom: 0.35rem;
}

.cdh-ai__proposal-tech > summary {
    cursor: pointer;
}

.cdh-ai__proposal-args {
    margin: 0.35rem 0 0;
    font-size: 0.72rem;
    max-height: 10rem;
    overflow: auto;
    padding: 0.5rem;
    background: var(--cdh-surface);
    border-radius: var(--cdh-radius-sm);
}

.cdh-ai__composer {
    flex: none;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    background: var(--cdh-surface);
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius-lg);
    padding: 0.65rem 0.75rem;
    box-shadow: var(--cdh-shadow-sm);
}

.cdh-ai__composer-row {
    display: flex;
    align-items: flex-end;
    gap: 0.5rem;
}

.cdh-ai__composer-tools {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
    padding-top: 0.35rem;
    border-top: 1px solid var(--cdh-border);
}

.cdh-ai__input {
    flex: 1;
    min-width: 0;
    min-height: 2.5rem;
    max-height: 8rem;
    border: 1px solid var(--cdh-border);
    border-radius: var(--cdh-radius);
    padding: 0.55rem 0.75rem;
    font: inherit;
    line-height: 1.4;
    resize: none;
}

.cdh-ai__input:focus {
    outline: none;
    border-color: var(--cdh-primary-interactive);
    box-shadow: var(--cdh-focus-ring);
}

.cdh-ai__send {
    flex: none;
    background: var(--cdh-primary-interactive);
    color: #fff;
    border-color: var(--cdh-primary-interactive);
    font-weight: var(--cdh-font-weight-semibold);
}

.cdh-ai__send:hover:not(:disabled) {
    background: var(--cdh-primary-hover);
    border-color: var(--cdh-primary-hover);
    color: #fff;
}

.cdh-ai__send:disabled {
    opacity: 0.55;
}

.cdh-ai__message-failed {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: var(--cdh-space-2);
    margin-top: var(--cdh-space-2);
    padding: 0.45rem 0.65rem;
    border-radius: var(--cdh-radius);
    background: rgba(255, 255, 255, 0.92);
}

.cdh-ai__message-error {
    margin: 0;
    font-size: 0.8125rem;
    color: var(--cdh-danger);
}

.cdh-ai__message-tools {
    display: flex;
    align-items: center;
    gap: var(--cdh-space-2);
    margin-top: var(--cdh-space-2);
}

.cdh-ai__message-tools .cdh-ai__message-meta {
    margin: 0;
}

@media (min-width: 992px) {
    .cdh-ai__body {
        grid-template-columns: 17.5rem 1fr;
    }

    .cdh-ai__drawer-toggle,
    .cdh-ai__sidebar-close {
        display: none;
    }

    .cdh-ai__sidebar {
        display: flex;
        flex-direction: column;
        max-height: calc(100dvh - var(--cdh-topbar-height) - 9.5rem);
        overflow-y: auto;
        box-shadow: var(--cdh-shadow-xs);
    }
}

@media (max-width: 767.98px) {
    .cdh-ai {
        min-height: calc(100dvh - var(--cdh-topbar-height) - var(--cdh-bottom-nav-height) - 2.5rem);
    }

    .cdh-ai__transcript {
        padding: var(--cdh-space-3);
        min-height: 12rem;
        max-height: calc(100dvh - var(--cdh-topbar-height) - var(--cdh-bottom-nav-height) - 18.5rem);
    }

    .cdh-ai__message {
        max-width: 92%;
        padding: 0.6rem 0.8rem;
    }

    .cdh-ai__input {
        font-size: 1rem;
        padding: 0.45rem 0.65rem;
        line-height: 1.3;
        min-height: 2.75rem;
        white-space: normal;
        overflow-y: auto;
    }
}
</style>
