import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import DemoTryChanges from '@/components/demo/DemoTryChanges.vue';
import type { DemoPageProps, DemoVariation } from '@/lib/demo';
import type { DemoAnalysis, DemoAnalysisDimension, DemoEditor } from '@/lib/demoRecalculation';
import scenario from '../../../demo/portugues-7.v1.json';
import snapshot from '../../../demo/portugues-7.v1.snapshot.json';
import DomainResults from './DomainResults.vue';
import EvaluationSheet from './EvaluationSheet.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        props: { href: { type: String, default: '' }, preserveScroll: { type: Boolean, default: false } },
        setup: (props, { attrs, slots }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
    router: { visit: vi.fn(), get: vi.fn(), post: vi.fn(), reload: vi.fn() },
    usePage: () => ({ url: '/demonstracao/pauta', props: { modules: ['classes'] } }),
    useForm: <T extends object>(data: T) => ({ ...data, errors: {}, processing: false, post: vi.fn(), clearErrors: vi.fn() }),
}));

type Snapshot = typeof snapshot;

/** As props exatamente como o DemoClassController as monta a partir do snapshot. */
function propsFor(variationKey: string | null): DemoPageProps {
    const data = snapshot as unknown as Snapshot & { variations: DemoVariation[] };
    const variation = data.variations.find((candidate) => candidate.key === variationKey) ?? null;

    return {
        notice: data.notice,
        demoClass: data.class,
        rules: data.rules,
        scale: data.scale,
        domains: data.domains,
        students: data.students,
        studentKeys: data.student_keys,
        instruments: data.instruments,
        sheet: data.sheet,
        teacherDecisionExample: data.teacher_decision_example,
        variations: data.variations.map(({ key, title, summary }) => ({ key, title, summary })),
        variation,
        editor: editorFor(),
    } as unknown as DemoPageProps;
}

/** O editor como o DemoClassController o monta: os elementos que contam e os factos do cenário. */
function editorFor(): DemoEditor {
    const editable = snapshot.calculation.instruments.map((instrument) => instrument.key);
    const instruments = scenario.instruments.filter((instrument) => editable.includes(instrument.key));

    return {
        scenario: scenario.key,
        maxChanges: 40,
        instruments: instruments.map((instrument) => ({
            key: instrument.key,
            title: instrument.title,
            applied_on: instrument.applied_on,
            items: instrument.items.map((item) => ({ code: item.code, label: item.label, points: item.points, bonus: 'bonus' in item && item.bonus === true })),
        })),
        cells: Object.fromEntries(instruments.map((instrument) => [instrument.key, (scenario.cells as Record<string, object>)[instrument.key] ?? {}])) as DemoEditor['cells'],
        weights: Object.fromEntries(scenario.domains.map((domain) => [domain.key, domain.weight])),
    };
}

const noAnalysis: { analysis: DemoAnalysis; variationAnalysis: null } = {
    analysis: { global: {} as DemoAnalysisDimension, domains: {} },
    variationAnalysis: null,
};

function sheetPage(variationKey: string | null = null) {
    return mount(EvaluationSheet, { props: propsFor(variationKey) });
}

function nameOf(key: string): string {
    return snapshot.students.find((student) => student.key === key)!.name;
}

