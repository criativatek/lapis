import type { Locator, Page } from '@playwright/test';
import { execute, grid } from './support/data';
import { expect, test } from './support/fixtures';

/**
 * A identidade visual (`identidade.css`, só com `<html data-app>`) não pode pintar por cima
 * dos ESTADOS da grelha. Mede-se o estilo computado: as classes podem estar certas e uma regra
 * fora de `@layer` ganhar-lhes na mesma.
 */

/** A cor que o browser dá a um token do tema desta página. */
const token = (page: Page, name: string): Promise<string> =>
    page.evaluate((variable) => {
        const probe = document.body.appendChild(document.createElement('div'));
        probe.style.color = `var(${variable})`;
        const { color } = getComputedStyle(probe);
        probe.remove();

        return color;
    }, name);

const style = (
    target: Locator,
    property: 'borderTopColor' | 'borderTopStyle',
): Promise<string> =>
    target.evaluate(
        (element, name) => getComputedStyle(element)[name],
        property,
    );

const cell = (page: Page) => page.locator('input[data-cell="0-1"]');

async function openGrid(page: Page): Promise<void> {
    await page.goto(grid().path);
    await expect(page.locator('html[data-app]')).toHaveCount(1);
    await expect(cell(page)).toBeVisible();
}

test('uma célula inválida tem o contorno destrutivo', async ({ page }) => {
    await openGrid(page);
    const normal = await token(page, '--input');
    const destructive = await token(page, '--destructive');
    expect(await style(cell(page), 'borderTopColor')).toBe(normal);

    await cell(page).fill('abc');

    await expect(cell(page)).toHaveAttribute('aria-invalid', 'true');
    expect(await style(cell(page), 'borderTopColor')).toBe(destructive);
});

test('uma caixa só de leitura não tem o contorno normal', async ({ page }) => {
    execute(
        `update instruments set status = 'completed' where ulid = ?`,
        grid().instrumentUlid,
    );
    await openGrid(page);
    await expect(cell(page)).toHaveAttribute('readonly', '');

    expect(await style(cell(page), 'borderTopColor')).toBe('rgba(0, 0, 0, 0)');
});

test('a célula «Por avaliar» mantém o tracejado', async ({ page }) => {
    await openGrid(page);
    // Eva, n.º 5: a Q3 ficou por avaliar.
    const pending = page
        .getByRole('combobox', { name: /Estado de Eva .* em Q3/ })
        .locator('xpath=..');
    await expect(pending).toContainText('Por avaliar');

    expect(await style(pending, 'borderTopStyle')).toBe('dashed');
});
