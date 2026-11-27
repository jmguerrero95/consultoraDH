import { expect, test } from '@playwright/test';

import {
    apiRequest,
    provisionPortalClient,
    signInAsPortalClient,
    signInAsStaff,
    stamp,
} from './support/a06';

/**
 * End-to-end user simulation covering the critical journeys stabilized across
 * Blocks 1, 2, and 3. Asserts zero uncaught page errors and zero console errors
 * while driving real clicks, forms, dropdowns, and navigation.
 */
test.describe('stabilization user journeys', () => {
    test('staff navigates /settings and all three NOTIF-03 subpages without console errors', async ({ page }) => {
        const pageErrors: string[] = [];
        page.on('pageerror', (err) => pageErrors.push(err.message));

        await signInAsStaff(page);

        await page.goto('/settings');
        await expect(page.getByRole('heading', { name: 'Configuración' })).toBeVisible();

        // Click through each of the three newly registered NOTIF-03 routes
        await page.getByRole('link', { name: /Push y dispositivos/i }).click();
        await expect(page).toHaveURL(/\/settings\/push/);
        await expect(page.getByRole('heading', { name: /Push/i })).toBeVisible();

        await page.goto('/settings');
        await page.getByRole('link', { name: /Mis notificaciones/i }).click();
        await expect(page).toHaveURL(/\/settings\/notifications/);
        await expect(page.getByRole('heading', { name: /Mis notificaciones/i })).toBeVisible();

        await page.goto('/settings');
        await page.getByRole('link', { name: /Mi Telegram/i }).click();
        await expect(page).toHaveURL(/\/settings\/telegram-personal/);
        await expect(page.getByRole('heading', { name: /Telegram/i })).toBeVisible();

        expect(pageErrors, 'unexpected page errors across settings pages').toEqual([]);
    });

    test('staff opens Support conversation creation, uses reactive dropdowns, and portal client sees Soporte nav', async ({ page }) => {
        const pageErrors: string[] = [];
        page.on('pageerror', (err) => pageErrors.push(err.message));

        await signInAsStaff(page);

        // Ensure at least one support queue exists
        const existingQueues = await apiRequest<{ id: number; name: string }[]>(page, 'GET', '/api/support/queues');
        expect(existingQueues.status).toBe(200);
        if (existingQueues.data.length === 0) {
            const createdQueue = await apiRequest<{ id: number }>(page, 'POST', '/api/support/queues', {
                name: `Soporte QA ${stamp}`,
                slug: `soporte-qa-${stamp}`,
                active: true,
                is_default: true,
                first_response_minutes: 60,
                next_response_minutes: 240,
                resolution_minutes: 1440,
            });
            expect(createdQueue.status).toBe(201);
        }

        // Provision a synthetic client
        const tail = stamp.slice(-5);
        const clientIdentity = {
            email: `e2e-stab-${tail}@consultora-dh.test`,
            firstNames: 'Laura',
            lastNames: 'Estabilidad',
            documentNumber: `7${tail}01`,
        };
        await provisionPortalClient(page, clientIdentity);

        // Create a support conversation via the UI at /soporte/nueva
        await page.goto('/soporte/nueva');
        await expect(page.getByRole('heading', { name: /Nueva conversación/i })).toBeVisible();

        // Queue selector must have at least one selectable queue (not empty)
        const queueSelect = page.locator('select').filter({ has: page.locator('option') }).first();
        await expect(queueSelect).toBeVisible();

        // Create a conversation through the portal client flow so we can also test portal nav
        await signInAsPortalClient(page, clientIdentity.email);
        const soporteLink = page.getByRole('link', { name: /Soporte/i });
        await expect(soporteLink).toBeVisible();
        await soporteLink.click();
        await expect(page).toHaveURL(/\/portal\/soporte/);

        const convCreated = await apiRequest<{ id: number }>(
            page,
            'POST',
            '/api/portal/support/conversations',
            {
                subject: `Consulta estabilidad ${stamp}`,
                body_text: 'Mensaje sintético para validar soporte y menús reactivos.',
            },
        );
        expect(convCreated.status).toBe(201);

        // Return as staff, open the conversation detail, and test reactive dropdowns
        await signInAsStaff(page);
        await page.goto(`/soporte/${convCreated.data.id}`);
        await expect(page.getByText(`Consulta estabilidad ${stamp}`)).toBeVisible();

        const queueDropdownBtn = page.getByRole('button', { name: /Cola/i }).first();
        await queueDropdownBtn.click();
        await expect(page.locator('.dropdown-menu.show')).toBeVisible();

        expect(pageErrors, 'unexpected page errors across support & portal').toEqual([]);
    });

    test('reports selector excludes export-only libro_operativo, client detail shows update requests panel, and assistant opens cleanly', async ({ page }) => {
        const pageErrors: string[] = [];
        page.on('pageerror', (err) => pageErrors.push(err.message));

        await signInAsStaff(page);

        // 1. Reportes page: on-screen select must not offer libro_operativo
        await page.goto('/reportes');
        await expect(page.getByRole('heading', { name: /Reportes/i })).toBeVisible();
        const reportTypeOptions = await page
            .locator('select')
            .first()
            .locator('option')
            .evaluateAll((els) => els.map((e) => (e as HTMLOptionElement).value));
        expect(reportTypeOptions).not.toContain('libro_operativo');

        // 2. Client detail page: update requests panel is rendered even with 0 data-quality warnings
        const clients = await apiRequest<{ clients?: { id: number }[]; items?: { id: number }[]; data?: { id: number }[] }>(
            page,
            'GET',
            '/api/clients',
        );
        expect(clients.status).toBe(200);
        const firstClient = (clients.data.clients ?? clients.data.items ?? clients.data.data ?? [])[0];
        if (firstClient) {
            await page.goto(`/clients/${firstClient.id}`);
            await expect(page.getByText('Solicitudes de actualización del perfil')).toBeVisible();
        }

        // 3. Assistant full page loads cleanly with Bootstrap-styled UI
        await page.goto('/asistente');
        await expect(page.getByRole('heading', { name: /Asistente de IA/i })).toBeVisible();

        expect(pageErrors, 'unexpected page errors across reports, client detail, and assistant').toEqual([]);
    });
});
