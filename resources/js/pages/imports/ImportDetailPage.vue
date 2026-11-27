<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import AppAlert from '@/components/ui/AppAlert.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppLoading from '@/components/ui/AppLoading.vue';
import AppModal from '@/components/ui/AppModal.vue';
import { useContextualSuggestion } from '@/composables/useContextualSuggestion';
import SuggestionHint from '@/components/assistant/SuggestionHint.vue';
import { businessApi } from '@/services/api';
import { ApiError } from '@/services/http';
import { useAuthStore } from '@/stores/auth';

import type {
    ImportAction,
    ImportIssue,
    ImportIssueGroup,
    ImportIssueDecision,
    ImportPlan as ImportPlanPayload,
    ImportRetirementPolicy,
    ImportRow,
    IssueResolutionDecision,
    LegacyImportDetail,
} from '@/types/api';

/**
 * The import review screen (§17.3–§17.5).
 *
 * ## The stepper is the status, spelled out
 *
 * `Archivo → Análisis → Revisión → Plan → Aplicado`, and each step is either done, current
 * or not reached. A step is never shown as "done" because a request returned, and never
 * hidden because it is inconvenient: a reviewer deciding whether to apply a plan is deciding
 * about somebody's history.
 *
 * ## Apply is disabled while a blocker is open, and the reason is shown
 *
 * The server refuses it too — §14's "backend manda". Here the button is disabled and the
 * blocking count is stated next to it, because a button that is simply greyed out with no
 * explanation is the most common way an interface loses a reviewer's trust.
 *
 * ## The preview reads the plan, never recomputes it
 *
 * §5.4 and §17.5: the actions listed here are the rows `ApplyLegacyImport` will execute. The
 * counts on this screen are therefore a promise, not an estimate.
 */

const route = useRoute();
const router = useRouter();

const auth = useAuthStore();
const canReview = computed(() => auth.can('imports.review'));
const canApply = computed(() => auth.can('imports.apply'));

const STEPS = [
    { key: 'uploaded', label: 'Archivo' },
    { key: 'parsing', label: 'Análisis' },
    { key: 'review', label: 'Revisión' },
    { key: 'ready', label: 'Plan' },
    { key: 'applied', label: 'Aplicado' },
] as const;

type Tab = 'resumen' | 'filas' | 'incidencias' | 'plan';

const TABS: { key: Tab; label: string }[] = [
    { key: 'resumen', label: 'Resumen' },
    { key: 'filas', label: 'Filas' },
    { key: 'incidencias', label: 'Incidencias' },
    { key: 'plan', label: 'Plan' },
];

const importId = computed(() => Number(route.params.id));

const detail = ref<LegacyImportDetail | null>(null);
const rows = ref<ImportRow[]>([]);
const issues = ref<ImportIssue[]>([]);
/**
 * FIX-IMPORT-02 Correction J: the findings counted by kind.
 *
 * Deliberately kept separate from `issues` rather than derived from it. The list is paginated —
 * 50 rows of 195 — so anything computed from it describes the current page, and a summary of a
 * page is a summary that is wrong most of the time. These come from the server's own aggregate.
 */
const issueGroups = ref<ImportIssueGroup[]>([]);
const plan = ref<ImportPlanPayload | null>(null);

const loading = ref(true);
const error = ref<string | null>(null);
const notice = ref<string | null>(null);
const busy = ref(false);

const tab = ref<Tab>('resumen');
const rowSearch = ref('');
const issueCode = ref('');
const issueUnresolved = ref(true);

/**
 * §15's "Listados con paginación server-side".
 *
 * The audit's Area U finding: `loadRows()` and `loadIssues()` took the first page and threw the
 * rest away. On the real workbook that is 2.560 rows and a few hundred findings, so the reviewer
 * searching for one client was shown page one of a table they could not reach the end of — and
 * the search ran server-side, so a document on page forty was *invisible* while the screen said
 * it had been filtered.
 *
 * The page and the search term are now part of the request, and `total` is displayed, so a
 * reviewer can see that a filter matched 3 of 2.560 rather than assuming it matched everything.
 */
const rowPage = ref(1);
const issuePage = ref(1);
const rowsMeta = ref({ current_page: 1, last_page: 1, per_page: 50, total: 0 });
const issuesMeta = ref({ current_page: 1, last_page: 1, per_page: 50, total: 0 });

const confirmApply = ref(false);
const resolving = ref<ImportIssue | null>(null);
const resolutionDecision = ref<IssueResolutionDecision | ''>('');
const resolutionValue = ref<Record<string, string>>({});
const resolutionNote = ref('');

let requestId = 0;
let pollTimer: ReturnType<typeof setTimeout> | null = null;

async function load(): Promise<void> {
    const current = ++requestId;

    loading.value = detail.value === null;
    error.value = null;

    try {
        const payload = await businessApi.imports.show(importId.value);

        if (current !== requestId) {
            return;
        }

        detail.value = payload.data;

        await Promise.all([loadRows(), loadIssues(), loadPlan()]);
    } catch (cause) {
        if (current !== requestId) {
            return;
        }

        error.value = cause instanceof ApiError ? cause.message : 'No fue posible cargar la importación.';
    } finally {
        if (current === requestId) {
            loading.value = false;
        }
    }
}

async function loadRows(): Promise<void> {
    try {
        const payload = await businessApi.imports.rows(importId.value, {
            search: rowSearch.value === '' ? undefined : rowSearch.value,
            page: rowPage.value,
        });

        rows.value = payload.data;
        rowsMeta.value = payload.meta;
    } catch {
        rows.value = [];
    }
}

/**
 * FIX-EXPORT-IMPORT-03: the state of the findings request, kept apart from the data.
 *
 * The previous version set `issues.value = []` on failure, which is a lie the reviewer cannot
 * see through: an empty table reads as "this batch is clean" and it is not — the request failed.
 * Three states, not two, and only one of them is "nothing to show".
 *
 * `issuesError` is deliberately not the page's `error`: a failed findings request leaves the rest
 * of the screen perfectly usable, and blanking the whole page for it would hide the summary, the
 * plan and the blockers that the reviewer came for.
 */
const issuesError = ref<string | null>(null);
const issuesLoaded = ref(false);

/**
 * Sequence number for the findings request.
 *
 * ## Why the stale response was a real bug and not a theoretical one
 *
 * `loadIssues()` had no sequencing, and it is called from three places that can overlap: the
 * initial load, the code filter's watcher, and the pagination watcher. Typing a code and then
 * clicking next — or simply typing two characters quickly — fires two requests. If the first is
 * slower than the second, the first response lands last and writes `invalid_affiliation_date`
 * rows over a table the reviewer is now looking at `company_identity_conflict`.
 *
 * That is precisely the reported symptom: the code filter said one thing and the table showed
 * another. The fix is the same pattern `load()` already used, applied to the request that had
 * been left out of it.
 */
let issuesRequestId = 0;

async function loadIssues(): Promise<void> {
    const current = ++issuesRequestId;

    issuesError.value = null;

    try {
        const payload = await businessApi.imports.issues(importId.value, {
            code: issueCode.value === '' ? undefined : issueCode.value,
            unresolved: issueUnresolved.value,
            page: issuePage.value,
        });

        // A response for a filter the reviewer has already moved on from is discarded, not
        // applied. The check is on the way in *and* on the way out, so a slow earlier request
        // cannot overwrite a fast later one in either order.
        if (current !== issuesRequestId) {
            return;
        }

        issues.value = payload.data;
        issuesMeta.value = payload.meta;
        issueGroups.value = payload.groups ?? [];
        issuesLoaded.value = true;
    } catch (cause) {
        if (current !== issuesRequestId) {
            return;
        }

        // The list is emptied and the reason is shown, rather than the other way round: keeping
        // the previous rows under a new filter would be showing data that does not match the
        // filter above it.
        issues.value = [];
        issueGroups.value = [];
        issuesLoaded.value = false;
        issuesError.value =
            cause instanceof ApiError ? cause.message : 'No fue posible cargar las incidencias.';
    }
}

/**
 * The three categories a reviewer actually has to think about.
 *
 * The previous version had two — "needs a decision" and "informational" — which merged the two
 * things that behave differently. A **blocker** stops Apply and cannot be ignored. An **optional
 * observation** is a real question with a real answer available (name the AFP, write the date) that
 * a person may simply skip: the batch applies without it. Showing both under one heading taught
 * people to treat the blockers as optional, which is the failure this screen exists to prevent.
 */

