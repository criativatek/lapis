import type { Page } from '@playwright/test';
import { grid } from './support/data';
import {
    expect,
    login,
    signedOut,
    signOutFromMenu,
    test,
    visit,
} from './support/fixtures';

/** Num computador da escola, «Atrás» depois de terminar sessão não mostra nada do professor. */
test.use({ storageState: signedOut });

const student = (page: Page) => page.getByText('Ana Marques');

test(
    'a página da turma não volta com «Atrás»',
    { tag: '@webkit' },
    async ({ page }) => {
        await login(page);
        const classPath = `/classes/${grid().classUlid}`;
        const response = await page.request.get(classPath);
        expect(response.headers()['cache-control']).toBe('no-store, private');

        await visit(page, classPath);
        await expect(
            student(page).filter({ visible: true }).first(),
        ).toBeVisible();
        // Cifrada no histórico: um ArrayBuffer, nunca o objeto da página.
        expect(
            await page.evaluate(
                () =>
                    (history.state as { page?: unknown }).page instanceof
                    ArrayBuffer,
            ),
        ).toBe(true);

        await visit(page, '/dashboard');
        await signOutFromMenu(page);
        await page.waitForURL((url) => url.pathname === '/');

        // Passo a passo, até à página da turma. Cada uma tem de voltar a ser pedida
        // ao servidor (que manda para o login) em vez de ser redesenhada da memória.
        // O endereço na barra pode ficar o antigo; o que se vê é o formulário.
        for (const path of ['/dashboard', classPath]) {
            const asked = page.waitForResponse(
                (answer) =>
                    new URL(answer.url()).pathname === path &&
                    answer.status() === 302,
            );
            await page.goBack();
            await asked;
            await page.waitForLoadState('networkidle');
            await expect(page.locator('input[name=password]')).toBeVisible();
            await expect(student(page)).toHaveCount(0);
        }
    },
);
