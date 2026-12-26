import { test as setup } from '@playwright/test';
import { teacherState } from './support/data';
import { login } from './support/fixtures';

setup('sessão da professora fictícia', async ({ page }) => {
    await login(page);
    await page.context().storageState({ path: teacherState });
});
