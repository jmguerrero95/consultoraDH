<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import SafeMarkdown from '@/components/ui/SafeMarkdown.vue';
import ArtifactCard from '@/components/assistant/ArtifactCard.vue';
import MicButton from '@/components/assistant/MicButton.vue';
import { useAiProgress } from '@/composables/useAiProgress';
import { useVoice } from '@/composables/useVoice';
import { ai, groupArtifactsByMessage, groupProposalsByMessage, newClientTurnId } from '@/services/ai';
import { useAuthStore } from '@/stores/auth';
import { humanizeToolName, proposalEntries } from '@/utils/aiLabels';
import { readDraft, writeDraft } from '@/utils/drafts';

import type { AiArtifact, AiProposal, AiStatusPayload, AiToolResult } from '@/services/ai';

/**
 * The assistant, available from every screen.
 *
 * ## Why it exists and what it reuses
 *
 * Before this, the assistant lived only at `/asistente`: a person had to leave the
 * screen they were working on, lose the context they were reading, and remember to
 * come back. This widget is the same assistant in a panel that never leaves the
 * page. It **reuses** the same service (`@/services/ai`) and the same endpoints as
 * the full screen — there is no second conversation store and no second protocol —
 * so a question asked here is the same question, with the same tools, proposals and
 * confirmation flow, as one asked on `/asistente`. The header links to that page for
 * the wider view.
 *
 * ## What survives a reload (BUG-020-R2)
 *
 * The panel remembers *which* conversation is open, not a copy of it. The id is
 * the only thing kept in the browser; the messages are re-read from the server,
 * so there is exactly one store of the conversation and a reload shows the real
 * thread rather than a local echo that could have drifted from it.
 *
 * ## Two rules it inherits from the full screen
 *
 * - An empty reply is never rendered as a success. The server refuses to produce
 *   one (BUG-018) and this panel only appends a bubble when there is text.
 * - A refusal is shown in the server's own words, which are already free of
 *   internals, rather than replaced with a generic apology.
 *
 * It is mounted once in the admin shell and shown only to someone who may use the
 * assistant, so its `status` call happens for those users only.
 *
 * ## Why this is a separate chunk (PERF-01 B01/B02)
 *
 * The panel carries the conversation, the attachment polling, the proposal flow
 * and its own styles. None of that is needed to draw the launcher, so the
 * launcher imports this file with `defineAsyncComponent` and the browser only
 * downloads it when the panel is opened (or was left open). The conversation is
 * still the server's: opening the panel re-reads the thread, and closing it only
 * hides the DOM.
 */

const emit = defineEmits<{ close: [] }>();

/**
 * Whether the launcher currently shows this panel.
 *
 * The launcher hides rather than unmounts the panel so an in-flight answer and
 * an unsent draft survive closing it. That means the panel's own `open` flag has
 * to follow the prop: closing sets both to false, and reopening has to set both
 * back to true or the section would stay collapsed inside a visible wrapper.
 */
const props = withDefaults(defineProps<{ active?: boolean }>(), { active: true });

const auth = useAuthStore();

/** The draft belongs to a person and a thread, exactly as on the full page. */
function draftOwnerId(): number | null {
    return auth.user?.id ?? null;
}

const canUse = computed(() => auth.can('ai.use'));

/** The browser's own storage, and the only thing it is trusted with: a pointer. */
const STORAGE_CONVERSATION = 'cdh.assistant.conversation';

// While this component is mounted the panel is open; the launcher owns the
// visibility and hides it with `v-show`. `open` remains because a failed close
// (an Escape, the X button) must first collapse the panel itself.
const open = ref(props.active);
const fullscreen = ref(false);
const status = ref<AiStatusPayload | null>(null);
const statusLoaded = ref(false);

interface ChatMessage {
    id: number;
    /** The server's own message id, when the message came from history. */
    serverId?: number;
    role: 'user' | 'assistant';
    content: string;
    model: string | null;
    /** A question the server refused: kept on screen, with a retry. */
    failed?: boolean;
    /** §10 turn state, so a failure survives a reload. */
    status?: 'pending' | 'processing' | 'failed' | 'completed';
    /** The attempt this bubble belongs to; a retry reuses it. */
    clientTurnId?: string;
    /** A short, safe reason for a failed turn. */
    error?: string | null;
    /** Read tools that were consulted to produce this answer. */
    tools?: AiToolResult[];
    /**
     * Files this answer produced.
     *
     * Kept on the message rather than in one list at the bottom: a PDF belongs
     * beside the reply that generated it, not three questions further down.
     */
    artifacts?: AiArtifact[];
    /** Writes this answer proposed, rendered inline beside it. */
    proposals?: AiProposal[];
}

let messageSeq = 0;

const messages = ref<ChatMessage[]>([]);
const proposals = ref<AiProposal[]>([]);
/**
 * Files this thread produced that have no reply to sit beside.
 *
 * A background task's file, or one from a turn that only proposed something.
 * They are shown in a secondary, collapsed section rather than mixed into the
 * transcript, because there is no answer they belong to.
 */
const artifacts = ref<AiArtifact[]>([]);
const draft = ref('');

// Every keystroke is kept for this person and this thread, so an F5 does not
// throw away what was typed; the key carries both ids, so nothing crosses an
// account or a conversation.
watch(draft, (value) => {
    writeDraft(draftOwnerId(), conversationId.value, value);
});

const sending = ref(false);
const error = ref<string | null>(null);

/**
 * The same dictation engine the full page uses, not a second one. The widget is
 * a view of the assistant, so its microphone must behave identically: the
 * recognised text is offered for editing and never sent on its own.
 */
const { dictation } = useVoice();

/** Append dictated words to whatever is already typed, without sending. */
function appendDictation(text: string): void {
    const spoken = text.trim();

    if (spoken === '') {
        return;
    }

    draft.value = draft.value.trim() === '' ? spoken : `${draft.value.trim()} ${spoken}`;
    void nextTick(() => input.value?.focus());
}
/**
 * The server's own account of what a confirmed action did.
 *
 * Kept apart from `error` so a success is never shown in red, and every confirm
 * shows *something*: a confirmation that silently removed the card left the
 * person unsure whether the action had run at all.
 */
