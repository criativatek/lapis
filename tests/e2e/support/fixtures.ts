import { test as base, expect } from '@playwright/test';
import type { BrowserContext, Page } from '@playwright/test';
import { resetDatabase, settings } from './data';

/** `test` com a base reposta antes de cada teste. */
export const test = base.extend<{ freshDatabase: void }>({
    freshDatabase: [
        async ({}, use) => {
            await resetDatabase();
            await use();
        },
        { auto: true },
    ],
});

export { expect };

/** Para testes que terminam a sessão: nunca gastam a sessão partilhada. */
export const signedOut = { cookies: [], origins: [] };

export async function login(
    page: Page,
    email: string = settings.teacher,
): Promise<void> {
    await page.goto('/login');
    await page.locator('input[name=email]').fill(email);
    await page.locator('input[name=password]').fill(settings.password);
    await page.locator('button[type=submit]').click();
    // O login é do Inertia: o redirecionamento chega depois do clique.
    await page.waitForURL((url) => url.pathname === '/dashboard');
}

/** Uma visita do Inertia, como a de uma ligação da aplicação (entra no histórico). */
export async function visit(page: Page, path: string): Promise<void> {
    await page.evaluate((url) => {
        const app = (
            document.querySelector('#app') as unknown as {
                __vue_app__: {
                    config: {
                        globalProperties: {
                            $inertia: { visit: (url: string) => void };
                        };
                    };
                };
            }
        ).__vue_app__;

        app.config.globalProperties.$inertia.visit(url);
    }, path);
    await page.waitForURL((url) => url.pathname === path);
}

export async function signOutFromMenu(page: Page): Promise<void> {
    await page.locator('[data-test=sidebar-menu-button]').click();
    await page.locator('[data-test=logout-button]').click();
}

/** O estado HTTP de um pedido com a sessão atual, sem seguir redirecionamentos. */
export async function status(page: Page, path: string): Promise<number> {
    return (await page.request.get(path, { maxRedirects: 0 })).status();
}

/** Cabeçalhos para escrever com a sessão de um contexto, como a aplicação faz. */
export async function writeHeaders(
    context: BrowserContext,
): Promise<Record<string, string>> {
    const cookie = (await context.cookies()).find(
        (candidate) => candidate.name === 'XSRF-TOKEN',
    );

    return {
        'X-XSRF-TOKEN': decodeURIComponent(cookie?.value ?? ''),
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    };
}

/** Atrasa os pedidos a um endereço, para os apanhar a meio. */
export async function delayRequests(
    page: Page,
    pattern: string,
    milliseconds: number,
): Promise<void> {
    await page.route(pattern, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, milliseconds));
        await route.continue();
    });
}
