import { request } from '@/services/http';

/**
 * A month as the server stores it for effective-dated configuration.
 *
 * A cutoff and a rate are effective *from* a date, so they are stored as the first
 * day of that month and sent that way. A period is named rather than dated — an
 * operator says "October", not "1 October" — so it is sent as `YYYY-MM`. The two
 * conversions live here so no page has to know about either of them.
 */
function comoMesDeVigencia(mes: string): string {
    return /-\d{2}$/.test(mes) ? `${mes}-01` : mes;
}

import type { AffiliationObservation } from '@/types/api';
import type {
    ImportDetailPayload,
    ImportIssuesPayload,
    ImportListPayload,
    ImportPlanPayload,
    ImportRetirementPolicy,
    ImportRowsPayload,
    IssueResolutionDecision,
    LegacyImport,
    LegacyImportDetail,
    AdjustmentSummary,
    Affiliation,
    Assignment,
    AutoAllocationPlan,
    BillingVocabularyPayload,
    ClientAccountPayload,
    AuthUser,
    Client,
    ClientDetailPayload,
    ClientListPayload,
    Company,
    CompanyDetailPayload,
    CompanyListPayload,
    CompanySummary,
    CutoffRuleListPayload,
    CutoffRuleSummary,
    DashboardPayload,
    EntityListPayload,
    HealthPayload,
    LoginPayload,
    GenerationPreviewPayload,
    GenerationResultPayload,
    MessagePayload,
    ObligationSummary,
    Pagination,
    PaymentListPayload,
    PaymentSummary,
    PeriodListPayload,
    PeriodSummary,
    RateHistoryPayload,
    RateListPayload,
    RateSummary,
    ReceivablesListPayload,
    SettingsPayload,
    SocialSecurityEntity,
    UpdateEmailPayload,
    UserPayload,
    AdjustmentListPayload,
    AdjustmentVocabularyPayload,
    AutomationRule,
    AutomationRuleListPayload,
    AutomationRulePayload,
    AutomationRunListPayload,
    AutomationVocabulary,
    TelegramEndpoint,
    TelegramBindingCodePayload,
    TelegramDelivery,
    TelegramEventDefinition,
    TelegramPersonalPayload,
    TelegramReconciliation,
    TelegramStatusPayload,
    NotificationPreferencesPayload,
    PushDevicesPayload,
    PushOverviewPayload,
    PushTestResult,
    SystemStatusPayload,
    AllocatableResponse,
    PaymentVocabularyPayload,
} from '@/types/api';

/**
 * Typed access to the Consultora DH JSON API.
 *
 * Pages and stores never build URLs themselves; they call one of these
 * functions, so the contract lives in a single module.
 */
interface ApiClient {
    health(): Promise<HealthPayload>;

    get<T>(url: string, options?: { query?: Record<string, string | number | boolean | null | undefined>; headers?: Record<string, string> }): Promise<{ data: T }>;
    post<T>(url: string, options?: { body?: unknown; headers?: Record<string, string> }): Promise<{ data: T }>;

    auth: {
        me(): Promise<UserPayload>;
        login(email: string, password: string, remember: boolean): Promise<LoginPayload>;
        logout(): Promise<MessagePayload>;
        forgotPassword(email: string): Promise<MessagePayload>;
        resetPassword(payload: { token: string; email: string; password: string; password_confirmation: string }): Promise<MessagePayload>;
    };

    dashboard(): Promise<DashboardPayload>;

    profile: {
        show(): Promise<UserPayload>;
        update(payload: { name: string }): Promise<UserPayload>;
        updateEmail(payload: { email: string; current_password: string }): Promise<UpdateEmailPayload>;
        updatePassword(payload: { current_password: string; password: string; password_confirmation: string }): Promise<MessagePayload>;
    };

    settings(): Promise<SettingsPayload>;

    systemStatus: {
        show(): Promise<SystemStatusPayload>;
        check(target: 'telegram'): Promise<{ telegram: Record<string, unknown> }>;
    };

    notificationPreferences: {
        show(): Promise<NotificationPreferencesPayload>;
        update(
            payload: Partial<NotificationPreferencesPayload['preferences']>,
        ): Promise<{ message: string; preferences: NotificationPreferencesPayload['preferences']; telegram_linked: boolean; push_devices: number }>;
    };

    telegramPersonal: {
        show(): Promise<TelegramPersonalPayload>;
        issueCode(): Promise<TelegramBindingCodePayload>;
        test(): Promise<{ message: string; dedupe_key: string }>;
        unlink(): Promise<{ message: string; removed: number }>;
    };

    pushDevices: {
        list(): Promise<PushDevicesPayload>;
        test(id: number, payload?: { title?: string; body?: string }): Promise<PushTestResult>;
        revoke(id: number): Promise<{ message: string }>;
    };

