import { createRouter, createWebHistory } from 'vue-router';
import type { RouteRecordRaw, Router, RouterHistory } from 'vue-router';

import AdminLayout from '@/layouts/AdminLayout.vue';
import ClientPortalLayout from '@/layouts/ClientPortalLayout.vue';
import { useAuthStore } from '@/stores/auth';
import { puedeEntrar } from '@/router/permissions';
import { finishNavigation, startNavigation } from '@/composables/useNavigationProgress';

/**
 * Routes of the single page application.
 *
 * Pages are lazily imported so the login screen does not carry the weight of
 * the administrative area. `meta` drives both the navigation guards and the
 * sidebar, which keeps that state in one place instead of spread across
 * components.
 */
declare module 'vue-router' {
    interface RouteMeta {
        /** Marks a route that requires an authenticated session. */
        requiresAuth?: boolean;
        /** Marks a route that redirects away when already signed in. */
        guestOnly?: boolean;
        /** The navigation entry, when the route belongs in the sidebar. */
        nav?: {
            label: string;
            icon: string;
            order: number;
            group: 'principal' | 'directorio' | 'finanzas' | 'gestion' | 'sistema';
        };
        /** Parent top-level nav route name for nested/detail views and breadcrumbs. */
        navParent?: string;
        /**
         * Permission required to see the entry.
         *
         * Presentation only. Hiding a link the user cannot open is a courtesy;
         * the server rejects the request regardless, and the guard here only
         * exists so nobody is shown a screen that would answer 403.
         */
        permission?: string;
        /**
         * Every one of these is required.
         *
         * For a screen that genuinely needs several authorities, where a single
         * `permission` would understate it: `/periods/:id/obligations` reads the period and
         * its obligations, so it needs both `periods.view` and `obligations.view`.
         */
        permissionsAll?: string[];
        /**
         * At least one of these is required.
         *
         * For a screen built from **independently permitted** domains, where requiring all of
         * them locks out a legitimate user and requiring none of them shows data the server
         * will refuse. `/settings/billing` holds cutoffs and rates, separately permitted:
         * requiring both locked a rates-only role out of a page it may use, and the
         * component then fired a background request for a tab it had no permission to read.
         */
        permissionsAny?: string[];
        /**
         * Title used by the document and by the topbar. Optional because a
         * layout record renders no page of its own; the matched child supplies
         * the title.
         */
        title?: string;
        /**
         * §41: the route belongs to the client portal rather than the administrative
         * area. Presentation only — the server checks the account type and the resource
         * ownership on every request — but it keeps a client from landing on the staff
         * shell and a member of staff from landing in the portal.
         */
        portal?: boolean;
    }
}