const confirmation = ref<string | null>(null);
const conversationId = ref<number | null>(null);
const scroller = ref<HTMLElement | null>(null);
const input = ref<HTMLInputElement | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);

/** A file attached to this conversation, and how far its ingest has got. */
interface Attachment {
    id: number;
    name: string;
    status: string;
    progress: number;
    error: string | null;
}

const attachments = ref<Attachment[]>([]);
const attachmentTimers = new Map<number, number>();
/** Local, negative ids for files the server has not named yet. */
let localAttachmentSeq = -1;
let restored = false;

/**
 * Attachments that have not finished ingesting.
 *
 * While any of them is in flight the turn waits: the file is not readable yet,
 * and an answer produced from a half-ingested spreadsheet reads as a wrong
 * answer about the right file.
 */
const pendingAttachments = computed(() =>
    attachments.value.filter((attachment) => !isFinishedStatus(attachment.status)),
);

/** A short, factual phrase for an attachment chip: Selected/Uploading/Processing/Ready/Error. */
function attachmentStateLabel(attachment: Attachment): string {
    if (attachment.status === 'selected') {
        return 'Seleccionado';
    }

    if (attachment.status === 'failed') {
        return 'Error';
    }

    if (isFinishedStatus(attachment.status)) {
        return 'Listo';
    }

    if (attachment.status === 'queued' || attachment.status === 'pending') {
        return `Subiendo ${attachment.progress}%`;
    }

    return `Procesando ${attachment.progress}%`;
}

function attachmentStateClass(attachment: Attachment): string {
    if (attachment.status === 'failed') {
        return 'cdh-assistant__chip--failed';
    }

    if (isFinishedStatus(attachment.status)) {
        return 'cdh-assistant__chip--ready';
    }

    return 'cdh-assistant__chip--busy';
}

/**
 * BUG-019. The launcher is no longer gated on a successful status call. It used
 * to be hidden unless the last `/api/ai/status` had answered `ai_enabled: true`,
 * so a failed status request — a 500, a network error, an expired session —
 * silently removed the entry point for someone who is allowed to use the
 * assistant. Visibility now follows the permission alone (RBAC unchanged) and
 * whatever the status says is shown *inside* the panel. This holds the reason
 * that the status could not be read, so the panel can say so.
 */
const statusError = ref<string | null>(null);

/**
 * The reason the assistant may not answer, in the panel's own words.
 *
 * `null` when there is nothing to warn about, including while the status is
 * still loading: the header says "Comprobando…" for that case already.
 */
const internalDataAvailability = computed(() => status.value?.capabilities?.internal_data ?? null);

/**
 * One honest sentence per operation state.
 *
 * `unverified` is not a failure: it means the server has no recent tool-use
 * evidence yet, and the turn may well succeed. Calling that "limited" made a
 * working XLSX generation look broken. `quota_limited`, `unavailable` and
 * `blocked` are different walls, and the sentence must not merge them.
 */
function internalDataNotice(): { variant: 'warning' | 'info'; message: string } | null {
    const internal = internalDataAvailability.value;

    if (!internal) {
        return null;
    }

    switch (internal.state) {
        case 'unverified':
            return {
                variant: 'info',
                message: 'Todavía no hay evidencia reciente de consultas internas con herramientas. El asistente puede intentarlo; esto no significa que los proveedores estén caídos.',
            };
        case 'degraded':
            return {
                variant: 'info',
                message: 'Las consultas con datos internos pueden intentarse, pero dependen de un solo proveedor independiente, sin respaldo.',
            };
        case 'quota_limited':
            return {
                variant: 'warning',
                message: 'La cuota de los proveedores para consultas con datos internos está agotada temporalmente. La conversación general puede seguir funcionando.',
            };
        case 'unavailable':
            return {
                variant: 'warning',
                message: 'Los proveedores para consultas con datos internos están temporalmente en espera. No es un fallo permanente.',
            };
        case 'blocked':
            return {
                variant: 'warning',
                message: internal.reason ?? 'Las consultas con datos internos están bloqueadas por configuración.',
            };
        case 'unconfigured':
            return {
                variant: 'warning',
                message: 'No hay un proveedor configurado para consultas con datos internos.',
            };
        default:
            return null;
    }
}

const notice = computed<{ variant: 'danger' | 'warning' | 'info'; message: string } | null>(() => {
    if (statusError.value) {
        return { variant: 'danger', message: statusError.value };
    }

    if (!statusLoaded.value || !status.value) {
        return null;
    }

    if (status.value.ai_enabled !== true) {
        return { variant: 'warning', message: 'El asistente no está habilitado en este entorno.' };
    }

    if (status.value.state === 'none') {
        return { variant: 'warning', message: 'No hay ningún proveedor de IA configurado. Contacte al administrador.' };
    }

    if (status.value.state === 'quota_limited') {
        return { variant: 'warning', message: 'El servicio de inteligencia artificial alcanzó temporalmente su límite de uso. Puedes reintentar cuando vuelva a estar disponible.' };
    }

    if (status.value.state === 'unavailable') {
        return { variant: 'warning', message: 'No hay un proveedor de inteligencia artificial disponible en este momento. Puedes reintentar cuando vuelva a estarlo.' };
    }

    // The pool-wide state can be healthy while the operations that need a
    // provider authorised for private data are not. Explain the specific state
    // instead of calling every non-ready operation "limited".
    return internalDataNotice();
});

const statusLabel = computed(() => {
    if (!status.value) {
        return 'Comprobando…';
    }

    switch (status.value.state) {
        case 'none':
            return 'Sin proveedor configurado';
        case 'unavailable':
            return 'No disponible ahora';
        case 'quota_limited':
            return 'Límite de uso alcanzado';
        case 'fallback':
            return `Respaldo${status.value.active_model ? ` · ${status.value.active_model}` : ''}`;
        case 'available':
            // Only a recent, observed answer is "available". A configured pool
            // that has not answered is not claimed to be working.
            return status.value.active_model ? `Disponible · ${status.value.active_model}` : 'Disponible';
        default:
            // `unchecked`: configured, but with no recent proof it answers.
            // `unverified` is not the same as "down" or "limited"; the notice
            // explains the specific operation state without overstating it.
            switch (internalDataAvailability.value?.state) {
                case 'quota_limited':
                    return 'Límite en consultas internas';
                case 'unavailable':
                    return 'Consulta interna en espera';
                case 'blocked':
                    return 'Consulta interna bloqueada';
                default:
                    return 'Listo · sin verificar';
            }
    }
});