    businessApi: {
        clients: {
            list(params: ListParams & { company_id?: number | null }, signal?: AbortSignal): Promise<ClientListPayload>;
            show(id: number): Promise<ClientDetailPayload>;
            create(payload: Record<string, string | null>): Promise<{ message: string; client: Client }>;
            update(id: number, payload: Record<string, string | null>): Promise<{ message: string; client: Client }>;
            changeStatus(id: number, payload: { status: 'active' | 'inactive'; when: 'block' | 'close'; effective_date?: string | null }): Promise<{ message: string; client: Client }>;
            companyOptions(search?: string): Promise<{ companies: CompanySummary[] }>;
        };
        relationships: {
            link(clientId: number, payload: { company_id: number; started_on: string; job_title?: string | null; notes?: string | null; resolution: string; parallel_reason?: string | null }): Promise<{ message: string; assignment: Assignment }>;
            close(assignmentId: number, payload: { ended_on: string; reason?: string | null }): Promise<{ message: string; assignment: Assignment }>;
            transfer(assignmentId: number, payload: { to_company_id: number; effective_on: string; job_title?: string | null; notes?: string | null }): Promise<{ message: string; closed_assignment: Assignment; assignment: Assignment }>;
        };
        affiliations: {
            create(clientId: number, payload: { social_security_entity_id: number; type: string; started_on?: string | null; arl_risk_class?: number | null; client_company_assignment_id?: number | null; notes?: string | null; replace_current?: boolean; effective_date?: string | null }): Promise<{ message: string; affiliation: Affiliation }>;
            close(affiliationId: number, payload: { ended_on: string; reason?: string | null }): Promise<{ message: string; affiliation: Affiliation }>;
            changeEntity(affiliationId: number, payload: { social_security_entity_id: number; type: string; effective_date: string; arl_risk_class?: number | null; notes?: string | null }): Promise<{ message: string; closed_affiliation: Affiliation; affiliation: Affiliation }>;
            // FIX-IMPORT-02: §9.1's bare `SI` — read and answered apart from the affiliations
            // above, which are what A03 bills from.
            //
            // The resolve payload carries no dates on purpose: the request forbids them, because
            // "which fund?" and "since when?" are separate answers. Declaring them here would invite
            // a caller to send one and get a 422 explaining a rule the caller had already broken.
            observations(clientId: number): Promise<{ affiliation_observations: AffiliationObservation[] }>;
            resolveObservation(clientId: number, observationId: number, payload: { social_security_entity_id: number; type: string; notes?: string | null }): Promise<{ message: string; affiliation: Affiliation; observation: AffiliationObservation }>;
        };
        companies: {
            list(params?: ListParams): Promise<CompanyListPayload>;
            show(id: number): Promise<CompanyDetailPayload>;
            create(payload: Record<string, string | null>): Promise<{ message: string; company: Company }>;
            update(id: number, payload: Record<string, string | null>): Promise<{ message: string; company: Company }>;
            changeStatus(id: number, payload: { status: 'active' | 'inactive'; reason?: string | null }): Promise<{ message: string; company: Company }>;
        };
        periods: {
            list(params?: ListParams): Promise<PeriodListPayload>;
            openPeriods(): Promise<{ current: PeriodSummary | null; open_periods: PeriodSummary[] }>;
            current(): Promise<{ current: PeriodSummary | null; open_periods: PeriodSummary[] }>;
            show(id: number): Promise<{ period: PeriodSummary }>;
            open(month: string): Promise<{ message: string; period: PeriodSummary }>;
            close(id: number, reason?: string | null): Promise<{ message: string; period: PeriodSummary }>;
            reopen(id: number, reason: string): Promise<{ message: string; period: PeriodSummary }>;
            obligations(id: number, params: ListParams & { client_id?: number | null; company_id?: number | null; settlement_state?: string | null }): Promise<{ items: ObligationSummary[]; pagination: Pagination }>;
            previewObligations(id: number): Promise<GenerationPreviewPayload>;
            generateObligations(id: number): Promise<GenerationResultPayload>;
        };
        obligations: {
            adjust(id: number, payload: { type: string; delta_cop: number; reason: string }): Promise<{ message: string; adjustment: AdjustmentSummary; obligation: ObligationSummary }>;
            adjustments(id: number): Promise<AdjustmentListPayload>;
            adjustmentVocabulary(): Promise<AdjustmentVocabularyPayload>;
            reverseAdjustment(adjustmentId: number, reason: string): Promise<{ message: string; adjustment: AdjustmentSummary }>;
        };
        payments: {
            list(params: ListParams & { client_id?: number | null; state?: string | null; method?: string | null; date_from?: string | null; date_to?: string | null; requires_reconciliation?: boolean }): Promise<PaymentListPayload>;
            show(id: number): Promise<{ payment: PaymentSummary }>;
            register(payload: { client_id: number; amount_cop: number; received_on: string; method: string; reference?: string | null; notes?: string | null; confirm_duplicate?: boolean; idempotency_key: string }): Promise<{ message: string; payment: PaymentSummary }>;
            allocate(paymentId: number, payload: { obligation_id: number; amount_cop: number; idempotency_key: string }): Promise<{ message: string; allocation: unknown; payment: PaymentSummary }>;
            allocatable(clientId: number): Promise<AllocatableResponse>;
            vocabulary(): Promise<PaymentVocabularyPayload>;
            previewAutoAllocation(paymentId: number): Promise<{ plan: AutoAllocationPlan }>;
            autoAllocate(paymentId: number, payload?: { idempotency_key?: string }): Promise<{ message: string; plan: AutoAllocationPlan; payment: PaymentSummary }>;
            reverseAllocation(allocationId: number, reason: string): Promise<{ message: string; allocation: { id: number; reversed_at: string | null; reversal_reason: string | null }; payment: PaymentSummary }>;
            void(paymentId: number, reason: string): Promise<{ message: string; payment: PaymentSummary }>;
        };
        receivables: {
            list(params: ListParams & { as_of?: string | null; client_id?: number | null; company_id?: number | null; settlement_state?: string | null; aging_bucket?: string | null; traffic_light?: string | null; overdue?: boolean; outstanding_only?: boolean; minimum_balance?: number | null; maximum_balance?: number | null }, signal?: AbortSignal): Promise<ReceivablesListPayload>;
            clientAccount(id: number, asOf?: string | null): Promise<ClientAccountPayload>;
            vocabulary(): Promise<BillingVocabularyPayload>;
        };
        billing: {
            cutoffRules(params: ListParams & { scope?: string | null }): Promise<CutoffRuleListPayload>;
            storeCutoffRule(payload: { scope: string; client_id?: number | null; company_id?: number | null; effective_month: string; cutoff_day: number; month_offset: number; notes?: string | null }): Promise<{ message: string; rule: CutoffRuleSummary }>;
            updateCutoffRule(id: number, payload: { cutoff_day?: number; month_offset?: number; notes?: string | null; effective_month?: string }): Promise<{ message: string; rule: CutoffRuleSummary }>;
            rates(params: ListParams & { client_id?: number | null; company_id?: number | null }): Promise<RateListPayload>;
            rateHistory(clientId: number, companyId?: number | null): Promise<RateHistoryPayload>;
            storeRate(payload: { client_id: number; company_id: number; effective_month: string; amount_cop: number; notes?: string | null }): Promise<{ message: string; rate: RateSummary }>;
            updateRate(id: number, payload: { amount_cop?: number; notes?: string | null }): Promise<{ message: string; rate: RateSummary }>;
        };
        entities: {
            list(params: ListParams & { type?: string | null }): Promise<EntityListPayload>;
            create(payload: Record<string, string | null>): Promise<{ message: string; entity: SocialSecurityEntity }>;
            update(id: number, payload: Record<string, string | null>): Promise<{ message: string; entity: SocialSecurityEntity }>;
            deactivate(id: number): Promise<{ message: string; entity: SocialSecurityEntity }>;
        };
        imports: {
            list(params: ListParams & { status?: string | null }): Promise<ImportListPayload>;
            show(id: number): Promise<ImportDetailPayload>;
            upload(file: File): Promise<{ message: string; data: LegacyImport; previous_import_id?: number }>;
            rows(id: number, params: ListParams & { parse_state?: string | null; company_tax_id?: string | null; sheet?: string | null }): Promise<ImportRowsPayload>;
            issues(id: number, params: ListParams & { code?: string | null; severity?: string | null; blocking?: boolean; unresolved?: boolean }): Promise<ImportIssuesPayload>;
            plan(id: number): Promise<ImportPlanPayload>;
            /**
             * FIX-EXPORT-IMPORT-03 Block B.
             *
             * Discards a batch's analysis and deletes its private copy of the file. The server owns
             * the state machine: it refuses anything outside `ImportLifecycle::ALLOWED` with a 409,
             * deletes the file through `ImportFileStore`, and takes the row lock so a queued parse
             * cannot revive the batch afterwards.
             */
            cancel(id: number): Promise<{ message: string }>;
            setRetirementPolicy(id: number, policy: ImportRetirementPolicy): Promise<{ message: string }>;
            resolveIssue(id: number, issueId: number, resolution: { decision: IssueResolutionDecision; value?: Record<string, unknown> | null; note?: string | null }): Promise<{
                message: string;
                data: {
                    issue: { id: number; fingerprint: string; blocking: boolean; resolved_at: string | null; resolution: Record<string, unknown>; summary: string };
                    reusable_mapping: { type: string; source_key: string; social_security_entity_id: number } | null;
                };
            }>;
            bulkResolve(id: number, issueIds: number[], resolution: { decision: IssueResolutionDecision; value?: Record<string, unknown> | null; note?: string | null }): Promise<{
                message: string;
                resolved: number;
                resolved_ids: number[];
                refused: { id: number; code: string | null; message: string; code_reason: string }[];
            }>;
            rebuildPlan(id: number): Promise<{ message: string }>;
            apply(id: number, identity: { plan_revision: number; plan_digest: string }): Promise<{ message: string; data: LegacyImportDetail }>;
        };
        automations: {
            vocabulary(): Promise<AutomationVocabulary>;
            list(params: ListParams & { active?: string | null; trigger_type?: string | null }): Promise<AutomationRuleListPayload>;
            show(id: number): Promise<AutomationRule>;
            create(payload: AutomationRulePayload): Promise<{ message: string; rule: AutomationRule }>;
            update(id: number, payload: Partial<AutomationRulePayload>): Promise<{ message: string; rule: AutomationRule }>;
            activate(id: number): Promise<{ message: string; rule: AutomationRule }>;
            deactivate(id: number): Promise<{ message: string; rule: AutomationRule }>;
            runs(id: number, params?: ListParams): Promise<AutomationRunListPayload>;
            validatePreview(payload: {
                trigger_type: string;
                trigger_config: Record<string, unknown>;
                condition_config?: unknown[];
                actions: { action_type: string; config: Record<string, unknown>; position: number }[];
            }): Promise<{ valid: boolean; errors: string[]; warnings: string[]; matched_events?: number }>;
        };
        telegram: {
            list(): Promise<TelegramEndpoint[]>;
            create(payload: {
                label: string;
                chat_id: string;
                conversation_id?: number | null;
                enabled?: boolean;
                event_preferences?: string[];
            }): Promise<TelegramEndpoint>;
            update(
                id: number,
                payload: {
                    label?: string;
                    conversation_id?: number | null;
                    enabled?: boolean;
                    event_preferences?: string[];
                },
            ): Promise<TelegramEndpoint>;
            revoke(id: number): Promise<{ message: string }>;
            test(id: number, message?: string): Promise<{ message: string }>;
            status(): Promise<TelegramStatusPayload>;
            events(): Promise<{ events: Record<string, TelegramEventDefinition>; available: string[]; admin_available?: string[] }>;
            deliveries(params?: { status?: string; dedupe_key?: string; page?: number; per_page?: number }): Promise<{
                data: TelegramDelivery[];
                pagination: Pagination;
            }>;
            reconciliations(params?: { state?: 'pending' | 'resolved' | 'all'; per_page?: number }): Promise<{
                data: TelegramReconciliation[];
                pagination: Pagination;
            }>;
            resolveReconciliation(
                id: number,
                payload: { outcome: 'effect_confirmed' | 'effect_not_performed' | 'inconclusive'; note: string },
            ): Promise<{ message: string; reconciled_at: string | null; outcome: string | null }>;
            webhookStatus(): Promise<Record<string, unknown>>;
            registerWebhook(): Promise<{ message: string; expected_url: string }>;
            rotateWebhookSecret(): Promise<{ message: string; grace_hours?: number }>;
            disableWebhook(): Promise<{ message: string }>;
            saveCredentials(payload: {
                bot_token?: string;
                webhook_secret?: string;
                bot_username?: string;
                verify?: boolean;
            }): Promise<{
                message: string;
                configured: boolean;
                source: string;
                bot_username: string | null;
                verified: { id: number; username: string | null; first_name: string | null } | null;
            }>;
        };
    };

