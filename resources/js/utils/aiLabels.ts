/**
 * Human-readable Spanish labels for AI tools and write-proposal arguments.
 *
 * Non-technical office users should see "Crear tarea operativa" and
 * "Fecha límite: 15 dic 2026" instead of raw snake_case identifiers and JSON.
 * Technical names stay available inside a collapsible audit block.
 */

const TOOL_LABELS: Record<string, string> = {
    search_clients: 'Buscar clientes',
    client_summary: 'Resumen de clientes',
    client_detail: 'Ficha del cliente',
    search_companies: 'Buscar empresas',
    company_summary: 'Resumen de empresas',
    receivables_summary: 'Consultar cartera',
    get_receivables_summary: 'Consultar cartera',
    client_account: 'Consultar cuenta del cliente',
    payment_summary: 'Consultar pagos',
    period_summary: 'Consultar periodos',
    planilla_summary: 'Consultar planillas',
    list_tasks: 'Consultar tareas',
    list_novelties: 'Consultar novedades',
    create_operational_task: 'Crear tarea operativa',
    create_task: 'Crear tarea operativa',
    create_novelty: 'Registrar novedad',
    create_automation_rule: 'Crear regla de automatización',
    create_report: 'Generar reporte',
    report_preview: 'Vista previa de reporte',
    create_document: 'Generar documento',
    generate_document: 'Generar documento',
    read_document: 'Leer documento adjunto',
    analyze_table: 'Analizar tabla adjunta',
    team_directory: 'Consultar directorio del equipo',
    web_search: 'Buscar en internet',
    web_fetch: 'Leer página web',
    discover_capabilities: 'Revisar herramientas disponibles',
};

const FIELD_LABELS: Record<string, string> = {
    title: 'Título',
    name: 'Nombre',
    description: 'Descripción',
    details: 'Detalle',
    notes: 'Notas',
    client_id: 'Cliente (ID)',
    client_name: 'Cliente',
    company_id: 'Empresa (ID)',
    company_name: 'Empresa',
    assigned_to: 'Responsable (ID)',
    assignee_name: 'Responsable',
    priority: 'Prioridad',
    category: 'Categoría',
    due_on: 'Fecha límite',
    occurred_on: 'Fecha del evento',
    reminder_at: 'Recordatorio',
    amount_cop: 'Valor (COP)',
    format: 'Formato',
    filename: 'Nombre de archivo',
    trigger_type: 'Disparador',
    status: 'Estado',
    reason: 'Motivo',
};

const PRIORITY_LABELS: Record<string, string> = {
    low: 'Baja',
    normal: 'Normal',
    high: 'Alta',
    urgent: 'Urgente',
};

export function humanizeToolName(tool: string): string {
    if (TOOL_LABELS[tool]) {
        return TOOL_LABELS[tool];
    }

    const cleaned = tool.replace(/[_-]+/g, ' ').trim();

    return cleaned ? cleaned.charAt(0).toUpperCase() + cleaned.slice(1) : 'Acción del asistente';
}

export function humanizeFieldName(key: string): string {
    if (FIELD_LABELS[key]) {
        return FIELD_LABELS[key];
    }

    const cleaned = key.replace(/[_-]+/g, ' ').trim();

    return cleaned ? cleaned.charAt(0).toUpperCase() + cleaned.slice(1) : key;
}

export function formatProposalFieldValue(key: string, value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    if (typeof value === 'boolean') {
        return value ? 'Sí' : 'No';
    }

    if (typeof value === 'number') {
        if (key.endsWith('_cop') || key === 'amount') {
            return `$${Math.trunc(value).toLocaleString('es-CO')}`;
        }

        return value.toLocaleString('es-CO');
    }

    if (typeof value === 'string') {
        if (key === 'priority' && PRIORITY_LABELS[value]) {
            return PRIORITY_LABELS[value];
        }

        return value;
    }

    if (Array.isArray(value)) {
        return value.map((item) => (typeof item === 'object' ? JSON.stringify(item) : String(item))).join(', ');
    }

    return JSON.stringify(value);
}

export function proposalEntries(args: Record<string, unknown> | null | undefined): { key: string; label: string; value: string }[] {
    if (!args || typeof args !== 'object') {
        return [];
    }

    return Object.entries(args)
        .filter(([, value]) => value !== null && value !== undefined && value !== '')
        .map(([key, value]) => ({
            key,
            label: humanizeFieldName(key),
            value: formatProposalFieldValue(key, value),
        }));
}
