/**
 * Shapes returned by the Consultora DH JSON API.
 *
 * These mirror the API resources in app/Http/Resources and the array payloads
 * produced by the A01 controllers. Keeping them in one place means a change in
 * the API contract surfaces as a type error instead of a runtime surprise.
 */

export type UserStatus = 'active' | 'inactive';

export type ServiceStatus = 'operational' | 'unavailable';

/** Field name -> list of messages, as produced by Laravel's validator. */
export type FieldErrors = Record<string, string[]>;

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    status: UserStatus;
    status_label: string;
    initials: string;
    roles: string[];
    primary_role: string | null;
    permissions: string[];
    last_login_at: string | null;
    email_verified_at: string | null;
    /**
     * §13: `staff` or `client`. The interface uses this only to choose which of the two
     * areas to render; the server decides what the account may read on every request.
     */
    account_type?: 'staff' | 'client';
    client_id?: number | null;
}

export interface ServiceCheck {
    status: ServiceStatus;
    label: string;
    detail: string | null;
}

/**
 * The dashboard figures.
 *
 * The relationship, affiliation and catalogue figures are optional because the
 * server withholds them from roles that may not read the section they describe.
 * A figure the role cannot read is absent rather than zero, because zero is a claim
 * about the portfolio and the interface must not make that claim on the server's
 * behalf.
 */
export interface PortfolioCounts {
    active_clients?: number;
    inactive_clients?: number;
    active_companies?: number;
    data_quality_issues?: number;
    data_quality_warnings?: number;
    active_relationships?: number;
    active_affiliations?: number;
    catalogue_entities?: number;
    authorised_parallel_relationships?: number;
}

export interface PortfolioPayload {
    /** False when the user's role may not see the portfolio at all. */
    visible: boolean;
    counts?: PortfolioCounts;
    /**
     * A03: the financial position, beside the directory counts it belongs with.
     *
     * Optional because the server withholds it from a role that may not read the
     * portfolio, exactly as it withholds the counts. An absent figure means withheld
     * and is never drawn as a zero.
     */
    /**
     * The financial position.
     *
     * §40: received, applied and unallocated are three different numbers, and the dashboard
     * published the applied one under the label "Recaudado" — so a 300000 payment that had not
     * been allocated yet read as nothing collected. `received = applied + unallocated` holds
     * over non-voided payments.
     */
    financial?: {
        total_received_cop: number;
        total_applied_cop: number;
        unallocated_credit_cop: number;
        outstanding_balance_cop: number;
        overdue_balance_cop: number;
        clients_with_debt: number;
        payments_requiring_reconciliation: number;
    };
    /** The per code figures behind the totals, filtered by the same permissions. */
    quality?: Record<string, number>;
    /** Only present with `relationships.view`. */
    multiple_companies?: number;
}

export interface DashboardPayload {
    greeting: {
        name: string;
        first_name: string;
        date: string;
    };
    user: {
        email: string;
        primary_role: string | null;
        roles: string[];
        status: UserStatus;
        last_login_at: string | null;
    };
    application: {
        name: string;
        version: string;
        environment: string;
        timezone: string;
        locale: string;
    };
    services: {
        database: ServiceCheck;
        redis: ServiceCheck;
    };
    portfolio: PortfolioPayload;
}

export type SystemCheckState =
    | 'verified'
    | 'connected'
    | 'configured'
    | 'degraded'
    | 'unavailable'
    | 'unknown';

export interface WorkerGroupStatus {
    group: string;
    label: string;
    queues: string[];
    timeout_seconds: number;
    state: SystemCheckState;
    activity: 'idle' | 'busy' | 'unknown';
    detail: string;
    last_heartbeat: string | null;
    age_seconds: number | null;
    job: string | null;
    job_started_at: string | null;
    job_age_seconds: number | null;
}

export interface SystemCheck {
    state: SystemCheckState;
    label: string;
    detail: string;
    latency_ms?: number | null;
    queues?: Record<string, unknown>[];
    groups?: WorkerGroupStatus[];
    configured?: boolean;
    source?: string;
    [key: string]: unknown;
}

export interface SystemStatusPayload {
    application: {
        name: string;
        version: string;
        environment: string;
        debug: boolean;
        url: string;
    };
    locale: {
        locale: string;
        fallback: string;
        timezone: string;
    };
    infrastructure: {
        database: string;
        cache: string;
        queue: string;
        sessions: string;
    };
    security: {
        session_cookie_secure: boolean;
        content_security_policy: boolean;
        debug_enabled: boolean;
    };
    access: {
        primary_role: string | null;
        roles: string[];
        permissions: string[];
    };
    services: Record<string, SystemCheck>;
    telegram_check: Record<string, unknown> | null;
    checked_at: string;
}

export interface NotificationPreferencesPayload {
    preferences: {
        in_app: boolean;
        push: boolean;
        push_tasks?: boolean;
        push_support?: boolean;
        push_documents?: boolean;
        push_reports_ai?: boolean;
        push_system?: boolean;
        push_privacy_mode?: boolean;
        push_quiet_hours_enabled?: boolean;
        push_quiet_start?: string;
        push_quiet_end?: string;
        telegram_task_reminders: boolean;
        telegram_report_ready: boolean;
    };
    available: Record<
        'in_app' | 'push' | 'telegram_task_reminders' | 'telegram_report_ready',
        { label: string; description: string; default: boolean }
    >;
    push_categories?: Record<
        'push_tasks' | 'push_support' | 'push_documents' | 'push_reports_ai' | 'push_system',
        { label: string; description: string; default: boolean }
    >;
    telegram_linked: boolean;
    push_devices: number;
}

export interface PushDevice {
    id: number;
    label: string;
    host: string;
    fingerprint?: string | null;
    created_at: string | null;
    last_success_at: string | null;
    failed_at: string | null;
    active: boolean;
    user?: { id: number; name: string } | null;
}

export interface PushDevicesPayload {
    data: PushDevice[];
    configured: boolean;
    permission_hint: string;
}

export interface PushOverviewPayload {
    vapid: {
        configured: boolean;
        public_key: string | null;
        source: string;
        subject?: string;
        subject_valid?: boolean;
        service_worker: boolean;
        rotation_warning: string;
    };
    counts: {
        devices: number;
        active: number;
        failed: number;
        people: number;
    };
    devices: PushDevice[];
    acknowledgements: {
        received_tasks: number;
        dismissed_tasks: number;
        note: string;
    };
}

export interface PushTestResult {
    outcome: 'accepted' | 'rejected' | 'temporary' | 'unknown' | 'not_configured' | 'no_subscriptions';
    http_status: number | null;
    detail: string;
    subscription_id: number;
}

export interface SettingsPayload {
    application: {
        name: string;
        version: string;
        environment: string;
        debug: boolean;
        url: string;
    };
    locale: {
        locale: string;
        fallback: string;
        timezone: string;
    };
    infrastructure: {
        database: string;
        cache: string;
        queue: string;
        sessions: string;
    };
    security: {
        session_cookie_secure: boolean;
        content_security_policy: boolean;
        debug_enabled: boolean;
    };
    access: {
        primary_role: string | null;
        roles: string[];
        permissions: string[];
    };
}

