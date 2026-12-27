import { execute, grid } from './support/data';
import { expect, test } from './support/fixtures';

/**
 * Cada página assinala uma e uma só entrada do menu, e nenhuma outra se parece com a atual
 * (fundo na linha, filete ou peso 600) — incluindo «Aulas e Sumários», que se distingue só
 * pelo marcador âmbar no ícone e por um peso ligeiramente maior.
 */
const pages = (): [string, string][] => {
    const { classUlid, instrumentUlid } = grid();
    const turma = `/classes/${classUlid}`;

    return [
        ['/dashboard', 'Painel do Professor'],
        ['/classes', 'Turmas'],
        ['/classes/create', 'Turmas'],
        [turma, 'Turmas'],
        ['/students', 'Alunos'],
        ['/instruments', 'Elementos de Avaliação'],
        [`${turma}/instruments/create`, 'Elementos de Avaliação'],
        [`/instruments/${instrumentUlid}/edit`, 'Elementos de Avaliação'],
        ['/assessments', 'Grelhas de correção'],
        [`/instruments/${instrumentUlid}`, 'Grelhas de correção'],
        [`/instruments/${instrumentUlid}/resultados`, 'Grelhas de correção'],
        [`${turma}/classifications`, 'Grelhas de correção'],
        ['/self-assessments', 'Autoavaliações'],
        ['/avaliacao/pautas', 'Pautas de Avaliação'],
        [`${turma}/pauta-avaliacao`, 'Pautas de Avaliação'],
        [`${turma}/pauta-avaliacao/historico`, 'Pautas de Avaliação'],
        ['/results', 'Turma'],
        [`${turma}/results/estatistica`, 'Turma'],
        ['/evolucao', 'Aluno'],
        ['/colaboracao/pedidos', 'Colaboração'],
        ['/interventions', 'Estratégias e Medidas'],
        ['/records', 'Registos'],
        [`/records?tab=panorama&class=${classUlid}`, 'Registos'],
        ['/reports', 'Relatórios'],
        ['/reports/novo', 'Relatórios'],
        ['/calendar', 'Calendário do Ano Letivo'],
        ['/academic-years', 'Ano letivo e disciplinas'],
        ['/timetable', 'Horário do Professor'],
        ['/lessons', 'Aulas e Sumários'],
        ['/assessment-profiles', 'Perfis de Avaliação'],
        ['/settings/profile', 'Configurações'],
        ['/help', 'Centro de Ajuda'],
        ['/support', 'Suporte'],
        ['/superior', 'Painel'],
        ['/superior?vista=unidades', 'Unidades curriculares'],
        ['/superior?vista=anos', 'Anos letivos'],
    ];
};

/** O Pro, só na base descartável: é com ele que «Aulas e Sumários» existe. */
function activatePro(): void {
    execute(
        `update organization_subscriptions set
            plan_id = (select id from plans where key = 'pro'),
            plan_version_id = (select v.id from plan_versions v join plans p on p.id = v.plan_id
                                where p.key = 'pro' order by v.version desc limit 1)
          where organization_id = (select organization_id from classes order by id limit 1)`,
    );
    // O Ensino Superior, para o menu próprio dele também ser verificado.
    execute(
        `insert into organization_module_overrides (organization_id, module_id, enabled, reason)
         values ((select organization_id from classes order by id limit 1),
                 (select id from modules where key = 'higher_education'), 1, 'e2e')`,
    );
    execute('update users set privacy_notice_dismissed_at = ?', '2027-01-01');
}

test('uma só entrada assinalada em cada página', async ({ page }) => {
    test.setTimeout(600_000);
    activatePro();

    for (const [path, label] of pages()) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(200);

        const items = page.locator(
            '[data-slot=sidebar] [data-sidebar=menu-button]:not([data-size=lg])',
        );
        const current = items.and(page.locator('[data-active=true]'));
        await expect(current, path).toHaveCount(1);
        await expect(current, path).toContainText(label);
        // «Onde estou» nunca fica escondido num grupo recolhido.
        await expect(current, path).toBeVisible();

        const lookingCurrent = await items.evaluateAll((elements) =>
            elements
                .filter((element) => {
                    const style = getComputedStyle(element);
                    const mark = getComputedStyle(element, '::before');

                    return (
                        Number(style.fontWeight) >= 600 ||
                        style.backgroundColor !== 'rgba(0, 0, 0, 0)' ||
                        (mark.content !== 'none' && mark.display !== 'none')
                    );
                })
                .map((element) => element.textContent?.trim()),
        );
        expect(lookingCurrent, path).toHaveLength(1);
    }
});

test('no telemóvel o menu é claro, com alvos de 44 px e sem scroll horizontal', async ({
    page,
}) => {
    execute('update users set privacy_notice_dismissed_at = ?', '2027-01-01');

    for (const viewport of [
        { width: 390, height: 844 },
        { width: 844, height: 390 },
    ]) {
        await page.setViewportSize(viewport);
        await page.goto('/dashboard');
        await page.getByTestId('mobile-nav-menu').click();

        const sheet = page.locator('[data-mobile=true]');
        await expect(sheet).toBeVisible();
        await sheet.getByTestId('nav-setup-toggle').click();
        await expect(
            sheet.getByRole('link', { name: /Suporte/ }),
        ).toBeAttached();

        const heights = await sheet
            .locator('[data-sidebar=menu-button], [data-testid=nav-setup-toggle]')
            .evaluateAll((elements) =>
                elements
                    .filter((element) => element.checkVisibility())
                    .map((element) => element.getBoundingClientRect().height),
            );
        expect(Math.min(...heights)).toBeGreaterThanOrEqual(44);
        expect(
            await sheet.evaluate(
                (element) => element.scrollWidth <= element.clientWidth,
            ),
        ).toBe(true);

        const support = sheet.getByRole('link', { name: /Suporte/ });
        await support.scrollIntoViewIfNeeded();
        await expect(support).toBeInViewport();
    }
});