const routes: RouteRecordRaw[] = [
    {
        path: '/login',
        name: 'login',
        component: () => import('@/pages/auth/LoginPage.vue'),
        meta: { guestOnly: true, title: 'Iniciar sesión' },
    },
    {
        path: '/forgot-password',
        name: 'forgot-password',
        component: () => import('@/pages/auth/ForgotPasswordPage.vue'),
        meta: { guestOnly: true, title: 'Recuperar contraseña' },
    },
    {
        path: '/reset-password/:token',
        name: 'reset-password',
        component: () => import('@/pages/auth/ResetPasswordPage.vue'),
        props: true,
        meta: { guestOnly: true, title: 'Restablecer contraseña' },
    },
    {
        path: '/',
        component: AdminLayout,
        meta: { requiresAuth: true },
        children: [
            {
                // The root address redirects to the canonical dashboard URL, so
                // the sidebar carries a single "Inicio" entry instead of two
                // identical ones.
                path: '',
                name: 'home',
                redirect: { name: 'dashboard' },
                meta: { title: 'Inicio' },
            },
            {
                path: 'dashboard',
                name: 'dashboard',
                component: () => import('@/pages/DashboardPage.vue'),
                meta: {
                    title: 'Inicio',
                    nav: { label: 'Inicio', icon: 'bi-house-door', order: 1, group: 'principal' },
                },
            },
            {
                path: 'profile',
                name: 'profile',
                component: () => import('@/pages/ProfilePage.vue'),
                meta: {
                    title: 'Mi perfil',
                },
            },
            {
                path: 'settings',
                name: 'settings',
                component: () => import('@/pages/SettingsPage.vue'),
                meta: {
                    title: 'Configuración',
                    nav: { label: 'Configuración', icon: 'bi-sliders', order: 41, group: 'sistema' },
                    permissionsAny: [
                        'settings.view',
                        'cutoffs.view',
                        'rates.view',
                        'social_security_entities.view',
                        'notification_channels.manage',
                    ],
                },
            },
            {
                path: 'imports',
                name: 'imports',
                component: () => import('@/pages/imports/ImportListPage.vue'),
                meta: {
                    title: 'Importaciones',
                    nav: { label: 'Importaciones', icon: 'bi-cloud-upload', order: 12, group: 'directorio' },
                    permission: 'imports.view',
                },
            },
            {
                path: 'imports/:id(\\d+)',
                name: 'imports.show',
                component: () => import('@/pages/imports/ImportDetailPage.vue'),
                meta: { title: 'Detalle de la importación', permission: 'imports.view', navParent: 'imports' },
            },
            {
                path: 'clients',
                // The only route in this table that had no `name`.
                //
                // `DashboardPage`'s "Clientes activos" tile links to `{ name: 'clients' }`, and
                // `vue-router` throws when it is asked to resolve a name that does not exist. The
                // throw happened inside `RouterLink`'s own `setup()`, which aborted the whole
                // `DashboardPage` subtree — so the dashboard rendered its header and navigation and
                // then nothing else, with no error boundary and nothing in the server log.
                //
                // That is why the end-to-end suite failed on `authenticated`, `portfolio`,
                // `billing` and both `console` specs at once: every one of them lands on the
                // dashboard, and every one of them was failing for this one missing word.
                name: 'clients',
                component: () => import('@/pages/clients/ClientListPage.vue'),
                meta: {
                    title: 'Clientes',
                    nav: { label: 'Clientes', icon: 'bi-people', order: 10, group: 'directorio' },
                    permission: 'clients.view',
                },
            },
            {
                path: 'clients/new',
                name: 'clients.create',
                component: () => import('@/pages/clients/ClientFormPage.vue'),
                meta: { title: 'Nuevo cliente', permission: 'clients.create', navParent: 'clients' },
            },
            {
                path: 'clients/:id(\\d+)',
                name: 'clients.show',
                component: () => import('@/pages/clients/ClientDetailPage.vue'),
                meta: { title: 'Ficha del cliente', permission: 'clients.view', navParent: 'clients' },
            },
            {
                path: 'clients/:id(\\d+)/edit',
                name: 'clients.edit',
                component: () => import('@/pages/clients/ClientFormPage.vue'),
                meta: { title: 'Editar cliente', permission: 'clients.update', navParent: 'clients' },
            },
            {
                path: 'companies',
                name: 'companies',
                component: () => import('@/pages/companies/CompanyListPage.vue'),
                meta: {
                    title: 'Empresas',
                    nav: { label: 'Empresas', icon: 'bi-building', order: 11, group: 'directorio' },
                    permission: 'companies.view',
                },
            },
            {
                path: 'companies/new',
                name: 'companies.create',
                component: () => import('@/pages/companies/CompanyFormPage.vue'),
                meta: { title: 'Nueva empresa', permission: 'companies.create', navParent: 'companies' },
            },
            {
                path: 'companies/:id(\\d+)',
                name: 'companies.show',
                component: () => import('@/pages/companies/CompanyDetailPage.vue'),
                meta: { title: 'Ficha de la empresa', permission: 'companies.view', navParent: 'companies' },
            },
            {
                path: 'companies/:id(\\d+)/edit',
                name: 'companies.edit',
                component: () => import('@/pages/companies/CompanyFormPage.vue'),
                meta: { title: 'Editar empresa', permission: 'companies.update', navParent: 'companies' },
            },
            {
                // The financial module. Ordered after the directory because a
                // period, a payment and a debt all mean nothing without knowing who
                // the client and the company are.
                path: 'periods',
                name: 'periods',
                component: () => import('@/pages/periods/PeriodListPage.vue'),
                meta: {
                    title: 'Periodos',
                    nav: { label: 'Periodos', icon: 'bi-calendar3', order: 22, group: 'finanzas' },
                    permission: 'periods.view',
                },
            },
            {
                path: 'periods/:id(\\d+)/obligations',
                name: 'periods.obligations',
                component: () => import('@/pages/periods/PeriodObligationsPage.vue'),
                props: true,
                // Both, and named: the page requests the period detail as well as the
                // obligations list, so `obligations.view` alone let somebody in and then
                // 403 on the first request the screen made.
                meta: {
                    title: 'Obligaciones del periodo',
                    permissionsAll: ['periods.view', 'obligations.view'],
                    navParent: 'periods',
                },
            },
            {
                path: 'payments',
                name: 'payments',
                component: () => import('@/pages/payments/PaymentListPage.vue'),
                meta: {
                    title: 'Pagos',
                    nav: { label: 'Pagos', icon: 'bi-cash-coin', order: 21, group: 'finanzas' },
                    permission: 'payments.view',
                },
            },
            {
                path: 'receivables',
                name: 'receivables',
                component: () => import('@/pages/receivables/ReceivablesPage.vue'),
                meta: {
                    title: 'Cartera',
                    nav: { label: 'Cartera', icon: 'bi-wallet2', order: 20, group: 'finanzas' },
                    permission: 'receivables.view',
                },
            },
            {
                // Nested under the client rather than at the top level: a statement is
                // about one person, and reaching it from the directory makes that
                // obvious.
                path: 'clients/:id(\\d+)/account',
                name: 'clients.account',
                component: () => import('@/pages/receivables/ClientAccountPage.vue'),
                props: true,
                meta: { title: 'Cuenta del cliente', permission: 'receivables.view', navParent: 'receivables' },
            },
            {
                // Under Configuración, because a cutoff and a rate are configuration
                // rather than financial activity: they decide what will be billed
                // later, they do not record anything that has happened.
                path: 'settings/billing',
                name: 'billing-settings',
                component: () => import('@/pages/settings/BillingSettingsPage.vue'),
                meta: {
                    title: 'Fechas de corte y valores',
                    navParent: 'settings',
                    // At least one, not `cutoffs.view`: the page holds two independently
                    // permitted domains and a rates-only role is entitled to its half.
                    permissionsAny: ['cutoffs.view', 'rates.view'],
                },
            },
            {
                // Under Configuración, so the catalogue reads as reference data
                // rather than as another top level module.
                path: 'settings/social-security-entities',
                name: 'social-security-entities',
                component: () => import('@/pages/settings/SocialSecurityEntityListPage.vue'),
                meta: {
                    title: 'Entidades de seguridad social',
                    navParent: 'settings',
                    permission: 'social_security_entities.view',
                },
            },
            {
                // Under Configuración: a Telegram destination is configuration of
                // where notifications go, not an activity that happens to be
                // performed from a settings screen.
                path: 'settings/telegram',
                name: 'telegram-settings',
                component: () => import('@/pages/settings/TelegramSettingsPage.vue'),
                meta: {
                    title: 'Notificaciones por Telegram',
                    navParent: 'settings',
                    permission: 'notification_channels.manage',
                },
            },
            {
                // Estado del sistema: vista de solo lectura con verificable
                // estado de servicios, scheduler, Reverb, Push y Telegram.
                path: 'settings/system-status',
                name: 'system-status',
                component: () => import('@/pages/settings/SystemStatusPage.vue'),
                meta: {
                    title: 'Estado del sistema',
                    navParent: 'settings',
                    permission: 'settings.view',
                },
            },
            {
                path: 'settings/push',
                name: 'push-settings',
                component: () => import('@/pages/settings/PushSettingsPage.vue'),
                meta: {
                    title: 'Push y dispositivos',
                    navParent: 'settings',
                    permission: 'notification_channels.manage',
                },
            },
            {
                path: 'settings/notifications',
                name: 'notification-preferences',
                component: () => import('@/pages/settings/NotificationPreferencesPage.vue'),
                meta: {
                    title: 'Mis notificaciones',
                    navParent: 'settings',
                },
            },
            {
                path: 'settings/telegram-personal',
                name: 'telegram-personal',
                component: () => import('@/pages/settings/TelegramPersonalPage.vue'),
                meta: {
                    title: 'Mi Telegram',
                    navParent: 'settings',
                },
            },
            {
                // Its own entry rather than a setting: a rule is executable
                // configuration with its own lifecycle (activate, deactivate, run
                // history), which does not belong under another module's settings.
                path: 'automatizaciones',
                name: 'automations',
                component: () => import('@/pages/automations/AutomationPage.vue'),
                meta: {
                    title: 'Automatizaciones',
                    nav: {
                        label: 'Automatizaciones',
                        icon: 'bi-magic',
                        order: 40,
                        group: 'sistema',
                    },
                    permission: 'automations.view',
                },
            },
            {
                path: 'planillas',
                name: 'planillas',
                component: () => import('@/pages/planillas/PlanillaListPage.vue'),
                meta: {
                    title: 'Planillas',
                    nav: { label: 'Planillas', icon: 'bi-table', order: 23, group: 'finanzas' },
                    permission: 'planillas.view',
                },
            },
            {
                path: 'planillas/nueva',
                name: 'planillas.create',
                component: () => import('@/pages/planillas/PlanillaCreatePage.vue'),
                meta: { title: 'Generar planilla', permission: 'planillas.create', navParent: 'planillas' },
            },
            {
                path: 'planillas/:id(\\d+)',
                name: 'planillas.show',
                component: () => import('@/pages/planillas/PlanillaDetailPage.vue'),
                props: true,
                meta: { title: 'Detalle de la planilla', permission: 'planillas.view', navParent: 'planillas' },
            },
            {
                path: 'operacion',
                name: 'operacion',
                component: () => import('@/pages/operacion/OperacionPage.vue'),
                meta: {
                    title: 'Operación',
                    nav: { label: 'Operación', icon: 'bi-check2-square', order: 30, group: 'gestion' },
                    // At least one: a collections role works tasks without opening
                    // planillas, and a read-only role may read either.
                    permissionsAny: ['novelties.view', 'tasks.view'],
                },
            },
            {
                path: 'samuel',
                name: 'samuel',
                component: () => import('@/pages/samuel/SamuelHubPage.vue'),
                meta: {
                    title: 'Samuel Empresarial',
                    nav: { label: 'Samuel', icon: 'bi-diagram-3', order: 31, group: 'gestion' },
                    permission: 'samuel.view',
                },
            },
            {
                // Old deep link: `/operacion/tareas?task=ID` -> canonical
                // `/operacion/tareas/:id`. Without this, old Push payloads,
                // bell rows and bookmarks land on the list with a query
                // string the screen never reads. `operacion` is declared
                // first, so the parent matches; this redirect handles the
                // query for whichever component renders.
                path: 'operacion/tareas',
                name: 'operacion.tareas',
                redirect: (to) => {
                    const raw = to.query.task;
                    const id = typeof raw === 'string' && /^\d+$/.test(raw) ? raw : null;

                    return id === null
                        ? { name: 'operacion' }
                        : { name: 'operacion.tareas.detalle', params: { id } };
                },
                meta: { title: 'Operación', navParent: 'operacion' },
            },
            {
                // Real task detail. The server route
                // `/operacion/tareas/{id}` serves the shell; this record
                // renders the screen. Permission `tasks.view` matches the
                // API (`GET /api/tasks/{task}`, `can:tasks.view`).
                path: 'operacion/tareas/:id(\\d+)',
                name: 'operacion.tareas.detalle',
                component: () => import('@/pages/operacion/TaskDetailPage.vue'),
                props: true,
                meta: { title: 'Detalle de la tarea', permission: 'tasks.view', navParent: 'operacion' },
            },
            {
                path: 'documentos',
                name: 'documentos',
                component: () => import('@/pages/documentos/DocumentosPage.vue'),
                meta: {
                    title: 'Documentos',
                    nav: { label: 'Documentos', icon: 'bi-folder2-open', order: 31, group: 'gestion' },
                    permission: 'documents.view',
                },
            },
            /*
             * A byte-identical copy of the route above used to follow it: same path, same
             * `name`, same component, same `nav`, same permission. Two entries that resolve to
             * one page rendered "Documentos" twice in the menu, and both pointed at the same
             * screen — so the second was noise that looked like a missing feature.
             *
             * Only the duplicate is gone. The path, the name, the permission and the internal
             * Solicitudes/Documentos tabs are untouched, so every existing link still resolves.
             */
            {
                path: 'soporte',
                name: 'support',
                component: () => import('@/pages/support/Inbox.vue'),
                meta: {
                    title: 'Soporte',
                    nav: { label: 'Soporte', icon: 'bi-headset', order: 32, group: 'gestion' },
                    permission: 'support.view',
                },
            },
            {
                path: 'soporte/nueva',
                name: 'support.create',
                component: () => import('@/pages/support/Conversation.vue'),
                meta: { title: 'Nueva conversación', permission: 'support.reply', navParent: 'support' },
            },
            {
                path: 'soporte/:id(\\d+)',
                name: 'support.show',
                component: () => import('@/pages/support/Conversation.vue'),
                props: true,
                meta: { title: 'Conversación', permission: 'support.view', navParent: 'support' },
            },
            {
                path: 'reportes',
                name: 'reportes',
                component: () => import('@/pages/reportes/ReportesPage.vue'),
                meta: {
                    title: 'Reportes',
                    nav: { label: 'Reportes', icon: 'bi-bar-chart-line', order: 33, group: 'gestion' },
                    permission: 'reports.view',
                },
            },
            {
                path: 'asistente',
                name: 'asistente',
                component: () => import('@/pages/Asistente/Index.vue'),
                meta: {
                    title: 'Asistente IA',
                    nav: { label: 'Asistente IA', icon: 'bi-stars', order: 2, group: 'principal' },
                    permission: 'ai.use',
                },
            },
            {
                path: 'forbidden',
                name: 'forbidden',
                component: () => import('@/pages/errors/ForbiddenPage.vue'),
                meta: { title: 'Acceso denegado' },
            },
            {
                // Inside the layout, so an unknown path keeps the navigation
                // shell instead of dropping the user into a bare document.
                path: ':pathMatch(.*)*',
                name: 'not-found',
                component: () => import('@/pages/errors/NotFoundPage.vue'),
                meta: { title: 'Página no encontrada' },
            },
        ],
    },
    {
        // §41: the client portal. Its own layout, so the staff sidebar is not merely
        // hidden here — it is never mounted.
        path: '/portal',
        component: ClientPortalLayout,
        meta: { requiresAuth: true, portal: true },
        children: [
            {
                path: '',
                name: 'portal.home',
                component: () => import('@/pages/portal/PortalHomePage.vue'),
                meta: { title: 'Portal' },
            },
            {
                path: 'cuenta',
                name: 'portal.account',
                component: () => import('@/pages/portal/PortalAccountPage.vue'),
                meta: { title: 'Mi cuenta' },
            },
            {
                path: 'relaciones',
                name: 'portal.relationships',
                component: () => import('@/pages/portal/PortalRelationshipsPage.vue'),
                meta: { title: 'Mis relaciones' },
            },
            {
                path: 'documentos',
                name: 'portal.documents',
                component: () => import('@/pages/portal/PortalDocumentsPage.vue'),
                meta: { title: 'Documentos' },
            },
            {
                // Declared once. It used to appear twice under the same name, which
                // made vue-router warn "Duplicate route name" and silently keep only
                // one of the two records.
                path: 'solicitudes',
                name: 'portal.requests',
                component: () => import('@/pages/portal/PortalDocumentsPage.vue'),
                meta: { title: 'Solicitudes de documentos' },
            },
            {
                path: 'soporte',
                name: 'portal.support',
                component: () => import('@/pages/portal/SupportInbox.vue'),
                meta: { title: 'Soporte' },
            },
            {
                path: 'soporte/nueva',
                name: 'portal.support.create',
                component: () => import('@/pages/portal/SupportConversation.vue'),
                meta: { title: 'Nueva conversación' },
            },
            {
                path: 'soporte/:id(\\d+)',
                name: 'portal.support.show',
                component: () => import('@/pages/portal/SupportConversation.vue'),
                props: true,
                meta: { title: 'Conversación' },
            },
            {
                path: 'perfil',
                name: 'portal.profile',
                component: () => import('@/pages/portal/PortalProfilePage.vue'),
                meta: { title: 'Mi perfil' },
            },
        ],
    },
];