/**
 * Where the "open full page" link goes.
 *
 * It carries the active conversation id so the full page selects the same
 * thread instead of opening a new one: something started in the widget and
 * continued in full screen must not split into two conversations.
 */
const fullPageTarget = computed(() => {
    if (conversationId.value === null) {
        return { name: 'asistente' as const };
    }

    return { name: 'asistente' as const, query: { conversation: String(conversationId.value) } };
});

async function loadStatus(): Promise<void> {    try {
        status.value = await ai.status();
        statusError.value = null;
    } catch (e) {
        // A failed status call must not remove the access point: keep the error
        // to show inside the panel and leave the launcher in place.
        status.value = null;
        statusError.value = readError(e, 'No fue posible consultar el estado del asistente. El acceso sigue disponible.');
    } finally {
        statusLoaded.value = true;
    }
}

function close(): void {
    open.value = false;
    fullscreen.value = false;
    emit('close');
}

function toggleFullscreen(): void {
    fullscreen.value = !fullscreen.value;
}

function newConversation(): void {
    // Recording belongs to the thread being left, not to the widget.
    dictation.abandon();
    conversationId.value = null;
    messages.value = [];
    proposals.value = [];
    artifacts.value = [];
    attachments.value = [];
    error.value = null;
    confirmation.value = null;
    persistConversation();
    // Whatever was typed for a new conversation is restored, not discarded.
    draft.value = readDraft(draftOwnerId(), null);
    void nextTick(() => input.value?.focus());
}

/**
 * Recover the conversation after a reload from the server, not from a local copy.
 *
 * The stored value is an id. The messages are always the server's, so the panel
 * cannot show a thread that no longer exists or that has moved on.
 */
async function restoreConversation(): Promise<void> {
    if (restored) {
        return;
    }

    restored = true;

    const stored = storedConversation();

    if (stored === null) {
        draft.value = readDraft(draftOwnerId(), null);

        return;
    }

    conversationId.value = stored;
    draft.value = readDraft(draftOwnerId(), stored);

    try {
        const history = await ai.history(stored);

        const { byMessage, orphan } = groupArtifactsByMessage(history.artifacts ?? []);
        const { byMessage: proposalsByMessage, orphan: orphanProposals } = groupProposalsByMessage(history.proposals ?? []);

        messages.value = history.messages
            .filter((message) => message.role === 'user' || message.role === 'assistant')
            .map((message) => ({
                id: ++messageSeq,
                serverId: message.id,
                role: message.role as 'user' | 'assistant',
                content: message.content,
                model: message.model,
                // §10: a failed question comes back as a failed turn, with the
                // attempt id its retry must reuse.
                status: message.status ?? 'completed',
                failed: message.status === 'failed',
                error: message.error ?? null,
                clientTurnId: message.client_turn_id ?? undefined,
                // The files this reply produced travel with it, so a reload shows
                // the report where it was asked for rather than at the bottom.
                artifacts: typeof message.id === 'number' ? (byMessage.get(message.id) ?? []) : [],
                // Proposals this question asked for, so they sit inline with it.
                proposals: typeof message.id === 'number' ? (proposalsByMessage.get(message.id) ?? []) : [],
            }));

        // Files with no reply to sit beside (a task's output, or a proposal-only
        // turn) go to the secondary section, never into the transcript.
        artifacts.value = orphan;
        // Proposals with no message to sit beside (created before this migration)
        // go to the secondary section.
        proposals.value = orphanProposals;

        // And the files the person attached. Restored from the server, not from
        // memory: a thread that was given a spreadsheet must still show it after
        // a reload or when the same thread is opened from the full page.
        attachments.value = (history.attachments ?? []).map((attachment) => ({
            id: attachment.id,
            name: attachment.name,
            status: attachment.status === 'processed' || attachment.status === 'empty'
                ? 'succeeded'
                : (attachment.status === 'unreadable' ? 'failed' : 'queued'),
            progress: attachment.status === 'processed' || attachment.status === 'empty' ? 100 : 0,
            error: attachment.status_note,
        }));

        scrollToEnd();
    } catch {
        // The thread is gone, or belongs to someone else now. Start clean rather
        // than show an error for something the person did not do.
        conversationId.value = null;
        messages.value = [];
        artifacts.value = [];
        persistConversation();
    }
}

