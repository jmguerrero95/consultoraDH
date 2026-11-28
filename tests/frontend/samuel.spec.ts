import type * as VueRouter from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import SamuelContextualHelp from '@/components/samuel/SamuelContextualHelp.vue';
import SamuelHubPage from '@/pages/samuel/SamuelHubPage.vue';
import { useAuthStore } from '@/stores/auth';

vi.mock('vue-router', async (importOriginal) => {
    const actual = await importOriginal<typeof VueRouter>();

    return {
        ...actual,
        useRoute: () => ({ query: {} }),
    };
});

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('Módulo Seguridad Social (Samuel)', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        const auth = useAuthStore();
        auth.user = {
            id: 1,
            name: 'Operador QA',
            email: 'qa@example.test',
            status: 'active',
            account_type: 'staff',
            client_id: null,
            roles: ['Super Admin'],
            permissions: ['samuel.view', 'samuel.operate', 'samuel.manage', 'ai.use'],
        } as unknown as typeof auth.user;
    });

    it('mantiene la ayuda IA contextual cerrada por defecto y la despliega al hacer clic', async () => {
        const wrapper = mount(SamuelContextualHelp, {
            props: { section: 'consulta' },
            global: { stubs: { RouterLink: true } },
        });

        expect(wrapper.find('#samuel-contextual-help-panel').exists()).toBe(false);
        expect(wrapper.text()).toContain('¿Necesitas ayuda?');

        await wrapper.find('button').trigger('click');

        expect(wrapper.find('#samuel-contextual-help-panel').exists()).toBe(true);
        expect(wrapper.text()).toContain('Consulta 360°');
        expect(wrapper.text()).toContain('Reglas clave');
    });

    it('carga el hub nativo, consulta 360° y permite importar desde Samuel o registrar un cliente nuevo en flujo unificado', async () => {
        let lookupMode: 'samuel_only' | 'none' = 'samuel_only';

        const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
            const url = String(input);

            if (url.includes('/api/samuel/overview')) {
                return jsonResponse({
                    connection: {
                        configured: true,
                        source: 'database',
                        base_url: 'http://64.79.71.234/Samuel/',
                        username_masked: 'LG*******EZ',
                        aliada_id: 42,
                    },
                    catalogs: { total_items: 150, last_synced_at: null, counts: { plans: 6 } },
                    mappings: { by_type: { client: 3 }, total: 3 },
                    portfolio: {
                        active_clients: 20,
                        clients_with_pila_profile: 5,
                        clients_linked_to_samuel: 3,
                    },
                    recent_logs: [],
                });
            }

            if (url.includes('/api/samuel/catalogs')) {
                return jsonResponse({
                    catalogs: {
                        plans: [{ id: '74', code: 'P74', label: 'PLAN INTEGRAL', parent_id: null, payload: null }],
                        departments: [{ id: '11', code: '11', label: 'BOGOTA', parent_id: null, payload: null }],
                    },
                    summary: { total_items: 150, last_synced_at: null, counts: { plans: 1 } },
                });
            }

            if (url.includes('/api/samuel/clients?')) {
                return jsonResponse({ clients: [] });
            }

            if (url.includes('/api/samuel/lookup')) {
                if (lookupMode === 'none') {
                    return jsonResponse({
                        query: { document_number: '9999888877', document_type: 'CC', include_bdua: false },
                        match_state: 'none',
                        samuel_connected: true,
                        samuel_error: null,
                        local: null,
                        samuel: null,
                        diff: [],
                        readiness: null,
                        bdua: null,
                        subtipos_sugeridos: [],
                    });
                }

                return jsonResponse({
                    query: { document_number: '1000200300', document_type: 'CC', include_bdua: false },
                    match_state: 'samuel_only',
                    samuel_connected: true,
                    samuel_error: null,
                    local: null,
                    samuel: {
                        status: 'AFILIADO',
                        summary: {
                            samuel_afda_id: '55501',
                            full_name: 'CARLOS RUIZ',
                            document_number: '1000200300',
                            first_name: 'CARLOS',
                            first_last_name: 'RUIZ',
                            ibc_cop: 1750905,
                        },
                        documents: [],
                        document_slots: {
                            uploaded_count: 1,
                            total_slots: 5,
                            slots: { cc: true, eps: false, arl: false, ccf: false, afp: false },
                            preview_urls: {
                                cc: '/api/samuel/documents/1000200300/cc/preview',
                                eps: null,
                                arl: null,
                                ccf: null,
                                afp: null,
                            },
                            arl_sent: false,
                        },
                        receipts_count: 2,
                        latest_receipts: [],
                    },
                    diff: [],
                    readiness: null,
                    bdua: null,
                    subtipos_sugeridos: [],
                });
            }

            return jsonResponse({});
        });

        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(SamuelHubPage, {
            global: { stubs: { RouterLink: true } },
        });

        await flushPromises();

        // Native header — no raw "Conectado (API Directa)" plumbing clutter
        expect(wrapper.text()).toContain('Seguridad Social');
        expect(wrapper.text()).not.toContain('API Directa');
        expect(wrapper.findAll('.cdh-tab').length).toBeGreaterThanOrEqual(6);

        await wrapper.find('#samuel-doc-number').setValue('1000200300');
        await wrapper.find('form').trigger('submit.prevent');
        await flushPromises();

        expect(wrapper.text()).toContain('Existe en Samuel (AFILIADO)');
        expect(wrapper.text()).toContain('Importar a Consultora DH');
        expect(wrapper.text()).toContain('Documentos PDF');

        // When document does not exist in either platform, show unified registration wizard inline
        lookupMode = 'none';
        await wrapper.find('#samuel-doc-number').setValue('9999888877');
        await wrapper.find('form').trigger('submit.prevent');
        await flushPromises();

        expect(wrapper.text()).toContain('Registro completo e ingreso a Seguridad Social');
        expect(wrapper.text()).toContain('1. Identidad');
    });
});
