import type { Page } from '@playwright/test';
import { execute, frozenNow, grid } from './data';
import { expect, signedOut } from './fixtures';

export type Screen = {
    name: string;
    path: () => string;
    signedOut?: boolean;
};

/** As páginas principais, para as imagens de referência e a acessibilidade. */
export const screens: Screen[] = [
    { name: 'login', path: () => '/login', signedOut: true },
    { name: 'painel', path: () => '/dashboard' },
    { name: 'turmas', path: () => '/classes' },
    { name: 'turma', path: () => `/classes/${grid().classUlid}` },
    { name: 'grelha', path: () => grid().path },
    {
        name: 'pauta',
        path: () => `/classes/${grid().classUlid}/pauta-avaliacao`,
    },
    { name: 'criar-turma', path: () => '/classes/create' },
    {
        name: 'criar-elemento',
        path: () => `/classes/${grid().classUlid}/instruments/create`,
    },
];

export const themes = [
    { name: 'claro', colorScheme: 'light' as const },
    { name: 'escuro', colorScheme: 'dark' as const },
];

export const sessionOf = (screen: Screen) =>
    screen.signedOut ? { storageState: signedOut } : {};

/** O mesmo instante no servidor (cabeçalho) e no browser. */
export const frozen = { extraHTTPHeaders: { 'X-E2E-Now': frozenNow } };

/** Abre a página num estado repetível: data fixa, sem a faixa legal, tudo carregado. */
export async function openScreen(page: Page, screen: Screen): Promise<void> {
    execute(
        'update users set privacy_notice_dismissed_at = ?',
        '2027-01-01 00:00:00',
    );
    await page.clock.setFixedTime(new Date(frozenNow));
    const response = await page.goto(screen.path());
    expect(response?.status()).toBe(200);
    await page.waitForLoadState('networkidle');
    await expect(page.getByRole('heading').first()).toBeVisible();
    await page.evaluate(async () => {
        await document.fonts.ready;
    });
}
