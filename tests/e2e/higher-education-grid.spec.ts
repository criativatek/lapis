import type { Page } from '@playwright/test';
import { query, settings } from './support/data';
import { expect, signedOut, test } from './support/fixtures';

/**
 * A grelha de correção por questões do Ensino Superior, do princípio ao fim: criar, definir as
 * questões, pontuar, interromper e retomar, conferir, confirmar e ver a pauta. Só dados fictícios.
 */
test.use({ storageState: signedOut, testIdAttribute: 'data-test' });
// Um percurso completo: várias páginas e gravações.
test.setTimeout(150_000);

async function signIn(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('input[name=email]').fill(settings.lecturer);
    await page.locator('input[name=password]').fill(settings.password);
    await page.locator('button[type=submit]').click();
    await page.waitForURL((url) => url.pathname !== '/login');
}

function unitUlid(): string {
    const [row] = query(
        'select classes.ulid from classes join subjects on subjects.id = classes.subject_id where subjects.code = ?',
        'UF01',
    );

    return String(row.ulid);
}

const scores = () =>
    query(
        `select higher_education_component_scores.score as score from higher_education_component_scores
           join enrollments on enrollments.id = higher_education_component_scores.enrollment_id
          order by enrollments.id`,
    ).map((row) => Number(row.score));

const row = (page: Page, name: string) =>
    page.locator('tbody tr', { hasText: name });
const cell = (page: Page, name: string, item: string) =>
    page.getByLabel(`${item} de ${name}`, { exact: true });
const saveStatus = (page: Page) => page.getByTestId('save-status');

test('grelha por questões: criar, corrigir, retomar, confirmar e consultar', async ({
    page,
}) => {
    await signIn(page);
    await page.goto(
        `/superior/unidades/${unitUlid()}?separador=classificacoes`,
    );
    await page.getByText('Corrigir uma prova por questões').click();
    await page
        .getByRole('button', { name: /Criar grelha de/ })
        .first()
        .click();

    for (const [index, max] of ['10', '8', '12'].entries()) {
        await page.getByTestId(`item-max-${index}`).fill(max);
    }

    await expect(page.getByTestId('items-total')).toHaveText(
        'Total: 30 pontos',
    );
    await page.getByTestId('save-items').click();
    await page.waitForURL(/\/superior\/grelhas\/[^/]+$/);
    const gridPath = new URL(page.url()).pathname;

    // Acima da cotação: fica assinalado (contorno de erro visível) e não se grava.
    await cell(page, 'Ana Exemplo', 'Q1').fill('11');
    await cell(page, 'Ana Exemplo', 'Q1').press('Enter');
    await expect(cell(page, 'Ana Exemplo', 'Q1')).toHaveAttribute(
        'aria-invalid',
        'true',
    );
    const [invalid, neutral] = await Promise.all(
        ['Ana Exemplo', 'Carla Exemplo'].map((name) =>
            cell(page, name, 'Q1').evaluate((input) => {
                const style = getComputedStyle(input);

                return `${style.borderTopColor} ${style.borderTopWidth}`;
            }),
        ),
    );
    expect(invalid).not.toBe(neutral);
    expect(invalid).toContain('2px');

    await cell(page, 'Ana Exemplo', 'Q1').fill('8');
    await cell(page, 'Ana Exemplo', 'Q2').fill('6');
    await cell(page, 'Ana Exemplo', 'Q3').fill('10');
    await cell(page, 'Bruno Exemplo', 'Q1').fill('7,5');
    await cell(page, 'Bruno Exemplo', 'Q1').press('Enter');
    await expect(cell(page, 'Carla Exemplo', 'Q1')).toBeFocused();
    await page
        .getByLabel('Estado de Diogo Exemplo')
        .selectOption({ label: 'Faltou' });
    await expect(saveStatus(page)).toHaveText('Guardado');
    await expect(row(page, 'Ana Exemplo')).toContainText('24 / 30');
    await expect(row(page, 'Bruno Exemplo')).toContainText('por corrigir');
    // Gravar não classifica.
    expect(scores()).toEqual([]);

    // Interromper e retomar.
    await page.goto('/superior');
    await page.goto(gridPath);
    await expect(cell(page, 'Ana Exemplo', 'Q3')).toHaveValue('10');
    await expect(cell(page, 'Bruno Exemplo', 'Q1')).toHaveValue('7,5');

    await page.getByTestId('open-review').click();
    await page.getByTestId('confirm-grid').click();
    await expect.poll(scores, { timeout: 30_000 }).toEqual([16, 0]);

    // Rever e corrigir um erro: a pauta só muda quando se confirma de novo.
    await page.goto(gridPath);
    await cell(page, 'Ana Exemplo', 'Q3').fill('7');
    await cell(page, 'Ana Exemplo', 'Q3').press('Tab');
    await expect(saveStatus(page)).toHaveText('Guardado');
    expect(scores()[0]).toBe(16);
    await page.getByTestId('open-review').click();
    await expect(
        page.locator('tbody tr', { hasText: 'Ana Exemplo' }),
    ).toContainText('Atualizar');
    await page.getByTestId('confirm-grid').click();
    await expect.poll(() => scores()[0], { timeout: 30_000 }).toBe(14);

    await page.getByTestId('open-results').click();
    await expect(
        page.locator('tbody tr', { hasText: 'Ana Exemplo' }).first(),
    ).toContainText('14');

    await page.goto(
        `/superior/unidades/${unitUlid()}?separador=classificacoes`,
    );
    await page.getByRole('link', { name: /Abrir a grelha de/ }).click();
    await expect(cell(page, 'Ana Exemplo', 'Q3')).toHaveValue('7');
});