async function send(retry?: ChatMessage): Promise<void> {
    const question = (retry?.content ?? draft.value).trim();

    if (question === '' || sending.value) {
        return;
    }

    // A file that is still being ingested cannot be analysed yet: asking now
    // would answer from a spreadsheet the server has not finished reading, and
    // the answer would look like a wrong one about the right file.
    if (pendingAttachments.value.length > 0) {
        error.value = 'Espera a que el archivo termine de procesarse antes de analizarlo.';

        return;
    }

    sending.value = true;
    error.value = null;
    confirmation.value = null;

    // §10: the attempt id makes a retry the same turn on the server. A retry
    // keeps the id it failed with; a new question gets a fresh one.
    const clientTurnId = retry?.clientTurnId ?? newClientTurnId();

    if (retry === undefined) {
        draft.value = '';
        messages.value = [
            ...messages.value,
            {
                id: ++messageSeq,
                role: 'user',
                content: question,
                model: null,
                proposals: [],
                status: 'processing',
                clientTurnId,
            },
        ];
    } else {
        // A retry reuses the bubble that failed rather than adding a duplicate.
        messages.value = messages.value.map((message) =>
            message === retry
                ? { ...message, failed: false, status: 'processing', error: null, clientTurnId, proposals: message.proposals ?? [] }
                : message,
        );
    }

    scrollToEnd();

    try {
        const turn = await ai.ask(question, conversationId.value, clientTurnId);

        conversationId.value = turn.conversation_id;
        persistConversation();

        // The attempt is history now, so a reload shows it as completed.
        messages.value = messages.value.map((message) =>
            message.role === 'user' && message.clientTurnId === clientTurnId
                ? { ...message, status: 'completed', failed: false, error: null }
                : message,
        );

        const turnArtifacts = turn.artifacts ?? [];
        const hasReply = Boolean(turn.reply && turn.reply.trim() !== '');

        // Only append when the server actually produced text: an empty bubble is
        // the failure this widget must not pretend is an answer.
        if (hasReply) {
            messages.value = [
                ...messages.value,
                {
                    id: ++messageSeq,
                    role: 'assistant',
                    content: turn.reply,
                    model: turn.model,
                    tools: turn.tools ?? [],
                    // The files this answer produced sit with it, not at the end
                    // of the thread. On reload the server says the same thing via
                    // `message_id`; here the reply is the one being appended.
                    artifacts: turnArtifacts,
                },
            ];
        } else if (turn.proposals.length === 0 && turnArtifacts.length === 0) {
            markLastUserFailed('El asistente no devolvió una respuesta. Intente reformular la pregunta.', clientTurnId);
            error.value = 'El asistente no devolvió una respuesta. Intente reformular la pregunta.';
        } else if (turnArtifacts.length > 0) {
            // No prose to sit beside (e.g. proposal/artifact-only turn): the files go to the
            // secondary section rather than pretend an answer produced them.
            mergeArtifacts(turnArtifacts);
        }

        // Attach proposals to the exact user turn (by clientTurnId) independently of
        // whether the assistant also returned textual prose in the same turn.
        if (turn.proposals.length > 0) {
            messages.value = messages.value.map((message) =>
                message.role === 'user' && message.clientTurnId === clientTurnId
                    ? { ...message, proposals: turn.proposals }
                    : message,
            );
        }

        scrollToEnd();
    } catch (e) {
        // Keep the question on screen, flagged, so a retry does not cost the
        // person their typing.
        const failure = readError(e, 'No fue posible completar la consulta.');

        // A first turn creates its conversation before the provider call; adopt
        // that id so an F5 shows the failed bubble and the retry uses the same
        // thread instead of creating another one.
        const failedId = conversationIdFromError(e);

        if (failedId !== null && conversationId.value === null) {
            conversationId.value = failedId;
            persistConversation();
        }

        markLastUserFailed(failure, clientTurnId);
        error.value = failure;
    } finally {
        sending.value = false;
        // The turn changed what the server knows about the pool (a recent
        // answer, or observed tool use). Re-read the status so the notice and
        // badge reflect that evidence instead of the pre-turn snapshot.
        void loadStatus();
    }
}

/**
 * Merge new artifacts into the ones already shown.
 *
 * Keyed by id: a turn, or a reload, may report a file that is already on screen,
 * and a second identical card would look like a second file.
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

/** The server's own words about a confirmed action, or a plain acknowledgement. */
function describeResult(tool: string, result: unknown): string {
    if (result !== null && typeof result === 'object') {
        const message = (result as { message?: unknown }).message;

        if (typeof message === 'string' && message.trim() !== '') {
            return message;
        }
    }

    return `Acción aplicada: ${tool}.`;
}

function markLastUserFailed(reason: string, clientTurnId: string): void {
    const next = [...messages.value];

    for (let index = next.length - 1; index >= 0; index -= 1) {
        if (next[index].role === 'user' && next[index].clientTurnId === clientTurnId) {
            next[index] = { ...next[index], failed: true, status: 'failed', error: reason };

            break;
        }
    }

    messages.value = next;
}

function retry(message: ChatMessage): void {
    void send(message);
}

/** A conversation must exist before a file can belong to it. */
async function ensureConversation(): Promise<number> {
    if (conversationId.value !== null) {
        return conversationId.value;
    }

    const opened = await ai.openConversation();
    conversationId.value = opened.conversation_id;
    persistConversation();

    return opened.conversation_id;
}

async function onFileSelected(event: Event): Promise<void> {
    const target = event.target as HTMLInputElement;
    const file = target.files?.[0];

    // Reset the input so selecting the same file twice still fires `change`.
    target.value = '';

    if (!file) {
        return;
    }

    error.value = null;

    // The file appears at once, before the request is even sent. "Seleccionado"
    // is what the person just did; waiting for the server to name the upload
    // before showing anything would read as the picker having done nothing.
    const localId = localAttachmentSeq--;

    attachments.value = [
        ...attachments.value,
        { id: localId, name: file.name, status: 'selected', progress: 0, error: null },
    ];

    if (!open.value) {
        open.value = true;
    }

    try {
        const conversation = await ensureConversation();
        const { task } = await ai.uploadTask(file, conversation);

        // The server's task replaces the local placeholder, carrying the real id
        // the polling loop follows.
        attachments.value = attachments.value.map((attachment) =>
            attachment.id === localId
                ? { id: task.id, name: task.name ?? file.name, status: task.status, progress: task.progress ?? 0, error: null }
                : attachment,
        );

        pollAttachment(task.id);
    } catch (e) {
        const message = readError(e, 'No fue posible adjuntar el archivo.');

        // The failure belongs to the file that failed, not to the panel: the
        // chip says so and the loop is never started.
        attachments.value = attachments.value.map((attachment) =>
            attachment.id === localId ? { ...attachment, status: 'failed', error: message } : attachment,
        );

        error.value = message;
    }
}

/**
 * Follow an upload until it finishes.
 *
 * A polling loop rather than a websocket: the same task endpoint the full screen
 * uses, and the result is on the server, so closing the panel does not lose it.
 */