export interface HealthPayload {
    status: 'ok' | 'degraded';
    application: string;
    version: string;
    checks: {
        database: 'up' | 'down';
        redis: 'up' | 'down';
    };
}

/** Response of the mutation endpoints that only return a confirmation. */
export interface MessagePayload {
    message: string;
}

export interface LoginPayload {
    user: AuthUser;
}

export interface UpdateEmailPayload extends MessagePayload {
    user: AuthUser;
}

export interface UserPayload {
    user: AuthUser;
}

/* -------------------------------------------------------------------------
 | A02: the business domain
 |------------------------------------------------------------------------- */

export type RecordStatus = 'active' | 'inactive';

export type DocumentType = 'CC' | 'CE' | 'TI' | 'PPT' | 'PASSPORT' | 'OTHER';

export type SocialSecurityType = 'EPS' | 'AFP' | 'ARL' | 'CCF';

export interface Option<T extends string | number = string> {
    value: T;
    label: string;
}

export interface Pagination {
    total: number;
    per_page: number;
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
}

export interface CompanySummary {
    id: number;
    legal_name: string;
    trade_name: string | null;
    display_name: string;
    status: RecordStatus;
    status_label: string;
}

export interface ClientListItem {
    id: number;
    document_type: DocumentType;
    document_type_short: string;
    document_number: string;
    document_label: string;
    full_name: string;
    first_names: string;
    last_names: string;
    email: string | null;
    phone: string | null;
    status: RecordStatus;
    status_label: string;
    /**
     * Absent, not null, for a role that may read clients but not relationships.
     * "No companies" and "not allowed to see them" are different answers, so the
     * column hides itself instead of claiming one of them.
     */
    companies_count?: number | null;
    companies?: CompanySummary[];
}