/** Blocking, answerable, and still unanswered. The only category that stops Apply. */
const blockingGroups = computed(() =>
    issueGroups.value.filter((group) => group.blocking && group.resolvable && group.open > 0),
);

/** Answerable but no longer blocking: a real question that a person may skip. */
const optionalGroups = computed(() =>
    issueGroups.value.filter((group) => !group.blocking && group.resolvable && group.open > 0),
);

/**
 * Nothing to answer.
 *
 * Collapsed because 153 rows of "invalid email" is not information a reviewer reads; shown
 * because hiding them would leave them unable to tell a clean import from a screen that lost
 * them.
 */
const informationalGroups = computed(() =>
    issueGroups.value.filter((group) => !group.resolvable),
);
function totalOf(groups: readonly ImportIssueGroup[]): number {
    return groups.reduce((sum, group) => sum + group.total, 0);
}

function openOf(groups: readonly ImportIssueGroup[]): number {
    return groups.reduce((sum, group) => sum + group.open, 0);
}

/**
 * Whether the backend offers this finding an answer that actually settles it.
 *
 * ## Why this reads `allowed_decisions` and not `groups`
 *
 * The previous version derived it from the grouped `resolvable` flag, with a fallback that
 * **inverted the failure**: `resolvableCodes.size === 0 || resolvableCodes.has(code)` meant that
 * when the breakdown was missing or the request had failed, every row got a "Resolver" button. An
 * incomplete response enabled controls. That is the wrong way round for anything that can exclude
 * a row, and on the delivered workbook it put 77 "Resolver" buttons on warnings whose only
 * available answer is "excluir fila".
 *
 * `allowed_decisions` is the backend's own per-finding contract: it is computed where the
 * decisions are defined, it survives a failure of the aggregate, and it is already what the
 * dialog reads. If the request failed there are no findings at all, so there is nothing to
 * resolve — and `issuesError` says why.
 *
 * The `resolves` flag is what separates "there is a way to answer" from "here are buttons that
 * would be refused": `ContractClosureTest` holds every finding with no settling decision in a
 * named list, and this is the reader that list exists for.
 */
function hasSettlingDecision(issue: ImportIssue): boolean {
    return (issue.allowed_decisions ?? []).some((decision) => decision.resolves === true);
}

function groupSeverityClass(group: ImportIssueGroup): string {
    return `cdh-badge--${group.severity}`;
}

/**
 * The Spanish name of a category, used as the summary's heading.
 *
 * Server labels for the individual findings, and interface wording for the categories — the two
 * answer different questions. `groups[].label` names *what the finding is* ("Correos omitidos por
 * formato inválido"); these name *what a person has to do about it*, which is the question the
 * summary exists to answer. Both are Spanish: the codes stay technical and stay in the table.
 */
const CATEGORY_HEADINGS = {
    blocking: 'Bloquean la importación',
    optional: 'Opcionales — puede continuar sin responderlas',
    informational: 'Informativas — no requieren ninguna acción',
} as const;

/**
 * Whether the informational block is expanded.
 *
 * Collapsed by default, and the state is local to this component rather than remembered across
 * visits: someone who opened it once to check a number should not have to re-expand it on every
 * reload, and someone who never did should not land in an expanded 153-row table.
 */
const informationalExpanded = ref(false);

/**
 * Jump to one kind from the summary.
 *
 * Reuses the code filter rather than adding a second filtering mechanism, so there is only one
 * place the list is narrowed and only one control that shows what it is narrowed to. The page
 * resets because `issuePage` is shared with the filter above it: staying on page 3 of a
 * one-row result is an empty screen that looks like a bug.
 */
function focusIssueGroup(group: ImportIssueGroup): void {
    issueCode.value = group.code;
    issuePage.value = 1;
}

/**
 * Drop both filters and go back to page one.
 *
 * Exists because "Sólo sin resolver" being on is invisible in a result list of zero: a reviewer
 * who filters, finds nothing, and does not notice the checkbox has quietly hidden every answered
 * finding concludes the batch is clean.
 */
function clearIssueFilters(): void {
    issueCode.value = '';
    issueUnresolved.value = true;
    issuePage.value = 1;
}

async function loadPlan(): Promise<void> {
    try {
        plan.value = (await businessApi.imports.plan(importId.value)).data;
    } catch {
        plan.value = null;
    }
}

/**
 * Whether the batch still has work in flight, and therefore whether to ask again.
 *
 * ## Why `review` counts as pending
 *
 * A04-R3. `BuildLegacyImportPlan` only runs the job when the batch is already in `review`, and
 * `settleAfterPlanBuild()` is what moves it on to `ready`. So `review` is the state a batch sits
 * in **while its plan is being built** — and this screen used to stop polling there, on the
 * assumption that `review` meant "a person still has work to do".
 *
 * The consequence was the screen's worst failure mode: a reviewer who opened the batch a second
 * after uploading it — the normal case, because that is when the link exists — saw "En revisión",
 * a greyed-out Apply, and no further updates. The plan was built seconds later and the batch
 * really was `ready` and applicable, but this page had stopped asking, so it kept asserting a
 * state the server had already left. §17.5 hands the enablement to the server; a screen that
 * stops listening is a screen that overrides it with a stale answer.
 *
 * `plan.digest` is the honest test rather than the status, because the plan is written inside the
 * same locked mutation that settles the status, and a rebuild invalidates the digest while leaving
 * the status alone. So: `ready` always has a digest, and a `review` with a digest is a batch with a
 * real blocker — settled, and must stop polling. Conversely a `review` or a `ready` with **no**
 * digest is a batch whose plan job has not landed yet, and the screen that stops asking there is
 * the screen that will misreport it.
 */
function isPending(): boolean {
    if (detail.value === null) {
        return false;
    }

    const status = detail.value.status;

    // Terminal states are never going to change on their own.
    if (['applied', 'failed', 'cancelled'].includes(status)) {
        return false;
    }

    if (['uploaded', 'queued', 'parsing', 'applying'].includes(status)) {
        return true;
    }

    return detail.value.plan.digest === null;
}

function schedulePoll(): void {
    if (pollTimer !== null) {
        clearTimeout(pollTimer);
        pollTimer = null;
    }

    if (!isPending()) {
        return;
    }

    pollTimer = setTimeout(() => void load(), 3000);
}

/**
 * §5.4's confirmation: the revision and digest this screen is showing.
 *
 * ## Why the identity travels with the click
 *
 * A04-R1. The audit found `apply` accepted no request body, so nothing connected the operator's
 * confirmation to the rows that were written. A resolution in another tab, or the plan job
 * finishing late, meant a different plan was applied — and the screen reported success while
 * reporting a different revision than the one that ran.
 *
 * The digest is captured **when the plan is loaded**, not when Apply is pressed. Capturing it at
 * press time would defeat the check: `loadPlan()` runs on a timer, and reading the current value
 * on click would send the newest revision even if the reviewer had been looking at an older one
 * for ten minutes.
 */
async function applyPlan(): Promise<void> {
    const confirmation = plan.value;

    if (confirmation === null || confirmation.plan_digest === null) {
        error.value = 'No hay un plan que aplicar. Recargue la página.';

        return;
    }

    busy.value = true;
    notice.value = null;
    error.value = null;

    try {
        const payload = await businessApi.imports.apply(importId.value, {
            plan_revision: confirmation.plan_revision,
            plan_digest: confirmation.plan_digest,
        });

        notice.value = payload.message;
        confirmApply.value = false;

        await load();
    } catch (cause) {
        if (cause instanceof ApiError && (STALE_PLAN_CODES as readonly string[]).includes(cause.code ?? '')) {
            // The plan moved. Nothing was written, and the useful next step is to read the new
            // one — so the dialog closes and the plan is reloaded, with the reason stated.
            stalePlan.value = cause.message;
            confirmApply.value = false;

            await loadPlan();

            return;
        }

        error.value = cause instanceof ApiError ? cause.message : 'No fue posible aplicar el plan.';
    } finally {
        busy.value = false;
    }
}

/**
 * §15's 409 codes that all mean the same first step: reload the plan and read it again.
 *
 * Distinct codes, one action. `stale_plan` is the case the audit describes — the content
 * changed. `plan_rebuilt` means it was rebuilt to identical content, so re-confirming is enough.
 * `plan_not_confirmed` means the request arrived without the identity, which this screen never
 * does and which a scripted client would.
 */
