import { request } from '@/services/http';

export interface SamuelCatalogItem {
    id: string;
    code: string | null;
    label: string;
    parent_id: string | null;
    payload: Record<string, unknown> | null;
}

export interface SamuelSyncLogItem {
    id: number;
    operation: string;
    endpoint: string;
    http_method: string;
    status: 'success' | 'failed' | 'blocked' | string;
    http_status: number | null;
    latency_ms: number | null;
    error_message: string | null;
    user_name: string | null;
    created_at: string | null;
}

export interface SamuelOverviewPayload {
    connection: {
        configured: boolean;
        source: 'database' | 'environment' | 'missing' | string;
        base_url: string;
        username_masked: string | null;
        aliada_id: number | null;
    };
    catalogs: {
        total_items: number;
        last_synced_at: string | null;
        counts: Record<string, number>;
    };
    mappings: {
        by_type: Record<string, number>;
        total: number;
    };
    portfolio: {
        active_clients: number;
        clients_with_pila_profile: number;
        clients_linked_to_samuel: number;
    };
    recent_logs: SamuelSyncLogItem[];
}

export interface SamuelReadinessResult {
    mode: string;
    ready: boolean;
    completion_pct: number;
    missing: { field: string; label: string; section: string }[];
    warnings: { field: string; message: string }[];
    sanitized_preview: Record<string, string | number | null>;
}

export interface SamuelLookupPayload {
    query: {
        document_number: string;
        document_type: string;
        include_bdua: boolean;
    };
    match_state: 'both' | 'dh_only' | 'samuel_only' | 'none';
    samuel_connected: boolean;
    samuel_error: string | null;
    local: {
        id: number;
        document_type: string;
        document_number: string;
        full_name: string;
        first_names: string;
        last_names: string;
        email: string | null;
        phone: string | null;
        address: string | null;
        city: string | null;
        department: string | null;
        status: string;
        samuel_mapping: { id: number; samuel_id: string; last_synced_at: string | null } | null;
        pila_profile: Record<string, unknown> | null;
        active_companies: {
            assignment_id: number;
            company_id: number;
            company_name: string | null;
            started_on: string | null;
            job_title: string | null;
        }[];
        active_affiliations: {
            id: number;
            type: string;
            entity_id: number;
            entity_name: string | null;
            arl_risk_class: number | null;
            started_on: string | null;
        }[];
    } | null;
    samuel: {
        status: string;
        summary: Record<string, unknown>;
        documents: Record<string, unknown>[];
        document_slots?: {
            uploaded_count: number;
            total_slots: number;
            missing_files_count?: number;
            slots: { cc: boolean; eps: boolean; arl: boolean; ccf: boolean; afp: boolean };
            declared_slots?: { cc: boolean; eps: boolean; arl: boolean; ccf: boolean; afp: boolean };
            preview_urls?: Record<string, string | null>;
            arl_sent: boolean;
        };
        receipts_count: number;
        latest_receipts: Record<string, unknown>[];
    } | null;
    diff: { field: string; label: string; local: string | null; samuel: string | null }[];
    readiness: SamuelReadinessResult | null;
    bdua: Record<string, unknown> | null;
    subtipos_sugeridos: Record<string, unknown>[];
}

export interface SamuelClientQueueItem {
    id: number;
    document_type: string;
    document_number: string;
    full_name: string;
    phone: string | null;
    company_name: string | null;
    linked: boolean;
    samuel_id: string | null;
    last_synced_at: string | null;
    ready: boolean;
    completion_pct: number;
    missing_count: number;
    warnings_count: number;
}

export interface SamuelAlignmentPayload {
    message: string;
    alignment: {
        duration_ms: number;
        samuel_affiliates_scanned: { active: number; pre: number; retired: number; unique_docs: number };
        clients_total: number;
        clients_matched: number;
        clients_created?: number;
        clients_profiles_enriched: number;
        dh_only_clients: number;
        samuel_only_docs: number;
        companies_matched: number;
        companies_created?: number;
        entities_matched: number;
        assignments_synced?: number;
        affiliations_synced?: number;
        operations?: {
            periods_created: number;
            obligations_created: number;
            payments_synced: number;
            payments_voided: number;
            allocations_created: number;
            pending_obligations_created: number;
            planillas_synced: number;
            receipts_scanned: number;
            planillas_scanned: number;
        };
    };
}

