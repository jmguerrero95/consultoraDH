import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory } from 'vue-router';

import UserMenu from '@/components/layout/UserMenu.vue';
import ClientDetailPage from '@/pages/clients/ClientDetailPage.vue';
import DocumentosPage from '@/pages/documentos/DocumentosPage.vue';
import PeriodListPage from '@/pages/periods/PeriodListPage.vue';
import BillingSettingsPage from '@/pages/settings/BillingSettingsPage.vue';
import type * as A05Module from '@/services/a05';
import type * as ApiModule from '@/services/api';
import { createAppRouter } from '@/router';
import { useAuthStore } from '@/stores/auth';

const mocks = vi.hoisted(() => ({
    clientShow: vi.fn(),
    clientUpdateRequests: vi.fn(),
    periodsList: vi.fn(),
    cutoffsList: vi.fn(),
    ratesList: vi.fn(),
    companiesList: vi.fn(),
    clientsList: vi.fn(),
    documentsTypes: vi.fn(),
    documentsListRequests: vi.fn(),
    documentsList: vi.fn(),
    documentsReviewRequest: vi.fn(),
}));

vi.mock('@/services/api', async (importOriginal) => {
    const actual = await importOriginal<typeof ApiModule>();

    return {
        ...actual,
        businessApi: {
            ...actual.businessApi,
            clients: {
                ...actual.businessApi.clients,
                list: (...args: unknown[]) => mocks.clientsList(...args),
                show: (...args: unknown[]) => mocks.clientShow(...args),
            },
            companies: {
                ...actual.businessApi.companies,
                list: (...args: unknown[]) => mocks.companiesList(...args),
            },
            periods: {
                ...actual.businessApi.periods,
                list: (...args: unknown[]) => mocks.periodsList(...args),
            },
            billing: {
                ...actual.businessApi.billing,
                cutoffRules: (...args: unknown[]) => mocks.cutoffsList(...args),
                rates: (...args: unknown[]) => mocks.ratesList(...args),
            },
        },
    };
});

vi.mock('@/services/a05', async (importOriginal) => {
    const actual = await importOriginal<typeof A05Module>();

    return {
        ...actual,
        a05: {
            ...actual.a05,
            clients: {
                ...actual.a05.clients,
                updateRequests: (...args: unknown[]) => mocks.clientUpdateRequests(...args),
            },
            documents: {
                ...actual.a05.documents,
                types: (...args: unknown[]) => mocks.documentsTypes(...args),
                listRequests: (...args: unknown[]) => mocks.documentsListRequests(...args),
                list: (...args: unknown[]) => mocks.documentsList(...args),
                reviewRequest: (...args: unknown[]) => mocks.documentsReviewRequest(...args),
            },
        },
    };
});

function setAdminAuth(permissions: string[]): ReturnType<typeof useAuthStore> {
    const auth = useAuthStore();
    auth.user = {
        id: 1,
        name: 'Operador QA',
        email: 'qa@test.local',
        status: 'active',
        status_label: 'Activo',
        initials: 'OQ',
        account_type: 'staff',
        client_id: null,
        roles: ['Administrator'],
        primary_role: 'Administrator',
        permissions,
        last_login_at: null,
        email_verified_at: null,
    };
    auth.initialised = true;
    return auth;
}

