import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory } from 'vue-router';

import ClientPortalLayout from '@/layouts/ClientPortalLayout.vue';
import SettingsPage from '@/pages/SettingsPage.vue';
import { createAppRouter } from '@/router';
import type * as ApiModule from '@/services/api';
import { useAuthStore } from '@/stores/auth';
import { useRealtimeStore } from '@/stores/realtime';
import { useRealtime } from '@/composables/useRealtime';

const settingsMock = vi.fn();

vi.mock('@/services/api', async (importOriginal) => {
    const actual = await importOriginal<typeof ApiModule>();

    return {
        ...actual,
        api: {
            ...actual.api,
            settings: (...args: unknown[]) => settingsMock(...args),
        },
    };
});

describe('Block 1 stabilization', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        settingsMock.mockReset();
        settingsMock.mockResolvedValue({
            application: { name: 'Consultora DH', version: '1.0.0', environment: 'testing', debug: false, url: 'http://localhost' },
            locale: { locale: 'es', fallback: 'es', timezone: 'America/Bogota' },
            infrastructure: { database: 'pgsql', cache: 'redis', queue: 'redis', sessions: 'redis' },
            security: { session_cookie_secure: false, content_security_policy: false, debug_enabled: false },
            access: { primary_role: 'Super Admin', roles: ['Super Admin'], permissions: [] },
        });
    });

    it('renders SettingsPage without crashing on push-settings, notification-preferences, and telegram-personal links', async () => {
        const auth = useAuthStore();
        auth.user = {
            id: 1,
            name: 'Admin',
            email: 'admin@test.local',
            status: 'active',
            status_label: 'Activo',
            initials: 'AD',
            account_type: 'staff',
            client_id: null,
            roles: ['Super Admin'],
            primary_role: 'Super Admin',
            permissions: ['settings.view', 'notification_channels.manage'],
            last_login_at: null,
            email_verified_at: null,
        };
        auth.initialised = true;

        const router = createAppRouter(createMemoryHistory());
        await router.push('/settings');
        await router.isReady();

        const wrapper = mount(SettingsPage, {
            global: { plugins: [router] },
        });

        await flushPromises();

        expect(wrapper.text()).toContain('Push y dispositivos');
        expect(wrapper.text()).toContain('Mis notificaciones');
        expect(wrapper.text()).toContain('Mi Telegram');
        expect(router.hasRoute('push-settings')).toBe(true);
        expect(router.hasRoute('notification-preferences')).toBe(true);
        expect(router.hasRoute('telegram-personal')).toBe(true);
    });

    it('includes Soporte in ClientPortalLayout navigation', async () => {
        const auth = useAuthStore();
        auth.user = {
            id: 2,
            name: 'Cliente Demo',
            email: 'cliente@test.local',
            status: 'active',
            status_label: 'Activo',
            initials: 'CD',
            account_type: 'client',
            client_id: 10,
            roles: ['Client'],
            primary_role: 'Client',
            permissions: [],
            last_login_at: null,
            email_verified_at: null,
        };
        auth.initialised = true;

        const router = createAppRouter(createMemoryHistory());
        await router.push('/portal');
        await router.isReady();

        const wrapper = mount(ClientPortalLayout, {
            global: { plugins: [router] },
        });

        expect(wrapper.html()).toContain('/portal/soporte');
        expect(wrapper.text()).toContain('Soporte');
    });

    it('subscribes to support realtime events with leading dot and cancels pending joins on unmount', async () => {
        const store = useRealtimeStore();
        let resolveInit!: () => void;
        vi.spyOn(store, 'initialize').mockImplementation(
            () => new Promise<void>((resolve) => { resolveInit = resolve; }),
        );
        const joinSpy = vi.spyOn(store, 'joinPrivateChannel').mockImplementation(() => null);
        const leaveSpy = vi.spyOn(store, 'leaveChannel').mockImplementation(() => undefined);

        const rt = useRealtime();

        // Cancel before initialize settles -> must never join
        const stopCancelled = rt.subscribeToConversation(99, {});
        stopCancelled();
        resolveInit();
        await flushPromises();
        expect(joinSpy).not.toHaveBeenCalled();
        expect(leaveSpy).toHaveBeenCalledWith('support.conversation.99');

        // Subsequent subscription when initialize resolves -> subscribes using dot-prefixed event names
        vi.spyOn(store, 'initialize').mockResolvedValue(undefined);
        rt.subscribeToConversation(42, {});
        await flushPromises();
        expect(joinSpy).toHaveBeenCalledTimes(1);
        const handlers = joinSpy.mock.calls[0][1] as Record<string, unknown>;
        expect(Object.keys(handlers)).toContain('.message.created');
        expect(Object.keys(handlers)).toContain('.conversation.updated');
        expect(Object.keys(handlers)).toContain('.conversation.closed');
        expect(Object.keys(handlers)).toContain('.read.updated');
    });
});