    /**
     * The client's own support conversations.
     *
     * Separate endpoints from the staff ones on purpose: the staff routes are
     * guarded by permissions a client does not hold, so the portal screens have
     * to use these rather than the staff client.
     *
     * The return types are `any` because `request` resolves to the parsed body:
     * these endpoints answer with the model itself, not an envelope. Declaring
     * `{ data: ... }` here is what led both conversation screens to read
     * `response.data`, which was always undefined, so the page rendered with no
     * conversation in it and no error either.
     */
    portal: {
        inbox<T = unknown>(params: Record<string, string | number | boolean | null | undefined>): Promise<{
            data: T[];
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        }>;
        conversation(id: number, params: Record<string, string | number | boolean | null | undefined>): Promise<unknown>;
        createConversation(payload: { subject: string; body_text: string; queue_id?: number | null }): Promise<unknown>;
        sendMessage(conversationId: number, payload: { body_text: string; attachment_ids?: number[] }): Promise<unknown>;
        uploadAttachment(conversationId: number, file: File): Promise<unknown>;
        markRead(conversationId: number, upToMessageId: number): Promise<unknown>;
    },

    support: {
        queues(): Promise<{ data: { id: number; name: string }[] }>;
        /**
         * The staff who can be assigned a conversation.
         *
         * Declared here because the inbox and the conversation screen both call it and the
         * implementation has always answered it; without the declaration TypeScript treated
         * `api.support` as a shape that does not contain it, which failed the whole object
         * literal in the client and cascaded onto every other `support` call.
         */
        agents(): Promise<{ data: { id: number; name: string; email: string }[] }>;
        inbox<T = unknown>(params: Record<string, string | number | boolean | null | undefined>): Promise<{ data: T[]; current_page: number; last_page: number; total: number; per_page: number }>;
        conversation(id: number, params: Record<string, string | number | boolean | null | undefined>): Promise<unknown>;
        createConversation(payload: Record<string, string | number | boolean | null | undefined>): Promise<{ data: unknown }>;
        sendMessage(conversationId: number, payload: { body_text: string; attachment_ids?: number[] }): Promise<unknown>;
        sendNote(conversationId: number, payload: { body_text: string }): Promise<unknown>;
        uploadAttachment(conversationId: number, file: File): Promise<unknown>;
        sendMessageWithAttachment(conversationId: number, payload: { body_text: string; attachment_ids: number[] }): Promise<unknown>;
        changePriority(conversationId: number, priority: string): Promise<{ data: unknown }>;
        changeQueue(conversationId: number, payload: { queue_id: number; assignee_user_id?: number | null }): Promise<{ data: unknown }>;
        resolveConversation(conversationId: number): Promise<{ data: unknown }>;
        closeConversation(conversationId: number): Promise<{ data: unknown }>;
        reopenConversation(conversationId: number): Promise<{ data: unknown }>;
        assignConversation(conversationId: number, userId: number | null): Promise<{ data: unknown }>;
        /** Records how far this user has read, so the unread badge clears. */
        markRead(conversationId: number, upToMessageId: number): Promise<unknown>;
        loadMoreMessages(conversationId: number, beforeId: number, perPage: number): Promise<unknown>;
    };