describe('Block 2 stabilization', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        Object.values(mocks).forEach((m) => m.mockReset());
    });

    it('renders ClientUpdateRequestsPanel on ClientDetailPage even when warnings array is empty', async () => {
        setAdminAuth(['clients.view', 'client_update_requests.view']);
        mocks.clientShow.mockResolvedValue({
            client: {
                id: 7,
                document_type: 'CC',
                document_type_label: 'Cédula de ciudadanía',
                document_number: '10101010',
                first_names: 'Laura',
                last_names: 'Gomez',
                full_name: 'Laura Gomez',
                email: 'laura@test.local',
                phone: '3001112233',
                address: 'Calle 10',
                city: 'Bogota',
                department: 'Cundinamarca',
                status: 'active',
                status_label: 'Activo',
                notes: null,
                created_at: null,
                updated_at: null,
            },
            companies: { visible: false, active: [], history: [] },
            affiliations: { visible: false, active: [], history: [] },
            warnings: [],
            history: [],
        });
        mocks.clientUpdateRequests.mockResolvedValue({
            data: [
                {
                    id: 55,
                    client_id: 7,
                    status: 'pending',
                    status_label: 'Pendiente',
                    requested_changes: { phone: '3009998877' },
                    current_snapshot: { phone: '3001112233' },
                    reason: 'Cambio de numero',
                    created_at: '2026-10-20T10:00:00Z',
                },
            ],
            pagination: { current_page: 1, last_page: 1, total: 1 },
        });

        const router = createAppRouter(createMemoryHistory());
        await router.push('/clients/7');
        await router.isReady();

        const wrapper = mount(ClientDetailPage, {
            global: { plugins: [router] },
        });

        await flushPromises();

        expect(mocks.clientUpdateRequests).toHaveBeenCalledWith(7);
        expect(wrapper.text()).toContain('Solicitudes de actualización del perfil');
        expect(wrapper.text()).toContain('1 pendiente(s)');
    });

    it('fetches page 2 when pagination advances in PeriodListPage and BillingSettingsPage', async () => {
        setAdminAuth(['periods.view', 'cutoffs.view', 'rates.view', 'receivables.view']);
        mocks.periodsList.mockResolvedValue({
            items: [
                {
                    id: 1,
                    month_key: '2026-10',
                    month_label: 'Octubre 2026',
                    status: 'open',
                    status_label: 'Abierto',
                    obligations_count: 2,
                    total_charged_cop: 400000,
                    total_paid_cop: 200000,
                    opened_at: '2026-10-01',
                    closed_at: null,
                },
            ],
            pagination: { current_page: 1, last_page: 3, per_page: 15, total: 35 },
        });
        mocks.cutoffsList.mockResolvedValue({
            items: [
                {
                    id: 10,
                    scope: 'general',
                    scope_label: 'General',
                    company_id: null,
                    company_name: null,
                    client_id: null,
                    client_name: null,
                    effective_month: '2026-01',
                    cutoff_day: 10,
                    month_offset: 1,
                    notes: null,
                    locked: false,
                },
            ],
            pagination: { current_page: 1, last_page: 2, per_page: 25, total: 30 },
        });
        mocks.ratesList.mockResolvedValue({
            items: [],
            pagination: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
        });
        mocks.companiesList.mockResolvedValue({
            items: [],
            pagination: { current_page: 1, last_page: 1, per_page: 50, total: 0 },
        });
        mocks.clientsList.mockResolvedValue({
            items: [],
            pagination: { current_page: 1, last_page: 1, per_page: 50, total: 0 },
        });

        const router = createAppRouter(createMemoryHistory());
        await router.push('/periods');
        await router.isReady();

        const periodWrapper = mount(PeriodListPage, { global: { plugins: [router] } });
        await flushPromises();
        expect(mocks.periodsList).toHaveBeenCalledWith(expect.objectContaining({ page: 1 }));

        const nextBtn = periodWrapper.findAll('button').find((b) => b.text().includes('Siguiente'));
        expect(nextBtn).toBeDefined();
        await nextBtn!.trigger('click');
        await flushPromises();
        expect(mocks.periodsList).toHaveBeenCalledWith(expect.objectContaining({ page: 2 }));

        const billingWrapper = mount(BillingSettingsPage, { global: { plugins: [router] } });
        await flushPromises();
        expect(mocks.cutoffsList).toHaveBeenCalledWith(expect.objectContaining({ page: 1 }));

        const nextRuleBtn = billingWrapper.findAll('button').find((b) => b.text().includes('Siguiente'));
        expect(nextRuleBtn).toBeDefined();
        await nextRuleBtn!.trigger('click');
        await flushPromises();
        expect(mocks.cutoffsList).toHaveBeenCalledWith(expect.objectContaining({ page: 2 }));
    });

    it('does not approve document request when user cancels window.prompt', async () => {
        setAdminAuth(['documents.view', 'documents.review']);
        mocks.documentsTypes.mockResolvedValue({ data: [] });
        mocks.documentsList.mockResolvedValue({ data: [] });
        mocks.documentsListRequests.mockResolvedValue({
            data: [
                {
                    id: 99,
                    client_id: 7,
                    client_name: 'Laura Gomez',
                    title: 'Cédula legible',
                    status: 'received',
                    status_label: 'Recibida',
                    due_on: null,
                    decision_note: null,
                },
            ],
        });
        const promptSpy = vi.spyOn(window, 'prompt').mockReturnValue(null);

        const router = createAppRouter(createMemoryHistory());
        await router.push('/documentos');
        await router.isReady();

        const wrapper = mount(DocumentosPage, { global: { plugins: [router] } });
        await flushPromises();

        const approveBtn = wrapper.findAll('button').find((b) => b.text().trim() === 'Aprobar');
        expect(approveBtn).toBeDefined();
        await approveBtn!.trigger('click');
        await flushPromises();

        expect(promptSpy).toHaveBeenCalled();
        expect(mocks.documentsReviewRequest).not.toHaveBeenCalled();
        promptSpy.mockRestore();
    });

    it('still navigates to /login in UserMenu when auth.logout rejects after clearing session', async () => {
        const auth = setAdminAuth([]);
        vi.spyOn(auth, 'logout').mockImplementation(async () => {
            auth.clear();
            throw new Error('Network down');
        });

        const router = createAppRouter(createMemoryHistory());
        await router.push('/dashboard');
        await router.isReady();
        const pushSpy = vi.spyOn(router, 'push');

        const wrapper = mount(UserMenu, {
            global: {
                plugins: [router],
                stubs: {
                    AppModal: {
                        name: 'AppModal',
                        props: ['open'],
                        emits: ['confirm', 'cancel', 'close'],
                        template: '<div class="stub-modal" />',
                    },
                },
            },
        });

        // Open account dropdown, then click "Cerrar sesión" to open confirm modal
        const menuTrigger = wrapper.find('button[aria-haspopup="menu"]');
        await menuTrigger.trigger('click');
        const logoutMenuItem = wrapper.findAll('[role="menuitem"]').find((el) => el.text().includes('Cerrar sesión'));
        expect(logoutMenuItem).toBeDefined();
        await logoutMenuItem!.trigger('click');
        await flushPromises();

        // Confirm in modal
        const modal = wrapper.findComponent({ name: 'AppModal' });
        expect(modal.props('open')).toBe(true);
        modal.vm.$emit('confirm');

        await vi.waitFor(() => {
            expect(pushSpy).toHaveBeenCalledWith({ name: 'login' });
        });
    });
});