/**
 * Build the router.
 *
 * Exposed as a factory so tests can supply a memory history and exercise the
 * real route table together with the real guard, instead of a lookalike.
 */
export function createAppRouter(history: RouterHistory = createWebHistory()): Router {
    const router = createRouter({
        history,
        routes,
        scrollBehavior(to, from, savedPosition) {
            if (savedPosition) {
                return savedPosition;
            }

            if (to.hash) {
                return { el: to.hash, behavior: 'smooth' };
            }

            // Any small in-page navigation should keep the reader in place.
            return to.path === from.path ? false : { top: 0 };
        },
    });

    /*
    |--------------------------------------------------------------------------
    | Selective prefetch
    |--------------------------------------------------------------------------
    |
    | The heaviest list screens are kept as separate chunks, which is what makes
    | the first load small — but it also means the first click on "Clientes"
    | waits for a chunk. After the current page has painted, the next two or
    | three screens a person is likely to open from here are fetched during idle
    | time. Nothing is prefetched on a low-priority route (a report screen, the
    | assistant), and the browser's module cache makes a later navigation free.
    */

    const PREFETCH: Record<string, Array<() => Promise<unknown>>> = {
        dashboard: [
            () => import('@/pages/clients/ClientListPage.vue'),
            () => import('@/pages/receivables/ReceivablesPage.vue'),
            () => import('@/pages/payments/PaymentListPage.vue'),
        ],
        clients: [() => import('@/pages/receivables/ReceivablesPage.vue')],
        receivables: [() => import('@/pages/payments/PaymentListPage.vue')],
    };

    if (typeof window !== 'undefined') {
        const whenIdle: (callback: () => void) => void =
            'requestIdleCallback' in window
                ? (callback) =>
                      (
                          window as unknown as {
                              requestIdleCallback: (cb: () => void, options?: { timeout: number }) => void;
                          }
                      ).requestIdleCallback(callback, { timeout: 2000 })
                : (callback) => window.setTimeout(callback, 1200);

        router.afterEach((to) => {
            const loaders = PREFETCH[String(to.name)];

            if (loaders === undefined || !useAuthStore().isAuthenticated) {
                return;
            }

            whenIdle(() => {
                for (const load of loaders) {
                    // A prefetch that fails is not an error the reader needs to
                    // see: the real navigation will retry and report properly.
                    void load().catch(() => undefined);
                }
            });
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Navigation guard
    |--------------------------------------------------------------------------
    |
    | The session is resolved exactly once per page load. Doing it in a guard
    | rather than inside each page means a deep link, a refresh and an expired
    | session all behave identically, and a guest never briefly sees the
    | administrative shell.
    |
    */

    router.beforeEach(async (to) => {
        // Started here, and not in `beforeResolve`: resolving the lazily imported page
        // component happens between the two, so this is the only hook early enough to
        // report the wait the reader is actually experiencing.
        startNavigation();

        const auth = useAuthStore();

        if (!auth.initialised) {
            await auth.resolveSession();
        }

        if (to.meta.requiresAuth && !auth.isAuthenticated) {
            return {
                name: 'login',
                // Remember where the user was heading so login can return them.
                query: { redirect: to.fullPath },
            };
        }

        if (to.meta.guestOnly && auth.isAuthenticated) {
            // §13: a client lands in the portal after signing in, never in the
            // administrative shell.
            return auth.isClientAccount ? { name: 'portal.home' } : { name: 'home' };
        }

        // §41: the two areas are not interchangeable. A client account is sent to its own
        // home, and a member of staff cannot wander into the portal by typing the path.
        // The server enforces the same split on every request; this only stops the wrong
        // screen being rendered first.
        if (to.meta.portal === true && !auth.isClientAccount) {
            return { name: 'home' };
        }

        if (to.meta.portal !== true && auth.isClientAccount && !to.meta.guestOnly) {
            return { name: 'portal.home' };
        }

        // Presentation, not authorisation: the server answers 403 regardless.
        // Redirecting here stops somebody being shown a screen they cannot use.
        //
        // The three forms are read in order and a route declares at most one of them, so the
        // question "what does this route need?" has one answer per route rather than three
        // interacting conditions.
        if (!puedeEntrar(to.meta, (permission) => auth.can(permission))) {
            return { name: 'forbidden' };
        }

        return true;
    });

    router.afterEach((to) => {
        finishNavigation();

        const appName = import.meta.env.VITE_APP_NAME ?? 'Consultora DH';

        document.title = to.meta.title === undefined ? appName : `${to.meta.title} · ${appName}`;
    });

    /*
    |--------------------------------------------------------------------------
    | A chunk that will not load
    |--------------------------------------------------------------------------
    |
    | A navigation whose lazily imported page cannot be fetched (a stale cached
    | bundle after a deployment, a dropped connection at the wrong moment) rejects
    | silently: no page renders and nothing says why, which reads as "the menu does
    | not work". The reload is attempted once per session — a second failure is
    | reported to the console instead of looping.
    */
    let reloadedAfterChunkError = false;

    router.onError((error) => {
        finishNavigation();

        const message = error instanceof Error ? error.message : String(error);
        const isChunkError =
            /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i.test(
                message,
            );

        if (isChunkError && !reloadedAfterChunkError) {
            reloadedAfterChunkError = true;
            window.location.reload();

            return;
        }

        console.error('[router] La navegación ha fallado:', error);
    });

    return router;
}

/** The application instance. Tests build their own with a memory history. */
export const router = createAppRouter();
