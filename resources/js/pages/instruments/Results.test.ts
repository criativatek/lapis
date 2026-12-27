import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { ResultsAnalysisProps } from '@/types/resultsAnalysis';
import Results from './Results.vue';

type MockForm = Record<string, unknown> & { errors: Record<string, string> };

const mocks = vi.hoisted(() => ({ forms: [] as MockForm[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: vi.fn(), post: vi.fn(), put: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        }) as unknown as MockForm;

        mocks.forms.push(form);

        return form;
    },
}));

function analysis(overrides: Partial<ResultsAnalysisProps['dimensions'][number]['analysis']> = {}) {
    return {
        universe: 20,
        classified: 18,
        partial: 0,
        out_of_scope: 1,
        missing: {
            total: 2, pending: 1, under_review: 0, absent: 1, absent_justified: 0,
            exempt: 0, not_applicable: 0, annulled: 0,
        },
        mean: '68.4',
        median: '70.0',
        min: '20.0',
        max: '98.0',
        threshold: { value: '49.5', available: true, below: { count: 4, percent: '22.2' }, at_or_above: { count: 14, percent: '77.8' } },
        quantitative: {
            total: 18,
            classes: [
                { key: 'c0', label: '[0, 10[', count: 0, percent: '0.0', below_threshold: true },
                { key: 'c4', label: '[40, 50[', count: 4, percent: '22.2', below_threshold: true },
                { key: 'c9', label: '[90, 100]', count: 2, percent: '11.1', below_threshold: false },
            ],
        },
        qualitative: {
            available: true,
            total: 18,
            unplaced: 0,
            categories: [
                { key: 'insuf', code: 'Insuf', label: 'Insuficiente', sequence: 1, is_negative: true, count: 4, percent: '22.2' },
                { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false, count: 8, percent: '44.4' },
                { key: 'bom', code: 'Bom', label: 'Bom', sequence: 3, is_negative: false, count: 6, percent: '33.3' },
            ],
        },
        ...overrides,
    };
}

function baseProps(overrides: Partial<ResultsAnalysisProps> = {}): ResultsAnalysisProps {
    return {
        availability: { official: true, status: 'official', status_label: 'Oficial', message: null },
        context: {
            kind: 'instrument',
            is_diagnostic: false,
            classificatory: true,
            counts_toward_classification: true,
            instrument: {
                ulid: 'instrument-a', title: 'Teste de Frações', applied_on: '2026-09-13',
                status: 'completed', status_label: 'Concluído', type: 'Teste', purpose: 'summative',
                purpose_label: 'Sumativa',
            },
            class: { ulid: 'class-a', label: '7.º C' },
            period: { label: '1.º Período' },
            absence_mode: 'zero_all', absence_mode_label: 'Ausências contam zero',
            threshold: { value: '49.5', label: '49,5 %', explanation: 'A escala 1-5 define 49,5 % como o início de «Suficiente».' },
            scale: {
                name: 'Escala 1-5', has_bands: true,
                bands: [
                    { key: 'insuf', code: 'Insuf', label: 'Insuficiente', sequence: 1, is_negative: true },
                    { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false },
                    { key: 'bom', code: 'Bom', label: 'Bom', sequence: 3, is_negative: false },
                ],
            },
            domains: [{ key: 'd1', id: 1, name: 'Conhecimento', weight_percent: '60.0' }],
            items_without_domain: 0,
            notes: ['Nota metodológica de exemplo.'],
        },
        students: [
            {
                enrollment_id: 1, class_number: 1, name: 'Ana Martins', status: 'classified', status_label: 'Classificado',
                global: { value: '72.4', value_precise: null, exact: '72.399123', band: { key: 'bom', code: 'Bom', label: 'Bom', sequence: 3, is_negative: false }, below_threshold: false, is_partial: false },
                domains: { d1: { value: '72.4', value_precise: null, exact: '72.399123', band: null, below_threshold: false, is_partial: false } },
            },
            {
                enrollment_id: 2, class_number: 2, name: 'Rui Santos', status: 'out_of_scope', status_label: 'Não aplicável — entrou depois',
                global: { value: null, value_precise: null, exact: null, band: null, below_threshold: null, is_partial: false },
                domains: {},
            },
        ],
        dimensions: [
            { key: 'global', label: 'Global', analysis: analysis() },
            { key: 'd1', label: 'Conhecimento', analysis: analysis({ mean: '50.0' }) },
        ],
        report: {
            title: 'Relatório — Teste de Frações', generated_at: '2026-09-25T10:00:00Z',
            sections: [
                { key: 'identification', title: 'Identificação', paragraphs: ['Teste de Frações, 7.º C.'], table: null },
                { key: 'differences', title: 'Principais diferenças estatísticas', paragraphs: ['Nada de relevante a assinalar.'], table: null },
            ],
        },
        note: { body: 'Observação inicial.', lock_version: 1, updated_at: '2026-09-24T18:00:00Z', updated_by: 'Prof. Ana' },
        can_edit: true,
        include_individual: false,
        links: {
            grid: '/instruments/instrument-a/grelha',
            results: '/instruments/instrument-a/resultados',
            report: '/instruments/instrument-a/resultados/relatorio',
            report_with_individual: '/instruments/instrument-a/resultados/relatorio?individual=1',
            note: '/instruments/instrument-a/resultados/nota',
        },
        ...overrides,
    };
}