describe('demo/EvaluationSheet — a pauta fictícia, só de leitura', () => {
    it('com um exemplo escolhido há um atalho para a pauta junto do detalhe; sem ele, não', () => {
        const key = snapshot.variations[0].key;

        expect(sheetPage().find('[data-testid="demo-jump-sheet-example"]').exists()).toBe(false);
        expect(sheetPage(key).get('[data-testid="demo-variation-detail"] [data-testid="demo-jump-sheet-example"]').attributes('href')).toBe('#demo-sheet-title');
    });

    it('mostra a pauta antes das caixas de experimentar, com um atalho para elas', () => {
        const page = sheetPage();
        const html = page.html();

        expect(html.indexOf('id="demo-sheet-title"')).toBeLessThan(html.indexOf('data-testid="demo-experience"'));
        expect(html.indexOf('data-testid="demo-experience"')).toBeLessThan(html.indexOf('data-testid="demo-try"'));
        expect(page.get('[data-testid="demo-jump-try"]').attributes('href')).toBe('#demo-experience-title');
        expect(page.get('[data-testid="demo-banner"]').text()).toContain('cria um perfil em rascunho seu');
    });

    it('mostra a faixa permanente e a saída imediata', () => {
        const page = sheetPage();
        const banner = page.find('[data-testid="demo-banner"]');

        expect(banner.text()).toContain('Turma de demonstração · dados fictícios');
        expect(page.find('[data-testid="demo-exit"]').attributes('href')).toBe('/dashboard');
        expect(page.find('[data-testid="demo-exit"]').text()).toContain('Sair da demonstração');
    });

    it('mostra os 24 alunos fictícios na grelha', () => {
        const text = sheetPage().text();

        for (const student of snapshot.students) {
            expect(text).toContain(student.name);
        }
    });

    it('diz que as variações são exemplos predefinidos e aponta para o recálculo livre', () => {
        const page = sheetPage();
        const experience = page.find('[data-testid="demo-experience"]');

        expect(experience.text()).toContain('Experimente concluir esta avaliação e descubra o que muda.');
        expect(experience.text()).toContain('São exemplos predefinidos');
        expect(experience.text()).toContain('use «Experimente alterar»');
        expect(page.find('[data-testid="demo-try-notice"]').text()).toContain('Recálculo sobre os dados fictícios');
        expect(page.find('[data-testid="demo-try-notice"]').text()).toContain('Nada é guardado');
    });

    it('nunca mostra um zero onde o motor não deu valor: «—»', () => {
        const page = sheetPage();
        const cells = page.findAll('table td').map((cell) => cell.text().trim());

        expect(cells).toContain('—');
        expect(cells.filter((text) => /^0([,.]0+)?\s*%?$/.test(text))).toEqual([]);
    });

    it('não oferece ações de escrita: nem botões de decidir, nem formulários', () => {
        const page = sheetPage();

        expect(page.findAll('form')).toHaveLength(0);
        expect(page.text()).not.toContain('Atribuir');
    });

    it('a única ação é «Usar este perfil como ponto de partida», que só abre um diálogo (D13)', () => {
        for (const page of [sheetPage(), mount(DomainResults, { props: { ...propsFor(null), ...noAnalysis } })]) {
            const action = page.get('[data-testid="demo-profile-starter-open"]');

            expect(action.text()).toBe('Usar este perfil como ponto de partida');
            expect(action.attributes('type')).toBe('button');
        }
    });

    it('com «Concluir a correção» mostra os valores anteriores e posteriores que o motor deu', () => {
        const page = sheetPage('concluir-correcao');
        const comparison = page.find('[data-testid="demo-comparison"]');
        const rows = comparison.findAll('tbody tr').map((row) => row.text());

        const bento = rows.find((row) => row.includes(nameOf('s2')))!;
        expect(bento).toContain('nível 2');
        expect(bento).toContain('nível 3');
        expect(bento).toContain('Muda o nível proposto.');

        expect(rows.find((row) => row.includes(nameOf('s4')))).toContain('o nível mantém-se');
        expect(rows.find((row) => row.includes(nameOf('s11')))).toContain('Passa a ter aviso de cobertura.');
        expect(page.find('[data-testid="demo-reset"]').attributes('href')).toBe('/demonstracao/pauta');
        expect(page.find('[data-testid="demo-variation-concluir-correcao"]').attributes('aria-current')).toBe('true');
    });

    it('mostra a proposta calculada ao lado de uma decisão fictícia diferente, sem a gravar', () => {
        const decision = sheetPage().find('[data-testid="demo-teacher-decision"]');

        expect(decision.find('[data-testid="demo-decision-proposal"]').text()).toContain('3 — Suficiente');
        expect(decision.find('[data-testid="demo-decision-decided"]').text()).toContain('4 — Bom');
        expect(decision.text()).toContain('nenhuma decisão é gravada');
    });

    it('identifica o elemento diagnóstico e o que ficou em correção', () => {
        const instruments = sheetPage().find('[data-testid="demo-instruments"]').text();

        expect(instruments).toContain('Diagnóstico · não conta para a classificação');
        expect(instruments).toContain('alunos com questões obrigatórias por corrigir');
    });

    it('acessibilidade: um h1, regiões com nome, navegação com página atual e tabelas com cabeçalhos', () => {
        const page = sheetPage('concluir-correcao');

        expect(page.findAll('h1')).toHaveLength(1);

        for (const section of page.findAll('section[aria-labelledby]')) {
            expect(page.find(`#${section.attributes('aria-labelledby')}`).exists()).toBe(true);
        }

        expect(page.find('nav[aria-label="Páginas da demonstração"] [aria-current="page"]').text()).toBe('Pauta');

        for (const region of page.findAll('[role="region"]')) {
            expect(region.attributes('aria-label')).toBeTruthy();
            expect(region.attributes('tabindex')).toBe('0');
        }

        expect(page.find('[data-testid="demo-comparison"] caption').exists()).toBe(true);
        expect(page.findAll('[data-testid="demo-comparison"] th[scope="col"]').length).toBeGreaterThan(0);

        for (const link of page.findAll('a')) {
            expect(link.text().trim().length).toBeGreaterThan(0);
        }
    });
});

