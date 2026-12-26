import { teacherState } from './support/data';
// O `test` das fixtures confirma primeiro que o servidor é o destes testes.
import { login, test as setup } from './support/fixtures';

setup('sessão da professora fictícia', async ({ page }) => {
    await login(page);
    await page.context().storageState({ path: teacherState });
});