const STALE_PLAN_CODES = ['stale_plan', 'plan_rebuilt', 'plan_not_confirmed'] as const;

const stalePlan = ref<string | null>(null);

async function setPolicy(policy: ImportRetirementPolicy): Promise<void> {
    busy.value = true;

    try {
        const payload = await businessApi.imports.setRetirementPolicy(importId.value, policy);

        notice.value = payload.message;

        await load();
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No fue posible guardar la política.';
    } finally {
        busy.value = false;
    }
}

async function rebuildPlan(): Promise<void> {
    busy.value = true;

    try {
        const payload = await businessApi.imports.rebuildPlan(importId.value);

        notice.value = payload.message;

        await load();
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No fue posible reconstruir el plan.';
    } finally {
        busy.value = false;
    }
}

function openResolution(issue: ImportIssue): void {
    resolving.value = issue;
    resolutionDecision.value = '';
    resolutionValue.value = {};
    resolutionNote.value = '';
}

/**
 * The decisions this issue accepts, from the server.
 *
 * ## Why this list is not written here
 *
 * A04-R1. The previous `resolutionOptions()` was a `switch` in this file listing decision names
 * that **did not exist in the backend** — `accept_absence`, `correct_date`, `keep_first`,
 * `acknowledge`, `recognise_transfer`, `authorise_parallel` — none of which the API would ever
 * accept, while the API accepted any string at all. So the dialog offered answers that failed and
 * hid the ones that worked, and the backend's actual whitelist (`IssueResolutionDecision`) was
 * invisible to the only person who needed it.
 *
 * `allowed_decisions` comes from `IssueResolution::allowedFor()` on the server, so there is one
 * whitelist and it is the one that validates.
 */
function resolutionOptions(issue: ImportIssue): ImportIssueDecision[] {
    return issue.allowed_decisions;
}

const selectedDecision = computed<ImportIssueDecision | null>(() => {
    if (resolving.value === null || resolutionDecision.value === '') {
        return null;
    }

    return resolutionOptions(resolving.value).find((option) => option.value === resolutionDecision.value) ?? null;
});

/**
 * The fields the chosen decision needs, as a list the template can render controls from.
 *
 * `value_schema` is the server's declaration — the same one `IssueResolution` validates against —
 * so a dialog cannot offer a field the API will refuse, and a field the API requires cannot be
 * missing from the form.
 */
const decisionFields = computed<{ key: string; rule: string }[]>(() =>
    Object.entries(selectedDecision.value?.value_schema ?? {}).map(([key, rule]) => ({ key, rule })),
);

/**
 * Whether the form has everything the chosen decision requires.
 *
 * A `requires_value` decision with a missing field is a guaranteed 422, so the button is
 * disabled instead — with the reason being visible rather than the click failing.
 */
const resolutionValueComplete = computed(
    () => decisionFields.value.every((field) => (resolutionValue.value[field.key] ?? '').trim() !== ''),
);

const canSubmitResolution = computed(
    () =>
        resolving.value !== null
        && resolutionDecision.value !== ''
        && (!selectedDecision.value?.requires_value || resolutionValueComplete.value)
        && !busy.value,
);

/** §9.1's four columns. Mirrors `SocialSecurityEntityType`, which is what the value must be. */
const entityTypes = ['EPS', 'AFP', 'ARL', 'CCF'] as const;

/** §9.4's tie-break: which of the two contradicting sources to believe. */
const arlSources = ['title', 'header'] as const;

/** A label per declared rule, so the dialog names the field rather than showing a bare input. */
function fieldLabel(field: { key: string; rule: string }): string {
    const base: Record<string, string> = {
        date: 'Fecha',
        boundary: 'Frontera',
        precision: 'Precisión',
        positive_integer: 'Identificador',
        risk_class: 'Nivel de riesgo (1 a 5)',
        entity_name: 'Nombre de la entidad',
        entity_type: 'Tipo de entidad',
        source_key: 'Fila de referencia',
        tax_id: 'NIT',
        optional_single_char: 'Dígito de verificación',
        optional_text: 'Nombre (opcional)',
        arl_source: 'Fuente del ARL',
    };

    return base[field.rule] ?? field.key;
}

/**
 * Help per rule, where the answer is not obvious from the type.
 *
 * §8.3's precision and §9.4's ARL source are the two that matter: both are cases where picking
 * the wrong value silently changes somebody's history, and a bare dropdown gives no reason to
 * think about it.
 */
function fieldHelp(field: { key: string; rule: string }): string | null {
    const help: Record<string, string> = {
        precision: 'Con «mes» la fecha debe ser el primer día del mes: el archivo afirma el mes, no el día.',
        boundary: 'La fecha donde termina el episodio anterior y empieza el siguiente.',
        arl_source: '§9.4 da prioridad al título de la empresa; elija la columna sólo si el título no la nombra.',
        source_key: 'La fila de la que es duplicado. Búsquela en la pestaña Filas.',
        entity_name: 'Se creará en el catálogo sólo cuando se aplique el plan.',
    };

    return help[field.rule] ?? null;
}

/** The value the API expects for each field's declared type. */
function typedResolutionValue(): Record<string, unknown> | null {
    const decision = selectedDecision.value;

    if (decision === null || !decision.requires_value) {
        return null;
    }

    const value: Record<string, unknown> = {};

    for (const field of decisionFields.value) {
        const raw = (resolutionValue.value[field.key] ?? '').trim();

        switch (field.rule) {
            case 'positive_integer':
            case 'risk_class':
                value[field.key] = Number.parseInt(raw, 10);
                break;
            case 'optional_text':
            case 'optional_single_char':
                // Null rather than `''`: the schemas distinguish "not supplied" from "supplied
                // empty", and `IssueResolution::asOptionalText()` treats `''` as absent anyway.
                value[field.key] = raw === '' ? null : raw;
                break;
            default:
                value[field.key] = raw;
        }
    }

    return value;
}

async function submitResolution(): Promise<void> {
    const issue = resolving.value;

    if (issue === null || resolutionDecision.value === '') {
        return;
    }

    busy.value = true;

    try {
        const payload = await businessApi.imports.resolveIssue(importId.value, issue.id, {
            decision: resolutionDecision.value,
            value: typedResolutionValue(),
            note: resolutionNote.value === '' ? null : resolutionNote.value,
        });

        notice.value = payload.message;

        // §5.5: an approved entity mapping is reusable, and saying so is the difference between a
        // reviewer trusting that the answer generalises and guessing whether it does.
        if (payload.data.reusable_mapping !== null) {
            notice.value = `${payload.message} «${payload.data.reusable_mapping.source_key}» queda asociado a esa entidad para las próximas importaciones.`;
        }

        resolving.value = null;

        await load();
    } catch (cause) {
        error.value = cause instanceof ApiError ? cause.message : 'No fue posible resolver la incidencia.';
    } finally {
        busy.value = false;
    }
}

// A new search or filter starts at page one. Paging forward from the previous page's cursor is
// how a reviewer ends up on an empty page and concludes the filter found nothing.
watch(rowSearch, () => {
    rowPage.value = 1;
    void loadRows();
});
// `issueUnresolved` is a checkbox: one keystroke, one request, no debounce.
watch(issueUnresolved, () => {
    issuePage.value = 1;
    void loadIssues();
});
watch(rowPage, () => void loadRows());
watch(issuePage, () => void loadIssues());

/**
 * A debounced search rather than one request per keystroke.
 *
 * Two reasons, and the second is the one that matters. One request per character is eight
 * requests for an eight-character code, each one queued against the same database; and it is
 * exactly the overlap that `issuesRequestId` was added to survive. Debouncing does not replace the
 * sequence guard — a request can still be in flight when the user clicks a summary group — but it
 * stops the page generating work nobody is waiting for.
 */
let codeSearchTimer: number | undefined;

watch(issueCode, () => {
    window.clearTimeout(codeSearchTimer);

    codeSearchTimer = window.setTimeout(() => {
        issuePage.value = 1;
        void loadIssues();
    }, 300);
});
watch(tab, (value) => {
    if (value === 'filas' && rows.value.length === 0) {
        void loadRows();
    }

    if (value === 'plan' && plan.value === null) {
        void loadPlan();
    }
});
watch(detail, schedulePoll);

