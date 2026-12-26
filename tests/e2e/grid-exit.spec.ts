import type { Page } from '@playwright/test';
import { changeElsewhere, grid, query, score } from './support/data';
import type { Grid } from './support/data';
import {
    delayRequests,
    expect,
    login,
    signedOut,
    signOutFromMenu,
    status,
    test,
    visit,
} from './support/fixtures';

/**
 * As classificações escritas na grelha não se perdem ao sair dela (#500).
 * Cada teste escreve em Q2 da primeira aluna (31 no cenário) e confere o valor
 * NA BASE DE DADOS, não na caixa.
 */

let data: Grid;
let q2: number;

test.beforeEach(() => {
    data = grid();
    q2 = data.itemIds[1];
});

const cell = (page: Page) => page.locator('input[data-cell="0-1"]');
const saved = () => score(q2, 1);
const path = (page: Page) => new URL(page.url()).pathname;
const menuLink = (page: Page) =>
    page.getByRole('link', { name: 'Painel do Professor' });
const dialog = (page: Page) => page.getByRole('dialog');

/** Chega à grelha como um professor, de outra página da aplicação. */
async function openGrid(page: Page): Promise<void> {
    await page.goto('/dashboard');
    await expect(menuLink(page)).toBeVisible();
    // Deixar o Painel assentar: já se viu uma navegação pedida logo a seguir à
    // montagem não arrancar, numa máquina carregada.
    await page.waitForLoadState('networkidle');
    await visit(page, '/classes');
    await visit(page, data.path);
    await expect(cell(page)).toBeVisible();
}

/**
 * «Grava e só então sai»: quando a grelha desaparece, o valor JÁ tem de estar no
 * servidor. Sem esperar por ele, de propósito: uma gravação que chegasse uns
 * segundos depois da saída seria um acaso, não a garantia.
 */
async function leftGridSaving(page: Page, value: number): Promise<void> {
    await expect(cell(page)).toHaveCount(0);
    expect(saved()).toBe(value);
}

async function type(page: Page, value: string): Promise<void> {
    await cell(page).click();
    await cell(page).fill(value);
}

test.describe('sair da grelha grava o que está escrito', () => {
    test(
        '«Atrás» meio segundo depois de escrever',
        { tag: '@webkit' },
        async ({ page }) => {
            await openGrid(page);
            await type(page, '37');
            await page.waitForTimeout(500);
            expect(saved(), 'a gravação automática ainda não correu').toBe(31);

            await page.goBack();

            await leftGridSaving(page, 37);
            expect(path(page)).toBe('/classes');
            await expect(dialog(page)).toHaveCount(0);
        },
    );

    test('«Avançar»', { tag: '@webkit' }, async ({ page }) => {
        await openGrid(page);
        await visit(page, '/dashboard');
        await page.goBack();
        await expect.poll(() => path(page)).toBe(data.path);
        await expect(cell(page)).toHaveValue('31');
        await type(page, '36');
        expect(saved()).toBe(31);

        await page.goForward();

        await leftGridSaving(page, 36);
        expect(path(page)).toBe('/dashboard');
        await expect(dialog(page)).toHaveCount(0);
    });

    test('«Atrás» num browser sem Navigation API', async ({ page }) => {
        await page.addInitScript(() =>
            Object.defineProperty(window, 'navigation', {
                value: undefined,
                configurable: true,
            }),
        );
        await openGrid(page);
        await type(page, '35');

        await page.goBack();

        await leftGridSaving(page, 35);
        expect(path(page)).toBe('/classes');
    });

    test('uma ligação do menu', { tag: '@webkit' }, async ({ page }) => {
        await openGrid(page);
        await type(page, '34');
        expect(saved()).toBe(31);

        await menuLink(page).click();

        await leftGridSaving(page, 34);
        expect(path(page)).toBe('/dashboard');
    });

    test('«Guardar e continuar», depois de uma falha de rede', async ({
        page,
        context,
    }) => {
        await openGrid(page);
        await type(page, '33');
        await context.setOffline(true);
        await menuLink(page).click();
        await expect(dialog(page)).toBeVisible();
        expect(path(page)).toBe(data.path);
        expect(saved()).toBe(31);

        await context.setOffline(false);
        await page.getByRole('button', { name: 'Guardar e continuar' }).click();

        await leftGridSaving(page, 33);
        expect(path(page)).toBe('/dashboard');
    });
});