describe('demo/DomainResults — os resultados por domínio', () => {
    it('mostra os cinco domínios com as ponderações de exemplo', () => {
        const page = mount(DomainResults, { props: { ...propsFor(null), ...noAnalysis } });

        for (const domain of snapshot.domains) {
            expect(page.find(`[data-testid="demo-domain-${domain.key}"]`).text()).toContain(domain.name);
        }

        expect(page.find('nav [aria-current="page"]').text()).toBe('Resultados por domínio');
    });

    it('com as outras ponderações põe ao lado o que o motor deu e mostra as ponderações novas', () => {
        const page = mount(DomainResults, { props: { ...propsFor('outras-ponderacoes'), ...noAnalysis } });
        const writing = page.find('[data-testid="demo-domain-ESCRITA"]');

        expect(writing.text()).toContain('Com o exemplo');
        expect(writing.text()).toContain('30,0%');
        expect(page.find('[data-testid="demo-reset"]').attributes('href')).toBe('/demonstracao/dominios');
    });

    it('mostra «—» e nunca 0 quando um domínio não tem valor', () => {
        const page = mount(DomainResults, { props: { ...propsFor(null), ...noAnalysis } });
        const cells = page.findAll('td').map((cell) => cell.text().trim());

        expect(cells.filter((text) => /^0([,.]0+)?\s*%?/.test(text))).toEqual([]);
    });
});

describe('demo/EvaluationSheet — o recálculo livre com um exemplo predefinido escolhido', () => {
    /** O que o servidor devolve: a pauta do original com as alterações e os elementos do ORIGINAL, recontados. */
    function recalculation(pendingOpinion: number) {
        const data = snapshot as unknown as { sheet: DemoVariation['sheet']; domains: DemoVariation['domains']; instruments: DemoPageProps['instruments'] };

        return {
            sheet: data.sheet,
            domains: data.domains,
            analysis: noAnalysis.analysis,
            changes: 4,
            instruments: data.instruments.map((instrument) =>
                instrument.is_diagnostic ? instrument : { ...instrument, completion_refused: null, recalculated: true, pending: instrument.key === 'opin' ? pendingOpinion : 0 },
            ),
        };
    }

    function rowOf(page: ReturnType<typeof sheetPage>, title: string): string {
        return page.findAll('[data-testid="demo-instruments"] li').map((row) => row.text()).find((text) => text.includes(title))!;
    }

    it('com «Concluir a correção» escolhido, o recálculo diz que o exemplo deixou de estar aplicado e a lista de elementos acompanha', async () => {
        const page = sheetPage('concluir-correcao');
        const opinion = snapshot.instruments.find((instrument) => instrument.key === 'opin')!.title;

        // Antes: o exemplo aplicado diz «Concluído».
        expect(rowOf(page, opinion)).toContain('Concluído');
        expect(page.find('[data-testid="demo-variation-left"]').exists()).toBe(false);

        page.findComponent(DemoTryChanges).vm.$emit('result', recalculation(0));
        await flushPromises();

        expect(page.get('#demo-sheet-title').text()).toContain('alterações experimentadas');
        const note = page.get('[data-testid="demo-variation-left"]');
        expect(note.text()).toContain('deixou de estar aplicado');
        expect(note.text()).toContain('Concluir a correção');
        // A lista é a do original, com a contagem do recálculo: nunca «Concluído» por cima de uma pauta original.
        expect(rowOf(page, opinion)).toContain('Em correção · todas as classificações registadas');
        expect(page.get('[data-testid="demo-instruments-recalculated"]').text()).toContain('concluir a correção é um passo do professor');

        page.findComponent(DemoTryChanges).vm.$emit('result', recalculation(8));
        await flushPromises();
        expect(rowOf(page, opinion)).toContain('Em correção · 8 alunos com classificações por registar');

        // «Repor o exemplo» volta ao exemplo escolhido, sem a nota.
        page.findComponent(DemoTryChanges).vm.$emit('result', null);
        await flushPromises();
        expect(page.find('[data-testid="demo-variation-left"]').exists()).toBe(false);
        expect(rowOf(page, opinion)).toContain('Concluído');
    });
});