function pollAttachment(id: number): void {
    const tick = async (): Promise<void> => {
        try {
            const { task } = await ai.task(id);

            attachments.value = attachments.value.map((attachment) =>
                attachment.id === id
                    ? { ...attachment, status: task.status, progress: task.progress ?? attachment.progress, error: task.error }
                    : attachment,
            );

            if (task.finished) {
                attachmentTimers.delete(id);

                return;
            }
        } catch {
            // A transient failure: leave the last known state and stop polling
            // rather than loop against an endpoint that is refusing.
            attachmentTimers.delete(id);

            return;
        }

        attachmentTimers.set(id, window.setTimeout(() => void tick(), 1500));
    };

    void tick();
}

function isFinishedStatus(state: string): boolean {
    return state === 'succeeded' || state === 'failed' || state === 'cancelled';
}

async function confirmProposal(id: number): Promise<void> {
    error.value = null;
    confirmation.value = null;

    try {
        const result = await ai.confirmProposal(id);

        // Remove from orphan proposals
        proposals.value = proposals.value.filter((proposal) => proposal.id !== id);
        // Also remove from inline proposals on messages
        messages.value = messages.value.map((message) => ({
            ...message,
            proposals: (message.proposals ?? []).filter((proposal) => proposal.id !== id),
        }));

        // Use the server's own account of what ran. Removing the card and saying
        // nothing left the person unsure whether the action had happened.
        confirmation.value = describeResult(result.tool, result.result);
    } catch (e) {
        error.value = readError(e, 'No fue posible confirmar la propuesta.');
    }
}

async function rejectProposal(id: number): Promise<void> {
    error.value = null;

    try {
        await ai.rejectProposal(id);

        // Remove from orphan proposals
        proposals.value = proposals.value.filter((proposal) => proposal.id !== id);
        // Also remove from inline proposals on messages
        messages.value = messages.value.map((message) => ({
            ...message,
            proposals: (message.proposals ?? []).filter((proposal) => proposal.id !== id),
        }));
    } catch (e) {
        error.value = readError(e, 'No fue posible rechazar la propuesta.');
    }
}

function readError(e: unknown, fallback: string): string {
    const message = (e as { message?: string } | null)?.message;

    return message !== undefined && message !== '' ? message : fallback;
}

/**
 * The conversation a failed turn belongs to, when the server reported it.
 *
 * Only adopted when this widget has no thread yet: the first question creates
 * the conversation server-side before the provider is asked, so without this the
 * failed turn would be unreachable after a reload.
 */
function conversationIdFromError(e: unknown): number | null {
    const payload = (e as { payload?: { conversation_id?: unknown } } | null)?.payload;
    const id = payload?.conversation_id;

    return typeof id === 'number' && Number.isInteger(id) && id > 0 ? id : null;
}

const progress = useAiProgress();

watch(sending, (isSending) => {
    if (isSending) {
        progress.reset();
        void progress.subscribe();
    }
});

function scrollToEnd(): void {
    void nextTick(() => {
        if (scroller.value) {
            scroller.value.scrollTop = scroller.value.scrollHeight;
        }
    });
}

/** A one-line description of a proposed write, for the confirmation card. */
function describeArguments(arguments_: Record<string, unknown>): string {
    const entries = Object.entries(arguments_);

    if (entries.length === 0) {
        return 'Sin argumentos';
    }

    return entries
        .map(([key, value]) => `${key}: ${typeof value === 'object' ? JSON.stringify(value) : String(value)}`)
        .join(' · ');
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Escape' || !open.value) {
        return;
    }

    // Escape leaves full screen first, then closes: a person in full screen who
    // presses Escape usually means to go back one step, not to lose the thread.
    if (fullscreen.value) {
        fullscreen.value = false;

        return;
    }

    close();
}

function conversationStorageKey(): string {
    return `${STORAGE_CONVERSATION}.${draftOwnerId() ?? 'anon'}`;
}

function persistConversation(): void {
    try {
        const key = conversationStorageKey();
        // Drop any legacy unscoped pointer so another account never inherits it.
        window.localStorage.removeItem(STORAGE_CONVERSATION);

        if (conversationId.value === null) {
            window.localStorage.removeItem(key);
        } else {
            window.localStorage.setItem(key, String(conversationId.value));
        }
    } catch {
        // Storage can be unavailable (private mode, policy). The panel still
        // works for this session; it just will not reopen the thread.
    }
}

function persistOpen(): void {
    try {
        window.localStorage.setItem('cdh.assistant.open', '1');
    } catch {
        // Storage can be unavailable (private mode, policy). The panel still
        // works for this session; it just will not reopen the thread.
    }
}

function storedConversation(): number | null {
    try {
        const raw = window.localStorage.getItem(conversationStorageKey())
            ?? window.localStorage.getItem(STORAGE_CONVERSATION);
        const value = raw === null ? Number.NaN : Number(raw);

        return Number.isInteger(value) && value > 0 ? value : null;
    } catch {
        return null;
    }
}

watch(
    () => auth.user?.id ?? null,
    (nextId, prevId) => {
        if (prevId !== undefined && nextId !== prevId) {
            conversationId.value = null;
            messages.value = [];
            proposals.value = [];
            artifacts.value = [];
            attachments.value = [];
            draft.value = '';
            restored = false;
        }
    },
);

onMounted(() => {
    // The keydown listener is cheap and does not depend on permissions.
    document.addEventListener('keydown', onKeydown);

    if (canUse.value) {
        // The launcher only mounts this chunk when the panel opens, so opening
        // is what makes these two calls happen at all.
        persistOpen();
        void loadStatus();
        void restoreConversation();
    }
});

onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown);

    for (const handle of attachmentTimers.values()) {
        window.clearTimeout(handle);
    }

    attachmentTimers.clear();
});

// BUG-019. The authenticated user — and with it the permission list — can
// arrive after this component has mounted: on a cold load the auth store is
// still restoring the session when the admin shell renders, so `canUse` is
// false on the first tick and only turns true later. Without this watcher the
// status was never loaded for that user and the launcher never appeared.
// Loading is idempotent: once a status has been fetched, later transitions do
// not fetch again.
watch(canUse, (value) => {
    if (!value) {
        return;
    }

    if (!statusLoaded.value) {
        void loadStatus();
    }

    if (!restored) {
        void restoreConversation();
    }
});

