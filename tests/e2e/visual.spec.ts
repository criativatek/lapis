import { expect, test } from './support/fixtures';
import {
    frozen,
    openScreen,
    screens,
    sessionOf,
    themes,
} from './support/pages';

/**
 * Regressão visual: cada página principal, em claro e em escuro, contra a imagem
 * de referência do sistema operativo onde corre.
 */
for (const theme of themes) {
    for (const screen of screens) {
        test.describe(`${screen.name} (${theme.name})`, () => {
            test.use({
                ...sessionOf(screen),
                ...frozen,
                colorScheme: theme.colorScheme,
                ...(screen.viewport ? { viewport: screen.viewport } : {}),
            });

            test('igual à referência', async ({ page }) => {
                await openScreen(page, screen);
                await screen.shows(page);

                await expect(page).toHaveScreenshot(
                    `${screen.name}-${theme.name}.png`,
                    {
                        fullPage: true,
                        animations: 'disabled',
                        // A versão muda a cada publicação (e a largura do texto
                        // com ela: tapa-se o rodapé da aplicação inteiro) e os pseudónimos dos
                        // alunos são sorteados a cada seed. As datas e o ano
                        // letivo são fixos (seeder e servidor na mesma data).
                        mask: [
                            // Só o rodapé da aplicação (`AppFooter`).
                            page.locator(
                                'footer:has([data-test="footer-whats-new"])',
                            ),
                            page.getByText(/^\s*ALU-/),
                        ],
                    },
                );
            });
        });
    }
}