describe('Results.vue', () => {
    it('mostra as secções pela ordem exigida, com o relatório depois dos indicadores/gráficos/tabelas', () => {
        const wrapper = mount(Results, { props: baseProps() });
        const headings = wrapper.findAll('h2').map((node) => node.text());

        const order = ['Resultados por aluno', 'Indicadores da turma', 'Distribuição', 'Resultados por domínio', 'Relatório descritivo'];
        const positions = order.map((title) => headings.indexOf(title));

        expect(positions.every((position) => position !== -1)).toBe(true);
        expect(positions).toEqual([...positions].sort((a, b) => a - b));
    });

    it('oferece «Imprimir / PDF» para a grelha imprimível, com ou sem resultados oficiais, e não num anulado', () => {
        const link = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('a').find((anchor) => anchor.text() === 'Imprimir / PDF');

        const official = mount(Results, { props: baseProps() });
        expect(link(official)?.attributes('href')).toBe('/instruments/instrument-a/impressao');

        const provisional = mount(Results, {
            props: baseProps({
                availability: { official: false, status: 'under_correction', status_label: 'Em correção', message: 'A correção ainda não está concluída.' },
                dimensions: [],
                students: [],
                report: null,
            }),
        });
        expect(link(provisional)?.attributes('href')).toBe('/instruments/instrument-a/impressao');

        const base = baseProps();
        const cancelled = mount(Results, {
            props: baseProps({ context: { ...base.context, instrument: { ...base.context.instrument, status: 'cancelled' } } }),
        });
        expect(link(cancelled)).toBeUndefined();
    });

    it('muda a média mostrada ao trocar de dimensão', async () => {
        const wrapper = mount(Results, { props: baseProps() });

        expect(wrapper.text()).toContain('68,4 %');

        const buttons = wrapper.findAll('button[aria-pressed]');
        const domainButton = buttons.find((button) => button.text() === 'Conhecimento');
        await domainButton?.trigger('click');

        expect(wrapper.text()).toContain('50,0 %');
    });

    it('D-4: o nível negativo da distribuição qualitativa é dito pelo nome, sem selo «abaixo do limiar» nem listras', () => {
        const wrapper = mount(Results, { props: baseProps() });
        const qualitative = wrapper.findAll('figure').find((figure) => figure.text().includes('Distribuição qualitativa'));

        expect(qualitative).toBeDefined();
        expect(qualitative!.text()).toContain('Insuficiente');
        expect(qualitative!.text()).not.toContain('abaixo do limiar');
        expect(qualitative!.find('.bar-stripe').exists()).toBe(false);
        expect(qualitative!.html()).not.toMatch(/rose-|red-/);
    });

    it('mostra só as categorias de «sem classificação» com contagem diferente de zero', () => {
        const wrapper = mount(Results, { props: baseProps() });

        expect(wrapper.text()).toContain('Por avaliar');
        expect(wrapper.text()).toContain('Ausentes');
        expect(wrapper.text()).not.toContain('Em revisão');
        expect(wrapper.text()).not.toContain('Ausências justificadas');
        expect(wrapper.text()).not.toContain('Dispensados');
    });

    it('diz sempre que um diagnóstico não contribui para as médias, sem aviso de configuração', () => {
        // A exclusão é garantida pelo motor, seja qual for o valor gravado —
        // por isso a frase não depende de counts_toward_classification.
        for (const counts of [false, true]) {
            const wrapper = mount(Results, {
                props: baseProps({ context: { ...baseProps().context, is_diagnostic: true, counts_toward_classification: counts } }),
            });

            expect(wrapper.text()).toContain('Avaliação diagnóstica');
            expect(wrapper.text()).toContain(
                'Os instrumentos de avaliação diagnóstica não contribuem para as médias classificativas.',
            );
            expect(wrapper.text()).not.toContain('contrário à regra do produto');
        }
    });

    it('não mostra avisos de diagnóstico quando não é diagnóstico', () => {
        const wrapper = mount(Results, { props: baseProps() });

        expect(wrapper.text()).not.toContain('Avaliação diagnóstica');
    });

    it('mostra o valor preciso a duas casas e a nota quando o servidor envia value_precise', () => {
        const props = baseProps();
        props.students[0].global = {
            value: '49.5', value_precise: '49.46', exact: '49.459999', band: null, below_threshold: true, is_partial: false,
        };

        const wrapper = mount(Results, { props });

        expect(wrapper.find('sup').exists()).toBe(true);
        expect(wrapper.text()).toContain('49,46 %');
        expect(wrapper.text()).toContain(
            'Valor apresentado com duas casas: o corte a uma casa sugeriria outra apreciação ou o outro lado do limiar; a apreciação usa o valor exato.',
        );
    });

    it('quando o instrumento não tem resultados oficiais, mostra só o estado, a ligação para os comentários e nenhum número', () => {
        const props = baseProps({
            availability: { official: false, status: 'under_correction', status_label: 'Em correção', message: 'A correção ainda não está concluída.' },
            dimensions: [],
            students: [],
            report: null,
        });

        const wrapper = mount(Results, { props });

        expect(wrapper.text()).toContain('Estado: Em correção');
        expect(wrapper.text()).toContain('A correção ainda não está concluída.');
        expect(wrapper.text()).toContain('As observações do professor estão agora em Comentários.');
        expect(wrapper.text()).not.toContain('Resultados por aluno');
        expect(wrapper.text()).not.toContain('Indicadores da turma');
        expect(wrapper.text()).not.toContain('68,4');
    });

    it('quando a escala não define limiar, mostra a explicação em vez do KPI «Inferiores a»', () => {
        const props = baseProps();
        props.context.threshold = { value: null, label: null, explanation: 'A escala não define um limiar inequívoco.' };

        for (const dimension of props.dimensions) {
            dimension.analysis.threshold = { value: null, available: false, below: null, at_or_above: null };
        }

        const wrapper = mount(Results, { props });

        expect(wrapper.text()).toContain('A escala não define um limiar inequívoco.');
        expect(wrapper.text()).not.toContain('Inferiores a');
    });

    it('já não edita as observações: aponta para o separador Comentários', () => {
        const wrapper = mount(Results, { props: baseProps({ can_edit: true }) });

        expect(wrapper.find('textarea').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Guardar observações');
        expect(wrapper.text()).toContain('As observações do professor estão agora em Comentários.');
        expect(wrapper.find('a[href="/instruments/instrument-a/comentarios"]').exists()).toBe(true);
    });

    it('mostra os quatro separadores do elemento, com Resultados ativo', () => {
        const wrapper = mount(Results, { props: baseProps() });
        const nav = wrapper.find('nav[aria-label="Secções do elemento de avaliação"]');

        expect(nav.text()).toContain('Grelha de correção');
        expect(nav.text()).toContain('Comentários');
        expect(nav.text()).toContain('Imprimir / PDF');
        expect(nav.find('[aria-current="page"]').text()).toBe('Resultados');
    });
});

describe('Results.vue — tabela por aluno: domínios, pontos e cores', () => {
    const band = { key: 'bom', code: 'Bom', label: 'Bom', sequence: 3, is_negative: false };
    const cellOf = (exact: string, extra: Record<string, unknown> = {}) => ({
        value: Number(exact).toFixed(1), value_precise: null, exact, band, below_threshold: false, is_partial: false, ...extra,
    });

    function twoDomains() {
        const props = baseProps();
        props.context.domains = [
            { key: 'd1', id: 1, name: 'Leitura', weight_percent: '50.0' },
            { key: 'd2', id: 2, name: 'Escrita', weight_percent: '50.0' },
        ];
        props.students = [
            {
                enrollment_id: 1, class_number: 1, name: 'Ana Martins', status: 'classified', status_label: 'Classificado',
                global: cellOf('79.43', { points_earned: '23.83', points_possible: '30.0000' }),
                domains: {
                    d1: cellOf('79.15', { points_earned: '15.83', points_possible: '20.00' }),
                    d2: cellOf('80', { points_earned: '8', points_possible: '10' }),
                },
            },
            {
                enrollment_id: 2, class_number: 2, name: 'Rui Santos', status: 'classified', status_label: 'Classificado',
                global: cellOf('40'),
                domains: {
                    d1: cellOf('40', { points_earned: '8', points_possible: '20' }),
                    d2: cellOf('40'),
                },
            },
        ];

        return props;
    }

    it('ordena as colunas: N.º | Aluno | domínios | Classificação do elemento | Apreciação global', () => {
        const wrapper = mount(Results, { props: twoDomains() });

        const headers = wrapper.findAll('thead th').map((th) => th.text());

        expect(headers.slice(0, 6)).toEqual(['N.º', 'Aluno', 'Leitura', 'Escrita', 'Classificação do elemento', 'Apreciação global']);
        // DEC-RESP-20261227-S: a média ponderada dos domínios não é a classificação do elemento.
        expect(wrapper.text()).not.toContain('Classificação global');
    });

    it('mostra pontos/cotação, percentagem e menção em cada domínio', () => {
        const wrapper = mount(Results, { props: twoDomains() });

        const cell = wrapper.findAll('tbody tr')[0].get('[data-testid="domain-cell-d1"]');

        expect(cell.get('[data-testid="domain-points"]').text()).toBe('15,83/20');
        expect(cell.text()).toContain('79,1 %');
        expect(cell.text()).toContain('Bom');
    });

    it('a classificação do elemento mostra a pontuação obtida sobre a cotação, com a mesma base da percentagem', () => {
        const wrapper = mount(Results, { props: twoDomains() });
        const rows = wrapper.findAll('tbody tr');

        // DEC-RESP-20261227-S: a fração e a percentagem são a mesma conta (23,83/30 = 79,43 %).
        expect(rows[0].get('[data-testid="global-points"]').text()).toBe('23,83/30 pts');
        expect(rows[0].get('[data-testid="global-percent"]').text()).toContain('79,4 %');
        expect(rows[0].text()).not.toContain('(soma)');
        // Sem as parcelas do servidor não se inventam pontos.
        expect(rows[1].find('[data-testid="global-points"]').exists()).toBe(false);
        expect(rows[1].get('[data-testid="domain-points"]').text()).toBe('8/20');
    });

    it('colore a percentagem: vermelho abaixo de 49,5 %, verde acima da média, e diz porquê', () => {
        const wrapper = mount(Results, { props: twoDomains() });
        const rows = wrapper.findAll('tbody tr');

        expect(rows[0].get('[data-testid="global-percent"]').classes()).toContain('text-green-700');
        expect(rows[0].get('[data-testid="global-percent"]').text()).toContain('Superior à média da turma');
        expect(rows[1].get('[data-testid="global-percent"]').classes()).toContain('text-red-700');
        expect(rows[1].get('[data-testid="global-percent"]').attributes('title')).toBe('Inferior a 49,5 %');
        expect(rows[0].get('[data-testid="domain-cell-d1"] [data-testid="domain-percent"]').classes()).toContain('text-green-700');
    });

    it('o limiar usa o valor exato: 49,5 exato não é vermelho, 49,499999 é', () => {
        const props = twoDomains();
        props.students[0].global = cellOf('49.5');
        props.students[1].global = cellOf('49.499999');

        const wrapper = mount(Results, { props });
        const rows = wrapper.findAll('tbody tr');

        expect(rows[0].get('[data-testid="global-percent"]').classes()).not.toContain('text-red-700');
        expect(rows[1].get('[data-testid="global-percent"]').classes()).toContain('text-red-700');
    });

    it('mantém os ramos «Não aplicável» e sem valor com o colspan dos domínios', () => {
        const props = twoDomains();
        props.students[0] = { ...props.students[0], status: 'out_of_scope', status_label: 'Não aplicável — entrou depois', global: { ...cellOf('0'), value: null, exact: null, band: null }, domains: {} };

        const wrapper = mount(Results, { props });
        const row = wrapper.findAll('tbody tr').find((tr) => tr.text().includes('Ana Martins'))!;
        const cells = row.findAll('td');

        expect(cells[2].attributes('colspan')).toBe('2');
        expect(cells[3].text()).toBe('Não aplicável — entrou depois');
    });
    it('mostra a «Análise por questão» também durante a correção, e nada quando não vem', () => {
        const item = {
            code: 'Q1', content: 'Frações', group_id: 1, quota: '10', is_bonus: false, without_quota: false,
            covered: 4, assessed: 1, mean_points: '8', mean_percent: '80.0', full: 0, partial: 1, zero: 0,
            minimum: '8', maximum: '8', pending: 3, absent: 0, exempt: 0, not_applicable: 0, other: 0,
        };
        const base = baseProps();
        const inCorrection = mount(Results, {
            props: {
                ...base,
                availability: { official: false, status: 'in_correction', status_label: 'Em correção', message: 'Ainda em correção.' },
                item_analysis: {
                    covered: 4, caution: null, note: 'Nota.', domain_note: '', bonus_note: '', questions_without_domain: 0,
                    questions: [item], groups: [], domains: [], contents: [], signals: [],
                },
            },
        });

        expect(inCorrection.get('[data-testid="item-analysis"]').text()).toContain('1 de 4');
        expect(inCorrection.text()).not.toContain('Resultados por aluno');
        expect(mount(Results, { props: baseProps() }).find('[data-testid="item-analysis"]').exists()).toBe(false);
    });
});