export interface SamuelConnectionTestPayload {
    ok: boolean;
    latency_ms: number;
    session: {
        aliada_id: number;
        login_id: number;
        usuario: string;
        nombre_completo: string;
        empresa_aliada: string;
        codigo_aliada: string;
        tipo_usuario: string;
    };
    aliado: {
        razon_social: string | null;
        nombre_comercial: string | null;
        codigo: string | null;
        requiere_confirmacion_pago: boolean;
        imprime_periodo: string | null;
        valor_afiliacion_fijo: number | null;
        valor_administracion: number | null;
        prefijo_recibo: string | null;
        ano_parametro: string | null;
    };
}

export interface SamuelMappingRow {
    id: number;
    local_type: string;
    local_id: number;
    samuel_entity: string;
    samuel_id: string;
    samuel_code: string | null;
    samuel_label: string | null;
    last_synced_at: string | null;
}

export interface SamuelMappingsPayload {
    mappings: SamuelMappingRow[];
    local_companies: { id: number; name: string; tax_id: string | null }[];
    local_entities: { id: number; type: string; name: string; code: string | null }[];
}

export interface SamuelClientDocumentOption {
    id: number;
    title: string;
    original_name: string;
    type_name: string | null;
    mime_type: string | null;
    size_bytes: number;
    created_at: string | null;
}