    /**
     * Web Push. The browser holds the subscription; the server only ever stores
     * it encrypted, keyed by the hash of the endpoint.
     */
    push: {
        vapidPublicKey(): Promise<{ public_key: string }>;
        storeSubscription(payload: {
            endpoint: string;
            keys: { p256dh: string; auth: string };
        }): Promise<{ id: number; fingerprint?: string }>;
        destroySubscription(id: number): Promise<{ message: string }>;
        destroyCurrentSubscription(endpoint: string): Promise<{ message: string; deleted: number }>;
        overview(): Promise<PushOverviewPayload>;
        saveVapidKeys(payload: {
            public_key?: string;
            private_key?: string;
            subject?: string;
            confirm?: boolean;
        }): Promise<{
            message: string;
            configured: boolean;
            source: string;
            public_key: string | null;
            subject?: string;
            subject_valid?: boolean;
            requires_confirmation?: boolean;
        }>;
        generateVapidKeys(confirm?: boolean): Promise<{
            message: string;
            configured: boolean;
            source: string;
            public_key: string | null;
            subject?: string;
            subject_valid?: boolean;
            requires_confirmation?: boolean;
        }>;
        purgeFailedDevices(): Promise<{ message: string; deleted: number }>;
    };
}

export const api: ApiClient = {
    health(): Promise<HealthPayload> {
        return request<HealthPayload>('GET', '/api/health');
    },

    get<T>(url: string, options?: { query?: Record<string, string | number | boolean | null | undefined>; headers?: Record<string, string> }): Promise<{ data: T }> {
        return request<{ data: T }>('GET', url, options);
    },

    post<T>(url: string, options?: { body?: unknown; headers?: Record<string, string> }): Promise<{ data: T }> {
        return request<{ data: T }>('POST', url, options);
    },

    auth: {
        /** Resolve the current session. Rejects with 401 when there is none. */
        me(): Promise<UserPayload> {
            return request<UserPayload>('GET', '/api/auth/me');
        },

        login(email: string, password: string, remember: boolean): Promise<LoginPayload> {
            return request<LoginPayload>('POST', '/api/auth/login', {
                body: { email, password, remember },
            });
        },

        logout(): Promise<MessagePayload> {
            return request<MessagePayload>('POST', '/api/auth/logout');
        },

        forgotPassword(email: string): Promise<MessagePayload> {
            return request<MessagePayload>('POST', '/api/auth/forgot-password', {
                body: { email },
            });
        },

        resetPassword(payload: {
            token: string;
            email: string;
            password: string;
            password_confirmation: string;
        }): Promise<MessagePayload> {
            return request<MessagePayload>('POST', '/api/auth/reset-password', { body: payload });
        },
    },

    dashboard(): Promise<DashboardPayload> {
        return request<DashboardPayload>('GET', '/api/dashboard');
    },

    profile: {
        show(): Promise<UserPayload> {
            return request<UserPayload>('GET', '/api/profile');
        },

        update(payload: { name: string }): Promise<UserPayload> {
            return request<UserPayload>('PATCH', '/api/profile', { body: payload });
        },

        updateEmail(payload: { email: string; current_password: string }): Promise<UpdateEmailPayload> {
            return request<UpdateEmailPayload>('PUT', '/api/profile/email', { body: payload });
        },

        updatePassword(payload: {
            current_password: string;
            password: string;
            password_confirmation: string;
        }): Promise<MessagePayload> {
            return request<MessagePayload>('PUT', '/api/profile/password', { body: payload });
        },
    },

    settings(): Promise<SettingsPayload> {
        return request<SettingsPayload>('GET', '/api/settings');
    },

    systemStatus: {
        show(): Promise<SystemStatusPayload> {
            return request<SystemStatusPayload>('GET', '/api/settings/status');
        },

        check(target: 'telegram'): Promise<{ telegram: Record<string, unknown> }> {
            return request<{ telegram: Record<string, unknown> }>('POST', '/api/settings/status/check', {
                body: { target },
            });
        },
    },

    notificationPreferences: {
        show(): Promise<NotificationPreferencesPayload> {
            return request<NotificationPreferencesPayload>('GET', '/api/notifications/preferences');
        },

        update(
            payload: Partial<NotificationPreferencesPayload['preferences']>,
        ): Promise<{ message: string; preferences: NotificationPreferencesPayload['preferences']; telegram_linked: boolean; push_devices: number }> {
            return request('PATCH', '/api/notifications/preferences', { body: payload });
        },
    },

    telegramPersonal: {
        show(): Promise<TelegramPersonalPayload> {
            return request<TelegramPersonalPayload>('GET', '/api/telegram/personal');
        },

        issueCode(): Promise<TelegramBindingCodePayload> {
            return request<TelegramBindingCodePayload>('POST', '/api/telegram/binding-token', { body: {} });
        },

        test(): Promise<{ message: string; dedupe_key: string }> {
            return request<{ message: string; dedupe_key: string }>('POST', '/api/telegram/personal/test', { body: {} });
        },

        unlink(): Promise<{ message: string; removed: number }> {
            return request<{ message: string; removed: number }>('DELETE', '/api/telegram/personal');
        },
    },

    pushDevices: {
        list(): Promise<PushDevicesPayload> {
            return request<PushDevicesPayload>('GET', '/api/push/devices');
        },

        test(id: number, payload: { title?: string; body?: string } = {}): Promise<PushTestResult> {
            return request<PushTestResult>('POST', `/api/push/devices/${id}/test`, { body: payload });
        },

        revoke(id: number): Promise<{ message: string }> {
            return request<{ message: string }>('DELETE', `/api/push/subscriptions/${id}`);
        },
    },

    businessApi: {
        clients: {
            list(params: ListParams & { company_id?: number | null } = {}, signal?: AbortSignal): Promise<ClientListPayload> {
                return request<ClientListPayload>('GET', '/api/clients', { query: params, signal });
            },

            show(id: number): Promise<ClientDetailPayload> {
                return request<ClientDetailPayload>('GET', `/api/clients/${id}`);
            },

            create(payload: Record<string, string | null>): Promise<{ message: string; client: Client }> {
                return request('POST', '/api/clients', { body: payload });
            },

            update(id: number, payload: Record<string, string | null>): Promise<{ message: string; client: Client }> {
                return request('PATCH', `/api/clients/${id}`, { body: payload });
            },

            changeStatus(
                id: number,
                payload: { status: 'active' | 'inactive'; when: 'block' | 'close'; effective_date?: string | null },
            ): Promise<{ message: string; client: Client }> {
                return request('POST', `/api/clients/${id}/status`, { body: payload });
            },

            companyOptions(search?: string): Promise<{ companies: CompanySummary[] }> {
                const isDefault = !search || search.trim() === '';

                return request('GET', '/api/company-options', {
                    query: { search },
                    cacheTtl: isDefault ? 60_000 : 0,
                });
            },
        },

        relationships: {
            link(
                clientId: number,
                payload: {
                    company_id: number;
                    started_on: string;
                    job_title?: string | null;
                    notes?: string | null;
                    resolution: string;
                    parallel_reason?: string | null;
                },
            ): Promise<{ message: string; assignment: Assignment }> {
                return request('POST', `/api/clients/${clientId}/companies`, { body: payload });
            },

            close(
                assignmentId: number,
                payload: { ended_on: string; reason?: string | null },
            ): Promise<{ message: string; assignment: Assignment }> {
                return request('POST', `/api/client-company-assignments/${assignmentId}/close`, { body: payload });
            },

            transfer(
                assignmentId: number,
                payload: {
                    to_company_id: number;
                    effective_on: string;
                    job_title?: string | null;
                    notes?: string | null;
                },
            ): Promise<{ message: string; closed_assignment: Assignment; assignment: Assignment }> {
                return request('POST', `/api/client-company-assignments/${assignmentId}/transfer`, { body: payload });
            },
        },

        affiliations: {
            create(
                clientId: number,
                payload: {
                    social_security_entity_id: number;
                    type: string;
                    started_on?: string | null;
                    arl_risk_class?: number | null;
                    client_company_assignment_id?: number | null;
                    notes?: string | null;
                    replace_current?: boolean;
                    effective_date?: string | null;
                },
            ): Promise<{ message: string; affiliation: Affiliation }> {
                return request('POST', `/api/clients/${clientId}/affiliations`, { body: payload });
            },

            close(
                affiliationId: number,
                payload: { ended_on: string; reason?: string | null },
            ): Promise<{ message: string; affiliation: Affiliation }> {
                return request('POST', `/api/client-affiliations/${affiliationId}/close`, { body: payload });
            },

            changeEntity(
                affiliationId: number,
                payload: {
                    social_security_entity_id: number;
                    type: string;
                    effective_date: string;
                    arl_risk_class?: number | null;
                    notes?: string | null;
                },
            ): Promise<{ message: string; closed_affiliation: Affiliation; affiliation: Affiliation }> {
                return request('POST', `/api/client-affiliations/${affiliationId}/change`, { body: payload });
            },

            // FIX-IMPORT-02: §9.1's bare `SI` — the file asserted an affiliation and did not
            // name the entity. Read and answered separately from `create`/`close`, because an
            // observation is a note about a gap and must never be read as one of the
            // affiliations A03 bills from.
            //
            // `started_on` and `ended_on` are deliberately absent from the resolve payload: the
            // request forbids them. Offering them here would invite the interface to send them and
            // get a 422 explaining a rule the interface had already broken.
            observations(clientId: number): Promise<{ affiliation_observations: AffiliationObservation[] }> {
                return request('GET', `/api/clients/${clientId}/affiliation-observations`);
            },

            resolveObservation(
                clientId: number,
                observationId: number,
                payload: { social_security_entity_id: number; type: string; notes?: string | null },
            ): Promise<{ message: string; affiliation: Affiliation; observation: AffiliationObservation }> {
                return request(
                    'POST',
                    `/api/clients/${clientId}/affiliation-observations/${observationId}/resolve`,
                    { body: payload },
                );
            },
        },

        companies: {
            list(params: ListParams = {}): Promise<CompanyListPayload> {
                return request<CompanyListPayload>('GET', '/api/companies', { query: params });
            },

            show(id: number): Promise<CompanyDetailPayload> {
                return request<CompanyDetailPayload>('GET', `/api/companies/${id}`);
            },

            create(payload: Record<string, string | null>): Promise<{ message: string; company: Company }> {
                return request('POST', '/api/companies', { body: payload });
            },

            update(id: number, payload: Record<string, string | null>): Promise<{ message: string; company: Company }> {
                return request('PATCH', `/api/companies/${id}`, { body: payload });
            },

            changeStatus(
                id: number,
                payload: { status: 'active' | 'inactive'; reason?: string | null },
            ): Promise<{ message: string; company: Company }> {
                return request('POST', `/api/companies/${id}/status`, { body: payload });
            },
        },

        periods: {
            list(params: ListParams = {}): Promise<PeriodListPayload> {
                return request<PeriodListPayload>('GET', '/api/periods', { query: params });
            },

            openPeriods(): Promise<{ current: PeriodSummary | null; open_periods: PeriodSummary[] }> {
                return request('GET', '/api/periods/current');
            },

            current(): Promise<{ current: PeriodSummary | null; open_periods: PeriodSummary[] }> {
                return request('GET', '/api/periods/current');
            },

            show(id: number): Promise<{ period: PeriodSummary }> {
                return request('GET', `/api/periods/${id}`);
            },

            open(month: string): Promise<{ message: string; period: PeriodSummary }> {
                return request('POST', '/api/periods', { body: { period_month: month } });
            },

            close(id: number, reason?: string | null): Promise<{ message: string; period: PeriodSummary }> {
                return request('POST', `/api/periods/${id}/close`, {
                    body: { reason: reason ?? null, confirm: true },
                });
            },

            reopen(id: number, reason: string): Promise<{ message: string; period: PeriodSummary }> {
                return request('POST', `/api/periods/${id}/reopen`, {
                    body: { reason, confirm: true },
                });
            },

            obligations(
                id: number,
                params: ListParams & { client_id?: number | null; company_id?: number | null; settlement_state?: string | null } = {},
            ): Promise<{ items: ObligationSummary[]; pagination: Pagination }> {
                return request('GET', `/api/periods/${id}/obligations`, { query: params });
            },

            previewObligations(id: number): Promise<GenerationPreviewPayload> {
                return request('POST', `/api/periods/${id}/obligations/preview`);
            },

            generateObligations(id: number): Promise<GenerationResultPayload> {
                return request('POST', `/api/periods/${id}/obligations/generate`);
            },
        },

        obligations: {
            adjust(
                id: number,
                payload: { type: string; delta_cop: number; reason: string },
            ): Promise<{ message: string; adjustment: AdjustmentSummary; obligation: ObligationSummary }> {
                return request('POST', `/api/obligations/${id}/adjustments`, { body: payload });
            },

            adjustments(id: number): Promise<AdjustmentListPayload> {
                return request('GET', `/api/obligations/${id}/adjustments`);
            },

            adjustmentVocabulary(): Promise<AdjustmentVocabularyPayload> {
                return request('GET', '/api/obligation-adjustments/vocabulary');
            },

            reverseAdjustment(
                adjustmentId: number,
                reason: string,
            ): Promise<{ message: string; adjustment: AdjustmentSummary }> {
                return request('POST', `/api/obligation-adjustments/${adjustmentId}/reverse`, {
                    body: { reason, confirm: true },
                });
            },
        },

        payments: {
            list(
                params: ListParams & {
                    client_id?: number | null;
                    state?: string | null;
                    method?: string | null;
                    date_from?: string | null;
                    date_to?: string | null;
                    requires_reconciliation?: boolean;
                } = {},
            ): Promise<PaymentListPayload> {
                return request<PaymentListPayload>('GET', '/api/payments', { query: params });
            },

            show(id: number): Promise<{ payment: PaymentSummary }> {
                return request('GET', `/api/payments/${id}`);
            },

            register(payload: {
                client_id: number;
                amount_cop: number;
                received_on: string;
                method: string;
                reference?: string | null;
                notes?: string | null;
                confirm_duplicate?: boolean;
            }): Promise<{ message: string; payment: PaymentSummary }> {
                return request('POST', '/api/payments', { body: payload });
            },

            allocate(
                paymentId: number,
                payload: { obligation_id: number; amount_cop: number },
            ): Promise<{ message: string; allocation: unknown; payment: PaymentSummary }> {
                return request('POST', `/api/payments/${paymentId}/allocations`, { body: payload });
            },

            allocatable(clientId: number): Promise<AllocatableResponse> {
                return request('GET', `/api/payments/clients/${clientId}/allocatable`);
            },

            vocabulary(): Promise<PaymentVocabularyPayload> {
                return request('GET', '/api/payments/vocabulary', { cacheTtl: 5 * 60_000 });
            },

            previewAutoAllocation(paymentId: number): Promise<{ plan: AutoAllocationPlan }> {
                return request('POST', `/api/payments/${paymentId}/auto-allocate/preview`);
            },

            autoAllocate(paymentId: number, payload?: { idempotency_key?: string }): Promise<{
                message: string;
                plan: AutoAllocationPlan;
                payment: PaymentSummary;
            }> {
                return request('POST', `/api/payments/${paymentId}/auto-allocate`, { body: payload });
            },

            reverseAllocation(
                allocationId: number,
                reason: string,
            ): Promise<{
                message: string;
                allocation: { id: number; reversed_at: string | null; reversal_reason: string | null };
                payment: PaymentSummary;
            }> {
                return request('POST', `/api/payment-allocations/${allocationId}/reverse`, {
                    body: { reason, confirm: true },
                });
            },

            void(paymentId: number, reason: string): Promise<{ message: string; payment: PaymentSummary }> {
                return request('POST', `/api/payments/${paymentId}/void`, {
                    body: { reason, confirm: true },
                });
            },
        },

        receivables: {
            list(
                params: ListParams & {
                    as_of?: string | null;
                    client_id?: number | null;
                    company_id?: number | null;
                    settlement_state?: string | null;
                    aging_bucket?: string | null;
                    traffic_light?: string | null;
                    overdue?: boolean;
                    outstanding_only?: boolean;
                    minimum_balance?: number | null;
                    maximum_balance?: number | null;
                } = {},
                signal?: AbortSignal,
            ): Promise<ReceivablesListPayload> {
                return request<ReceivablesListPayload>('GET', '/api/receivables', { query: params, signal });
            },

            clientAccount(id: number, asOf?: string | null): Promise<ClientAccountPayload> {
                return request('GET', `/api/clients/${id}/account`, { query: { as_of: asOf } });
            },

            vocabulary(): Promise<BillingVocabularyPayload> {
                return request<BillingVocabularyPayload>('GET', '/api/receivables/vocabulary', { cacheTtl: 5 * 60_000 });
            },
        },

        billing: {
            cutoffRules(params: ListParams & { scope?: string | null } = {}): Promise<CutoffRuleListPayload> {
                return request('GET', '/api/cutoff-rules', { query: params });
            },

            storeCutoffRule(payload: {
                scope: string;
                client_id?: number | null;
                company_id?: number | null;
                effective_month: string;
                cutoff_day: number;
                month_offset: number;
                notes?: string | null;
            }): Promise<{ message: string; rule: CutoffRuleSummary }> {
                return request('POST', '/api/cutoff-rules', {
                    body: { ...payload, effective_month: comoMesDeVigencia(payload.effective_month) },
                });
            },

            updateCutoffRule(
                id: number,
                payload: { cutoff_day?: number; month_offset?: number; notes?: string | null; effective_month?: string },
            ): Promise<{ message: string; rule: CutoffRuleSummary }> {
                return request('PATCH', `/api/cutoff-rules/${id}`, {
                    body:
                        payload.effective_month === undefined
                            ? payload
                            : { ...payload, effective_month: comoMesDeVigencia(payload.effective_month) },
                });
            },

            rates(params: ListParams & { client_id?: number | null; company_id?: number | null } = {}): Promise<RateListPayload> {
                return request('GET', '/api/rates', { query: params });
            },

            rateHistory(clientId: number, companyId?: number | null): Promise<RateHistoryPayload> {
                return request('GET', `/api/clients/${clientId}/rates`, { query: { company_id: companyId } });
            },

            storeRate(payload: {
                client_id: number;
                company_id: number;
                effective_month: string;
                amount_cop: number;
                notes?: string | null;
            }): Promise<{ message: string; rate: RateSummary }> {
                return request('POST', '/api/rates', { body: payload });
            },

            updateRate(
                id: number,
                payload: { amount_cop?: number; notes?: string | null },
            ): Promise<{ message: string; rate: RateSummary }> {
                return request('PATCH', `/api/rates/${id}`, { body: payload });
            },
        },

        entities: {
            list(params: ListParams & { type?: string | null } = {}): Promise<EntityListPayload> {
                return request<EntityListPayload>('GET', '/api/social-security-entities', { query: params });
            },

            create(payload: Record<string, string | null>): Promise<{
                message: string;
                entity: SocialSecurityEntity;
            }> {
                return request('POST', '/api/social-security-entities', { body: payload });
            },

            update(id: number, payload: Record<string, string | null>): Promise<{
                message: string;
                entity: SocialSecurityEntity;
            }> {
                return request('PATCH', `/api/social-security-entities/${id}`, { body: payload });
            },

            deactivate(id: number): Promise<{ message: string; entity: SocialSecurityEntity }> {
                return request('POST', `/api/social-security-entities/${id}/deactivate`);
            },
        },

        automations: {
            vocabulary(): Promise<AutomationVocabulary> {
                return request<AutomationVocabulary>('GET', '/api/automations/vocabulary');
            },

            list(params: ListParams & { active?: string | null; trigger_type?: string | null } = {}): Promise<
                AutomationRuleListPayload
            > {
                return request<AutomationRuleListPayload>('GET', '/api/automations', { query: params });
            },

            show(id: number): Promise<AutomationRule> {
                return request<AutomationRule>('GET', `/api/automations/${id}`);
            },

            create(payload: AutomationRulePayload): Promise<{ message: string; rule: AutomationRule }> {
                return request('POST', '/api/automations', { body: payload });
            },

            update(id: number, payload: Partial<AutomationRulePayload>): Promise<{
                message: string;
                rule: AutomationRule;
            }> {
                return request('PATCH', `/api/automations/${id}`, { body: payload });
            },

            activate(id: number): Promise<{ message: string; rule: AutomationRule }> {
                return request('POST', `/api/automations/${id}/activate`);
            },

            deactivate(id: number): Promise<{ message: string; rule: AutomationRule }> {
                return request('POST', `/api/automations/${id}/deactivate`);
            },

            runs(id: number, params: ListParams = {}): Promise<AutomationRunListPayload> {
                return request<AutomationRunListPayload>('GET', `/api/automations/${id}/runs`, { query: params });
            },

            validatePreview(payload: {
                trigger_type: string;
                trigger_config: Record<string, unknown>;
                condition_config?: unknown[];
                actions: { action_type: string; config: Record<string, unknown>; position: number }[];
            }): Promise<{ valid: boolean; errors: string[]; warnings: string[]; matched_events?: number }> {
                return request('POST', '/api/automations/validate-preview', { body: payload });
            },
        },

        telegram: {
            list(): Promise<TelegramEndpoint[]> {
                return request<TelegramEndpoint[]>('GET', '/api/telegram/endpoints');
            },

            create(payload: {
                label: string;
                chat_id: string;
                conversation_id?: number | null;
                enabled?: boolean;
                event_preferences?: string[];
            }): Promise<TelegramEndpoint> {
                return request('POST', '/api/telegram/endpoints', { body: payload });
            },

            update(
                id: number,
                payload: {
                    label?: string;
                    conversation_id?: number | null;
                    enabled?: boolean;
                    event_preferences?: string[];
                },
            ): Promise<TelegramEndpoint> {
                return request('PATCH', `/api/telegram/endpoints/${id}`, { body: payload });
            },

            revoke(id: number): Promise<{ message: string }> {
                return request<{ message: string }>('DELETE', `/api/telegram/endpoints/${id}`);
            },

            test(id: number, message?: string): Promise<{ message: string }> {
                return request('POST', `/api/telegram/endpoints/${id}/test`, {
                    body: message === undefined ? {} : { message },
                });
            },

            status(): Promise<TelegramStatusPayload> {
                return request<TelegramStatusPayload>('GET', '/api/telegram/status');
            },

            events(): Promise<{
                events: Record<string, TelegramEventDefinition>;
                available: string[];
                /** Keys an administrative destination may subscribe to. */
                admin_available?: string[];
            }> {
                return request('GET', '/api/telegram/events');
            },

            deliveries(params: { status?: string; dedupe_key?: string; page?: number; per_page?: number } = {}): Promise<{
                data: TelegramDelivery[];
                pagination: Pagination;
            }> {
                return request('GET', '/api/telegram/deliveries', { query: params });
            },

            reconciliations(params: { state?: 'pending' | 'resolved' | 'all'; per_page?: number } = {}): Promise<{
                data: TelegramReconciliation[];
                pagination: Pagination;
            }> {
                return request('GET', '/api/telegram/reconciliations', { query: params });
            },

            resolveReconciliation(
                id: number,
                payload: { outcome: 'effect_confirmed' | 'effect_not_performed' | 'inconclusive'; note: string },
            ): Promise<{ message: string; reconciled_at: string | null; outcome: string | null }> {
                return request('POST', `/api/telegram/reconciliations/${id}/resolve`, { body: payload });
            },

            webhookStatus(): Promise<Record<string, unknown>> {
                return request<Record<string, unknown>>('GET', '/api/telegram/webhook');
            },

            registerWebhook(): Promise<{ message: string; expected_url: string; commands_synced?: boolean }> {
                return request('POST', '/api/telegram/webhook/register', { body: {} });
            },

            rotateWebhookSecret(): Promise<{ message: string; grace_hours?: number }> {
                return request('POST', '/api/telegram/webhook/rotate', { body: {} });
            },

            disableWebhook(): Promise<{ message: string }> {
                return request('DELETE', '/api/telegram/webhook', { body: { confirm: true } });
            },

            saveCredentials(payload: {
                bot_token?: string;
                webhook_secret?: string;
                bot_username?: string;
                verify?: boolean;
            }): Promise<{
                message: string;
                configured: boolean;
                source: string;
                bot_username: string | null;
                verified: { id: number; username: string | null; first_name: string | null } | null;
            }> {
                return request('PUT', '/api/telegram/credentials', { body: payload });
            },
        },

        imports: {
            list(params: ListParams & { status?: string | null } = {}): Promise<ImportListPayload> {
                return request<ImportListPayload>('GET', '/api/imports', { query: params });
            },

            show(id: number): Promise<ImportDetailPayload> {
                return request<ImportDetailPayload>('GET', `/api/imports/${id}`);
            },

            upload(file: File): Promise<{ message: string; data: LegacyImport; previous_import_id?: number }> {
                const body = new FormData();
                body.append('file', file);

                return request('POST', '/api/imports', { body });
            },

            rows(
                id: number,
                params: ListParams & { parse_state?: string | null; company_tax_id?: string | null; sheet?: string | null } = {},
            ): Promise<ImportRowsPayload> {
                return request<ImportRowsPayload>('GET', `/api/imports/${id}/rows`, { query: params });
            },

            issues(
                id: number,
                params: ListParams & { code?: string | null; severity?: string | null; blocking?: boolean; unresolved?: boolean } = {},
            ): Promise<ImportIssuesPayload> {
                return request<ImportIssuesPayload>('GET', `/api/imports/${id}/issues`, { query: params });
            },

            plan(id: number): Promise<ImportPlanPayload> {
                return request<ImportPlanPayload>('GET', `/api/imports/${id}/plan`);
            },

            setRetirementPolicy(id: number, policy: ImportRetirementPolicy): Promise<{ message: string }> {
                return request('PUT', `/api/imports/${id}/interpretation-policy`, {
                    body: { retirement_policy: policy },
                });
            },

            resolveIssue(
                id: number,
                issueId: number,
                resolution: { decision: IssueResolutionDecision; value?: Record<string, unknown> | null; note?: string | null },
            ): Promise<{
                message: string;
                data: {
                    issue: { id: number; fingerprint: string; blocking: boolean; resolved_at: string | null; resolution: Record<string, unknown>; summary: string };
                    reusable_mapping: { type: string; source_key: string; social_security_entity_id: number } | null;
                };
            }> {
                return request('POST', `/api/imports/${id}/issues/${issueId}/resolve`, { body: { resolution } });
            },

            bulkResolve(
                id: number,
                issueIds: number[],
                resolution: { decision: IssueResolutionDecision; value?: Record<string, unknown> | null; note?: string | null },
            ): Promise<{
                message: string;
                resolved: number;
                resolved_ids: number[];
                refused: { id: number; code: string | null; message: string; code_reason: string }[];
            }> {
                return request('POST', `/api/imports/${id}/issues/bulk-resolve`, {
                    body: { issue_ids: issueIds, resolution },
                });
            },

            rebuildPlan(id: number): Promise<{ message: string }> {
                return request('POST', `/api/imports/${id}/rebuild-plan`);
            },

            apply(
                id: number,
                identity: { plan_revision: number; plan_digest: string },
            ): Promise<{ message: string; data: LegacyImportDetail }> {
                return request('POST', `/api/imports/${id}/apply`, { body: identity });
            },

            /**
             * FIX-EXPORT-IMPORT-03 Block B.
             *
             * Discards a batch's analysis and deletes its private copy of the file. The server owns
             * the state machine: it refuses anything outside `ImportLifecycle::ALLOWED` with a 409,
             * deletes the file through `ImportFileStore`, and takes the row lock so a queued parse
             * cannot revive the batch afterwards.
             *
             * The endpoint and this wrapper already existed; Block B only had to be **reachable**,
             * from a screen with a confirmation.
             */
            cancel(id: number): Promise<{ message: string }> {
                return request('POST', `/api/imports/${id}/cancel`);
            },
        },
    },

    /**
     * The client's own support conversations.
     *
     * Separate endpoints from the staff ones on purpose: the staff routes are
     * guarded by permissions a client does not hold, so the portal screens have
     * to use these rather than the staff client.
     */
    portal: {
        inbox<T = unknown>(params: Record<string, string | number | boolean | null | undefined> = {}): Promise<{
            data: T[];
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        }> {
            return request('GET', '/api/portal/support/conversations', { query: params });
        },

        conversation(id: number, params: Record<string, string | number | boolean | null | undefined> = {}): Promise<{ data: unknown }> {
            return request('GET', `/api/portal/support/conversations/${id}`, { query: params });
        },

        createConversation(payload: {
            subject: string;
            body_text: string;
            queue_id?: number | null;
        }): Promise<{ data: unknown }> {
            return request('POST', '/api/portal/support/conversations', { body: payload });
        },

        sendMessage(conversationId: number, payload: { body_text: string; attachment_ids?: number[] }): Promise<{
            data: unknown;
        }> {
            return request('POST', `/api/portal/support/conversations/${conversationId}/messages`, {
                body: payload,
            });
        },

        uploadAttachment(conversationId: number, file: File): Promise<{ data: unknown }> {
            const form = new FormData();
            form.append('file', file);

            return request('POST', `/api/portal/support/conversations/${conversationId}/attachments`, {
                body: form,
            });
        },

        markRead(conversationId: number, upToMessageId: number): Promise<{ data: unknown }> {
            return request('POST', `/api/portal/support/conversations/${conversationId}/read`, {
                body: { up_to_message_id: upToMessageId },
            });
        },
    },

    support: {
        /**
         * The active support queues.
         *
         * The controller answers with a bare array, while an older client
         * expected `{ data }`. The union is deliberate: both shapes are accepted
         * so a dropdown is never empty because of an envelope mismatch.
         */
        async queues(): Promise<{ data: { id: number; name: string }[] }> {
            const response = await request<{ id: number; name: string }[] | { data: { id: number; name: string }[] }>(
                'GET',
                '/api/support/queues',
                { cacheTtl: 60_000 },
            );

            // The controller answers with a bare array. Normalise here so every
            // caller gets one shape; the union keeps an older envelope working.
            return Array.isArray(response) ? { data: response } : response;
        },


        inbox<T = unknown>(params: Record<string, string | number | boolean | null | undefined> = {}): Promise<{ data: T[]; current_page: number; last_page: number; total: number; per_page: number }> {
            return request('GET', '/api/support/inbox', { query: params });
        },

        conversation(id: number, params: Record<string, string | number | boolean | null | undefined> = {}): Promise<{ data: unknown }> {
            return request('GET', `/api/support/conversations/${id}`, { query: params });
        },

        createConversation(payload: Record<string, string | number | boolean | null | undefined>): Promise<{ data: unknown }> {
            return request('POST', '/api/support/conversations', { body: payload });
        },

        sendMessage(conversationId: number, payload: { body_text: string; attachment_ids?: number[] }): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/messages`, { body: payload });
        },

        sendNote(conversationId: number, payload: { body_text: string }): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/notes`, { body: payload });
        },

        /**
         * Record how far this user has read.
         *
         * The staff screen called `api.support.markRead` and the method did not exist, so the
         * transcript could never clear its unread marker. The endpoint has always existed
         * (`POST /api/support/conversations/{id}/read`); this is the declaration of it.
         */
        markRead(conversationId: number, upToMessageId: number): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/read`, {
                body: { up_to_message_id: upToMessageId },
            });
        },

        /**
         * Active staff, for the assignment dropdown.
         *
         * Both support screens used to call `api.get('/users', …)`. No such route exists, the
         * SPA catch-all answered it with `index.html`, and the browser reported
         * `Unexpected token '<' … is not valid JSON`. This is the endpoint that answers the
         * question they were actually asking.
         */
        agents(): Promise<{ data: { id: number; name: string; email: string }[] }> {
            return request('GET', '/api/support/agents', { cacheTtl: 60_000 });
        },

        uploadAttachment(conversationId: number, file: File): Promise<{ data: unknown }> {
            const formData = new FormData();
            formData.append('file', file);
            return request('POST', `/api/support/conversations/${conversationId}/attachments`, { body: formData });
        },

        sendMessageWithAttachment(conversationId: number, payload: { body_text: string; attachment_ids: number[] }): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/messages`, { body: payload });
        },

        changePriority(conversationId: number, priority: string): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/priority`, { body: { priority } });
        },

        changeQueue(conversationId: number, payload: { queue_id: number; assignee_user_id?: number | null }): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/queue`, { body: payload });
        },

        resolveConversation(conversationId: number): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/resolve`);
        },

        closeConversation(conversationId: number): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/close`);
        },

        reopenConversation(conversationId: number): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/reopen`);
        },

        assignConversation(conversationId: number, userId: number | null): Promise<{ data: unknown }> {
            return request('POST', `/api/support/conversations/${conversationId}/assign`, { body: { user_id: userId } });
        },

        loadMoreMessages<T = unknown>(conversationId: number, beforeId: number, perPage: number = 50): Promise<{ data: { messages: T[] } }> {
            return request('GET', `/api/support/conversations/${conversationId}`, { query: { before_id: beforeId, per_page: perPage } });
        },
    },

    push: {
        vapidPublicKey(): Promise<{ public_key: string }> {
            return request<{ public_key: string }>('GET', '/api/push/vapid-public-key');
        },

        storeSubscription(payload: {
            endpoint: string;
            keys: { p256dh: string; auth: string };
        }): Promise<{ id: number; fingerprint?: string }> {
            return request<{ id: number; fingerprint?: string }>('POST', '/api/push/subscriptions', { body: payload });
        },

        destroySubscription(id: number): Promise<{ message: string }> {
            return request<{ message: string }>('DELETE', `/api/push/subscriptions/${id}`);
        },

        destroyCurrentSubscription(endpoint: string): Promise<{ message: string; deleted: number }> {
            return request<{ message: string; deleted: number }>('DELETE', '/api/push/subscriptions/current', {
                body: { endpoint },
            });
        },

        overview(): Promise<PushOverviewPayload> {
            return request<PushOverviewPayload>('GET', '/api/push/overview');
        },

        saveVapidKeys(payload: {
            public_key?: string;
            private_key?: string;
            subject?: string;
            confirm?: boolean;
        }): Promise<{
            message: string;
            configured: boolean;
            source: string;
            public_key: string | null;
            subject?: string;
            subject_valid?: boolean;
            requires_confirmation?: boolean;
        }> {
            return request('PUT', '/api/push/vapid-keys', { body: payload });
        },

        generateVapidKeys(confirm = false): Promise<{
            message: string;
            configured: boolean;
            source: string;
            public_key: string | null;
            subject?: string;
            subject_valid?: boolean;
            requires_confirmation?: boolean;
        }> {
            return request('POST', '/api/push/vapid-keys/generate', { body: { confirm } });
        },

        purgeFailedDevices(): Promise<{ message: string; deleted: number }> {
            return request<{ message: string; deleted: number }>('DELETE', '/api/push/devices/failed');
        },
    },
} as const satisfies ApiClient;

/** Re-exported so components do not need to know where the user type lives. */
export type { AuthUser };

/** Business API surface for A02-A05 compatibility */
export const businessApi = api.businessApi;

/** Re-export ListParams for use in other files */
export interface ListParams {
    search?: string;
    status?: string;
    per_page?: number;
    page?: number;
    [key: string]: string | number | boolean | null | undefined;
}