onMounted(load);
watch(importId, () => {
    detail.value = null;
    void load();
});
onBeforeUnmount(() => {
    if (pollTimer !== null) {
        clearTimeout(pollTimer);
        pollTimer = null;
    }
    window.clearTimeout(codeSearchTimer);
});

/**
 * Where the import sits in the stepper.
 *
 * `failed` and `cancelled` are terminal and are not a step, so they report the last step that
 * was actually reached rather than pretending to be one of the five.
 */
const stepIndex = computed(() => {
    const status = detail.value?.status;

    if (status === undefined) {
        return 0;
    }

    if (status === 'failed' || status === 'cancelled') {
        const appliedAt = detail.value?.applied_at;

        return appliedAt === null ? 2 : 4;
    }

    const reached: Record<string, number> = {
        uploaded: 0,
        queued: 0,
        parsing: 1,
        review: 2,
        ready: 3,
        applying: 3,
        applied: 4,
    };

    return reached[status] ?? 0;
});

const blockers = computed(() => detail.value?.issues.blocking ?? 0);
const canApplyNow = computed(
    () => canApply.value && detail.value?.applicable === true && !busy.value,
);

/**
 * FIX-EXPORT-IMPORT-03 Block B: whether this batch may be cancelled at all.
 *
 * ## Why the states are listed here rather than left to the server
 *
 * `ImportLifecycle::ALLOWED` is the authority and the server refuses anything else with a 409. This
 * list exists so the button is not offered for a transition that is certain to be refused — and,
 * more importantly, so a reviewer looking at a batch that is mid-parse is not invited to cancel it
 * and then told it could not be.
 *
 * The three states absent from the list are deliberate and all three come from the lifecycle:
 *
 *  - `applying` — the plan is being written inside a transaction. Cancelling then would promise to
 *    undo an apply that is already in flight.
 *  - `applied` and `cancelled` — terminal. `Applied` is the important one: cancelling it would be
 *    a way to roll back business data without going through anything that reverses a write.
 */
const CANCELLABLE_STATUSES = ['uploaded', 'queued', 'review', 'ready', 'failed'];

const canCancel = computed(
    () =>
        canReview.value &&
        detail.value !== null &&
        CANCELLABLE_STATUSES.includes(detail.value.status),
);

const confirmCancel = ref(false);

async function cancelImport(): Promise<void> {
    busy.value = true;

    try {
        await businessApi.imports.cancel(importId.value);

        // Re-read the batch rather than patching `detail` by hand: the server owns the state
        // machine and the reason the transition succeeded is whatever it says. A local `'cancelled'`
        // would show a batch as cancelled even if the row lock had sent it somewhere else.
        await load();

        notice.value = 'La importación quedó cancelada y se eliminó su copia privada del archivo.';
    } catch (cause) {
        error.value =
            cause instanceof ApiError ? cause.message : 'No fue posible cancelar la importación.';
    } finally {
        busy.value = false;
        confirmCancel.value = false;
    }
}

const summary = computed(() => detail.value?.summary ?? {});

/**
 * FIX-IMPORT-REVIEW: the counts Summary shows, read from the same source as the Incidencias tab.
 *
 * ## The contradiction this removes
 *
 * Summary used to print `summary.blocking_issues` and `summary.warning_issues`. Those come from
 * `ParsedWorkbook::fingerprint()`, which is computed while the workbook is being parsed — **before
 * the plan exists**. They are not "how many findings this batch has"; they are "how many the parser
 * emitted on its first pass, and never revised afterwards".
 *
 * On the delivered workbook the two tabs therefore contradicted each other and both were right
 * about different things:
 *
 *     Resumen      3 bloqueos, 172 advertencias     ← parse-time, frozen at upload
 *     Incidencias  16 bloqueantes, 63 opcionales, 154 informativas  ← post-plan, live
 *
 * A reviewer who read both had no way to tell which one governed Apply, and the one labelled
 * "Bloqueos" was the one that did not. `applicable` and the Apply button are computed from the
 * post-plan counts, so Summary was reporting a number the screen's own button contradicted.
 *
 * ## What these now read
 *
 * `blockingGroups` / `optionalGroups` are the same computed properties the Incidencias tab renders,
 * filtered to findings that are still open. `informationalGroups` is everything with no settling
 * decision — kept and counted, because hiding them is what makes a clean import look like a broken
 * one, but never presented as work to do.
 *
 * `openOf()` and not `total`: a finding somebody already answered is not something outstanding.
 * Counting totals would put 233 next to 16 and make the second look like a rounding error.
 *
 * The parser's own figures are still on `summary` and still worth reading — they describe what the
 * file looked like before any history was reconstructed. They are kept, under their own labels, as
 * the record of the parse rather than as the state of the batch.
 */
const summaryCounts = computed(() => ({
    blocking: openOf(blockingGroups.value),
    optional: openOf(optionalGroups.value),
    informational: openOf(informationalGroups.value),
    total: detail.value?.issues.total ?? 0,
}));

/**
 * Findings the parse emitted that the plan has since withdrawn, answered or replaced.
 *
 * Shown so the two sets reconcile instead of merely contradicting: `total` is every finding this
 * batch has ever recorded, while the three above are what is still outstanding. On the delivered
 * workbook those differ a lot, and the difference is the history of the reconstruction, not a bug.
 */
const settledCount = computed(() =>
    Math.max(0, summaryCounts.value.total - summaryCounts.value.blocking
        - summaryCounts.value.optional - summaryCounts.value.informational),
);

/**
 * How a finding stands, in one word. A04-R2.
 *
 * Three states, because two of them used to look alike: answered by a person, withdrawn because
 * the reconstruction stopped producing it, and still open. The middle one is the reason
 * `superseded_at` is a separate column rather than a value written into `resolved_at`.
 */
function answerState(issue: ImportIssue): string {
    if (issue.is_resolved) {
        return 'Respondida';
    }

    if (issue.is_superseded) {
        return 'Ya no aplica';
    }

    return 'Abierta';
}

/**
 * §8.3's three forms, verbatim.
 *
 * The date is never formatted by this screen on its own: a boundary the source stated as a
 * month has to read as a month, and the only reliable way to do that is for the precision to
 * travel with the value rather than being inferred from the day number.
 */
function dateLabel(value: string | null, precision: string | null): string {
    if (value === null || precision === 'unknown') {
        return 'Fecha desconocida';
    }

    if (precision === 'month') {
        const parsed = new Date(`${value}T00:00:00`);

        if (Number.isNaN(parsed.getTime())) {
            return 'Mes aproximado';
        }

        const month = parsed.toLocaleDateString('es-CO', { month: 'long', year: 'numeric' });

        return `${month.charAt(0).toUpperCase()}${month.slice(1)} (mes aproximado)`;
    }

    const parsed = new Date(`${value}T00:00:00`);

    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleDateString('es-CO');
}

function amount(value: number | null): string {
    if (value === null) {
        return '—';
    }

    return `$${value.toLocaleString('es-CO')}`;
}

/**
 * §12.3's three outcomes plus `planned`.
 *
 * A04-R1 added `failed`, and it has to be visibly different from `planned` and `applied`: the
 * audit's finding was that an action which could not be executed was left `planned` and counted
 * as applied, so an operator reading the plan after the fact had no way to tell which writes
 * actually happened. The three states now look like three different things.
 */
function actionStateClass(action: ImportAction): string {
    switch (action.state) {
        case 'applied':
            return 'cdh-badge--success';
        case 'skipped':
            return 'cdh-badge--info';
        case 'failed':
            return 'cdh-badge--error';
        default:
            return 'cdh-badge--warning';
    }
}

function severityClass(issue: ImportIssue): string {
    if (issue.blocking) {
        return 'cdh-badge--error';
    }

    return issue.severity === 'warning' ? 'cdh-badge--warning' : 'cdh-badge--info';
}


// The proactive hint for this screen.
//
// `null` when the screen has no context, which is the case the backend then
// answers with nothing and no banner is drawn. The key is the data that could
// change the signal, so a reload re-asks once instead of polling.
const hint = useContextualSuggestion('imports.show', () => detail.value?.id ?? null);
</script>


