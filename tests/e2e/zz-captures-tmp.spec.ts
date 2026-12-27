import type { Page } from '@playwright/test';
import { query, settings } from './support/data';
import { expect, signedOut, test } from './support/fixtures';

const OUT = 'C:/Users/PCUser/lapis-preservation/retoma-20261224/superior-grelhas-20261227';

test.use({
    storageState: signedOut,
    testIdAttribute: 'data-test',
    channel: 'chromium',
    launchOptions: { args: ['--lang=pt-PT'] },
});
test.setTimeout(240_000);

const unit = () =>
    String(
        query(
            'select classes.ulid from classes join subjects on subjects.id = classes.subject_id where subjects.code = ?',
            'UF01',
        )[0].ulid,
    );

for (const scheme of ['light', 'dark'] as const) {
    for (const width of [1366, 390]) {
        test(`capturas ${scheme} ${width}`, async ({ page }) => {
            await page.emulateMedia({ colorScheme: scheme });
            await page.setViewportSize({ width, height: width === 390 ? 844 : 800 });
            const shot = async (name: string, full = true) => {
                await page.waitForTimeout(500);
                await page.screenshot({ path: `${OUT}/${scheme}-${width}-${name}.png`, fullPage: full });
            };
            const cell = (name: string, item: string) => page.getByLabel(`${item} de ${name}`, { exact: true });
            const fill = async (name: string, values: string[]) => {
                for (const [index, value] of values.entries()) {
                    await cell(name, `Q${index + 1}`).fill(value);
                    await cell(name, `Q${index + 1}`).press('Tab');
                }
            };
            const saved = () => expect(page.getByTestId('save-status')).toHaveText('Guardado');

            await page.goto('/login');
            await page.locator('input[name=email]').fill(settings.lecturer);
            await page.locator('input[name=password]').fill(settings.password);
            await page.locator('button[type=submit]').click();
            await page.waitForURL((url) => url.pathname !== '/login');

            const unitPath = `/superior/unidades/${unit()}`;
            await page.goto(`${unitPath}?separador=estudantes`);
            const close = page.getByRole('button', { name: 'Fechar' });
            if (await close.isVisible()) await close.click();
            await shot('01-unidade');
            await page.goto(`${unitPath}?separador=regime`);
            await shot('02-componentes');
            await page.goto(`${unitPath}?separador=classificacoes`);
            await page.getByText('Corrigir uma prova por questões').click();
            await shot('03-criar-grelha', false);
            await page.getByRole('button', { name: /Criar grelha de/ }).first().click();
            for (const [index, max] of ['10', '8', '12'].entries()) {
                await page.getByTestId(`item-max-${index}`).fill(max);
                await page.getByLabel(`Grupo da questão ${index + 1}`).fill(index < 2 ? 'Grupo I' : 'Grupo II');
            }
            await shot('04-questoes');
            await page.getByTestId('save-items').click();
            await page.waitForURL(/\/superior\/grelhas\/[^/]+$/);
            const gridPath = new URL(page.url()).pathname;
            await shot('05-grelha-vazia');

            await fill('Ana Exemplo', ['8', '6', '10']);
            await fill('Bruno Exemplo', ['7,5', '8']);
            await fill('Carla Exemplo', ['0', 'b', '12']);
            await fill('Eva Exemplo', ['10', 'n', '9,5']);
            await page.getByLabel('Estado de Diogo Exemplo').selectOption({ label: 'Faltou' });
            await page.getByLabel('Estado de Filipe Exemplo').selectOption({ label: 'Dispensado' });
            await cell('Gabriela Exemplo', 'Q1').fill('11');
            await cell('Gabriela Exemplo', 'Q1').press('Tab');
            await saved().catch(() => undefined);
            await shot('06-pontuacoes-e-erro', false);
            await cell('Gabriela Exemplo', 'Q1').fill('');
            await cell('Gabriela Exemplo', 'Q1').press('Tab');
            await saved();

            await page.route('**/celulas', (route) => route.abort());
            await cell('Hugo Exemplo', 'Q1').fill('9');
            await cell('Hugo Exemplo', 'Q1').press('Tab');
            await expect(page.getByTestId('save-failure')).toBeVisible();
            await shot('07a-sem-ligacao-por-guardar', false);
            page.on('dialog', (dialog) => void dialog.accept());
            await page.unroute('**/celulas');
            await page.goto('/superior');
            await page.goto(gridPath);
            await expect(cell('Hugo Exemplo', 'Q1')).toHaveValue('9');
            await saved();
            await shot('07b-retomada', false);
            await shot('08-totais');

            await page.getByTestId('open-review').click();
            await page.getByTestId('confirm-grid').waitFor();
            await shot('10a-conferencia');
            await page.getByTestId('confirm-grid').click();
            await expect(page.getByTestId('confirm-grid')).toBeDisabled();

            await page.goto(gridPath);
            await cell('Ana Exemplo', 'Q3').fill('7');
            await cell('Ana Exemplo', 'Q3').press('Tab');
            await saved();
            await shot('09-correcao', false);
            await page.getByTestId('open-review').click();
            await page.getByTestId('confirm-grid').waitFor();
            await shot('10b-conferencia-atualizacao');
            await page.getByTestId('confirm-grid').click();
            await expect(page.getByTestId('confirm-grid')).toBeDisabled();
            await page.getByTestId('open-results').click();
            await page.waitForURL(/separador=resultados/);
            await shot('11-pauta');
            await page.goto(`${unitPath}?separador=classificacoes`);
            await shot('12a-recuperar', false);
            await page.getByRole('link', { name: /Abrir a grelha de/ }).click();
            await expect(cell('Ana Exemplo', 'Q3')).toHaveValue('7');
            await shot('12b-grelha-recuperada', false);
        });
    }
}