test('dois separadores: o segundo recebe um conflito, sem sobrepor', async ({
    page,
    context,
}) => {
    await signIn(page);
    await page.goto(
        `/superior/unidades/${unitUlid()}?separador=classificacoes`,
    );
    await page.getByText('Corrigir uma prova por questões').click();
    await page
        .getByRole('button', { name: /Criar grelha de/ })
        .first()
        .click();

    for (const index of [0, 1, 2]) {
        await page.getByTestId(`item-max-${index}`).fill('10');
    }

    await page.getByTestId('save-items').click();
    await page.waitForURL(/\/superior\/grelhas\/[^/]+$/);

    const other = await context.newPage();
    await other.goto(page.url());

    await cell(page, 'Ana Exemplo', 'Q1').fill('9');
    await cell(page, 'Ana Exemplo', 'Q1').press('Tab');
    await expect(saveStatus(page)).toHaveText('Guardado');

    await cell(other, 'Ana Exemplo', 'Q1').fill('4');
    await cell(other, 'Ana Exemplo', 'Q1').press('Tab');
    await expect(saveStatus(other)).toHaveText('Em conflito (1)');
    await other.getByTestId('keep-stored').click();
    await expect(cell(other, 'Ana Exemplo', 'Q1')).toHaveValue('9');
    await expect(saveStatus(other)).toHaveText('Guardado');
});

test('grelha: copiar a estrutura, critério, exportar e imprimir', async ({
    page,
}) => {
    await signIn(page);
    const unit = `/superior/unidades/${unitUlid()}?separador=classificacoes`;
    await page.goto(unit);
    await page.getByText('Corrigir uma prova por questões').click();
    await page
        .getByRole('button', { name: /Criar grelha de/ })
        .first()
        .click();

    await page.getByTestId('item-max-0').fill('5');
    // O critério escrito antes de dividir fica na alínea a).
    await page.getByTestId('item-menu-0').click();
    await page.getByTestId('toggle-criterion-0').click();
    await page.getByTestId('item-criterion-0').fill('Define o conceito.');
    await page.getByTestId('item-menu-0').click();
    await page.getByTestId('split-0').click();
    await expect(page.getByTestId('item-criterion-0')).toHaveValue(
        'Define o conceito.',
    );
    await page.getByTestId('item-max-2').fill('10');
    await page.getByTestId('item-max-3').fill('5');
    await expect(page.getByTestId('items-total')).toHaveText(
        'Total: 20 pontos',
    );

    // Em ecrã estreito o grupo passa para cima e a designação fica com largura para se ler.
    const viewport = page.viewportSize()!;
    await page.setViewportSize({ width: 390, height: 844 });
    const box = (await page.getByTestId('item-label-0').boundingBox())!;
    expect(box.width).toBeGreaterThanOrEqual(150);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.getByTestId('save-items').scrollIntoViewIfNeeded();
    await page.screenshot({ path: 'test-results/grelha-questoes-390.png' });
    await page.setViewportSize(viewport);

    await page.getByTestId('save-items').click();
    await page.waitForURL(/\/superior\/grelhas\/[^/]+$/);

    await cell(page, 'Ana Exemplo', 'Q1 a)').click();
    await page.getByText('Critério de correção').click();
    await expect(page.getByTestId('active-criterion')).toContainText(
        'Define o conceito.',
    );
    await cell(page, 'Ana Exemplo', 'Q1 a)').fill('2');
    // Exportar guarda primeiro o que falta.
    await page.getByTestId('open-print').click();
    await page.waitForURL(/\/imprimir$/);
    await expect(page.getByTestId('print-block-0')).toContainText('2,5');
    const [download] = await Promise.all([
        page.waitForEvent('download'),
        page.getByTestId('export-csv').click(),
    ]);
    expect(download.suggestedFilename()).toMatch(
        /^ensino-superior-grelha-\d{8}\.csv$/,
    );
    await page.getByTestId('with-criteria').check();
    await expect(page.getByTestId('print-criteria')).toContainText(
        'Define o conceito.',
    );

    // Outra prova, a partir da mesma estrutura, sem pontuações.
    await page.goto(unit);
    await page
        .getByRole('button', { name: /Criar grelha de/ })
        .first()
        .click();
    await page.getByTestId('copy-source').selectOption({ index: 1 });
    await page.getByTestId('copy-apply').click();
    await expect(page.getByTestId('items-total')).toHaveText(
        'Total: 20 pontos',
    );
    await page.getByTestId('save-items').click();
    await page.waitForURL(/\/superior\/grelhas\/[^/]+$/);
    await expect(cell(page, 'Ana Exemplo', 'Q1 a)')).toHaveValue('');
});