<template>
    <section class="cdh-content">
        <AppLoading v-if="loading && detail === null" label="Cargando la importación" />

        <AppAlert v-else-if="error && detail === null" variant="danger" :title="error" class="mb-4" />

        <template v-else-if="detail !== null">
            <header class="cdh-page-header">
                <div>
                    <h1 class="cdh-page-header__title">{{ detail.original_filename }}</h1>
                    <p class="cdh-page-header__subtitle">
                        {{ detail.status_label }} · {{ detail.rows }} filas leídas
                    </p>
                </div>

                <div class="cdh-button-row">
                    <AppButton variant="secondary" icon="bi-arrow-left" @click="router.push({ name: 'imports' })">
                        Volver
                    </AppButton>
                </div>
            </header>

            <!-- §17.3's stepper. Each step is done, current or not reached. -->
            <ol class="cdh-stepper mb-4" aria-label="Estado de la importación">
                <li
                    v-for="(step, index) in STEPS"
                    :key="step.key"
                    class="cdh-stepper__step"
                    :class="{
                        'cdh-stepper__step--done': index < stepIndex,
                        'cdh-stepper__step--current': index === stepIndex,
                    }"
                    :aria-current="index === stepIndex ? 'step' : undefined"
                >
                    {{ step.label }}
                </li>
            </ol>

            <AppAlert v-if="error" variant="danger" :title="error" class="mb-3" />
            <AppAlert v-if="notice" variant="success" :title="notice" class="mb-3" />

            <!--
                The proactive hint. Drawn only when the backend returned a real,
                authorised suggestion for *this* screen; `hasSuggestion` is false
                otherwise, and nothing is rendered. Nothing here performs work:
                accepting confirms with the server and opens the assistant with the
                suggested action as a draft to read.
            -->
            <SuggestionHint
                v-if="hint.hasSuggestion.value && hint.suggestion.value"
                class="mb-3"
                :suggestion="hint.suggestion.value"
                :busy="hint.busy.value"
                @accept="hint.accept"
                @dismiss="hint.dismiss"
            />

            <!-- §17.2 / §12: a refused or failed import says so, in words. -->
            <AppAlert
                v-if="detail.failure_message !== null"
                variant="warning"
                :title="detail.failure_message"
                class="mb-4"
            />

            <div class="cdh-tabs mb-4" role="tablist" aria-label="Secciones de la importación">
                <button
                    v-for="item in TABS"
                    :key="item.key"
                    type="button"
                    role="tab"
                    class="cdh-tab"
                    :class="{ 'cdh-tab--active': tab === item.key }"
                    :aria-selected="tab === item.key"
                    @click="tab = item.key"
                >
                    {{ item.label }}
                    <span
                        v-if="item.key === 'incidencias' && detail.issues.total > 0"
                        class="cdh-badge cdh-badge--error"
                    >
                        {{ detail.issues.total }}
                    </span>
                </button>
            </div>

            <!-- ------------------------------------------------------- Resumen -->
            <section v-if="tab === 'resumen'" role="tabpanel" aria-label="Resumen">
                <div class="cdh-stat-grid mb-4">
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summary.monthly_sheets ?? '—' }}</span>
                        <span class="cdh-stat__label">Hojas mensuales</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summary.blocks ?? '—' }}</span>
                        <span class="cdh-stat__label">Bloques de empresa</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summary.rows ?? '—' }}</span>
                        <span class="cdh-stat__label">Filas</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summary.document_identities ?? '—' }}</span>
                        <span class="cdh-stat__label">Clientes detectados</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summary.company_names ?? '—' }}</span>
                        <span class="cdh-stat__label">Empresas detectadas</span>
                    </div>
                </div>

                <!--
                    FIX-IMPORT-REVIEW: what is still outstanding, in the three buckets the
                    Incidencias tab uses and computed from the same grouped findings.

                    These replace `summary.blocking_issues` / `summary.warning_issues`, which are
                    parse-time aggregates frozen at upload. See `summaryCounts` for the full
                    account; the short version is that the number next to "Bloquean la importación"
                    used to be the one figure on this screen that the Apply button did not obey.
                -->
                <div class="cdh-stat-grid mb-4">
                    <div class="cdh-stat" :class="{ 'cdh-stat--blocking': summaryCounts.blocking > 0 }">
                        <span class="cdh-stat__value">{{ summaryCounts.blocking }}</span>
                        <span class="cdh-stat__label">Bloquean la importación</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summaryCounts.optional }}</span>
                        <span class="cdh-stat__label">Opcionales — puede continuar sin responderlas</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summaryCounts.informational }}</span>
                        <span class="cdh-stat__label">Informativas</span>
                    </div>
                    <div class="cdh-stat">
                        <span class="cdh-stat__value">{{ summaryCounts.total }}</span>
                        <span class="cdh-stat__label">Incidencias registradas en total</span>
                    </div>
                </div>

                <!--
                    The reconciliation, so the four numbers above can be checked against each
                    other. `settledCount` is findings already answered, superseded or replaced by
                    the reconstruction — the difference between everything ever recorded and what
                    is still outstanding.
                -->
                <p
                    v-if="settledCount > 0"
                    class="cdh-text-muted d-block mb-4"
                >
                    {{ settledCount }} de {{ summaryCounts.total }} incidencias ya están respondidas o
                    fueron retiradas al reconstruir el historial. Los contadores de arriba son sólo lo
                    que queda pendiente.
                </p>

                <!--
                    The parse's own aggregates, kept because they describe something the live
                    counters do not: what the workbook looked like before any history was
                    reconstructed. Labelled as historical so they are never read as the batch's
                    current state — which is exactly the confusion they caused when they sat here
                    unlabeled next to the buttons.
                -->
                <details class="cdh-text-muted d-block mb-4">
                    <summary>Métricas del análisis inicial del archivo</summary>
                    <dl class="cdh-stat-grid mt-2">
                        <div class="cdh-stat">
                            <dt class="cdh-stat__label">Bloqueos en el análisis inicial</dt>
                            <dd class="cdh-stat__value">{{ summary.blocking_issues ?? 0 }}</dd>
                        </div>
                        <div class="cdh-stat">
                            <dt class="cdh-stat__label">Advertencias en el análisis inicial</dt>
                            <dd class="cdh-stat__value">{{ summary.warning_issues ?? 0 }}</dd>
                        </div>
                        <div class="cdh-stat">
                            <dt class="cdh-stat__label">Celdas con contraseñas</dt>
                            <dd class="cdh-stat__value">{{ summary.credential_like_cells ?? 0 }}</dd>
                        </div>
                    </dl>
                    <p>
                        Son las cifras del primer análisis, antes de reconstruir el historial. Se
                        conservan como registro de lo que contenía el archivo; no son el estado del
                        lote.
                    </p>
                </details>

                <!--
                    §8.2's batch rule. It is a decision about this import, so it lives on the
                    screen where the decision is made rather than in a settings page. The safe
                    option is the default and is stated first.
                -->
                <section v-if="canReview" class="cdh-card mb-4" aria-labelledby="policy-title">
                    <div class="cdh-card__body">
                        <h2 id="policy-title" class="cdh-card__title">Interpretación de los retiros</h2>
                        <p class="cdh-text-muted mb-3">
                            Las notas de retiro dicen «15 días», que no es una fecha. Elija qué hacer con
                            ellas antes de generar el plan.
                        </p>

                        <div class="cdh-form-field mb-3">
                            <label class="cdh-form-label" for="retirement-policy">Regla para este archivo</label>
                            <select
                                id="retirement-policy"
                                class="form-control form-control-sm"
                                :value="summary.retirement_policy ?? 'manual_only'"
                                :disabled="busy"
                                @change="setPolicy(($event.target as HTMLSelectElement).value as ImportRetirementPolicy)"
                            >
                                <option value="manual_only">
                                    Sólo registrar el retiro, sin derivar fecha (recomendado)
                                </option>
                                <option value="month_end_boundary">
                                    Cerrar el primer día del mes siguiente al retiro
                                </option>
                            </select>
                        </div>

                        <AppButton variant="secondary" :disabled="busy" @click="rebuildPlan">
                            Regenerar el plan
                        </AppButton>
                    </div>
                </section>

                <section class="cdh-card">
                    <div class="cdh-card__body">
                        <h2 class="cdh-card__title">Aplicar</h2>
                        <p class="cdh-text-muted">
                            <template v-if="blockers > 0">
                                Faltan <strong>{{ blockers }}</strong>
                                {{ blockers === 1 ? 'incidencia bloqueante' : 'incidencias bloqueantes' }} por
                                resolver. No se puede aplicar hasta resolverlas.
                            </template>
                            <template v-else-if="!canApply">
                                Su rol puede revisar pero no aplicar.
                            </template>
                            <template v-else-if="detail.status !== 'ready'">
                                El plan se genera cuando termine la revisión.
                            </template>
                            <template v-else>
                                El plan se aplicará en una sola transacción. Si algo falla, no queda nada
                                escrito a medias.
                            </template>
                        </p>

                        <AppButton :disabled="!canApplyNow" @click="confirmApply = true">
                            Aplicar plan
                        </AppButton>
                    </div>
                </section>

                <!--
                    FIX-EXPORT-IMPORT-03 Block B. Cancel a batch the reviewer is not going to use.

                    Its own card rather than another button next to "Aplicar plan", because the two
                    actions are opposites and putting them side by side invites the wrong one on a
                    bad day. It is shown for every cancellable state and hidden for `applying` and
                    the two terminal ones, so the button never promises something the lifecycle will
                    refuse.
                -->
                <section v-if="canCancel" class="cdh-card mb-3 cdh-card--danger" aria-labelledby="cancel-title">
                    <div class="cdh-card__body">
                        <h2 id="cancel-title" class="cdh-card__title">Cancelar esta importación</h2>
                        <p class="cdh-text-muted">
                            Descarta el análisis de este archivo. No se borran clientes, empresas ni
                            pagos ya registrados, y la operación queda registrada para auditoría.
                        </p>

                        <AppButton variant="danger" :disabled="busy" @click="confirmCancel = true">
                            Cancelar importación
                        </AppButton>
                    </div>
                </section>
            </section>

            <!-- --------------------------------------------------------- Filas -->
            <section v-else-if="tab === 'filas'" role="tabpanel" aria-label="Filas">
                <div class="cdh-filters" role="search">
                    <div class="cdh-filters__field cdh-filters__field--grow">
                        <label class="cdh-form-label" for="rows-search">Buscar</label>
                        <input
                            id="rows-search"
                            v-model="rowSearch"
                            class="form-control form-control-sm"
                            type="search"
                            placeholder="Documento, nombre o empresa"
                            autocomplete="off"
                        />
                    </div>
                </div>

                <div class="cdh-table-wrap">
                    <table class="cdh-table">
                        <caption class="cdh-visually-hidden">Filas del archivo, ya redactadas</caption>
                        <thead>
                            <tr>
                                <th scope="col">Hoja</th>
                                <th scope="col">Fila</th>
                                <th scope="col">Documento</th>
                                <th scope="col">Nombre</th>
                                <th scope="col" class="cdh-table__wide">Empresa</th>
                                <th scope="col">Fecha de afiliación</th>
                                <th scope="col">Valor</th>
                                <th scope="col">Riesgo</th>
                                <!--
                                    §4.3: this is the redacted text, never the cell as it was
                                    typed. A reviewer resolving a retirement note has to be
                                    able to read what the file actually said.
                                -->
                                <th scope="col" class="cdh-table__wide">Novedad</th>
                                <th scope="col">Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td>{{ row.sheet_name }}</td>
                                <td>{{ row.source_row_number }}</td>
                                <td>{{ row.document_number ?? '—' }}</td>
                                <td>{{ [row.first_names, row.last_names].filter(Boolean).join(' ') || '—' }}</td>
                                <td>{{ row.company_display_name ?? '—' }}</td>
                                <!--
                                    §8.3: the precision travels with the date, so a month the
                                    source stated as a month is never shown as a day.
                                -->
                                <td>
                                    {{ dateLabel(row.affiliation_date, row.affiliation_date_precision) }}
                                    <span
                                        v-if="row.affiliation_date_raw"
                                        class="cdh-text-muted d-block"
                                    >
                                        (en el archivo: {{ row.affiliation_date_raw }})
                                    </span>
                                </td>
                                <td>{{ amount(row.monthly_amount_cop) }}</td>
                                <td>{{ row.arl_risk_class ?? '—' }}</td>
                                <td>{{ row.novelty ?? '—' }}</td>
                                <td>
                                    <span
                                        class="cdh-badge"
                                        :class="row.parse_state === 'blocked' ? 'cdh-badge--error' : 'cdh-badge--info'"
                                    >
                                        {{ row.parse_state ?? '—' }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                    <!--
                        §15: "Listados con paginación server-side".

                        The count matters as much as the buttons. A reviewer who searched for one
                        document needs to see that it matched 1 of 2.560, because a filtered
                        first page that happens to be empty is indistinguishable from "not found" —
                        and the previous version took page one and discarded the rest, so on the
                        real workbook a document on page forty was invisible while the screen
                        claimed it had been filtered.
                    -->
                    <nav v-if="rowsMeta.last_page > 1" class="cdh-pagination" aria-label="Paginación de filas">
                        <button
                            type="button"
                            class="cdh-link"
                            :disabled="rowsMeta.current_page <= 1"
                            @click="rowPage = rowsMeta.current_page - 1"
                        >
                            Anterior
                        </button>
                        <span class="cdh-pagination__label">
                            Página {{ rowsMeta.current_page }} de {{ rowsMeta.last_page }} · {{ rowsMeta.total }} filas
                        </span>
                        <button
                            type="button"
                            class="cdh-link"
                            :disabled="rowsMeta.current_page >= rowsMeta.last_page"
                            @click="rowPage = rowsMeta.current_page + 1"
                        >
                            Siguiente
                        </button>
                    </nav>
            </section>

            <!-- ---------------------------------------------------- Incidencias -->
            <section v-else-if="tab === 'incidencias'" role="tabpanel" aria-label="Incidencias">
                <!--
                    FIX-EXPORT-IMPORT-03. The summary a reviewer reads first.

                    Three categories, not two, because the two things that used to be merged
                    behave differently and conflating them taught people to treat blockers as
                    optional:

                      1. Bloqueantes — stop Apply. Cannot be skipped.
                      2. Opcionales — a real question with a real answer available (name the AFP,
                         write the date) that a person may simply skip.
                      3. Informativas — nothing to answer. Collapsed, and shown.

                    On the delivered workbook that is 3 / 38 / 154 instead of a 195-row table with
                    a "Resolver" button on every row.
                -->
                <div v-if="issuesError !== null" class="cdh-alert cdh-alert--danger" role="alert">
                    <p>{{ issuesError }}</p>
                    <button type="button" class="cdh-link" @click="loadIssues()">Reintentar</button>
                </div>

                <div v-else-if="issueGroups.length > 0" class="cdh-issue-summary">
                    <!-- 1. Blocking. The only category that stops Apply. -->
                    <div
                        v-if="blockingGroups.length > 0"
                        class="cdh-issue-summary__block cdh-issue-summary__block--blocking"
                    >
                        <h3 class="cdh-issue-summary__title">
                            {{ CATEGORY_HEADINGS.blocking }}
                            <span class="cdh-issue-summary__count">
                                {{ openOf(blockingGroups) }}
                            </span>
                        </h3>

                        <ul class="cdh-issue-summary__list">
                            <li v-for="group in blockingGroups" :key="`b-${group.code}`">
                                <button
                                    type="button"
                                    class="cdh-issue-summary__item"
                                    @click="focusIssueGroup(group)"
                                >
                                    <span class="cdh-badge cdh-badge--error">bloqueante</span>
                                    <span class="cdh-issue-summary__label">{{ group.label }}</span>
                                    <span class="cdh-issue-summary__count">
                                        {{ group.open }}<span v-if="group.open !== group.total">/{{ group.total }}</span>
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </div>

                    <!-- 2. Optional. Answerable, and skippable. -->
                    <div v-if="optionalGroups.length > 0" class="cdh-issue-summary__block">
                        <h3 class="cdh-issue-summary__title">
                            {{ CATEGORY_HEADINGS.optional }}
                            <span class="cdh-issue-summary__count">{{ openOf(optionalGroups) }}</span>
                        </h3>

                        <ul class="cdh-issue-summary__list">
                            <li v-for="group in optionalGroups" :key="`o-${group.code}`">
                                <button
                                    type="button"
                                    class="cdh-issue-summary__item"
                                    @click="focusIssueGroup(group)"
                                >
                                    <span class="cdh-badge cdh-badge--info">opcional</span>
                                    <span class="cdh-issue-summary__label">{{ group.label }}</span>
                                    <span class="cdh-issue-summary__count">
                                        {{ group.open }}<span v-if="group.open !== group.total">/{{ group.total }}</span>
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </div>

                    <!--
                        3. Informational. Collapsed by default, and never hidden: a reviewer has
                        to be able to tell a clean import from a screen that lost 154 rows.
                    -->
                    <div v-if="informationalGroups.length > 0" class="cdh-issue-summary__block">
                        <button
                            type="button"
                            class="cdh-issue-summary__toggle"
                            :aria-expanded="informationalExpanded"
                            @click="informationalExpanded = !informationalExpanded"
                        >
                            <span class="cdh-issue-summary__chevron" :class="{ 'is-open': informationalExpanded }"
                                >&#9656;</span
                            >
                            {{ CATEGORY_HEADINGS.informational }}
                            <span class="cdh-issue-summary__count">
                                {{ totalOf(informationalGroups) }}
                            </span>
                        </button>

                        <ul v-if="informationalExpanded" class="cdh-issue-summary__list">
                            <li v-for="group in informationalGroups" :key="`i-${group.code}`">
                                <button
                                    type="button"
                                    class="cdh-issue-summary__item cdh-issue-summary__item--muted"
                                    @click="focusIssueGroup(group)"
                                >
                                    <span class="cdh-badge" :class="groupSeverityClass(group)">
                                        {{ group.severity }}
                                    </span>
                                    <span class="cdh-issue-summary__label">{{ group.label }}</span>
                                    <span class="cdh-issue-summary__count">{{ group.total }}</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="cdh-filters" role="search">
                    <div class="cdh-filters__field cdh-filters__field--grow">
                        <label class="cdh-form-label" for="issues-code">Código</label>
                        <input
                            id="issues-code"
                            v-model="issueCode"
                            class="form-control form-control-sm"
                            type="search"
                            placeholder="invalid_affiliation_date"
                            autocomplete="off"
                        />
                    </div>

                    <div class="cdh-filters__field">
                        <label class="cdh-form-check" for="issues-unresolved">
                            <input id="issues-unresolved" v-model="issueUnresolved" type="checkbox" />
                            <span>Sólo sin resolver</span>
                        </label>
                    </div>
                </div>

                <div v-if="issueCode !== '' || !issueUnresolved" class="cdh-filters__result">
                    <span class="cdh-text-muted">
                        Filtrando por <code>{{ issueCode || 'todos los códigos' }}</code
                        >{{ issueUnresolved ? ', sólo sin resolver' : '' }} ·
                        {{ issuesMeta.total }} de {{ totalOf(issueGroups) }} incidencias.
                    </span>

                    <button type="button" class="cdh-link" @click="clearIssueFilters">
                        Quitar filtros
                    </button>
                </div>

                <!--
                    The empty state is only allowed to say "nothing matches" once the request has
                    actually succeeded. `issuesLoaded` is what distinguishes "this batch is clean"
                    from "the request failed", and conflating them is how a reviewer ends up
                    pressing Apply on a batch they never saw.
                -->
                <div v-if="issuesError !== null" class="cdh-empty">
                    <p class="cdh-text-muted">
                        No se pudieron cargar las incidencias. Use «Reintentar» arriba.
                    </p>
                </div>

                <div v-else-if="issues.length === 0 && issuesLoaded" class="cdh-empty">
                    <p class="cdh-text-muted">
                        {{
                            issueCode === '' && issueUnresolved
                                ? 'No hay incidencias pendientes en esta importación.'
                                : 'No hay incidencias que coincidan con el filtro.'
                        }}
                    </p>
                </div>

                <div v-else class="cdh-table-wrap">
                    <table class="cdh-table">
                        <caption class="cdh-visually-hidden">Incidencias por resolver</caption>
                        <thead>
                            <tr>
                                <th scope="col">Código</th>
                                <th scope="col">Gravedad</th>
                                <th scope="col" class="cdh-table__wide">Qué ocurre</th>
                                <th scope="col">Resuelta</th>
                                <th scope="col"><span class="cdh-visually-hidden">Acciones</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="issue in issues" :key="issue.id">
                                <th scope="row" class="cdh-table__primary">{{ issue.code }}</th>
                                <td><span class="cdh-badge" :class="severityClass(issue)">{{ issue.severity }}</span></td>
                                <td>
                                    {{ issue.message }}
                                    <!--
                                        §5.3's record of what was decided. The previous cell said
                                        only "Sí", so a reviewer opening the batch later could
                                        not tell what the earlier answer actually was — and the
                                        audit found the answer was stored but never read by
                                        anything at all.
                                    -->
                                    <span v-if="issue.resolution_summary" class="cdh-text-muted d-block">
                                        {{ issue.resolution_summary }}
                                    </span>
                                    <!--
                                        A04-R2. A withdrawn finding is neither answered nor open,
                                        and the screen has to say which: "Sí" would put a
                                        reviewer who never saw this dialog into the record.
                                    -->
                                    <span v-if="issue.is_superseded" class="cdh-text-muted d-block">
                                        Ya no aplica: la reconstrucción cambió.
                                    </span>
                                </td>
                                <td>{{ answerState(issue) }}</td>
                                <td>
                                    <!--
                                        FIX-EXPORT-IMPORT-03. The "Resolver" button now reads
                                        `issue.allowed_decisions` — the backend's own per-finding
                                        contract — and nothing else.

                                        The previous condition was
                                        `resolvableCodes.size === 0 || resolvableCodes.has(code)`,
                                        which meant that when the grouped breakdown was missing or
                                        the request had failed, **every** row got the button. An
                                        incomplete response enabled controls, which is the wrong way
                                        round for anything that can exclude a row: on the delivered
                                        workbook it put 77 "Resolver" buttons on invalid-email
                                        warnings whose only available answer is "excluir fila", and
                                        clearing them would have dropped 77 clients.

                                        `resolves === true` is the test because it separates "there
                                        is a way to answer this" from "here are buttons the server
                                        would refuse" — `ContractClosureTest` keeps every finding
                                        with no settling decision in a named list, and this is that
                                        list's only reader.
                                    -->
                                    <button
                                        v-if="
                                            canReview &&
                                            issue.resolved_at === null &&
                                            !issue.is_superseded &&
                                            hasSettlingDecision(issue)
                                        "
                                        type="button"
                                        class="cdh-link"
                                        @click="openResolution(issue)"
                                    >
                                        Resolver
                                    </button>
                                    <span v-else-if="!hasSettlingDecision(issue)" class="cdh-text-muted">
                                        Nada que responder
                                    </span>
                                    <span v-else class="cdh-text-muted">—</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                    <nav v-if="issuesMeta.last_page > 1" class="cdh-pagination" aria-label="Paginación de incidencias">
                        <button
                            type="button"
                            class="cdh-link"
                            :disabled="issuesMeta.current_page <= 1"
                            @click="issuePage = issuesMeta.current_page - 1"
                        >
                            Anterior
                        </button>
                        <span class="cdh-pagination__label">
                            Página {{ issuesMeta.current_page }} de {{ issuesMeta.last_page }} ·
                            {{ issuesMeta.total }} incidencias
                        </span>
                        <button
                            type="button"
                            class="cdh-link"
                            :disabled="issuesMeta.current_page >= issuesMeta.last_page"
                            @click="issuePage = issuesMeta.current_page + 1"
                        >
                            Siguiente
                        </button>
                    </nav>
            </section>

            <!-- ---------------------------------------------------------- Plan -->
            <section v-else role="tabpanel" aria-label="Plan">
                <div v-if="plan === null" class="cdh-empty">
                    <p class="cdh-text-muted">Todavía no hay un plan para esta importación.</p>
                </div>

                <template v-else>
                    <!--
                        §5.4's identity. Shown because the reviewer is about to approve *this*
                        revision, and the number is what appears in the audit trail if something
                        goes wrong afterwards. The digest is truncated for display and sent whole.
                    -->
                    <AppAlert
                        v-if="stalePlan !== null"
                        variant="warning"
                        title="El plan cambió"
                        class="mb-3"
                    >
                        {{ stalePlan }}
                    </AppAlert>

                    <p class="cdh-text-muted mb-3">
                        Revisión del plan <strong>{{ plan.plan_revision }}</strong>
                        <span v-if="plan.plan_built_at">
                            · generado el {{ new Date(plan.plan_built_at).toLocaleString('es-CO') }}
                        </span>
                        <span v-if="plan.plan_digest !== null">
                            · huella <code>{{ plan.plan_digest.slice(0, 12) }}</code>
                        </span>
                    </p>

                    <!-- §17.5's four buckets, with counts. -->
                    <div class="cdh-stat-grid mb-4">
                        <div class="cdh-stat">
                            <span class="cdh-stat__value">{{ plan.counts.create }}</span>
                            <span class="cdh-stat__label">Crear</span>
                        </div>
                        <div class="cdh-stat">
                            <span class="cdh-stat__value">{{ plan.counts.update }}</span>
                            <span class="cdh-stat__label">Actualizar</span>
                        </div>
                        <div class="cdh-stat">
                            <span class="cdh-stat__value">{{ plan.counts.unchanged }}</span>
                            <span class="cdh-stat__label">Sin cambios</span>
                        </div>
                        <div class="cdh-stat">
                            <span class="cdh-stat__value">{{ plan.counts.blocked }}</span>
                            <span class="cdh-stat__label">Bloqueados</span>
                        </div>
                    </div>

                    <div class="cdh-table-wrap">
                        <table class="cdh-table">
                            <caption class="cdh-visually-hidden">
                                Acciones exactas que se aplicarán
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">Acción</th>
                                    <th scope="col" class="cdh-table__wide">Identificador</th>
                                    <th scope="col">Estado</th>
                                    <th scope="col">Evidencia</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="action in plan.actions" :key="action.id">
                                    <th scope="row" class="cdh-table__primary">{{ action.action_type }}</th>
                                    <td>{{ action.natural_key }}</td>
                                    <td>
                                        <span class="cdh-badge" :class="actionStateClass(action)">
                                            {{ action.state }}
                                        </span>
                                        <span v-if="action.skip_reason" class="cdh-text-muted d-block">
                                            {{ action.skip_reason }}
                                        </span>
                                        <!--
                                            A04-R1. `failed` is new, and it is the state the
                                            audit found unreachable: an action whose payload
                                            could not be written was skipped silently, counted as
                                            a success and left `planned`, while the batch still
                                            reported `applied`. §12.3's reason has to be on
                                            screen.
                                        -->
                                        <span v-if="action.failure_message" class="cdh-form-hint d-block">
                                            {{ action.failure_message }}
                                        </span>
                                    </td>
                                    <!--
                                        §13 and §17.5: which lines of the file produced this
                                        write, and the *ids* so the claim is verifiable rather
                                        than a row number that collides across the ten sheets.
                                    -->
                                    <td>
                                        <span v-if="action.source_evidence !== null && action.source_evidence.cells.length > 0">
                                            {{ action.source_evidence.cells.join(' · ') }}
                                        </span>
                                        <span v-else class="cdh-text-muted">—</span>
                                        <span v-if="action.source_row_ids.length > 0" class="cdh-text-muted d-block">
                                            filas {{ action.source_row_ids.join(', ') }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </section>

            <!--
                §17.5: an explicit confirmation, and not the closing of a modal. The button
                below is the only way in, and it says what will happen.
            -->
            <AppModal
                :open="confirmApply"
                title="Aplicar el plan"
                confirm-label="Sí, aplicar"
                cancel-label="No, volver"
                :busy="busy"
                :disabled="blockers > 0"
                @confirm="applyPlan"
                @cancel="confirmApply = false"
            >
                <p>
                    Se escribirán <strong>{{ plan?.counts.create ?? 0 }}</strong> registros nuevos en
                    clientes, empresas, relaciones, afiliaciones y valores. La operación es de todo o
                    nada: si algo falla, no queda nada escrito.
                </p>
                <p v-if="blockers > 0" class="cdh-text-danger">
                    Quedan {{ blockers }} incidencias bloqueantes sin resolver. El servidor rechazará
                    la operación.
                </p>
            </AppModal>

            <!--
                FIX-EXPORT-IMPORT-03 Block B. The cancellation confirmation.

                Four things are said, because each one answers a question a person has before
                pressing a button that discards work:

                  - the analysis stops being used;
                  - the private copy of the file is deleted — it is a file of national identifiers
                    and §4.3's premise is that it is not kept once there is no reason to;
                  - **nothing already in the master is touched** — no clients, no companies, no
                    payments. That is the sentence that decides whether somebody presses the button
                    at all, so it is not left implicit;
                  - the operation is recorded for audit.

                The project's own `AppModal`, not `window.confirm()`: the native dialog cannot
                render four sentences and two buttons with any consistency, and it cannot be
                styled to match the rest of the screen.
            -->
            <AppModal
                :open="confirmCancel"
                title="¿Cancelar esta importación?"
                confirm-label="Sí, cancelar"
                cancel-label="No, volver"
                destructive
                :busy="busy"
                @confirm="cancelImport"
                @cancel="confirmCancel = false"
            >
                <p v-if="detail">
                    Se descartará el análisis de <strong>{{ detail.original_filename }}</strong>.
                </p>

                <ul class="cdh-modal__list">
                    <li>El análisis de este archivo dejará de utilizarse.</li>
                    <li>Se eliminará la copia privada del archivo asociada a este lote.</li>
                    <li>
                        <strong>No se eliminarán clientes, empresas ni pagos</strong> ya registrados:
                        esta operación no toca los datos del sistema.
                    </li>
                    <li>La cancelación quedará registrada para auditoría.</li>
                </ul>
            </AppModal>

            <!-- §17.4: a decision is one of the options this issue offers. -->
            <AppModal
                :open="resolving !== null"
                :title="resolving === null ? 'Resolver' : `Resolver ${resolving.code}`"
                confirm-label="Guardar decisión"
                cancel-label="Cancelar"
                :busy="busy"
                :disabled="!canSubmitResolution"
                @confirm="submitResolution"
                @cancel="resolving = null"
            >
                <p v-if="resolving !== null" class="mb-3">{{ resolving.message }}</p>

                <div class="cdh-form-field mb-3">
                    <label class="cdh-form-label" for="resolution-decision">Qué decide</label>
                    <select
                        id="resolution-decision"
                        v-model="resolutionDecision"
                        class="form-control form-control-sm"
                    >
                        <option value="">Elija una opción</option>
                        <option
                            v-for="option in resolving === null ? [] : resolutionOptions(resolving)"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}{{ option.resolves ? '' : ' (no quita el bloqueo)' }}
                        </option>
                    </select>
                </div>

                <!--
                    The fields come from the chosen decision's `value_schema`, which is the
                    server's own declaration. A04-R1: the previous dialog had no value inputs at
                    all — it sent `{decision, note}` and nothing else — so every decision that
                    needs a value (a date, an entity id, a NIT) could not be expressed. The
                    server refused those payloads, which is the right answer, and the screen had
                    no way to give it one.
                -->
                <div v-if="decisionFields.length > 0" class="cdh-form-field mb-3">
                    <div v-for="field in decisionFields" :key="field.key" class="mb-2">
                        <label class="cdh-form-label" :for="`resolution-${field.key}`">
                            {{ fieldLabel(field) }}
                        </label>
                        <select
                            v-if="field.rule === 'entity_type' || field.rule === 'arl_source'"
                            :id="`resolution-${field.key}`"
                            v-model="resolutionValue[field.key]"
                            class="form-control form-control-sm"
                        >
                            <option value="">Elija…</option>
                            <option v-for="option in field.rule === 'entity_type' ? entityTypes : arlSources" :key="option" :value="option">
                                {{ option }}
                            </option>
                        </select>
                        <input
                            v-else
                            :id="`resolution-${field.key}`"
                            v-model="resolutionValue[field.key]"
                            class="form-control form-control-sm"
                            :type="field.rule === 'date' ? 'date' : 'text'"
                            :inputmode="field.rule === 'positive_integer' || field.rule === 'risk_class' ? 'numeric' : undefined"
                            :min="field.rule === 'risk_class' ? '1' : undefined"
                            :max="field.rule === 'risk_class' ? '5' : undefined"
                        />
                        <p v-if="fieldHelp(field)" class="cdh-form-hint">{{ fieldHelp(field) }}</p>
                    </div>
                </div>

                <div class="cdh-form-field">
                    <label class="cdh-form-label" for="resolution-note">Nota (opcional)</label>
                    <input
                        id="resolution-note"
                        v-model="resolutionNote"
                        class="form-control form-control-sm"
                        type="text"
                        maxlength="500"
                    />
                </div>
            </AppModal>
        </template>
    </section>
</template>
