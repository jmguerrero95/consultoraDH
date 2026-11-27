import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory } from 'vue-router';

import FloatingAssistant from '@/components/assistant/FloatingAssistant.vue';
import SuggestionHint from '@/components/assistant/SuggestionHint.vue';
import TaskRow from '@/components/assistant/TaskRow.vue';
import { useContextualSuggestion } from '@/composables/useContextualSuggestion';
import type * as AiModule from '@/services/ai';
import { createAppRouter } from '@/router';
import { useAuthStore } from '@/stores/auth';
import { defineComponent } from 'vue';

const aiMocks = vi.hoisted(() => ({
    status: vi.fn(),
    ask: vi.fn(),
    history: vi.fn(),
    suggestion: vi.fn(),
}));

vi.mock('@/services/ai', async (importOriginal) => {
    const actual = await importOriginal<typeof AiModule>();

    return {
        ...actual,
        ai: {
            ...actual.ai,
            status: (...args: unknown[]) => aiMocks.status(...args),
            ask: (...args: unknown[]) => aiMocks.ask(...args),
            history: (...args: unknown[]) => aiMocks.history(...args),
            suggestion: (...args: unknown[]) => aiMocks.suggestion(...args),
        },
    };
});

function setUser(id: number, permissions: string[]): void {
    const auth = useAuthStore();
    auth.user = {
        id,
        name: `User ${id}`,
        email: `u${id}@test.local`,
        status: 'active',
        status_label: 'Activo',
        initials: 'U1',
        account_type: 'staff',
        client_id: null,
        roles: ['Operator'],
        primary_role: 'Operator',
        permissions,
        last_login_at: null,
        email_verified_at: null,
    };
    auth.initialised = true;
}

describe('Block 3 stabilization', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        window.localStorage.clear();
        Object.values(aiMocks).forEach((m) => m.mockReset());
        aiMocks.status.mockResolvedValue({
            ai_enabled: true,
            state: 'available',
            active_model: 'test-model',
            capabilities: {},
        });
    });

    it('does not fetch contextual suggestions when the user lacks ai.use permission', async () => {
        setUser(1, ['clients.view']);

        const router = createAppRouter(createMemoryHistory());
        await router.push('/receivables');
        await router.isReady();

        const Host = defineComponent({
            setup() {
                useContextualSuggestion('receivables');
                return {};
            },
            template: '<div />',
        });

        mount(Host, { global: { plugins: [router] } });
        await flushPromises();

        expect(aiMocks.suggestion).not.toHaveBeenCalled();
    });

    it('renders proposals in FloatingAssistant even when the turn also includes textual reply and scopes storage by user id', async () => {
        setUser(42, ['ai.use']);
        aiMocks.ask.mockResolvedValue({
            conversation_id: 77,
            title: 'Nueva tarea',
            reply: 'Propongo crear esta tarea para tu aprobación.',
            provider: 'groq',
            model: 'llama-3.3',
            tools: [],
            artifacts: [],
            proposals: [
                {
                    id: 901,
                    tool: 'create_operational_task',
                    arguments: { title: 'Llamar cliente', assigned_to: 42 },
                    expires_at: '2026-11-26 15:00:00',
                    message_id: null,
                },
            ],
        });

        const router = createAppRouter(createMemoryHistory());
        await router.push('/dashboard');
        await router.isReady();

        const wrapper = mount(FloatingAssistant, {
            props: { active: true },
            global: { plugins: [router] },
        });
        await flushPromises();

        const input = wrapper.find('input[type="text"]');
        await input.setValue('Crea una tarea para llamar al cliente');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('Propongo crear esta tarea para tu aprobación.');
        expect(wrapper.text()).toContain('create_operational_task');
        expect(window.localStorage.getItem('cdh.assistant.conversation.42')).toBe('77');
        expect(window.localStorage.getItem('cdh.assistant.conversation')).toBeNull();
    });

    it('uses Bootstrap 5 classes in SuggestionHint and TaskRow instead of missing Tailwind classes', () => {
        const hintWrapper = mount(SuggestionHint, {
            props: {
                suggestion: {
                    id: 1,
                    explanation: 'Cartera vencida alta',
                    suggested_action: 'Revisar vencidos',
                    category: 'overdue_concentration',
                    module: 'receivables',
                    operation: 'list',
                    evidence: {},
                    relevance: 0.9,
                    expires_at: '2026-11-26 23:59:59',
                },
            },
        });
        expect(hintWrapper.find('[data-testid="suggestion-accept"]').classes()).toContain('btn-primary');
        expect(hintWrapper.html()).not.toContain('bg-indigo-600');

        const taskWrapper = mount(TaskRow, {
            props: {
                task: {
                    id: 5,
                    kind: 'document_ingest',
                    status: 'running',
                    progress: 40,
                    stage: 'Extrayendo',
                    name: 'archivo.pdf',
                    result: null,
                    error: null,
                    attempts: 1,
                    finished: false,
                    recoverable: false,
                    conversation_id: 1,
                    created_at: null,
                    finished_at: null,
                },
            },
        });
        expect(taskWrapper.find('[role="progressbar"]').classes()).toContain('progress');
        expect(taskWrapper.find('.progress-bar').exists()).toBe(true);
        expect(taskWrapper.html()).not.toContain('bg-slate-200');
    });
});
