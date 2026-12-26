import type { Page } from '@playwright/test';
import { execute, frozenNow, grid } from './data';
import { expect, signedOut } from './fixtures';

export type Screen = {
    name: string;
    path: () => string;
    signedOut?: boolean;
    /** Para a imagem, onde a janela normal deixaria conteúdo num scroll interno. */
    viewport?: { width: number; height: number };
    /** O conteúdo que a página tem de mostrar antes de se comparar a imagem. */
    shows: (page: Page) => Promise<void>;
};

const text = async (page: Page, ...expected: (string | RegExp)[]) => {
    for (const value of expected) {
        await expect(page.getByText(value).first()).toBeVisible();
    }
};

// Há tabelas repetidas só para impressão: conta a linha que se vê.
const row = (page: Page, name: string) =>
    page
        .locator('main table tbody tr')
        .filter({ hasText: name })
        .filter({ visible: true })
        .first();

const students = [
    'Ana Marques',
    'Bruno Teixeira',
    'Carolina Nunes',
    'Diogo Ferreira',
    'Eva Salgado',
    'Filipe Andrade',
];

/** As notas do cenário, por aluno e questão (vazio = sem nota). */
const marks = [
    ['34', '31', '16'],
    ['28', '24', '11'],
    ['38', '36', '18'],
    ['', '', ''],
    ['22', '19', ''],
    ['', '', ''],
];

async function gridShowsScores(page: Page): Promise<void> {
    for (const [line, values] of marks.entries()) {
        for (const [column, value] of values.entries()) {
            await expect(
                page.locator(`input[data-cell="${line}-${column}"]`),
            ).toHaveValue(value);
        }
    }

    const totals = [
        /81\s*\/\s*100/,
        /63\s*\/\s*100/,
        /92\s*\/\s*100/,
        /Faltou/,
        /41 pontos/,
    ];

    for (const [line, total] of totals.entries()) {
        await expect(row(page, students[line])).toContainText(total);
    }
}

async function sheetShowsResults(page: Page): Promise<void> {
    const results = [
        /82,1%\s*4\s*77,5%\s*4\s*80,0%\s*4[^%]*80,0%\s*4/,
        /66,2%\s*3\s*60,0%\s*3\s*55,0%\s*3[^%]*61,3%\s*3/,
        /93,1%\s*5\s*90,0%\s*5\s*90,0%\s*5[^%]*91,3%\s*5/,
        /Faltou/,
        /52,1%\s*3\s*47,5%\s*2[^%]*50,1%\s*3/,
    ];

    for (const [line, expected] of results.entries()) {
        await expect(row(page, students[line])).toContainText(expected);
    }
}

/** As páginas principais, para as imagens de referência e a acessibilidade. */
export const screens: Screen[] = [
    {
        name: 'login',
        path: () => '/login',
        signedOut: true,
        shows: (page) => text(page, 'Entrar na sua conta', 'Entrar'),
    },
    {
        name: 'painel',
        path: () => '/dashboard',
        shows: (page) =>
            text(
                page,
                /Corrigir «Teste de Compreensão Leitora»/,
                '1 de 5 alunos por corrigir',
            ),
    },
    {
        name: 'turmas',
        path: () => '/classes',
        shows: (page) => text(page, '7.º A', '6 alunos'),
    },
    {
        name: 'turma',
        path: () => `/classes/${grid().classUlid}`,
        shows: async (page) => {
            await text(page, /1 aluno por corrigir/);

            for (const student of students) {
                await expect(row(page, student)).toBeVisible();
            }
        },
    },
    {
        name: 'grelha',
        path: () => grid().path,
        viewport: { width: 1920, height: 1600 },
        shows: gridShowsScores,
    },
    {
        name: 'pauta',
        path: () => `/classes/${grid().classUlid}/pauta-avaliacao`,
        shows: sheetShowsResults,
    },
    {
        name: 'criar-turma',
        path: () => '/classes/create',
        shows: (page) => text(page, 'Nova turma', 'Designação'),
    },
    {
        name: 'criar-elemento',
        path: () => `/classes/${grid().classUlid}/instruments/create`,
        shows: (page) =>
            text(page, /Novo Elemento de Avaliação/, 'Domínios avaliados'),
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