watch(open, (value) => {
    if (!value) {
        return;
    }

    // Refresh the status when the panel opens: a provider that was cooling down a
    // moment ago may be back, and the badge should say so.
    void loadStatus();
});

watch(
    () => props.active,
    (active) => {
        open.value = active;

        if (active) {
            void nextTick(() => input.value?.focus());
        }
    },
);
</script>

<template>
    <div v-if="canUse" class="cdh-assistant">
        <!-- The panel itself. The launcher owns the button and the visibility;
             this chunk is only fetched when the panel is first opened. -->
        <section
            v-if="open"
            id="cdh-assistant-panel"
            class="cdh-assistant__panel"
            :class="{ 'cdh-assistant__panel--full': fullscreen }"
            role="dialog"
            aria-modal="false"
            aria-label="Asistente de IA"
        >
            <header class="cdh-assistant__header">
                <div class="cdh-assistant__title">
                    <i class="bi bi-robot" aria-hidden="true" />
                    <div>
                        <p class="cdh-assistant__heading">Asistente IA</p>
                        <p class="cdh-assistant__status">{{ statusLabel }}</p>
                    </div>
                </div>

                <div class="cdh-assistant__actions">
                    <button type="button" class="cdh-assistant__icon-btn" title="Nueva conversación" @click="newConversation">
                        <i class="bi bi-plus-lg" aria-hidden="true" />
                        <span class="visually-hidden">Nueva conversación</span>
                    </button>
                    <button
                        type="button"
                        class="cdh-assistant__icon-btn"
                        :title="fullscreen ? 'Salir de pantalla completa' : 'Pantalla completa'"
                        @click="toggleFullscreen"
                    >
                        <i class="bi" :class="fullscreen ? 'bi-fullscreen-exit' : 'bi-arrows-fullscreen'" aria-hidden="true" />
                        <span class="visually-hidden">{{ fullscreen ? 'Salir de pantalla completa' : 'Pantalla completa' }}</span>
                    </button>
                    <RouterLink
                        class="cdh-assistant__icon-btn"
                        :to="fullPageTarget"
                        title="Abrir en la página del asistente"
                        @click="close"
                    >
                        <i class="bi bi-box-arrow-up-right" aria-hidden="true" />
                        <span class="visually-hidden">Abrir en la página del asistente</span>
                    </RouterLink>
                    <button type="button" class="cdh-assistant__icon-btn" title="Cerrar" @click="close">
                        <i class="bi bi-x-lg" aria-hidden="true" />
                        <span class="visually-hidden">Cerrar</span>
                    </button>
                </div>
            </header>

            <AppAlert
                v-if="notice"
                :variant="notice.variant"
                :message="notice.message"
                class="cdh-assistant__notice"
            />

            <div ref="scroller" class="cdh-assistant__body">
                <div v-if="messages.length === 0 && proposals.length === 0 && attachments.length === 0 && artifacts.length === 0" class="cdh-assistant__empty">
                    <i class="bi bi-chat-square-text" aria-hidden="true" />
                    <p>Pregúntame lo que necesites. Puedo consultar la cartera, los clientes y los reportes.</p>
                </div>

                <div
                    v-for="message in messages"
                    :key="message.id"
                    class="cdh-assistant__message"
                    :class="`cdh-assistant__message--${message.role}`"
                >
                    <div class="cdh-assistant__bubble">
                        <SafeMarkdown v-if="message.role === 'assistant'" :content="message.content" />
                        <span v-else class="cdh-assistant__text">{{ message.content }}</span>
                    </div>
                    <span v-if="message.role === 'assistant' && message.model" class="cdh-assistant__meta">
                        {{ message.model }}
                    </span>
                    <span v-if="message.role === 'user' && message.failed && message.error" class="cdh-assistant__failed-reason">
                        {{ message.error }}
                    </span>
                    <button
                        v-if="message.role === 'user' && message.failed"
                        type="button"
                        class="cdh-assistant__retry"
                        @click="retry(message)"
                    >
                        <i class="bi bi-arrow-clockwise" aria-hidden="true" /> Reintentar
                    </button>
                    <div v-if="message.tools && message.tools.length" class="cdh-assistant__tools">
                        <span class="cdh-assistant__tools-title">Consultó:</span>
                        <span
                            v-for="tool in message.tools"
                            :key="tool.tool"
                            class="cdh-assistant__tool-chip"
                            :title="tool.tool"
                        >
                            {{ humanizeToolName(tool.tool) }}
                        </span>
                    </div>
                    <div
                        v-if="message.role === 'assistant' && message.artifacts && message.artifacts.length"
                        class="cdh-assistant__message-artifacts"
                    >
                        <ArtifactCard v-for="artifact in message.artifacts" :key="artifact.id" :artifact="artifact" />
                    </div>
                    <!-- Proposals this question asked for, inline with it. -->
                    <div
                        v-if="message.role === 'user' && message.proposals && message.proposals.length"
                        class="cdh-assistant__message-proposals"
                    >
                        <div
                            v-for="proposal in message.proposals"
                            :key="proposal.id"
                            class="cdh-assistant__proposal cdh-assistant__proposal--inline"
                        >
                            <p class="cdh-assistant__proposal-title">
                                <i class="bi bi-shield-check" aria-hidden="true" />
                                {{ humanizeToolName(proposal.tool) }}
                            </p>
                            <ul v-if="proposalEntries(proposal.arguments).length" class="cdh-assistant__proposal-list">
                                <li v-for="entry in proposalEntries(proposal.arguments)" :key="entry.key">
                                    <strong>{{ entry.label }}:</strong> {{ entry.value }}
                                </li>
                            </ul>
                            <p v-else class="cdh-assistant__proposal-args">{{ describeArguments(proposal.arguments) }}</p>
                            <details class="cdh-assistant__proposal-tech">
                                <summary>Ver detalle técnico</summary>
                                <code>{{ proposal.tool }}</code>
                            </details>
                            <p class="cdh-assistant__proposal-note">No se ha cambiado nada. Confirme para aplicarlo.</p>
                            <div class="cdh-assistant__proposal-actions">
                                <AppButton variant="primary" size="sm" @click="confirmProposal(proposal.id)">
                                    Confirmar
                                </AppButton>
                                <AppButton variant="secondary" size="sm" @click="rejectProposal(proposal.id)">
                                    Descartar
                                </AppButton>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Orphan proposals (no message to sit beside) in a secondary section. -->
                <details v-if="proposals.length" class="cdh-assistant__proposals">
                    <summary class="cdh-assistant__proposals-title">Propuestas anteriores ({{ proposals.length }})</summary>
                    <div
                        v-for="proposal in proposals"
                        :key="proposal.id"
                        class="cdh-assistant__proposal"
                    >
                        <p class="cdh-assistant__proposal-title">
                            <i class="bi bi-shield-check" aria-hidden="true" />
                            {{ humanizeToolName(proposal.tool) }}
                        </p>
                        <p class="cdh-assistant__proposal-args">{{ describeArguments(proposal.arguments) }}</p>
                        <p class="cdh-assistant__proposal-note">No se ha cambiado nada. Confirme para aplicarlo.</p>
                        <div class="cdh-assistant__proposal-actions">
                            <AppButton variant="primary" size="sm" @click="confirmProposal(proposal.id)">
                                Confirmar
                            </AppButton>
                            <AppButton variant="secondary" size="sm" @click="rejectProposal(proposal.id)">
                                Descartar
                            </AppButton>
                        </div>
                    </div>
                </details>

                <div v-if="sending" class="cdh-assistant__message cdh-assistant__message--assistant">
                    <div class="cdh-assistant__bubble cdh-assistant__bubble--pending">
                        <span class="cdh-spinner" aria-hidden="true" />
                        <span>{{ progress.steps.value[progress.steps.value.length - 1]?.label ?? 'Consultando…' }}</span>
                    </div>
                </div>
            </div>

            <AppAlert v-if="confirmation" variant="success" :message="confirmation" class="cdh-assistant__alert" />
            <AppAlert v-if="error" variant="danger" :message="error" class="cdh-assistant__alert" />

            <!-- The files being attached, next to the composer where they were
                 chosen, each with its own state: Selected, Uploading,
                 Processing, Ready or Error. While any is still in flight the
                 turn waits, so an answer is never produced from a half-read
                 spreadsheet. -->
            <div v-if="attachments.length" class="cdh-assistant__composer-attachments" data-testid="attachment-chips">
                <span
                    v-for="attachment in attachments"
                    :key="attachment.id"
                    class="cdh-assistant__chip"
                    :class="attachmentStateClass(attachment)"
                    :title="attachment.error ?? attachment.name"
                >
                    <i
                        class="bi"
                        :class="attachment.status === 'failed'
                            ? 'bi-exclamation-triangle'
                            : (isFinishedStatus(attachment.status) ? 'bi-check2-circle' : 'bi-arrow-repeat')"
                        aria-hidden="true"
                    />
                    <span class="cdh-assistant__chip-name">{{ attachment.name }}</span>
                    <span class="cdh-assistant__chip-state">{{ attachmentStateLabel(attachment) }}</span>
                </span>
            </div>

            <form class="cdh-assistant__composer" @submit.prevent="send()">
                <button
                    type="button"
                    class="cdh-assistant__attach"
                    title="Adjuntar archivo"
                    :disabled="sending"
                    @click="fileInput?.click()"
                >
                    <i class="bi bi-paperclip" aria-hidden="true" />
                    <span class="visually-hidden">Adjuntar archivo</span>
                </button>
                <input
                    ref="fileInput"
                    type="file"
                    class="visually-hidden"
                    accept=".txt,.csv,.md,.pdf,.docx,.xlsx,.json"
                    @change="onFileSelected"
                />
                <input
                    ref="input"
                    v-model="draft"
                    type="text"
                    class="form-control"
                    placeholder="Escribe una pregunta…"
                    aria-label="Pregunta para el asistente"
                    :disabled="sending"
                />
                <MicButton :dictation="dictation" @send="appendDictation" />
                <AppButton
                    type="submit"
                    variant="primary"
                    icon="bi-send"
                    :loading="sending"
                    :disabled="draft.trim() === '' || pendingAttachments.length > 0"
                >
                    <span class="visually-hidden">Enviar</span>
                </AppButton>
            </form>
        </section>
    </div>