export interface Client extends ClientListItem {
    address: string | null;
    city: string | null;
    department: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface Company extends CompanySummary {
    tax_id: string | null;
    tax_id_label: string | null;
    verification_digit: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    city: string | null;
    department: string | null;
    /** Absent unless the viewer may read relationships: it is relationship data. */
    active_clients_count?: number | null;
    total_clients_count?: number | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface Assignment {
    id: number;
    client_id: number;
    company_id: number;
    company: CompanySummary | null;
    /** Present only on the screens that are about the client, not the company. */
    client: {
        id: number;
        full_name: string;
        document_type?: string | null;
        document_number?: string | null;
        document_label?: string | null;
    } | null;
    started_on: string | null;
    ended_on: string | null;
    /**
     * How exact each end is: `day`, `month`, or `unknown` for an imported interval
     * whose date the source never stated. The interface shows the month rather than
     * inventing a day for it.
     */
    started_on_precision?: string | null;
    ended_on_precision?: string | null;
    is_active: boolean;
    job_title: string | null;
    notes: string | null;
    is_parallel: boolean;
    parallel_reason: string | null;
    parallel_authorized_at: string | null;
}

export interface EntitySummary {
    id: number;
    type: SocialSecurityType;
    type_label: string;
    name: string;
    code: string | null;
    status: RecordStatus;
    status_label: string;
}

export interface Affiliation {
    id: number;
    client_id: number;
    social_security_entity_id: number;
    entity: EntitySummary | null;
    client_company_assignment_id: number | null;
    type: SocialSecurityType;
    type_label: string;
    type_full_label: string;
    started_on: string | null;
    ended_on: string | null;
    is_active: boolean;
    /** Stored as the integer 1..5, never as a numeral. */
    arl_risk_class: number | null;
    arl_risk_label: string | null;
    notes: string | null;
}

export interface SocialSecurityEntity extends EntitySummary {
    type_full_label: string;
    tax_id: string | null;
    /** Absent unless the viewer may read affiliations: it is affiliation data. */
    affiliations_count?: number | null;
    active_affiliations_count?: number | null;
    created_at: string | null;
    updated_at: string | null;
}

export type DataQualitySeverity = 'error' | 'warning' | 'notice';

export interface DataQualityFinding {
    code: string;
    label: string;
    severity: DataQualitySeverity;
    severity_label: string;
    message: string;
    suggestion: string | null;
    blocking: boolean;
}

export interface TimelineEntry {
    action: string;
    subject: string | null;
    at: string;
    metadata: Record<string, unknown> | null;
}

export interface ClientListPayload {
    clients: ClientListItem[];
    pagination: Pagination;
    filters: { search: string | null; status: string | null; company_id: number | null };
}

/**
 * A section that can be withheld.
 *
 * `visible: false` means the role may not read it, which is not the same as it
 * being empty, so the interface says so instead of drawing an empty list that
 * looks like an answer.
 */
export interface ReadSection<T> {
    visible: boolean;
    active?: T[];
    history?: T[];
    history_count?: number;
}

export interface ClientDetailPayload {
    client: Client;
    samuel?: {
        linked: boolean;
        samuel_id: string | null;
        status: string | null;
        last_synced_at: string | null;
    } | null;
    /**
     * The ARL risk classes, from the domain enum. The interface does not keep its
     * own copy: a second list is a second thing to be wrong about what a class means.
     */
    risk_options: { value: number; label: string }[];
    companies: ReadSection<Assignment>;
    affiliations: ReadSection<Affiliation>;
    history: TimelineEntry[];
    data_quality: DataQualityFinding[];
}

export interface CompanyListPayload {
    companies: Company[];
    pagination: Pagination;
    filters: { search: string | null; status: string | null };
}

export interface CompanyDetailPayload {
    company: Company;
    clients: ReadSection<Assignment>;
    data_quality: DataQualityFinding[];
}

export interface EntityListPayload {
    entities: SocialSecurityEntity[];
    pagination: Pagination;
    filters: { search: string | null; status: string | null; type: string | null };
}

/** The three ways an existing relationship can be resolved, from the server. */
export interface ResolutionOption {
    value: string;
    label: string;
    description: string;
    requires_reason?: boolean;
}

export interface ConflictPayload {
    message: string;
    code: string;
    options: ResolutionOption[];
    open_assignments?: number[];
    existing_affiliation_id?: number;
    existing_entity_id?: number;
    open_relationships_count?: number;
    open_affiliations_count?: number;
    active_clients_count?: number;
    errors?: FieldErrors;
}

// --- A03: periods, obligations, payments and receivables ---------------------
//
// Money is a whole number of pesos everywhere, on the wire and in the interface.
// It is never a formatted string sent from the server and never a float: the value
// that arrives is the value that is owed, and the formatting is this application's
// business and nobody else's.

export type PeriodStatus = 'open' | 'closed';

/** Where an obligation's amount came from, for the interface to explain itself. */
export type ObligationSource = 'generated' | 'manual' | 'imported';

export type SettlementState = 'paid' | 'partial' | 'pending';

export type AgingBucketKey =
    | 'not_due'
    | '1_30'
    | '31_60'
    | '61_90'
    | 'over_90';

export type TrafficLightKey = 'green' | 'yellow' | 'orange' | 'red';

export type PaymentMethodKey = 'cash' | 'bank_transfer' | 'deposit' | 'other';

export type ReconciliationStateKey =
    | 'unallocated'
    | 'partially_allocated'
    | 'fully_allocated'
    | 'voided';

/**
 * The types an operator may choose.
 *
 * `credit` was missing from this union while the API accepted it, so the screen offered three
 * of the four. `reversal` is absent on purpose: it is what the system writes when somebody
 * undoes something, and there is no such thing as choosing one.
 */
export type AdjustmentTypeKey = 'correction' | 'discount' | 'surcharge' | 'credit';

/** Which way a type may move the amount. Published by the vocabulary endpoint. */
export type AdjustmentDirection = 'decrease' | 'increase' | 'either';

export interface AdjustmentTypeOption {
    value: AdjustmentTypeKey;
    label: string;
    direction: AdjustmentDirection;
}

export interface AdjustmentVocabularyPayload {
    types: AdjustmentTypeOption[];
}

export interface PeriodSummary {
    id: number;
    key: string;
    label: string;
    period_month: string;
    starts_on: string;
    ends_on_exclusive: string;
    status: PeriodStatus;
    status_label: string;
    opened_at: string | null;
    closed_at: string | null;
    reopened_at: string | null;
    last_reopen_reason: string | null;
    generation_performed_at: string | null;
    /**
     * Obligation-derived figures. Present only with `obligations.view` or
     * `obligations.generate`, and **absent** otherwise — not zero, because a zero would claim
     * the month is worth nothing, which is a financial statement this permission does not
     * entitle anybody to make.
     */
    obligation_count?: number;
    total_base_cop?: number;
    total_effective_cop?: number;
    total_paid_cop?: number;
    total_balance_cop?: number;
    accepts_structural_change?: boolean;
    accepts_financial_activity?: boolean;
}

export interface PeriodListPayload {
    items: PeriodSummary[];
    pagination: Pagination;
    /** The period the system considers current, or null when none is open. */
    current: PeriodSummary | null;
}

export interface ObligationTotals {
    base_amount_cop: number;
    adjustments_cop: number;
    effective_amount_cop: number;
    paid_amount_cop: number;
    balance_cop: number;
    settlement_state: SettlementState;
    is_overdue: boolean;
    days_late: number;
    aging_bucket: AgingBucketKey;
}

export interface ObligationSummary extends ObligationTotals {
    id: number;
    period_id: number;
    period_key?: string | null;
    period_label?: string | null;
    client_id: number;
    client_name?: string | null;
    company_id: number;
    company_name?: string | null;
    due_on: string | null;
    source: ObligationSource;
    source_label: string;
    settlement_state_label?: string;
    aging_bucket_label?: string;
}

export interface AdjustmentSummary {
    id: number;
    obligation_id: number;
    type: AdjustmentTypeKey;
    type_label: string;
    delta_cop: number;
    reason: string;
    reverses_adjustment_id: number | null;
    /**
     * The ledger's truth about this row, derived from the reversal **relation**.
     *
     * The published shape used to carry `reversed_at`, `reversed_by` and `reversal_reason`,
     * none of which exists in the schema: a reversal is a new row with
     * `reverses_adjustment_id` pointing back, so those keys were permanently null and an
     * adjustment that had been undone looked identical to a live one. A03-R1 removed them and
     * publishes what the row actually is.
     */
    /** This row undoes another. */
    is_reversal: boolean;
    /** Some row undoes this one. */
    is_reversed: boolean;
    /** The id of that row. */
    reversed_by_adjustment_id: number | null;
    /** When it was written. */
    reversal_created_at: string | null;
    /** Why, which lives on the reversal row. */
    reversal_reason: string | null;
    /** Whether a second reversal is even possible. Published, not derived by the interface. */
    can_reverse: boolean;
    /** Whether this adjustment is still in force. */
    is_active: boolean;
    created_at: string;
}

/**
 * The adjustment list envelope.
 *
 * `items`, not `adjustments`. The backend has always published `items`; the interface asked
 * for `adjustments`, so the history modal received `undefined` on a request that had
 * succeeded.
 */
export interface AdjustmentListPayload {
    items: AdjustmentSummary[];
    adjustments_total_cop: number;
}

export interface GenerationFinding {
    code: string;
    message: string;
    context?: Record<string, unknown>;
}

export interface ObligationCandidate {
    client_id: number;
    company_id: number;
    client_name: string | null;
    company_name: string | null;
    /**
     * The single relationship, when exactly one produced this candidate.
     *
     * Null when several did: a client who worked for a company, left and was rehired inside
     * the month has two segments and one obligation, and claiming one of them would
     * misattribute the debt. The complete set is in `source_assignment_ids`.
     */
    assignment_id: number | null;
    /** Every segment behind this candidate, ascending. */
    source_assignment_ids: number[];
    source_count: number;
    /** Non-empty only when the segments contradict each other, which blocks the month. */
    overlapping_assignment_ids: number[];
    amount_cop: number | null;
    /**
     * The rule that resolved this candidate, and what it produced. Null `due_on`
     * with `resolved: false` is how a missing cutoff says so.
     */
    cutoff: {
        resolved: boolean;
        due_on: string | null;
        source: string | null;
        source_label: string | null;
        cutoff_rule_id: number | null;
        cutoff_day: number | null;
        month_offset: number | null;
    };
    rate_id: number | null;
    already_exists: boolean;
    will_be_created: boolean;
    blockers: GenerationFinding[];
    warnings: GenerationFinding[];
    /** Whether the configuration behind this row is resolved right now. */
    resolved: boolean;
}

export interface GenerationPreview {
    period: { key: string; label: string };
    /**
     * Four disjoint buckets that sum to `candidate_count`.
     *
     * The interface used to derive "already exists" as
     * `candidate_count - creatable_count - blocker_count`, and `blocker_count` counted
     * **findings**: one candidate missing both a rate and a cutoff contributed two, so the
     * subtraction could go negative. These four cannot.
     */
    candidate_count: number;
    existing_candidate_count: number;
    creatable_count: number;
    blocked_candidate_count: number;
    /** Findings, not rows. One blocked candidate with two findings counts twice here. */
    blocker_finding_count: number;
    /** What this execution would write. Excludes obligations that already exist. */
    creatable_amount_cop: number;
    /** The month's resolved total, existing rows included. A portfolio figure, not a write. */
    resolved_portfolio_amount_cop: number;
    /** How many candidates have their configuration resolved, written or not. */
    resolved_count: number;
    /** False when at least one blocker stands: the month cannot be generated yet. */
    can_generate: boolean;
    candidates: ObligationCandidate[];
    blockers: GenerationFinding[];
    warnings: GenerationFinding[];
}

export interface GenerationPreviewPayload {
    period: PeriodSummary;
    preview: GenerationPreview;
}

/**
 * What generation wrote.
 *
 * `total_amount_cop` is the sum of the rows **this execution inserted**, so it agrees with
 * `created`. It used to carry the month's resolved total, which meant a run that created
 * nothing could report a large non-zero amount.
 */
export interface GenerationResultPayload {
    message: string;
    result: {
        created: number;
        /** Candidates that already had an obligation and were left untouched. */
        existing: number;
        considered: number;
        total_amount_cop: number;
        nothing_to_do: boolean;
    };
    period: PeriodSummary;
}

export interface PaymentSummary {
    id: number;
    client_id: number;
    client_name: string | null;
    amount_cop: number;
    received_on: string | null;
    method: PaymentMethodKey;
    method_label: string;
    reference: string | null;
    notes: string | null;
    allocated_amount_cop: number;
    unallocated_amount_cop: number;
    reconciliation_state: ReconciliationStateKey;
    reconciliation_state_label: string;
    requires_reconciliation: boolean;
    is_voided: boolean;
    voided_at: string | null;
    void_reason: string | null;
    allocations?: PaymentAllocationSummary[];
}

/**
 * One allocation of a payment to an obligation.
 *
 * Mirrors what `/api/payments/{id}` returns. The previous declaration listed
 * `obligation_label`, `reversed_by` and `created_at` as if they were the only keys, omitted
 * the nested obligation and `is_reversed`, and so could not describe a reversed row at all.
 *
 * A reversed allocation stays in this list: it is the record of what somebody did, and
 * hiding it would make the history incomplete.
 */
export interface PaymentAllocationSummary {
    id: number;
    payment_id: number;
    obligation_id: number;
    amount_cop: number;
    is_reversed: boolean;
    is_active: boolean;
    reversed_at: string | null;
    reversed_by: number | null;
    reversal_reason: string | null;
    created_at: string;
    /** The full obligation, for a detail row. */
    obligation: ObligationSummary;
    /**
     * Flat copies of what the obligation shows.
     *
     * Published by the server so a table column does not have to reach three levels into a
     * nested object, and so the values come from the same batched description rather than
     * being re-derived in the interface.
     */
    obligation_label: string | null;
    company_name: string | null;
    due_on: string | null;
}

/**
 * A debt a payment could be applied to.
 *
 * The minimum needed to choose one: no statement, no aging, no portfolio figure. This is not
 * the receivables screen and it is guarded by `payments.allocate`, not by
 * `receivables.view`.
 */
export interface AllocatableDebt {
    obligation_id: number;
    period_id: number;
    period_key: string | null;
    period_label: string | null;
    company_id: number;
    company_name: string | null;
    due_on: string | null;
    balance_cop: number;
}

export interface AllocatableResponse {
    client_id: number;
    items: AllocatableDebt[];
}

export interface PaymentListPayload {
    items: PaymentSummary[];
    pagination: Pagination;
    /**
     * The payment vocabulary, from the payments domain.
     *
     * It used to be `filters`, and nothing read that; the page fetched
     * `/api/receivables/vocabulary` instead, which made recording a payment depend on a
     * permission a collections account has no reason to hold.
     */
    methods: VocabularyOption[];
    reconciliation_states?: VocabularyOption[];
}

export interface PaymentVocabularyPayload {
    methods: VocabularyOption[];
    reconciliation_states: VocabularyOption[];
}

/** A payment that looks like one already recorded, offered for confirmation. */
export interface PossibleDuplicate {
    id: number;
    amount_cop: number;
    received_on: string | null;
    reference: string | null;
    method: PaymentMethodKey;
}

export interface DuplicateWarningPayload {
    message: string;
    code: 'possible_duplicate';
    possible_duplicates: PossibleDuplicate[];
}

export interface AutoAllocationLine {
    obligation_id: number;
    period_key: string;
    period_label: string | null;
    due_on: string | null;
    balance_cop: number;
    /** How much of this obligation the payment would reach. */
    would_apply_cop: number;
}

export interface AutoAllocationPlan {
    payment_id: number;
    available_cop: number;
    would_apply_count: number;
    would_apply_cop: number;
    would_remain_unallocated_cop: number;
    allocations: AutoAllocationLine[];
}

export interface ReceivableRow {
    client_id: number;
    full_name: string;
    document_label: string;
    /**
     * The companies this client currently owes.
     *
     * Derived from balances still outstanding, so a former employer whose debt was settled
     * does not appear to be part of the current balance.
     */
    company_names: string[];
    company_ids: number[];
    balance_cop: number;
    paid_amount_cop: number;
    overdue_balance_cop: number;
    open_obligations_count: number;
    /** Rows that are late. Named as rows, so it is not confused with the semaphore. */
    overdue_obligations_count: number;
    /**
     * Distinct late months. This is what the semaphore counts and what its label says:
     * two companies owing in one March is one late month.
     */
    overdue_periods_count: number;
    /** Only the months with money still owed, deduplicated. */
    owed_periods: string[];
    oldest_due_on: string | null;
    aging_bucket: AgingBucketKey;
    traffic_light: TrafficLightKey;
    traffic_light_label: string;
    traffic_light_reason: string;
}

export interface ReceivablesTotals {
    outstanding_balance_cop: number;
    overdue_balance_cop: number;
    total_effective_obligations_cop: number;
    total_paid_cop: number;
    clients_with_debt: number;
    open_obligations_count: number;
    overdue_obligations_count: number;
    unallocated_credit_cop: number;
    payments_requiring_reconciliation: number;
}

export interface ReceivablesListPayload {
    items: ReceivableRow[];
    summary: ReceivablesTotals;
    /**
     * `total` counts the rows **after** every filter, including those applied as a `having`
     * on the grouped query — so the pager cannot offer a page of clients that were filtered
     * out.
     */
    total: number;
    page: number;
    per_page: number;
    last_page: number;
    /**
     * The question this response is answering.
     *
     * Published so the summary cards can state it rather than appearing to describe the whole
     * portfolio while the table shows a subset.
     */
    applied_filters: {
        overdue: boolean;
        outstanding_only: boolean;
        traffic_light: string | null;
        settlement_state: string | null;
        aging_bucket: string | null;
        as_of: string;
    };
}

export interface ClientAccountPayload {
    client: {
        id: number;
        full_name: string;
        document_label: string;
    };
    as_of: string;
    summary: {
        total_effective_obligations_cop: number;
        total_paid_cop: number;
        outstanding_balance_cop: number;
        overdue_balance_cop: number;
        unallocated_credit_cop: number;
        open_obligations_count: number;
        /**
         * Rows that are late. Named as rows so it is not read as a count of months, and
         * counted the same way `ReceivableRow.overdue_obligations_count` is.
         */
        overdue_obligations_count: number;
        /**
         * Distinct late months, and the number the semaphore is built from. Two employers
         * owing in one March is two late obligations and one late month; the account used to
         * publish the month count under the "obligations" name as well, so both fields
         * carried the same figure and only one of the two names could be true.
         */
        overdue_periods_count: number;
        owed_periods: string[];
        owed_period_count: number;
        traffic_light: TrafficLightKey;
        traffic_light_label: string;
        traffic_light_reason: string;
    };
    obligations: Array<
        ObligationSummary & {
            aging_bucket: AgingBucketKey;
            aging_bucket_label: string;
            settlement_state_label: string;
        }
    >;
}

export interface CutoffRuleSummary {
    id: number;
    scope: 'general' | 'company' | 'client';
    scope_label: string;
    company_id: number | null;
    company_name: string | null;
    client_id: number | null;
    client_name: string | null;
    effective_month: string;
    effective_month_label: string;
    cutoff_day: number;
    month_offset: number;
    month_offset_label: string;
    /** A worked example, so the rule can be checked without doing the arithmetic. */
    example_due_on: string;
    example_period: string;
    notes: string | null;
    /** A generated month already quotes this rule, so its day cannot change. */
    in_use: boolean;
}

export interface CutoffRuleListPayload {
    items: CutoffRuleSummary[];
    pagination: Pagination;
    scopes: VocabularyOption[];
    offsets: VocabularyOption[];
}

export interface RateSummary {
    id: number;
    client_id: number;
    client_name: string;
    company_id: number;
    company_name: string;
    effective_month: string;
    effective_month_label: string;
    amount_cop: number;
    notes: string | null;
    /** A generated obligation already quotes this value, so it cannot change. */
    in_use: boolean;
}

export interface RateListPayload {
    items: RateSummary[];
    pagination: Pagination;
}

export interface RateHistoryPayload {
    client_id: number;
    company_id: number;
    current: RateSummary | null;
    history: RateSummary[];
}

export interface VocabularyOption {
    value: string;
    label: string;
}

export interface BillingVocabularyPayload {
    aging_buckets: VocabularyOption[];
    traffic_lights: VocabularyOption[];
    payment_methods: VocabularyOption[];
    settlement_states: VocabularyOption[];
    period_statuses: VocabularyOption[];
}

/*
|--------------------------------------------------------------------------
| A04 — imports
|--------------------------------------------------------------------------
|
| The shapes §5 and §15 define. Two of them carry a rule rather than a field, and
| the types are where that rule becomes visible to the compiler:
|
|  - `ImportSummary` holds aggregates only. There is no name, no document and no
|    free text anywhere in it, because §4.3 forbids all three in anything that can
|    reach a log, and a type that could grow one is a type somebody will grow.
|
|  - `ImportAction.payload` is `Record<string, unknown>` because the payload's
|    shape is per action type. The alternative — one union of every payload — would
|    be a lie the moment a new action type is added, and §17.5 reads these rows
|    verbatim rather than recomputing them.
*/

export type ImportStatus =
    | 'uploaded'
    | 'queued'
    | 'parsing'
    | 'review'
    | 'ready'
    | 'applying'
    | 'applied'
    | 'failed'
    | 'cancelled';

export type ImportActionType =
    | 'create_client'
    | 'update_client'
    | 'create_company'
    | 'update_company'
    | 'create_social_entity'
    | 'create_relationship'
    | 'close_relationship'
    | 'create_affiliation'
    | 'close_affiliation'
    | 'create_rate';

/**
 * §12.3's three terminal states for one action.
 *
 * `failed` is A04-R1. The external audit found `ImportActionState::Failed` declared and written
 * by nothing, while an action whose payload could not be written was skipped silently, counted
 * as a success, and left `planned` — and the batch still reached `applied`. So the union has to
 * name the state the interface will render as an error.
 */
export type ImportActionState = 'planned' | 'applied' | 'skipped' | 'failed';

export type ImportRetirementPolicy = 'manual_only' | 'month_end_boundary';

/** Date precision, as §8.3 defines it. `month` is never shown as an exact day. */
export type DatePrecision = 'day' | 'month' | 'unknown';

/**
 * §5.5's closed set of answers, mirrored from `IssueResolutionDecision`.
 *
 * The backend owns the whitelist and validates against it; this union is what lets
 * `vue-tsc` reject a screen that offers a decision the API will refuse. A04-R1 replaced a
 * `string` with this, after the audit found `resolution.decision` accepted as `string|max:64`
 * and the only whitelist lived in a `.vue` file where a crafted request bypassed it entirely.
 */
export type IssueResolutionDecision =
    | 'accept_source'
    | 'skip_row'
    | 'use_suggested_date'
    | 'set_date'
    | 'ignore_date'
    | 'map_entity'
    | 'create_entity'
    | 'skip_affiliation'
    | 'treat_as_duplicate_of'
    | 'keep_both'
    | 'use_company_nit'
    | 'link_existing_company'
    | 'choose_arl_source'
    | 'close_on_disappearance'
    | 'keep_open'
    | 'split_overlap_at'
    | 'accept_existing'
    | 'overwrite_with_source'
    | 'accept_source_amount'
    | 'link_existing_client'
    | 'set_risk_class'
    // A04-R4. §7.2's tie-break for a contradictory verification digit, and §8.5's two readings of
    // an overlap. Added together because they arrived together: one answers a question about a
    // contradiction the reviewer must settle, the other answers a question about evidence the
    // reviewer is the only one who can weigh.
    | 'use_source_verification_digit'
    | 'recognize_transfer'
    | 'authorize_parallel';

/**
 * One decision's value shape, as §17.4's dialog needs it.
 *
 * `value_schema` is the server's, not a hand-written table: the audit's finding was that the
 * browser held its own copy of which decisions exist and what they take, so the two could
 * disagree. Deriving the control from `value_schema` means the dialog cannot offer a field the
 * validator will refuse.
 */
export interface ImportIssueDecision {
    value: IssueResolutionDecision;
    label: string;
    value_schema: Record<string, 'date' | 'precision' | 'positive_integer' | 'risk_class' | 'entity_name' | 'entity_type' | 'source_key' | 'tax_id' | 'optional_single_char' | 'optional_text' | 'arl_source'>;
    requires_value: boolean;
    /** Whether answering this clears the blocker. §5.3's `blocking` column. */
    resolves: boolean;
}

export interface ImportSummary {
    monthly_sheets?: number;
    blocks?: number;
    rows?: number;
    document_identities?: number;
    company_names?: number;
    blocking_issues?: number;
    warning_issues?: number;
    credential_like_cells?: number;
    credential_findings?: number;
    issues_by_code?: Record<string, number>;
    reconstruction?: Record<string, number>;
    plan?: ImportPlanCounts;
    unresolved_blockers?: number;
    retirement_policy?: ImportRetirementPolicy;
    /** A04-R1: the decisions in force when the plan was built. §13. */
    decisions?: { schema: number; total: number; by_decision: Record<string, number>; skipped_rows: number; created_entities: number };
    applied?: Record<string, number>;
    skipped?: number;
}

export interface ImportPlanCounts {
    create: number;
    update: number;
    unchanged: number;
    applied: number;
    blocked: number;
    total: number;
}

export interface LegacyImport {
    id: number;
    uuid: string;
    profile: string | null;
    original_filename: string;
    status: ImportStatus;
    status_label: string;
    file_size: number;
    sha256: string;
    created_at: string | null;
    parsed_at: string | null;
    applied_at: string | null;
    failed_at: string | null;
    failure_code: string | null;
    failure_message: string | null;
    created_by: string | null;
    summary: ImportSummary;
}

/**
 * §5.4's plan identity.
 *
 * A04-R1. The audit found `apply` accepted **no request body**, so nothing tied the write to the
 * plan a reviewer had read: a rebuild between the preview and the click was applied silently.
 * These two fields are what the confirmation dialog submits and the server compares.
 *
 * Both are needed. The revision orders builds; the digest says whether the *content* is the same
 * one. A rebuild that changes nothing keeps the digest and advances the revision, so §17.4's
 * "refrescar plan sin perder el resto" does not invalidate an open approval.
 */
export interface ImportPlanIdentity {
    revision: number;
    digest: string | null;
    built_at: string | null;
    decisions: ImportSummary['decisions'];
    interpretation_policy: ImportRetirementPolicy | null;
}

export interface LegacyImportDetail extends LegacyImport {
    rows: number;
    issues: { total: number; blocking: number };
    actions: number;
    plan: ImportPlanIdentity;
    /** §17.5's disabled-Apply flag. The server enforces it again. */
    applicable: boolean;
}

export interface ImportRow {
    id: number;
    sheet_name: string;
    sheet_month: string;
    source_row_number: number;
    company_block_key: string;
    company_tax_id: string | null;
    company_display_name: string | null;
    client_identity_key: string | null;
    document_type: string | null;
    document_number: string | null;
    first_names: string | null;
    last_names: string | null;
    /** Already redacted by the parser. Never the original. */
    affiliation_date_raw: string | null;
    affiliation_date: string | null;
    /** A04-R1: the precision travels with the date, and `month` is never shown as a day. */
    affiliation_date_precision: DatePrecision | null;
    /** A04-R1: §8.1's suggestion, so the review dialog has something to apply. */
    affiliation_date_suggestion: string | null;
    /** A04-R1: the parse's own diagnosis, restored rather than re-derived on a rebuild. */
    affiliation_date_problem: string | null;
    monthly_amount_cop: number | null;
    /** A04-R1: §10's blank-versus-invalid distinction. */
    amount_problem: string | null;
    eps_token: string | null;
    afp_token: string | null;
    ccf_token: string | null;
    arl_token: string | null;
    /** A04-R1: §9.4's two evidence sources, separately — the dialog needs both to ask. */
    arl_token_title: string | null;
    arl_token_row: string | null;
    arl_evidence: 'title' | 'header' | 'conflict' | null;
    arl_permitted_risks: number[] | null;
    arl_risk_class: number | null;
    job_title: string | null;
    /** A04-R1: §9.1's per-cell outcome, so "observed negative" is distinguishable from absent. */
    entity_states: Record<string, { token: string; problem: string | null }> | null;
    novelty: string | null;
    retirement_month_token: string | null;
    retirement_day_count: number | null;
    /** A04-R1: §13's provenance identity, stable across a re-parse. */
    source_key: string;
    parse_state: 'staged' | 'blocked' | 'invalid' | 'duplicate' | null;
}

export interface ImportIssue {
    id: number;
    row_id: number | null;
    code: string;
    severity: 'info' | 'warning' | 'error';
    blocking: boolean;
    field: string | null;
    message: string;
    /** Sanitised: positions and codes, never a source value. */
    context: Record<string, unknown> | null;
    /** A04-R1: §5.3's stable identity, so the screen can tell an open question from an answered one. */
    fingerprint: string;
    is_resolved: boolean;
    resolved_by: number | null;
    resolved_at: string | null;
    /**
     * A04-R2: the finding stopped applying — the reconstruction no longer produces it.
     *
     * Deliberately **not** the same thing as `is_resolved`. `is_resolved` means a person answered
     * this question; a superseded finding means the question stopped applying and nobody was
     * asked. Collapsing the two would put a reviewer who never saw the dialog into the record as
     * though they had, which is exactly what `superseded_at` exists to prevent.
     */
    is_superseded: boolean;
    superseded_at: string | null;
    resolution: Record<string, unknown> | null;
    /** A04-R1: the answer in the reviewer's own words, for the "ya respondida" state. */
    resolution_summary: string | null;
    /** A04-R1: the backend's whitelist, rendered as one dialog per code. §17.4. */
    allowed_decisions: ImportIssueDecision[];
}

/** §17.5: what a reviewer sees when they expand an action to its evidence. Positions only. */
export interface ImportActionEvidence {
    sheets: string[];
    rows: number[];
    cells: string[];
}

/**
 * A04-R1: what the plan assumed about existing data when it was built.
 *
 * The audit's TOCTOU finding: the comparison §11 requires was made once, at plan time, and never
 * re-checked — so a row created by hand between the preview and the click was either overwritten
 * or silently treated as the import's own write. These are re-read under the same lock that does
 * the writing.
 */
export interface ImportActionPreconditions {
    target_exists?: boolean;
    open_at_start?: boolean;
    open_affiliation_exists?: boolean;
    accepted_conflict?: boolean;
    approved_fields?: string[];
    conflict?: string;
    differs?: string[];
    observed?: Record<string, string | number | null>;
}

export interface ImportAction {
    id: number;
    ordinal: number;
    action_type: ImportActionType;
    natural_key: string;
    payload: Record<string, unknown>;
    /** §13's fingerprint, shown in the audit trail and written on the domain record. */
    batch_fingerprint: string;
    /**
     * §13: the staged rows this action was derived from.
     *
     * A04-R1 made these real `legacy_import_rows.id` values, verified by a database trigger.
     * They held Excel row numbers before, which collide across the ten sheet-months and match no
     * row in the database.
     */
    source_row_ids: number[];
    /** A04-R1: the human-readable form, so the dialog does not have to re-query. */
    source_evidence: ImportActionEvidence | null;
    preconditions: ImportActionPreconditions | null;
    state: ImportActionState;
    target_type: string | null;
    target_id: number | null;
    skip_reason: string | null;
    failure_message: string | null;
}

export interface ImportPlan {
    counts: ImportPlanCounts;
    /** §17.5's Crear / Actualizar / Sin cambios / Bloqueados. */
    counts_by_type: Record<string, number>;
    applicable: boolean;
    /** A04-R1: what the confirmation dialog submits back to `apply`. */
    plan_revision: number;
    plan_digest: string | null;
    plan_built_at: string | null;
    plan_decisions: ImportSummary['decisions'];
    interpretation_policy: ImportRetirementPolicy | null;
    actions: ImportAction[];
}

export interface ImportListPayload {
    data: LegacyImport[];
    meta: { current_page: number; last_page: number; per_page: number; total: number };
}

export interface ImportDetailPayload {
    data: LegacyImportDetail;
}

export interface ImportRowsPayload {
    data: ImportRow[];
    meta: { current_page: number; last_page: number; per_page: number; total: number };
}

export interface ImportIssuesPayload {
    data: ImportIssue[];
    meta: { current_page: number; last_page: number; per_page: number; total: number };
    /**
     * FIX-IMPORT-02: the same findings, counted by kind.
     *
     * On the delivered workbook this is the difference between a reviewer facing 210 rows with
     * 210 "Resolver" buttons and a reviewer facing 8 kinds, of which 3 need nothing from them at
     * all. The list below is not a filter — the table is still the list — it is the map that says
     * how much of the work is actually a decision.
     */
    groups: ImportIssueGroup[];
}

/**
 * One kind of finding, with how many there are and how many are still open.
 *
 * `resolvable` is the load-bearing field. It is false for the kinds whose outcome §7.1, §8.3,
 * §9.1 or §10 has **already** decided, so offering a "Resolver" button on one of those invites
 * somebody to press the only available control — "excluir fila" — to clear a warning about a
 * missing email address, which drops a real client from the import.
 */
export interface ImportIssueGroup {
    code: string;
    /** Server-owned Spanish label. The enum code alone is not something to show a person. */
    label: string;
    severity: 'info' | 'warning' | 'error';
    blocking: boolean;
    total: number;
    open: number;
    resolvable: boolean;
}

export interface ImportPlanPayload {
    data: ImportPlan;
}

/**
 * An affiliation the source asserted and did not name — §9.1's bare `SI`.
 *
 * A record about the **file**, not about the person, and `reason` is what keeps that visible:
 * rendered beside a real affiliation, it must not read as one. `social_security_entity_id` and
 * `entity` are explicitly `null` rather than absent, so a client of this API can tell "we did not
 * record the entity" from "this API has no such field" — the first is the truth, the second would
 * be a bug in a reader.
 */
export interface AffiliationObservation {
    id: number;
    client_id: number;
    type: string;
    type_label: string;
    type_full_label: string;
    social_security_entity_id: null;
    entity: null;
    reason: string;
    reason_label: string;
    started_on: string | null;
    started_on_precision: string;
    ended_on: string | null;
    ended_on_precision: string | null;
    is_active: boolean;
    /** The months the source actually asserted, `YYYY-MM`, ascending. */
    months: string[];
    /** True once a real affiliation of this type covers the observed months. */
    is_answered: boolean;
    legacy_import_id: number | null;
    created_at: string | null;
}

/* -------------------------------------------------------------------------
 * A05 — integrated operations, planillas, documents, portal and reports.
 *
 * The vocabularies (operator, status, category, format) are server-owned: the
 * server is the authority for what a planilla may become and what a novelty is
 * called, and a second copy of those lists in Vue would drift the first time a
 * new case is added. Where a page needs them it fetches the vocabulary endpoint.
 * ------------------------------------------------------------------------- */

export interface AuthUserAccountType {
    account_type: 'staff' | 'client';
    client_id: number | null;
}

export interface VocabularyOption {
    value: string;
    label: string;
}

export interface PlanillaOperatorOption extends VocabularyOption {
    requires_name: boolean;
}

/** One person's evidence as read from A02 history, before it becomes a line. */
export interface PlanillaCandidate {
    client_id: number;
    assignment_id: number;
    document_type: string;
    document_number: string;
    client_name: string;
    job_title: string | null;
    eps_name: string | null;
    afp_name: string | null;
    arl_name: string | null;
    ccf_name: string | null;
    arl_risk_class: string | null;
    relationship_started_on: string;
    relationship_ended_on: string | null;
}

/**
 * §20: the digest identifies the evidence a preview was computed from. Creation
 * takes it back and refuses a mismatch, so a preview and its creation can never
 * describe different people.
 */
export interface PlanillaPreview {
    period_id: number;
    company_id: number;
    candidate_count: number;
    candidates: PlanillaCandidate[];
    source_digest: string;
}

export interface PlanillaLine {
    id: number;
    client_name: string;
    document_number: string;
    document_type: string;
    company_name: string;
    job_title: string | null;
    eps_name: string | null;
    afp_name: string | null;
    arl_name: string | null;
    ccf_name: string | null;
    arl_risk_class: string | null;
    liquidated_amount_cop: number | null;
    included: boolean;
    exclusion_reason: string | null;
}

export interface PlanillaFile {
    id: number;
    kind: string;
    original_name: string;
    mime_type: string;
    size_bytes: number;
    created_at: string;
}

export interface PlanillaDetail {
    id: number;
    company_name: string;
    company_tax_id: string;
    period_month: string;
    operator: string;
    operator_label: string;
    operator_other_name: string | null;
    status: string;
    status_label: string;
    reference: string | null;
    sheet_number: string | null;
    submitted_on: string | null;
    paid_on: string | null;
    total_liquidated_cop: number;
    included_line_count: number;
    line_count: number;
    notes: string | null;
    /** Only present once the planilla has been cancelled. */
    cancellation_reason: string | null;
    cancelled_at: string | null;
    cancelled_by: { id: number; name: string } | null;
    source_digest: string;
    revision: number;
    files: PlanillaFile[];
    lines: PlanillaLine[];
}

export interface PlanillaSummary {
    id: number;
    company_name: string | null;
    period_month: string | null;
    operator: string | null;
    operator_label: string | null;
    status: string | null;
    status_label: string | null;
    reference: string | null;
    sheet_number: string | null;
    submitted_on: string | null;
    paid_on: string | null;
    total_liquidated_cop: number;
    included_line_count: number;
}

/**
 * §22: errors and warnings are separate collections because they mean different
 * things — an error blocks `ready`, a warning does not. Collapsing them would
 * force the validator to guess which is which.
 */
export interface ValidationFinding {
    code: string;
    message: string;
    line_id: number | null;
}

export interface PlanillaValidation {
    errors: ValidationFinding[];
    warnings: ValidationFinding[];
    valid: boolean;
    status?: string;
}

export interface Paginated<T> {
    data: T[];
    pagination: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

export interface Novelty {
    id: number;
    client_id: number;
    client_name: string | null;
    company_id: number | null;
    company_name: string | null;
    category: string;
    category_label: string;
    title: string;
    details: string | null;
    status: string;
    status_label: string;
    occurred_on: string | null;
    resolved_at: string | null;
    created_at: string;
}

export interface OperationalTask {
    id: number;
    client_id: number | null;
    client_name: string | null;
    title: string;
    description: string | null;
    assigned_to: number;
    assignee_name: string | null;
    priority: string;
    priority_label: string;
    status: string;
    status_label: string;
    due_on: string | null;
    reminder_at: string | null;
    reminder_sent_at: string | null;
    completed_at: string | null;
    created_at: string;
}

export interface CalendarEvent {
    type: string;
    date: string;
    title: string;
    priority: string;
}

export interface ClientDocumentType {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    retention_days: number | null;
    client_visible_default: boolean;
    active: boolean;
}

export interface ClientDocumentRequest {
    id: number;
    client_id: number;
    client_name: string | null;
    document_type_id: number;
    document_type_name: string | null;
    title: string;
    instructions: string | null;
    status: string;
    status_label: string;
    due_on: string | null;
    requested_at: string | null;
    received_at: string | null;
    reviewed_at: string | null;
    approved_at: string | null;
    decision_note: string | null;
    cancelled_at: string | null;
}

export interface ClientDocument {
    id: number;
    client_id: number;
    client_name: string | null;
    document_type_id: number;
    document_type_name: string | null;
    title: string;
    description: string | null;
    original_name: string | null;
    mime_type: string | null;
    size_bytes: number;
    visibility: string;
    review_status: string;
    review_status_label: string;
    uploaded_via_portal: boolean;
    retention_until: string | null;
    archived_at: string | null;
    created_at: string;
}

export interface ClientProfileUpdateRequest {
    id: number;
    status: string;
    status_label: string;
    proposed_changes: Record<string, string>;
    review_note: string | null;
    created_at: string;
    reviewed_at: string | null;
}

export interface PortalProfile {
    id: number;
    first_names: string;
    last_names: string;
    email: string | null;
    phone: string | null;
    address: string | null;
    city: string | null;
    department: string | null;
    document_type: string;
    document_number: string;
}

export interface PortalHome {
    client_name: string;
    pending_document_requests: number;
    visible_documents: number;
    open_update_requests: number;
}

export interface PortalRelationship {
    id: number;
    company_name: string | null;
    company_tax_id: string | null;
    /** The NIT as printed (`900.123.456-3`); absent on older servers. */
    company_tax_id_label?: string | null;
    started_on: string | null;
    ended_on: string | null;
    job_title: string | null;
}

export interface PortalAffiliation {
    id: number;
    type: string;
    entity_name: string | null;
    started_on: string | null;
    ended_on: string | null;
}

export interface PortalRelationshipsPayload {
    relationships: PortalRelationship[];
    affiliations: PortalAffiliation[];
}

export interface PortalDocument {
    id: number;
    title: string;
    document_type_name: string | null;
    original_name: string | null;
    review_status: string;
    review_status_label: string;
    created_at: string;
}

export interface PortalDocumentRequest {
    id: number;
    title: string;
    instructions: string | null;
    status: string;
    status_label: string;
    due_on: string | null;
    decision_note: string | null;
    created_at: string;
}

export interface ReportColumn {
    key: string;
    label: string;
    type: string;
}

export interface ReportPayload {
    meta: {
        report_type: string;
        title: string;
        as_of: string;
        filters: string[];
        generated_at: string;
        disclaimer: string;
    };
    columns: ReportColumn[];
    rows: Record<string, string | number | null>[];
    totals: Record<string, string | number | null>[];
}

export interface GeneratedReport {
    id: number;
    report_type: string;
    format: string;
    size_bytes: number;
    status: string;
    created_at: string;
}

export interface ReportSchedule {
    id: number;
    name: string;
    report_type: string;
    format: string;
    cadence: string;
    cadence_label: string;
    run_time: string;
    day_of_week: number | null;
    day_of_month: number | null;
    active: boolean;
    next_run_at: string | null;
    last_run_at: string | null;
}

export interface AppNotification {
    id: string;
    type: string;
    data: {
        type?: string;
        title?: string;
        message?: string;
        route?: string;
        task_id?: number | null;
    };
    read_at: string | null;
    created_at: string;
}

/* -------------------------------------------------------------------------- */
/* A06 — automatizaciones                                                       */
/* -------------------------------------------------------------------------- */

export type AutomationTriggerType =
    | 'audit_action'
    | 'schedule'
    | 'task_due'
    | 'document_request_due'
    | 'receivable_overdue'
    | 'support_sla_breach';

export type AutomationActionType =
    | 'internal_notification'
    | 'create_task'
    | 'send_email'
    | 'send_telegram'
    | 'assign_support_queue'
    | 'assign_support_user'
    | 'set_support_priority';

export interface AutomationAction {
    id: number;
    automation_rule_id: number;
    position: number;
    action_type: AutomationActionType;
    label: string;
    config: Record<string, unknown>;
    active: boolean;
}

export interface AutomationActionRun {
    id: number;
    automation_run_id: number;
    automation_action_id: number;
    status: 'pending' | 'running' | 'succeeded' | 'failed' | 'blocked';
    error_code: string | null;
    started_at: string | null;
    finished_at: string | null;
    action?: AutomationAction | null;
}

export interface AutomationRun {
    id: number;
    automation_rule_id: number;
    occurrence_key: string;
    status: 'pending' | 'running' | 'succeeded' | 'partial' | 'failed' | 'blocked' | 'skipped';
    error_code: string | null;
    trigger_snapshot: Record<string, unknown>;
    started_at: string | null;
    finished_at: string | null;
    actionRuns?: AutomationActionRun[];
}

export interface AutomationRule {
    id: number;
    name: string;
    description: string | null;
    trigger_type: AutomationTriggerType;
    trigger_config: Record<string, unknown>;
    condition_config: unknown[];
    owner_user_id: number;
    active: boolean;
    revision: number;
    next_run_at: string | null;
    last_run_at: string | null;
    created_at: string | null;
    updated_at: string | null;
    owner?: { id: number; name: string } | null;
    actions?: AutomationAction[];
    runs?: AutomationRun[];
}

export interface AutomationRuleListPayload {
    data: AutomationRule[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

export interface AutomationRunListPayload {
    data: AutomationRun[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

/** One configurable field, as the server describes it. */
export interface VocabularyField {
    type: 'string' | 'integer' | 'array';
    label: string;
    options?: string[];
}

export interface AutomationVocabulary {
    triggers: Record<string, { label: string; fields: Record<string, VocabularyField> }>;
    conditions: Record<string, { field: string; operators: string[] }>;
    actions: Record<
        string,
        { label: string; config: Record<string, VocabularyField> }
    >;
}

export interface AutomationRulePayload {
    name: string;
    description?: string | null;
    trigger_type: AutomationTriggerType;
    trigger_config: Record<string, unknown>;
    condition_config?: unknown[];
    actions: { action_type: AutomationActionType; config: Record<string, unknown>; position: number }[];
}

/* -------------------------------------------------------------------------- */
/* A06 — Telegram                                                              */
/* -------------------------------------------------------------------------- */

export type TelegramEventPreference =
    | 'support_sla_breach'
    | 'urgent_unassigned'
    | 'automation_alert'
    | 'document_overdue';

export interface TelegramEndpoint {
    id: number;
    label: string;
    chat_id: string;
    conversation_id: number | null;
    enabled: boolean;
    event_preferences: TelegramEventPreference[] | null;
    created_by: number | null;
    created_at: string | null;
    updated_at: string | null;
    kind?: 'admin' | 'personal';
    owner?: { id: number; name: string } | null;
    linked_at?: string | null;
    conversation?: { id: number; subject: string } | null;
}

export interface TelegramEventDefinition {
    label: string;
    description: string;
    available: boolean;
    unavailable_reason: string | null;
    producer: string;
    trigger: string;
    recipients: string;
    channels: string[];
    default_enabled: boolean;
    deduplication: string;
    route: string;
}

export interface TelegramStatusPayload {
    bot: {
        configured: boolean;
        source: string;
        username: string | null;
        webhook_secret_source: string;
    };
    webhook: {
        expected_url: string | null;
        last_check: Record<string, unknown> | null;
    };
    counts: {
        admin: number;
        personal: number;
        enabled: number;
        pending_reconciliations: number;
    };
    events: Record<string, TelegramEventDefinition>;
    last_error: { status: string; code: string | null; at: string | null } | null;
}

export interface TelegramPersonalPayload {
    linked: boolean;
    endpoint: {
        id: number;
        label: string;
        chat_id: string;
        linked_at: string | null;
        enabled: boolean;
    } | null;
    bot: { configured: boolean; username: string | null; deep_link: string | null };
    pending_token: { expires_at: string } | null;
    last_token_consumed_at: string | null;
    preferences: Record<string, boolean>;
}

export interface TelegramBindingCodePayload {
    token: string;
    expires_at: string;
    start_command: string;
    deep_link: string | null;
}

export interface TelegramDelivery {
    id: number;
    status: string;
    attempts: number;
    dedupe_key: string | null;
    error_code: string | null;
    conversation_id: number | null;
    recipient_user_id: number | null;
    sent_at: string | null;
    suppressed_at: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface TelegramReconciliation {
    id: number;
    update_id: number;
    chat_id: string | null;
    failure_code: string | null;
    attempt_count: number;
    external_started_at: string | null;
    created_at: string | null;
    reconciled_at: string | null;
    reconciled_by: string | null;
    outcome: string | null;
    note: string | null;
}