test.describe('o que não se pode gravar não sai sem perguntar', () => {
    test('nota acima da cotação', async ({ page }) => {
        await openGrid(page);
        await type(page, '999');

        await menuLink(page).click();

        await expect(dialog(page)).toBeVisible();
        expect(path(page)).toBe(data.path);
        await page.getByRole('button', { name: 'Continuar a editar' }).click();
        await expect(dialog(page)).toHaveCount(0);
        await expect(cell(page)).toHaveValue('999');
        expect(saved()).toBe(31);

        await menuLink(page).click();
        await page.getByRole('button', { name: 'Sair sem guardar' }).click();
        await expect.poll(() => path(page)).toBe('/dashboard');
        expect(saved()).toBe(31);
    });

    test('texto que não é uma nota', async ({ page }) => {
        await openGrid(page);
        await type(page, 'abc');
        await expect(
            page.getByText('Há classificações inválidas'),
        ).toBeVisible();

        await menuLink(page).click();

        await expect(dialog(page)).toBeVisible();
        expect(path(page)).toBe(data.path);
        expect(saved()).toBe(31);
    });
});

/**
 * A sessão terminou. Espera-se PRIMEIRO pela página pública: um pedido feito
 * a meio, com a mesma sessão, consumiria o «flash» que confirma a gravação à
 * grelha, e o teste passaria a medir outra coisa.
 */
async function signedOutNow(page: Page): Promise<void> {
    await page.waitForURL((url) => url.pathname === '/');
    expect(await status(page, '/dashboard')).toBe(302);
}

test.describe('terminar sessão com a grelha aberta', () => {
    test.use({ storageState: signedOut });

    test.beforeEach(async ({ page }) => {
        await login(page);
        await openGrid(page);
    });

    test(
        'uma nota escrita há um segundo grava-se antes de sair',
        { tag: '@webkit' },
        async ({ page }) => {
            await type(page, '32');
            await page.waitForTimeout(1000);
            expect(saved()).toBe(31);

            await signOutFromMenu(page);

            await signedOutNow(page);
            expect(saved()).toBe(32);
        },
    );

    test('com 999 pergunta e a sessão continua', async ({ page }) => {
        await type(page, '999');

        await signOutFromMenu(page);

        await expect(dialog(page)).toBeVisible();
        await page.getByRole('button', { name: 'Continuar a editar' }).click();
        expect(await status(page, '/dashboard')).toBe(200);
        expect(path(page)).toBe(data.path);
        expect(saved()).toBe(31);
    });

    test('com um conflito diz que a sessão não terminou, e deixa terminar mesmo assim', async ({
        page,
    }) => {
        changeElsewhere(q2, 1, 9);
        await type(page, '13');

        await signOutFromMenu(page);

        const blocked = page.getByTestId('blocked-exit-dialog');
        await expect(blocked).toContainText('A sessão não terminou');
        expect(await status(page, '/dashboard')).toBe(200);
        expect(saved(), 'o valor gravado por outra pessoa não se perde').toBe(
            9,
        );

        await blocked
            .getByRole('button', { name: 'Terminar sessão mesmo assim' })
            .click();

        await signedOutNow(page);
        expect(saved()).toBe(9);
    });
});

test('uma gravação lenta com o «Conteúdo» na fila não inventa um conflito', async ({
    page,
}) => {
    await openGrid(page);
    await delayRequests(page, '**/scores', 2500);
    const content = page.locator(`[data-content-item="${data.itemIds[0]}"]`);
    const label = () =>
        query(
            'select label from instrument_items where id = ?',
            data.itemIds[0],
        )[0].label;

    const sent = page.waitForRequest((request) =>
        request.url().endsWith('/scores'),
    );
    await type(page, '30');
    await cell(page).press('ArrowRight');
    await sent;
    // O «Conteúdo» muda com a gravação das notas ainda em voo: fica na fila.
    await content.click();
    await content.fill('Leitura do texto');
    await content.press('Tab');

    await expect.poll(label).toBe('Leitura do texto');
    expect(saved()).toBe(30);
    await expect(page.getByTestId('stale-notice')).toHaveCount(0);

    // E a mesma célula volta a gravar-se sem «alterado noutro sítio».
    await type(page, '29');
    await menuLink(page).click();
    await expect.poll(() => path(page)).toBe('/dashboard');
    expect(saved()).toBe(29);
});

test.describe('foco inicial (só numa célula de nota vazia e à vista)', () => {
    const focused = (page: Page) => page.locator('input[data-cell]:focus');
    // Eva, n.º 5: a Q3 ficou por avaliar.
    const emptyCell = (page: Page) => page.locator('input[data-cell="4-2"]');

    test('com a célula vazia à vista, o foco vai para ela', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1366, height: 1300 });
        await openGrid(page);

        await expect(focused(page)).toHaveAttribute('data-cell', '4-2');
        await expect(focused(page)).toHaveValue('');
        await expect(focused(page)).toBeInViewport({ ratio: 1 });
    });

    test('com a célula vazia fora do ecrã, não põe o foco em nenhuma', async ({
        page,
    }) => {
        await openGrid(page);
        await expect(emptyCell(page)).not.toBeInViewport({ ratio: 1 });

        // O foco, quando há, é posto logo a seguir à montagem.
        await page.waitForTimeout(500);
        await expect(focused(page)).toHaveCount(0);
    });
});