</template>

<style scoped>
.cdh-assistant {
    position: fixed;
    right: 1.25rem;
    bottom: 1.25rem;
    z-index: 1080;
}

.cdh-assistant__panel {
    display: flex;
    flex-direction: column;
    width: min(24rem, calc(100vw - 2rem));
    height: min(32rem, calc(100vh - 6rem));
    background: #fff;
    border-radius: 0.75rem;
    box-shadow: 0 12px 40px rgba(0, 0, 0, 0.28);
    overflow: hidden;
}

.cdh-assistant__panel--full {
    width: min(64rem, calc(100vw - 2rem));
    height: calc(100vh - 2rem);
}

.cdh-assistant__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    padding: 0.75rem 1rem;
    background: linear-gradient(135deg, var(--cdh-sidebar-bg, #0c2742) 0%, var(--cdh-primary-interactive, #0273c7) 100%);
    color: #fff;
}

.cdh-assistant__title {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    min-width: 0;
}

.cdh-assistant__heading {
    margin: 0;
    font-weight: 600;
}

.cdh-assistant__status {
    margin: 0;
    font-size: 0.75rem;
    opacity: 0.88;
}

.cdh-assistant__actions {
    display: flex;
    gap: 0.2rem;
    flex: none;
}

.cdh-assistant__icon-btn {
    display: inline-grid;
    place-items: center;
    width: 2.375rem;
    height: 2.375rem;
    border: 0;
    background: transparent;
    color: #fff;
    padding: 0;
    border-radius: var(--cdh-radius, 8px);
    cursor: pointer;
    text-decoration: none;
    line-height: 1;
    transition: background-color var(--cdh-transition-fast);
}

.cdh-assistant__icon-btn:hover {
    background-color: rgba(255, 255, 255, 0.18);
}

.cdh-assistant__body {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 0.85rem;
    background-color: #f5f7fa;
    display: flex;
    flex-direction: column;
    gap: 0.6rem;
}

.cdh-assistant__empty {
    margin: auto;
    text-align: center;
    color: var(--cdh-text-muted, #6b7280);
}

.cdh-assistant__empty i {
    font-size: 2rem;
}

/* Files generated by an answer, shown under it. */
.cdh-assistant__message-artifacts {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
    margin-top: 0.35rem;
    width: 100%;
}

/* The files being attached, next to the composer. */
.cdh-assistant__composer-attachments {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
    padding: 0 0.75rem 0.4rem;
}

.cdh-assistant__chip {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    max-width: 100%;
    padding: 0.2rem 0.5rem;
    border-radius: 999px;
    font-size: 0.72rem;
    border: 1px solid #e5e7eb;
    background: #fff;
    color: var(--cdh-text-muted, #6b7280);
}

.cdh-assistant__chip-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 11rem;
}

.cdh-assistant__chip-state {
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.cdh-assistant__chip--ready {
    border-color: #abefc6;
    background: #ecfdf3;
    color: #067647;
}

.cdh-assistant__chip--busy {
    border-color: #d0d5dd;
    background: #f9fafb;
}

.cdh-assistant__chip--failed {
    border-color: #fecdca;
    background: #fef3f2;
    color: #b42318;
}

.cdh-assistant__message {
    display: flex;
    flex-direction: column;
    max-width: 85%;
    min-width: 0;
}

.cdh-assistant__message--user {
    align-self: flex-end;
    align-items: flex-end;
}

.cdh-assistant__message--assistant {
    align-self: flex-start;
}

.cdh-assistant__bubble {
    padding: 0.5rem 0.75rem;
    border-radius: 0.65rem;
    background: #fff;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
    font-size: 0.9rem;
}

.cdh-assistant__message--user .cdh-assistant__bubble {
    background-color: var(--cdh-brand, #123a5e);
    color: #fff;
}

.cdh-assistant__bubble--pending {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.84rem;
    color: var(--cdh-text-muted, #5b6b7a);
}

.cdh-assistant__proposal-list {
    margin: 0 0 0.4rem;
    padding-left: 1rem;
    font-size: 0.8rem;
}

/* The user's own words, kept verbatim: their line breaks are meaningful and no
   Markdown they typed is interpreted. */
.cdh-assistant__text {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.cdh-assistant__artifacts {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
}

.cdh-assistant__artifacts-title {
    margin: 0;
    font-size: 0.7rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--cdh-text-muted, #6b7280);
    cursor: pointer;
}

.cdh-assistant__meta {
    font-size: 0.7rem;
    color: var(--cdh-text-muted, #6b7280);
    margin-top: 0.15rem;
}

.cdh-assistant__failed-reason {
    margin-top: 0.25rem;
    font-size: 0.72rem;
    color: #b42318;
    text-align: right;
}

.cdh-assistant__retry {
    margin-top: 0.25rem;
    border: 1px solid #b42318;
    background: transparent;
    color: #b42318;
    border-radius: 0.4rem;
    font-size: 0.75rem;
    padding: 0.15rem 0.5rem;
    cursor: pointer;
}

.cdh-assistant__tools {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.3rem;
    margin-top: 0.25rem;
}

.cdh-assistant__tools-title {
    font-size: 0.7rem;
    color: var(--cdh-text-muted, #6b7280);
}

.cdh-assistant__tool-chip {
    font-size: 0.68rem;
    background: #eef2ff;
    color: #3538cd;
    border-radius: 999px;
    padding: 0.05rem 0.45rem;
}

.cdh-assistant__proposal {
    border: 1px solid #f0b429;
    background: #fff8e6;
    border-radius: 0.6rem;
    padding: 0.6rem 0.75rem;
}

.cdh-assistant__proposal-title {
    margin: 0 0 0.25rem;
    font-weight: 600;
    font-size: 0.9rem;
}

.cdh-assistant__proposal-args {
    margin: 0 0 0.25rem;
    font-size: 0.8rem;
    word-break: break-word;
}

.cdh-assistant__proposal-note {
    margin: 0 0 0.5rem;
    font-size: 0.78rem;
    color: var(--cdh-text-muted, #6b7280);
}

.cdh-assistant__proposal-actions {
    display: flex;
    gap: 0.4rem;
}

.cdh-assistant__alert {
    margin: 0.5rem 0.85rem 0;
}

.cdh-assistant__notice {
    margin: 0.5rem 0.85rem 0;
}

.cdh-assistant__composer {
    display: flex;
    gap: 0.5rem;
    padding: 0.75rem;
    border-top: 1px solid #e5e7eb;
    background: #fff;
}

.cdh-assistant__attach {
    border: 1px solid #d0d5dd;
    background: #fff;
    color: var(--cdh-text-muted, #6b7280);
    border-radius: 0.5rem;
    padding: 0 0.6rem;
    cursor: pointer;
}

.cdh-assistant__attach:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

@media (max-width: 576px) {
    .cdh-assistant {
        right: 0.75rem;
        bottom: 0.75rem;
        left: 0.75rem;
    }

    .cdh-assistant__panel {
        width: 100%;
        height: min(34rem, calc(100vh - 5rem));
    }

    .cdh-assistant__panel--full {
        width: 100%;
        height: calc(100vh - 1.5rem);
    }
}

/* Small phones — 360 to 430 CSS pixels, the common Android and iPhone widths.
   The panel already fills the width; these rules buy back the few pixels the
   padding was taking so a full-width reply has room to breathe. */
@media (max-width: 430px) {
    .cdh-assistant {
        right: 0.4rem;
        bottom: 0.4rem;
        left: 0.4rem;
    }

    .cdh-assistant__header {
        padding: 0.6rem 0.7rem;
    }

    .cdh-assistant__body {
        padding: 0.6rem;
    }

    .cdh-assistant__message {
        max-width: 92%;
    }

    .cdh-assistant__composer {
        padding: 0.55rem;
    }
}
</style>