export const samuelApi = {
    overview(): Promise<SamuelOverviewPayload> {
        return request<SamuelOverviewPayload>('GET', '/api/samuel/overview');
    },

    catalogs(names: string[] = []): Promise<{
        catalogs: Record<string, SamuelCatalogItem[]>;
        summary: SamuelOverviewPayload['catalogs'];
    }> {
        return request('GET', '/api/samuel/catalogs', {
            query: names.length > 0 ? { names: names.join(',') } : undefined,
        });
    },

    cities(departmentCode: string): Promise<{
        department_code: string;
        cities: { external_id: string; code: string | null; label: string }[];
    }> {
        return request('GET', `/api/samuel/catalogs/cities/${encodeURIComponent(departmentCode)}`);
    },

    lookup(payload: {
        document_number: string;
        document_type?: string;
        include_bdua?: boolean;
    }): Promise<SamuelLookupPayload> {
        return request<SamuelLookupPayload>('POST', '/api/samuel/lookup', { body: payload });
    },

    align(options?: {
        include_retired?: boolean;
        sync_operations?: boolean;
        days_back?: number;
    }): Promise<SamuelAlignmentPayload> {
        return request<SamuelAlignmentPayload>('POST', '/api/samuel/align', {
            body: {
                include_retired: options?.include_retired ?? true,
                sync_operations: options?.sync_operations ?? true,
                days_back: options?.days_back ?? 90,
            },
        });
    },

    clientQueue(
        params?: { search?: string; filter?: string; limit?: number },
        signal?: AbortSignal,
    ): Promise<{ clients: SamuelClientQueueItem[]; total_matching?: number }> {
        return request('GET', '/api/samuel/clients', {
            query: { search: params?.search, filter: params?.filter, limit: params?.limit },
            signal,
        });
    },

    registerClient(payload: Record<string, unknown>): Promise<{
        message: string;
        client: { id: number; document_type: string; document_number: string; full_name: string };
        affiliation?: Record<string, unknown> | null;
    }> {
        return request('POST', '/api/samuel/clients/register', { body: payload });
    },

    localDocumentPreviewUrl(clientId: number, documentId: number): string {
        return `/api/samuel/clients/${clientId}/documents/${documentId}/preview`;
    },

    samuelDocumentPreviewUrl(documentNumber: string, slot: 'cc' | 'eps' | 'arl' | 'ccf' | 'afp' | 'docu'): string {
        return `/api/samuel/documents/${encodeURIComponent(documentNumber)}/${slot}/preview`;
    },

    showClientProfile(clientId: number): Promise<{
        client: Record<string, unknown>;
        profile: Record<string, unknown> | null;
        mapping: Record<string, unknown> | null;
        readiness: { affiliation: SamuelReadinessResult; pre_affiliation: SamuelReadinessResult };
    }> {
        return request('GET', `/api/samuel/clients/${clientId}/profile`);
    },

    updateClientProfile(
        clientId: number,
        payload: Record<string, unknown>,
    ): Promise<{
        message: string;
        profile: Record<string, unknown>;
        readiness: { affiliation: SamuelReadinessResult; pre_affiliation: SamuelReadinessResult };
    }> {
        return request('PUT', `/api/samuel/clients/${clientId}/profile`, { body: payload });
    },

    importClient(summary: Record<string, unknown>): Promise<{
        message: string;
        client: { id: number; document_type: string; document_number: string; full_name: string };
    }> {
        return request('POST', '/api/samuel/clients/import', { body: { summary } });
    },

    // Fase 2: Afiliaciones, Documentos, ARL, Inactivación
    calculateAffiliation(
        clientId: number,
        payload: Record<string, unknown> = {},
    ): Promise<{ quote: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/calculate`, { body: payload });
    },

    submitPreAffiliation(
        clientId: number,
        payload: Record<string, unknown>,
    ): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/pre-affiliate`, { body: payload });
    },

    submitAffiliation(
        clientId: number,
        payload: Record<string, unknown>,
    ): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/affiliate`, { body: payload });
    },

    clientDocuments(clientId: number): Promise<{ documents: SamuelClientDocumentOption[] }> {
        return request('GET', `/api/samuel/clients/${clientId}/documents`);
    },

    uploadDocuments(
        clientId: number,
        payload: Record<string, unknown>,
    ): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/documents`, { body: payload });
    },

    enrollArl(clientId: number): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/arl/enroll`, {
            body: { confirmed: true },
        });
    },

    arlCertificate(clientId: number): Promise<{ data: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/arl/certificate`);
    },

    deactivateAffiliate(
        clientId: number,
        observation: string,
    ): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', `/api/samuel/clients/${clientId}/deactivate`, {
            body: { confirmed: true, observation },
        });
    },

    // Fase 3: Recaudo
    pendingPayments(payload: {
        document_number: string;
        period: string;
        document_type_id?: string;
    }): Promise<{ response: boolean; rows: Record<string, unknown>[] }> {
        return request('POST', '/api/samuel/payments/pending', { body: payload });
    },

    liquidatePayment(payload: Record<string, unknown>): Promise<{ liquidation: Record<string, unknown> }> {
        return request('POST', '/api/samuel/payments/liquidate', { body: payload });
    },

    generateReceipt(payload: Record<string, unknown>): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/payments/receipt', { body: payload });
    },

    pendingConfirmations(params?: {
        fecha_inicial?: string;
        fecha_final?: string;
    }): Promise<{ receipts: Record<string, unknown>[] }> {
        return request('GET', '/api/samuel/payments/confirmations', { query: params });
    },

    confirmReceipt(payload: {
        confirmed: boolean;
        receipt_number: string;
        observation?: string;
    }): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/payments/confirm', { body: payload });
    },

    voidReceipt(payload: Record<string, unknown>): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/payments/void', { body: payload });
    },

    // Fase 4: Planillas PILA
    eligiblePlanillaAffiliates(payload: {
        empresa_planilla_id: number;
        period: string;
        opcion: string;
    }): Promise<{ affiliates: Record<string, unknown>[]; options: Record<string, string> }> {
        return request('POST', '/api/samuel/planillas/eligible', { body: payload });
    },

    listPlanillas(estado: 'P' | 'A' = 'P'): Promise<{ estado: string; planillas: Record<string, unknown>[] }> {
        return request('GET', '/api/samuel/planillas', { query: { estado } });
    },

    planillaItems(fileName: string): Promise<{ file_name: string; items: Record<string, unknown>[] }> {
        return request('GET', '/api/samuel/planillas/items', { query: { file_name: fileName } });
    },

    generatePlanilla(payload: {
        confirmed: boolean;
        variant?: string;
        payload: Record<string, unknown>;
    }): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/planillas/generate', { body: payload });
    },

    validatePlanillaOperator(payload: {
        confirmed: boolean;
        operator: 'arus' | 'simple';
        payload: Record<string, unknown>;
    }): Promise<{ data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/planillas/validate', { body: payload });
    },

    reportPlanilla(payload: {
        confirmed: boolean;
        payload: Record<string, unknown>;
    }): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/planillas/report', { body: payload });
    },

    recordPlanillaTransfer(payload: {
        confirmed: boolean;
        idplanilla: string;
        idtranferencia: string;
        numeroplanilla?: string;
        nit?: string;
        totales?: number;
        pse?: string;
        local_sheet_id?: number | null;
    }): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/planillas/transfer', { body: payload });
    },

    deletePlanilla(fileName: string, rpdedIds: string[] = []): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('DELETE', '/api/samuel/planillas', {
            body: {
                confirmed: true,
                file_name: fileName,
                rpded_ids: rpdedIds.length > 0 ? rpdedIds : undefined,
            },
        });
    },

    // Fase 5: Morosos e Incapacidades
    delinquentAffiliates(period: string): Promise<{ period: string; affiliates: Record<string, unknown>[] }> {
        return request('GET', '/api/samuel/operations/delinquent', { query: { period } });
    },

    searchCie10(term: string): Promise<{ items: Record<string, unknown>[] }> {
        return request('GET', '/api/samuel/operations/cie10', { query: { term } });
    },

    listIncapacities(params?: {
        status?: string;
        document_number?: string;
    }): Promise<{ incapacities: Record<string, unknown>[] }> {
        return request('GET', '/api/samuel/operations/incapacities', { query: params });
    },

    submitIncapacity(payload: Record<string, unknown>): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/operations/incapacities', { body: payload });
    },

    updateIncapacityStatus(payload: Record<string, unknown>): Promise<{ message: string; data: Record<string, unknown> }> {
        return request('POST', '/api/samuel/operations/incapacities/status', { body: payload });
    },

    // Admin / Settings / Mappings
    updateSettings(payload: {
        base_url?: string;
        username?: string;
        password?: string;
        aliada_id?: number | null;
    }): Promise<{ message: string; connection: SamuelOverviewPayload['connection'] }> {
        return request('PUT', '/api/samuel/settings', { body: payload });
    },

    testConnection(): Promise<SamuelConnectionTestPayload> {
        return request<SamuelConnectionTestPayload>('POST', '/api/samuel/connection/test');
    },

    syncCatalogs(): Promise<{
        message: string;
        sync: { synced_at: string; total_items: number; catalogs: Record<string, number>; errors: Record<string, string> };
    }> {
        return request('POST', '/api/samuel/catalogs/sync');
    },

    mappings(): Promise<SamuelMappingsPayload> {
        return request<SamuelMappingsPayload>('GET', '/api/samuel/mappings');
    },

    upsertMapping(payload: {
        local_type: 'client' | 'company' | 'social_security_entity';
        local_id: number;
        samuel_entity: string;
        samuel_id: string;
        samuel_code?: string | null;
        samuel_label?: string | null;
    }): Promise<{ message: string; mapping: SamuelMappingRow }> {
        return request('PUT', '/api/samuel/mappings', { body: payload });
    },

    deleteMapping(id: number): Promise<{ message: string }> {
        return request('DELETE', `/api/samuel/mappings/${id}`);
    },

    logs(): Promise<{ logs: SamuelSyncLogItem[] }> {
        return request('GET', '/api/samuel/logs');
    },
};
