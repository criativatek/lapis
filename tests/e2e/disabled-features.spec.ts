import { grid, query, settings } from './support/data';
import {
    expect,
    login,
    signedOut,
    status,
    test,
    writeHeaders,
} from './support/fixtures';

/**
 * As funcionalidades desligadas não existem. O ambiente e2e não define nenhuma
 * chave: testa-se o que a aplicação faz por omissão.
 */
// A única ligação para a Sala de Aula está na página de uma aula, que este cenário
// não tem (o horário é do plano Pro): aqui prova-se que as rotas não existem.
test('a Sala de Aula responde 404', async ({ page, context }) => {
    await page.goto('/dashboard');
    expect(await status(page, '/dashboard')).toBe(200);
    expect(await status(page, '/sala-de-aula')).toBe(404);

    const headers = await writeHeaders(context);
    const preferences = await page.request.put('/sala-de-aula/preferencias', {
        headers,
        data: {},
    });
    const item = await page.request.post('/sala-de-aula/itens', {
        headers,
        data: {},
    });
    expect([preferences.status(), item.status()]).toEqual([404, 404]);
});

test('o formulário de registos não oferece nem aceita os valores da Fase 1', async ({
    page,
    context,
}) => {
    const path = `/classes/${grid().classUlid}/records`;
    const total = () =>
        query('select count(*) as total from evidence_records')[0].total;
    await page.goto(path);

    const kinds = page.locator('form select').first().locator('option');
    // Controlo: os tipos de sempre lá estão.
    await expect(kinds.filter({ hasText: 'Falta de material' })).toHaveCount(1);

    for (const label of [
        'Observação comportamental',
        'Empenho',
        'Equipamento indisponível',
    ]) {
        await expect(kinds.filter({ hasText: label }), label).toHaveCount(0);
    }

    const before = total();
    const [enrollment] = query(
        'select id from enrollments where class_number = 1',
    );
    const response = await page.request.post(path, {
        headers: await writeHeaders(context),
        data: {
            kind: 'engagement',
            occurred_at: new Date().toISOString().slice(0, 10),
            description: 'Registo fictício.',
            enrollment_ids: [enrollment.id],
        },
        maxRedirects: 0,
    });
    expect(response.status()).toBe(422);
    expect(Object.keys((await response.json()).errors)).toContain('kind');
    expect(total()).toBe(before);
});

test.describe('turma de demonstração', () => {
    test.use({ storageState: signedOut });

    test('uma conta nova não a vê nem lhe chega', async ({ page }) => {
        // O colega ainda não tem nada no seu espaço: é quem a veria.
        await login(page, settings.colleague);
        await expect(
            page.getByRole('link', { name: 'Painel do Professor' }),
        ).toBeVisible();
        await expect(page.locator('a[href^="/demonstracao"]')).toHaveCount(0);

        for (const path of [
            '/demonstracao',
            '/demonstracao/pauta',
            '/demonstracao/reuniao',
        ]) {
            expect(await status(page, path), path).toBe(404);
        }
    });
});
