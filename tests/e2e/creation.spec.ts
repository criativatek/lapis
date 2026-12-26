import type { Page } from '@playwright/test';
import { query, settings } from './support/data';
import { expect, login, signedOut, test, visit } from './support/fixtures';

/** O primeiro contacto e a criação do que um professor precisa para trabalhar. */
test.use({ storageState: signedOut });

/** O que correr mal no browser, seja qual for a página. */
function browserErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(`${page.url()}: ${message.text()}`);
        }
    });

    return errors;
}

/** A organização pessoal de uma conta: é a ela que tudo o que se cria tem de pertencer. */
function organizationOf(email: string): number {
    const [row] = query(
        `select organizations.id from organizations
           join users on users.id = organizations.owner_id
          where users.email = ?`,
        email,
    );

    return Number(row.id);
}

test('primeiro contacto: um caminho claro para começar e nada partido', async ({
    page,
}) => {
    const errors = browserErrors(page);
    await login(page, settings.newcomer);

    const main = page.locator('main').last();
    await expect(main.getByText('Como começar').first()).toBeVisible();
    await expect(main.getByText('Próximo passo')).toBeVisible();
    await expect(
        main.getByText(
            'O ano letivo é o único passo indispensável para começar',
        ),
    ).toBeVisible();
    await expect(
        main.getByRole('link', { name: 'Criar ano letivo' }).first(),
    ).toHaveAttribute('href', /academic-years/);

    // Todas as entradas do menu abrem, mesmo sem nada criado.
    const links = await page
        .locator('[data-slot=sidebar] a[href]')
        .evaluateAll((anchors) =>
            anchors.map((a) => new URL((a as HTMLAnchorElement).href).pathname),
        );
    expect(links.length).toBeGreaterThan(10);

    for (const path of new Set(links)) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBeLessThan(400);
        await page.waitForLoadState('networkidle');
        await expect(page.locator('main').last(), path).not.toBeEmpty();
    }

    expect(errors).toEqual([]);
});

test('ano letivo, disciplina, turma e elemento de avaliação, do zero', async ({
    page,
}) => {
    const errors = browserErrors(page);
    await login(page, settings.newcomer);
    const organization = organizationOf(settings.newcomer);

    // Ano letivo, com as datas que o formulário sugere.
    await page
        .locator('main')
        .last()
        .getByRole('link', { name: 'Criar ano letivo' })
        .first()
        .click();
    await page.waitForURL(/\/academic-years/);

    if (!page.url().endsWith('/create')) {
        await page.getByRole('link', { name: 'Novo ano letivo' }).click();
    }

    await page.getByRole('button', { name: 'Guardar ano letivo' }).click();
    await page.waitForURL((url) => url.pathname === '/academic-years');
    const years = () =>
        query(
            'select id from academic_years where organization_id = ?',
            organization,
        );
    expect(years()).toHaveLength(1);

    // Disciplina: basta o nome.
    await visit(page, '/subjects');
    await page.getByRole('button', { name: 'Nova disciplina' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Nome').fill('Ciências Naturais');
    await dialog.getByRole('button', { name: 'Guardar' }).click();
    await expect(dialog).toHaveCount(0);
    const subjects = query(
        'select id from subjects where organization_id = ? and name = ?',
        organization,
        'Ciências Naturais',
    );
    expect(subjects).toHaveLength(1);

    // Turma, ainda sem perfil de avaliação.
    await page.getByRole('link', { name: /Criar a primeira turma/ }).click();
    await page.waitForURL((url) => url.pathname === '/classes/create');
    await page.getByLabel('Designação').fill('8.º B');
    await page.locator('#academic_year_id').selectOption({ index: 1 });
    await page.locator('#subject_id').selectOption({ index: 1 });
    await page.getByRole('button', { name: 'Criar turma' }).click();
    await page.waitForURL(/\/classes\/[0-9a-z]{26}$/);
    const [schoolClass] = query(
        `select id, academic_year_id, subject_id from classes
          where organization_id = ? and label = ?`,
        organization,
        '8.º B',
    );
    expect(Number(schoolClass.academic_year_id)).toBe(Number(years()[0].id));
    expect(Number(schoolClass.subject_id)).toBe(Number(subjects[0].id));
    expect(
        query(
            `select role from class_teachers
              where class_id = ? and user_id = (select id from users where email = ?)`,
            Number(schoolClass.id),
            settings.newcomer,
        ),
    ).toEqual([expect.objectContaining({ role: 'owner' })]);

    // Elemento de avaliação: sem perfil, guarda-se para continuar depois.
    await page
        .getByRole('link', { name: 'Novo elemento de avaliação' })
        .click();
    await page.waitForURL(/\/instruments\/create$/);
    await fillInstrument(page, 'Ficha de diagnóstico');
    await page
        .getByRole('button', { name: 'Guardar e continuar depois' })
        .click();
    await expect
        .poll(() =>
            query(
                `select status from instruments
                      where class_id = ? and title = ?`,
                Number(schoolClass.id),
                'Ficha de diagnóstico',
            ).map((row) => row.status),
        )
        .toEqual(['draft']);
    expect(errors).toEqual([]);
});

test('numa turma com perfil, o elemento fica logo com grelha', async ({
    page,
}) => {
    await login(page);
    const [schoolClass] = query(
        'select id, ulid, organization_id from classes where label = ?',
        '7.º A',
    );
    await page.goto(`/classes/${schoolClass.ulid}/instruments/create`);
    await fillInstrument(page, 'Questão-aula de gramática');
    // Sem um domínio escolhido não há grelha.
    await page.getByRole('checkbox', { name: 'Gramática' }).check();

    await page
        .getByRole('button', { name: 'Preparar grelha de correção' })
        .click();
    await page.waitForURL(/\/instruments\/[0-9a-z]{26}$/);

    await expect(page.locator('input[data-cell="0-0"]')).toBeVisible();
    const [instrument] = query(
        `select organization_id, class_id, status from instruments where title = ?`,
        'Questão-aula de gramática',
    );
    expect(Number(instrument.organization_id)).toBe(
        Number(schoolClass.organization_id),
    );
    expect(Number(instrument.class_id)).toBe(Number(schoolClass.id));
});

async function fillInstrument(page: Page, title: string): Promise<void> {
    await page.locator('#quick-title').fill(title);
    await page
        .locator('#quick-instrument-type')
        .selectOption({ label: 'Ficha' });
    await page.locator('#quick-applied-on').fill('2026-11-10');
    await page.locator('#quick-period').selectOption({ index: 1 });
}

test('registo de uma conta nova pelo formulário público', async ({ page }) => {
    const errors = browserErrors(page);
    const email = 'registo.novo@lapis.test';
    await page.goto('/register');
    await page.locator('input[name=name]').fill('Professor Registado');
    await page.locator('input[name=email]').fill(email);
    await page.locator('input[name=password]').fill('So-para-testes-e2e-2026!');
    await page
        .locator('input[name=password_confirmation]')
        .fill('So-para-testes-e2e-2026!');
    await page.getByRole('button', { name: 'Criar conta' }).click();

    // Antes de entrar na aplicação, o endereço tem de ser confirmado.
    await page.waitForURL((url) => url.pathname === '/email/verify');
    const [user] = query(
        'select email_verified_at, terms_accepted_at from users where email = ?',
        email,
    );
    expect(user.email_verified_at).toBeNull();
    expect(user.terms_accepted_at).not.toBeNull();
    expect(organizationOf(email)).toBeGreaterThan(0);

    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/email\/verify$/);
    expect(errors).toEqual([]);
});
