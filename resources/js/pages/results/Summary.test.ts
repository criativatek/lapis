import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { Synopsis } from '@/lib/synopsis';
import Summary from './Summary.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: vi.fn() },
}));

/**
 * O QUADRO SÍNTESE, VISTA «POR DOMÍNIO» — a grelha lida por blocos.
 *
 * A REGRA DE PRODUTO QUE ESTES TESTES DEFENDEM: um professor tem de conseguir
 * responder a «como é que este aluno terminou em Oralidade?» sem inferir que a
 * coluna «Final», encostada ao desempenho acumulado dentro do bloco de um
 * domínio, era a média contínua final. A conclusão do ano vive num bloco
 * próprio, domínio a domínio, e o global fecha-o uma vez só.
 *
 * O CENÁRIO É O REAL. Álvaro Simões, Oralidade: 77,3 % no 1.º semestre, 47,5 %
 * no 2.º, e 62,4 % de média final — a média dos dois, sem pesos declarados. Os
 * números não são calculados no browser: chegam no payload, e é isso que estes
 * testes verificam que a grelha mostra sem lhes tocar.
 */

const LEVELS = [
    { code: '1', label: 'Muito Insuficiente', sequence: 1, is_negative: true },
    { code: '2', label: 'Insuficiente', sequence: 2, is_negative: true },
    { code: '3', label: 'Suficiente', sequence: 3, is_negative: false },
    { code: '4', label: 'Bom', sequence: 4, is_negative: false },
    { code: '5', label: 'Muito Bom', sequence: 5, is_negative: false },
];

const SUFICIENTE = { code: '3', label: 'Suficiente', sequence: 3, is_negative: false };
const BOM = { code: '4', label: 'Bom', sequence: 4, is_negative: false };

const DOMAINS = [
    { id: 1, ulid: 'dom-oralidade', name: 'Oralidade' },
    { id: 2, ulid: 'dom-leitura', name: 'Leitura' },
];

const PERIODS = [
    { id: 1, ulid: 'per-1', label: '1.º Semestre', sequence: 1, closes_the_year: false },
    // A ÚLTIMA UNIDADE VEM MARCADA PELO SERVIDOR, nunca deduzida da posição.
    { id: 2, ulid: 'per-2', label: '2.º Semestre', sequence: 2, closes_the_year: true },
];

function continuousUnit(periodId: number, label: string, value: string | null) {
    return {
        period_id: periodId,
        label,
        kind_label: 'Semestre',
        weight_percent: '50.0000',
        normalized_value: value,
        counted: value !== null,
        level: null,
    };
}

/** A leitura contínua final de um domínio, tal como o servidor a envia. */
function continuousReading(
    first: string | null,
    second: string | null,
    final: string | null,
    level: typeof SUFICIENTE | null,
    decided: (typeof SUFICIENTE & { scale_level_id: number }) | null = null,
) {
    return {
        units: [continuousUnit(1, '1.º Semestre', first), continuousUnit(2, '2.º Semestre', second)],
        counted_units: [first, second].filter((value) => value !== null).length,
        normalized_value: final,
        proposal: { value: level?.code ?? null, state: 'ok', is_percentage: false },
        level,
        decision: decided === null ? null : { final: decided, final_value: null },
    };
}

function synopsis(decidedOralidade = false): Synopsis {
    return {
        moments: [],
        domains: [
            { domain_id: 1, name: 'Oralidade', sequence: 0, color: '#DCEAFB', weight_percent: '50.0000' },
            { domain_id: 2, name: 'Leitura', sequence: 1, color: '#E1F0E1', weight_percent: '50.0000' },
        ],
        students: [
            {
                enrollment_id: 10,
                enrollment_ulid: 'enr-alvaro',
                class_number: 3,
                name: 'Álvaro Simões',
                moments: [],
                continuous: continuousReading('80.000000', '70.000000', '75.000000', BOM),
                continuous_domains: {
                    // O CENÁRIO DE QA, fixado aqui: 77,3 e 47,5 dão 62,4.
                    1: continuousReading(
                        '77.300000',
                        '47.500000',
                        '62.400000',
                        SUFICIENTE,
                        decidedOralidade ? { ...BOM, scale_level_id: 4 } : null,
                    ),
                    2: continuousReading('82.000000', '92.000000', '87.000000', BOM),
                },
                elements: [],
            },
        ],
        continuous: {
            units: [
                { period_id: 1, label: '1.º Semestre', kind_label: 'Semestre', weight_percent: '50.0000' },
                { period_id: 2, label: '2.º Semestre', kind_label: 'Semestre', weight_percent: '50.0000' },
            ],
            weights_declared: false,
        },
        elements: [],
        periods: [
            { id: 1, ulid: 'per-1', label: '1.º Semestre', kind_label: 'Semestre', sequence: 1 },
            { id: 2, ulid: 'per-2', label: '2.º Semestre', kind_label: 'Semestre', sequence: 2 },
        ],
    };
}

function periodCell(periodId: number, label: string, weighted: string, accumulated: string) {
    return {
        period_id: periodId,
        period_label: label,
        weighted_average: weighted,
        accumulated_average: accumulated,
        coverage_warning: false,
        evolution: null,
        domains: DOMAINS.map((domain) => ({
            domain_id: domain.id,
            weighted_average: weighted,
            accumulated_average: accumulated,
            coverage_warning: false,
            evolution: null,
            self_assessment: null,
            mention: { scale_level_id: 3, ...SUFICIENTE },
        })),
        self_assessment: null,
        classification: null,
    };
}

function props(options: { decided?: boolean; canDecide?: boolean } = {}) {
    return {
        schoolClass: {
            ulid: 'class-1',
            label: '7.º A',
            subject: 'Português',
            academic_year: '2025/2026',
            has_profile: true,
            scale_name: 'Escala 1 a 5',
        },
        decision: {
            label: 'Nível atribuído',
            classifies_by_level: true,
            levels: LEVELS.map((level, index) => ({ id: index + 1, code: level.code, label: level.label })),
            min_value: null,
            max_value: null,
        },
        scaleBands: LEVELS,
        canExportToInovar: false,
        canViewStudentProgress: true,
        canDecideDomains: options.canDecide ?? true,
        printDocument: {
            identity: { name: 'Escola Teste', header_lines: ['Rua A'], footer_note: 'Nota da escola', is_configured: true, logo_url: null },
            issued_at: '2026-10-23T18:30:00+01:00',
            issued_label: 'Emitido a 23/10/2026, 18:30',
        },
        progression: {
            periods: PERIODS,
            domains: DOMAINS,
            students: [
                {
                    enrollment_id: 10,
                    enrollment_ulid: 'enr-alvaro',
                    name: 'Álvaro Simões',
                    class_number: 3,
                    periods: [
                        periodCell(1, '1.º Semestre', '77.300000', '75.000000'),
                        periodCell(2, '2.º Semestre', '47.500000', '60.000000'),
                    ],
                },
            ],
        },
        synopsis: synopsis(options.decided ?? false),
    };
}

const stubs = {
    ClassSynopsisTable: true,
    AccumulatedBreakdownPanel: true,
    FinalDomainDecisionDialog: true,
    EmptyState: true,
    Heading: true,
};

/** A vista «Por domínio», que é a que estes testes olham. */
async function domainsView(options: { decided?: boolean; canDecide?: boolean } = {}): Promise<VueWrapper> {
    const wrapper = mount(Summary, { props: props(options), global: { stubs } });

    await wrapper.findAll('button[role="tab"]')[1].trigger('click');

    return wrapper;
}

/** As células de dados da linha do aluno, por ordem. */
function bodyCells(wrapper: VueWrapper): string[] {
    return wrapper.findAll('tbody td').map((cell) => cell.text().trim());
}

async function withoutQuantitative(wrapper: VueWrapper): Promise<VueWrapper> {
    await wrapper.findAll('input[type="checkbox"]')[0].setValue(false);

    return wrapper;
}

/**
 * O SEGUNDO CONTROLO: a leitura acumulada sai da grelha, e mais nada muda.
 *
 * Encontrado pelo RÓTULO e não pela posição: dois controlos lado a lado trocam
 * de ordem à primeira mudança de layout, e um índice trocado faria este teste
 * afirmar coisas sobre o controlo errado sem nunca falhar.
 */
async function withoutAccumulated(wrapper: VueWrapper): Promise<VueWrapper> {
    const label = wrapper.findAll('label').find((candidate) => candidate.text().includes('desempenho acumulado'));

    if (label === undefined) {
        throw new Error('O controlo «Mostrar desempenho acumulado» não está no ecrã.');
    }

    await label.find('input[type="checkbox"]').setValue(false);

    return wrapper;
}

/**
 * A MESMA TURMA COM TRÊS PERÍODOS — porque nada nesta grelha pode saber quantas
 * unidades um ano letivo tem (§2). Uma largura escrita à mão desalinharia todas
 * as colunas à direita dela, e num quadro deste tamanho isso lê-se como o
 * resultado de outro aluno.
 */
async function threePeriodsView(): Promise<VueWrapper> {
    const base = props();
    const periods = [
        { id: 1, ulid: 'per-1', label: '1.º Período', sequence: 1, closes_the_year: false },
        { id: 2, ulid: 'per-2', label: '2.º Período', sequence: 2, closes_the_year: false },
        { id: 3, ulid: 'per-3', label: '3.º Período', sequence: 3, closes_the_year: true },
    ];

    const wrapper = mount(Summary, {
        props: {
            ...base,
            progression: {
                ...base.progression,
                periods,
                students: [
                    {
                        ...base.progression.students[0],
                        periods: periods.map((period) =>
                            periodCell(period.id, period.label, '70.000000', '68.000000'),
                        ),
                    },
                ],
            },
        },
        global: { stubs },
    });

    await wrapper.findAll('button[role="tab"]')[1].trigger('click');

    return wrapper;
}

describe('Quadro Síntese · ligação ao INOVAR', () => {
    it('aponta para a Pauta no período em curso, e não para o fluxo antigo', () => {
        const wrapper = mount(Summary, {
            props: { ...props(), canExportToInovar: true, inovarPeriodUlid: 'p-atual' },
            global: { stubs },
        });
        const link = wrapper.get('[data-testid="inovar-export-link"]');

        expect(link.attributes('href')).toBe('/classes/class-1/pauta-avaliacao/p-atual');
    });

    it('sem a capacidade, a ligação não existe', () => {
        const wrapper = mount(Summary, { props: { ...props(), canExportToInovar: false, inovarPeriodUlid: 'p-atual' }, global: { stubs } });

        expect(wrapper.find('[data-testid="inovar-export-link"]').exists()).toBe(false);
    });
});

describe('Quadro Síntese · por domínio — os quatro blocos', () => {
    it('lê-se por blocos: os domínios, cada síntese, e a avaliação contínua final', async () => {
        const headings = (await domainsView()).findAll('thead tr:first-child th').map((cell) => cell.text().trim());

        expect(headings).toEqual([
            'Aluno',
            'Resultados por domínio',
            'Síntese · 1.º Semestre',
            'Síntese · 2.º Semestre',
            'Avaliação Contínua Final',
        ]);
    });

    it('o bloco final repete cada domínio e fecha com o global, uma vez só', async () => {
        const groups = (await domainsView()).findAll('thead tr:nth-child(2) th').map((cell) => cell.text().trim());

        // Os domínios à esquerda, os mesmos domínios no bloco final, e o global.
        expect(groups).toEqual(['Oralidade', 'Leitura', 'Oralidade', 'Leitura', 'Global']);
        expect(groups.filter((label) => label === 'Global')).toHaveLength(1);
    });

    it('nenhuma coluna se chama «Final» nem «Aprec.»', async () => {
        const columns = (await domainsView()).findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        expect(columns).not.toContain('Final');
        expect(columns).not.toContain('Aprec.');
        expect(columns.filter((label) => label === 'Média final')).toHaveLength(3);
        expect(columns.filter((label) => label === 'Menção final')).toHaveLength(2);
    });
});

describe('Quadro Síntese · por domínio — a conclusão do ano', () => {
    it('mostra a média final e a menção de cada domínio, e nunca uma segunda conta', async () => {
        const cells = bodyCells(await domainsView());

        // Álvaro Simões, Oralidade: 77,3 % e 47,5 % nas colunas do domínio…
        expect(cells).toContain('77,3%');
        expect(cells).toContain('47,5%');

        // …e 62,4 % no bloco final, que é a resposta que faltava.
        expect(cells).toContain('62,4%');
        expect(cells).toContain('87,0%');
    });

    it('a média final vem do payload e não muda quando o professor decide', async () => {
        const decided = bodyCells(await domainsView({ decided: true }));

        expect(decided).toContain('62,4%');
    });

    it('sem decisão, a proposta é a que vigora — e não uma pendência', async () => {
        const wrapper = await domainsView();

        // A LEGENDA EXPLICA A MARCA, e por isso a palavra existe sempre na
        // página: o que não pode existir é na LINHA do aluno.
        expect(wrapper.find('tbody').text()).not.toContain('prof.');

        const oralidade = wrapper.find('[aria-label*="apreciação final de Oralidade"]');
        expect(oralidade.exists()).toBe(true);
        expect(oralidade.attributes('title')).toContain('Proposta do Lapispro');
        expect(oralidade.attributes('title')).toContain('vigente');
    });

    it('com decisão, a do professor prevalece e diz-se «prof.»', async () => {
        const wrapper = await domainsView({ decided: true });

        expect(wrapper.find('tbody').text()).toContain('prof.');

        const oralidade = wrapper.find('[aria-label*="apreciação final de Oralidade"]');
        expect(oralidade.attributes('title')).toContain('Decisão do professor: 4 — Bom');
        expect(oralidade.attributes('title')).toContain('Proposta do Lapispro: 3 — Suficiente');
    });

    it('sem autorização a menção lê-se na mesma, mas não é um botão', async () => {
        const wrapper = await domainsView({ canDecide: false });
        const oralidade = wrapper.find('[title*="Oralidade · Avaliação Contínua Final"]');

        expect(oralidade.exists()).toBe(true);
        expect(oralidade.element.tagName).toBe('SPAN');
    });
});

describe('Quadro Síntese · por domínio — os quantitativos', () => {
    it('desligados, as médias saem da grelha e ficam as palavras da escala', async () => {
        const wrapper = await withoutQuantitative(await domainsView());
        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        expect(columns).not.toContain('Média final');
        expect(columns.filter((label) => label === 'Menção final')).toHaveLength(2);

        // A MENÇÃO É A PALAVRA, e não o código: um «3» onde devia estar
        // «Suficiente» não é uma pauta sem números.
        const cells = bodyCells(wrapper);
        expect(cells).not.toContain('62,4%');
        expect(wrapper.find('tbody').text()).toContain('Suficiente');
        expect(wrapper.find('tbody').text()).toContain('Bom');
    });

    it('ligados, a menção usa o código e a média está lá', async () => {
        const wrapper = await domainsView();

        expect(bodyCells(wrapper)).toContain('62,4%');
        expect(wrapper.find('[aria-label*="apreciação final de Oralidade"]').text()).toBe('3');
    });
});

describe('Quadro Síntese · por domínio — a hierarquia do traço', () => {
    it('a fronteira entre grandes blocos é a mais forte, e nenhuma é azul', async () => {
        const wrapper = await domainsView();
        const html = wrapper.html();

        expect(html).toContain('border-l-4 border-l-foreground/25');
        expect(html).not.toContain('border-l-primary');
    });

    it('cada domínio abre com a régua de grupo, mais discreta do que a do bloco', async () => {
        const wrapper = await domainsView();

        expect(wrapper.html()).toContain('border-l-2 border-l-border');
    });
});

describe('Quadro Síntese · por domínio — três períodos', () => {
    it('acrescenta uma unidade a cada domínio sem mexer no bloco final', async () => {
        const wrapper = await threePeriodsView();
        const blocks = wrapper.findAll('thead tr:first-child th').map((cell) => cell.text().trim());

        expect(blocks).toEqual([
            'Aluno',
            'Resultados por domínio',
            'Síntese · 1.º Período',
            'Síntese · 2.º Período',
            'Síntese · 3.º Período',
            'Avaliação Contínua Final',
        ]);

        // Por domínio: 3 unidades + 2 evoluções + acumulado + menção = 7.
        // No bloco final continuam a ser 2 por domínio, porque a conclusão do
        // ano é uma só por muitas unidades que ele tenha.
        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        expect(columns.filter((label) => label === '1.º Período')).toHaveLength(2);
        expect(columns.filter((label) => label === 'Média final')).toHaveLength(3);
        expect(columns.filter((label) => label === 'Menção final')).toHaveLength(2);
    });

    it('as larguras declaradas batem certo com as células que a linha tem', async () => {
        const wrapper = await threePeriodsView();

        const declared = wrapper
            .findAll('thead tr:first-child th')
            .slice(1)
            .reduce((total, cell) => total + Number(cell.attributes('colspan') ?? 1), 0);

        // UMA CÉLULA A MAIS OU A MENOS DESALINHA A TABELA INTEIRA, e num quadro
        // desta largura isso lê-se como o resultado de outro aluno.
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(declared);
    });
});

describe('Quadro Síntese · por domínio — a grelha fecha certa', () => {
    /** A soma dos `colspan` da linha dos grandes blocos, sem a coluna do aluno. */
    function declaredWidth(wrapper: VueWrapper): number {
        return wrapper
            .findAll('thead tr:first-child th')
            .slice(1)
            .reduce((total, cell) => total + Number(cell.attributes('colspan') ?? 1), 0);
    }

    it('com os quantitativos ligados, o cabeçalho e a linha contam o mesmo', async () => {
        const wrapper = await domainsView();

        expect(wrapper.findAll('thead tr:nth-child(3) th')).toHaveLength(declaredWidth(wrapper));
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(declaredWidth(wrapper));
    });

    it('e desligados também — a largura acompanha as colunas que saem', async () => {
        const wrapper = await withoutQuantitative(await domainsView());

        expect(wrapper.findAll('thead tr:nth-child(3) th')).toHaveLength(declaredWidth(wrapper));
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(declaredWidth(wrapper));
    });

    it('os grupos do cabeçalho somam a largura do bloco a que pertencem', async () => {
        const wrapper = await domainsView();
        const blocks = wrapper.findAll('thead tr:first-child th').slice(1);
        const groups = wrapper.findAll('thead tr:nth-child(2) th');

        const domainsBlock = Number(blocks[0].attributes('colspan'));
        const finalBlock = Number(blocks[blocks.length - 1].attributes('colspan'));

        const width = (cells: typeof groups) =>
            cells.reduce((total, cell) => total + Number(cell.attributes('colspan') ?? 1), 0);

        // Os dois primeiros grupos são os domínios; os três últimos, o bloco
        // final (os mesmos domínios outra vez, e o Global).
        expect(width(groups.slice(0, 2))).toBe(domainsBlock);
        expect(width(groups.slice(2))).toBe(finalBlock);
    });
});

describe('Quadro Síntese · por domínio — os casos que faltavam', () => {
    it('um domínio sem leitura contínua mostra «—» e não uma célula em falta', async () => {
        const base = props();
        const synopsisWithoutLeitura = base.synopsis;
        // O ANO PODE NÃO TER FECHADO NUM DOMÍNIO — um domínio sem qualquer
        // resultado formal não tem média nenhuma, e «—» é a resposta honesta.
        // O que não pode acontecer é a célula desaparecer: a linha deixaria de
        // bater certo com o cabeçalho.
        delete synopsisWithoutLeitura.students[0].continuous_domains[2];

        const wrapper = mount(Summary, {
            props: { ...base, synopsis: synopsisWithoutLeitura },
            global: { stubs },
        });
        await wrapper.findAll('button[role="tab"]')[1].trigger('click');

        const declared = wrapper
            .findAll('thead tr:first-child th')
            .slice(1)
            .reduce((total, cell) => total + Number(cell.attributes('colspan') ?? 1), 0);

        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(declared);
        expect(wrapper.find('[title*="Leitura: sem resultados formais"]').exists()).toBe(true);
    });

    it('três períodos com os quantitativos desligados continuam a fechar certo', async () => {
        const wrapper = await withoutQuantitative(await threePeriodsView());

        const declared = wrapper
            .findAll('thead tr:first-child th')
            .slice(1)
            .reduce((total, cell) => total + Number(cell.attributes('colspan') ?? 1), 0);

        expect(wrapper.findAll('thead tr:nth-child(3) th')).toHaveLength(declared);
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(declared);

        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());
        expect(columns).not.toContain('Média final');
        expect(columns.filter((label) => label === 'Menção final')).toHaveLength(2);
    });
});

/**
 * DOIS CONTROLOS, DUAS PERGUNTAS.
 *
 * «Mostrar quantitativos» decide se se veem números; «Mostrar desempenho
 * acumulado» decide se a leitura analítica do ano está na grelha. Um professor
 * que desligue os números não pediu para tirar uma leitura, e um que tire a
 * leitura não pediu para ficar sem números.
 *
 * E DESLIGAR NÃO MUDA CONTA NENHUMA: a avaliação contínua final, a proposta e o
 * nível atribuído não dependem do acumulado, e o que sai da grelha são duas
 * colunas por domínio.
 */
describe('Quadro Síntese · por domínio — o desempenho acumulado', () => {
    it('ligado por omissão, com a coluna e a menção acumulada', async () => {
        const wrapper = await domainsView();
        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        expect(columns).toContain('Desemp. acum.');
        expect(columns).toContain('Menção');
    });

    it('desligado, as duas colunas saem e a grelha estreita', async () => {
        const before = (await domainsView()).findAll('tbody tr:first-child td').length;
        const wrapper = await withoutAccumulated(await domainsView());
        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        expect(columns).not.toContain('Desemp. acum.');
        expect(columns).not.toContain('Menção');

        // Dois domínios × duas colunas, mais a coluna que cada unidade tinha
        // no bloco das sínteses: seis ao todo, e a grelha estreita mesmo.
        expect(wrapper.findAll('tbody tr:first-child td').length).toBe(before - 6);
    });

    it('desligado, a avaliação contínua final não mexe', async () => {
        const wrapper = await withoutAccumulated(await domainsView());
        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        // O bloco final continua inteiro: cada domínio com a sua média e a sua
        // menção, e o global a fechar.
        expect(columns.filter((label) => label === 'Média final')).toHaveLength(3);
        expect(columns.filter((label) => label === 'Menção final')).toHaveLength(2);
        expect(bodyCells(wrapper)).toContain('62,4%');
    });

    it('as larguras declaradas continuam a bater certo com ele desligado', async () => {
        const wrapper = await withoutAccumulated(await domainsView());

        const declared = wrapper
            .findAll('thead tr:first-child th')
            .slice(1)
            .reduce((total, cell) => total + Number(cell.attributes('colspan') ?? 1), 0);

        expect(wrapper.findAll('thead tr:nth-child(3) th')).toHaveLength(declared);
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(declared);
    });

    it('os dois controlos não se confundem um com o outro', async () => {
        // Sem números, a leitura acumulada continua na grelha.
        const noNumbers = await withoutQuantitative(await domainsView());
        expect(noNumbers.findAll('thead tr:nth-child(3) th').map((c) => c.text().trim())).toContain('Desemp. acum.');

        // Sem a leitura acumulada, os números continuam.
        const noAccumulated = await withoutAccumulated(await domainsView());
        expect(bodyCells(noAccumulated).some((cell) => cell.includes('%'))).toBe(true);
    });
});

/**
 * A CONCLUSÃO DO ANO TEM UM SÍTIO SÓ.
 *
 * A síntese de uma unidade intermédia mostra a proposta e o nível daquela
 * unidade, que é o que ela tem a dizer. A síntese da unidade que FECHA o ano
 * não: aí a proposta é a média do ano e o nível é o nível do ano, e os dois
 * estão no bloco «Avaliação Contínua Final». Repetidos, liam-se como duas
 * conclusões a competir na mesma linha.
 *
 * QUAL DELAS FECHA O ANO VEM DO SERVIDOR (`closes_the_year`), nunca da posição:
 * um ano com uma unidade acrescentada ao fim limparia a síntese errada.
 */
describe('Quadro Síntese · por domínio — a conclusão do ano não se repete', () => {
    /** Os cabeçalhos de uma síntese, do bloco cujo título contém `label`. */
    function synthesisHeaders(wrapper: VueWrapper, label: string): string[] {
        const blocks = wrapper.findAll('thead tr:first-child th');
        const widths = blocks.map((cell) => Number(cell.attributes('colspan') ?? 1));
        const index = blocks.findIndex((cell) => cell.text().includes(label));

        if (index < 0) {
            throw new Error(`Não há bloco «${label}» no cabeçalho.`);
        }

        // O primeiro bloco é o do «Aluno», que tem rowspan e por isso NÃO tem
        // célula própria na linha de baixo: contá-lo desalinharia tudo por um.
        const before = widths.slice(1, index).reduce((total, width) => total + width, 0);
        const columns = wrapper.findAll('thead tr:nth-child(3) th').map((cell) => cell.text().trim());

        return columns.slice(before, before + widths[index]);
    }

    it('a síntese de uma unidade intermédia mantém a proposta e o nível', async () => {
        const columns = synthesisHeaders(await domainsView(), '1.º Semestre');

        expect(columns).toContain('Prop.');
        expect(columns).toContain('Nível');
        expect(columns).toContain('Autoav.');
    });

    it('a síntese da unidade que fecha o ano não os repete', async () => {
        const columns = synthesisHeaders(await domainsView(), '2.º Semestre');

        expect(columns).not.toContain('Prop.');
        expect(columns).not.toContain('Nível');
        // O que fica é analítico: o resultado da unidade, a evolução, o
        // acumulado e o que o aluno disse de si.
        expect(columns).toContain('MP');
        expect(columns).toContain('Evol.');
        expect(columns).toContain('Autoav.');
    });

    it('e a decisão continua a ler-se, uma vez, no bloco final', async () => {
        const columns = synthesisHeaders(await domainsView(), 'Avaliação Contínua Final');

        expect(columns).toContain('Média final');
        expect(columns).toContain('Proposta');
        expect(columns).toContain('Nível atribuído');
    });

    it('com três períodos, só o terceiro deixa de repetir', async () => {
        const wrapper = await threePeriodsView();

        expect(synthesisHeaders(wrapper, '1.º Período')).toContain('Prop.');
        expect(synthesisHeaders(wrapper, '2.º Período')).toContain('Prop.');
        expect(synthesisHeaders(wrapper, '3.º Período')).not.toContain('Prop.');
        expect(synthesisHeaders(wrapper, '3.º Período')).not.toContain('Nível');
    });

    it('sem o servidor marcar nenhuma, nada muda — o comportamento de antes', async () => {
        // Um payload anterior a `closes_the_year` existir não sabe responder à
        // pergunta, e a resposta certa é não esconder nada.
        const base = props();
        const wrapper = mount(Summary, {
            props: {
                ...base,
                progression: {
                    ...base.progression,
                    periods: base.progression.periods.map((period) => ({
                        id: period.id,
                        ulid: period.ulid,
                        label: period.label,
                        sequence: period.sequence,
                    })),
                },
            },
            global: { stubs },
        });
        await wrapper.findAll('button').find((b) => b.text() === 'Por domínio')!.trigger('click');

        expect(synthesisHeaders(wrapper as VueWrapper, '2.º Semestre')).toContain('Prop.');
    });
});

describe('Summary — autoavaliação com critérios anteriores', () => {
    const criteria = 'Avaliação final · versão 1 · Percentagem (0 a 100)';
    const previous = { code: '70', label: '70%', display: '70%', sequence: null, is_negative: false, scale: 'Percentagem (0 a 100)', previous_criteria: true, criteria, earlier: false };

    async function withOtherCriteria(): Promise<VueWrapper> {
        const data = props();
        const cells = data.progression.students[0].periods;

        cells[0].self_assessment = previous as never;
        cells[1].domains[0].self_assessment = { ...previous, earlier: true } as never;

        const wrapper = mount(Summary, { props: data, global: { stubs } });

        await wrapper.findAll('button[role="tab"]')[1].trigger('click');

        return wrapper;
    }

    it('marca «(ant.)» na síntese de cada unidade e no domínio, e explica a marca', async () => {
        const wrapper = await withOtherCriteria();
        const marks = wrapper.findAll('[data-test="self-assessment-value"]');

        expect(marks.map((mark) => mark.text())).toEqual(['Auto 70% (ant.)', '70% (ant.)']);
        expect(marks[1].attributes('aria-label')).toContain(`respondida com critérios anteriores: ${criteria}`);
        expect(marks[0].attributes('aria-label')).toContain('A nova autoavaliação não tem proposta global');
        expect(wrapper.get('[data-test="self-assessment-legend"]').text()).toContain('(ant.) — autoavaliação respondida com critérios anteriores');
    });

    it('sem leituras anteriores não há legenda', async () => {
        const wrapper = await domainsView();

        expect(wrapper.find('[data-test="self-assessment-legend"]').exists()).toBe(false);
    });
});

describe('Quadro Síntese · imprimir / PDF', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        document.head.querySelectorAll('style[data-document-print-page]').forEach((element) => element.remove());
    });

    function pageRule(): string {
        return document.head.querySelector('style[data-document-print-page]')?.textContent ?? '';
    }

    it('põe o botão ao lado de «Exportar Excel», fora do papel', async () => {
        const wrapper = mount(Summary, { props: props(), global: { stubs }, attachTo: document.body });
        const button = wrapper.get('[data-test="print-button"]');

        expect(button.text()).toContain('Imprimir / PDF');
        expect(button.element.previousElementSibling?.previousElementSibling?.textContent).toContain('Exportar Excel');
        // Os controlos saem do papel: estão dentro do bloco `print:hidden`.
        expect(button.element.closest('.print\\:hidden')).not.toBeNull();

        wrapper.unmount();
    });

    it('imprime a própria página: horizontal, e o papel recomendado conforme a vista', async () => {
        const wrapper = mount(Summary, { props: props(), global: { stubs }, attachTo: document.body });

        // Sem momentos o quadro é estreito: A4. A vista «Por domínio» é larga: A3.
        expect(pageRule()).toContain('size: A4 landscape');
        expect(wrapper.get('[data-test="print-paper"]').text()).toContain('Automático (A4)');

        await wrapper.findAll('button[role="tab"]')[1].trigger('click');

        expect(pageRule()).toContain('size: A3 landscape');
        expect(wrapper.get('[data-test="print-paper"]').text()).toContain('Automático (A3)');

        wrapper.unmount();
    });

    it('o professor pode forçar o papel, e isso segue o @page', async () => {
        const wrapper = mount(Summary, { props: props(), global: { stubs }, attachTo: document.body });

        await wrapper.get('[data-test="print-paper"]').setValue('A3');
        expect(pageRule()).toContain('size: A3 landscape');

        await wrapper.get('[data-test="print-paper"]').setValue('A4');
        await wrapper.findAll('button[role="tab"]')[1].trigger('click');
        expect(pageRule()).toContain('size: A4 landscape');

        wrapper.unmount();
    });

    it('o cabeçalho do papel traz escola, turma, ano, vista e emissão — e respeita as duas opções', async () => {
        const wrapper = mount(Summary, { props: props(), global: { stubs } });
        const header = () => wrapper.get('[data-test="print-header"]').text();

        expect(header()).toContain('Escola Teste');
        expect(header()).toContain('7.º A');
        expect(header()).toContain('Português');
        expect(header()).toContain('2025/2026');
        expect(header()).toContain('Vista: Ao longo do ano');
        expect(header()).toContain('Com valores quantitativos');
        expect(header()).toContain('Emitido a 23/10/2026, 18:30');
        expect(header()).not.toContain('desempenho acumulado');

        await wrapper.findAll('button[role="tab"]')[1].trigger('click');
        expect(header()).toContain('Vista: Por domínio');
        expect(header()).toContain('Com desempenho acumulado');

        await withoutAccumulated(wrapper);
        await withoutQuantitative(wrapper);
        expect(header()).toContain('Sem desempenho acumulado');
        expect(header()).toContain('Sem valores quantitativos');
        expect(wrapper.get('[data-test="print-footer"]').text()).toContain('Nota da escola');
    });

    it('antes de imprimir mede a tabela e põe a escala; depois limpa-a', async () => {
        const wrapper = mount(Summary, { props: props(), global: { stubs }, attachTo: document.body });
        await wrapper.findAll('button[role="tab"]')[1].trigger('click');

        const table = wrapper.get('table[data-quadro-table]').element as HTMLElement;
        Object.defineProperty(table, 'offsetWidth', { configurable: true, value: 3000 });

        window.dispatchEvent(new Event('beforeprint'));

        const root = wrapper.get('.quadro-print').element as HTMLElement;
        const zoom = Number(root.style.getPropertyValue('--quadro-print-zoom'));

        // A3 horizontal com 10 mm de margem: ~1512 px úteis para 3000 px de tabela.
        expect(zoom).toBeGreaterThan(0.49);
        expect(zoom).toBeLessThan(0.51);
        expect(table.style.minWidth).toBe('');

        window.dispatchEvent(new Event('afterprint'));
        expect(root.style.getPropertyValue('--quadro-print-zoom')).toBe('');

        wrapper.unmount();
    });

    it('uma tabela que não cabe com legibilidade avisa o professor no ecrã', async () => {
        const wrapper = mount(Summary, { props: props(), global: { stubs }, attachTo: document.body });
        await wrapper.findAll('button[role="tab"]')[1].trigger('click');

        Object.defineProperty(wrapper.get('table[data-quadro-table]').element, 'offsetWidth', { configurable: true, value: 9000 });
        window.dispatchEvent(new Event('beforeprint'));
        await wrapper.vm.$nextTick();

        expect(wrapper.get('[data-test="print-notice"]').text()).toContain('imprime-se a');

        wrapper.unmount();
    });

    it('o botão abre o diálogo de impressão do browser', async () => {
        const print = vi.fn();
        vi.stubGlobal('print', print);
        const wrapper = mount(Summary, { props: props(), global: { stubs } });

        await wrapper.get('[data-test="print-button"]').trigger('click');
        await wrapper.vm.$nextTick();

        expect(print).toHaveBeenCalledTimes(1);
        vi.unstubAllGlobals();
    });
});

describe('Quadro Síntese · por domínio — a decisão do professor por unidade', () => {
    type Level = { code: string | null; label: string | null } | null;

    /**
     * O MOMENTO FORMAL DE CADA UNIDADE, com a leitura do aluno por domínio tal
     * como o servidor a envia: `proposed` e `decided` à parte. O intercalar do
     * 1.º semestre traz uma decisão que NÃO deve aparecer — só o formal conta.
     */
    function withDecisions(
        decisions: Record<string, { proposed: Level; decided: Level }>,
        options: { interimDecision?: boolean } = {},
    ) {
        const base = props();
        const reading = (momentKey: string, periodId: number) => ({
            moment_key: momentKey,
            available: true,
            overall: null,
            domains: DOMAINS.map((domain) => {
                const entry = decisions[`${periodId}:${domain.id}`];
                const interim = momentKey.endsWith('interim');

                return {
                    domain_id: domain.id,
                    available: true,
                    normalized_value: '70.000000',
                    proposed: entry?.proposed ?? { code: '3', label: 'Suficiente' },
                    decided: interim ? (options.interimDecision ? { code: '5', label: 'Muito Bom' } : null) : (entry?.decided ?? null),
                    current: null,
                    trend: null,
                    has_coverage_warning: false,
                    self_assessment: null,
                };
            }),
            self_assessment: null,
            trend: null,
        });
        const moment = (periodId: number, kind: 'interim' | 'final') => ({
            key: `${periodId}-${kind}`,
            period_id: periodId,
            period_ulid: `per-${periodId}`,
            period_label: periodId === 1 ? '1.º Semestre' : '2.º Semestre',
            kind,
            label: kind,
            moment_label: kind,
            kind_label: 'Semestre',
            is_formal: kind === 'final',
            source: kind === 'final' ? 'live' : 'none',
            snapshot: null,
        });
        const data = base.synopsis as unknown as Record<string, unknown> & { students: Record<string, unknown>[] };

        data.moments = [moment(1, 'interim'), moment(1, 'final'), moment(2, 'interim'), moment(2, 'final')];
        data.students[0].moments = [reading('1-interim', 1), reading('1-final', 1), reading('2-interim', 2), reading('2-final', 2)];

        return { ...base, synopsis: data as unknown as Synopsis };
    }

    async function view(properties: ReturnType<typeof props>): Promise<VueWrapper> {
        const wrapper = mount(Summary, { props: properties, global: { stubs } });

        await wrapper.findAll('button[role="tab"]')[1].trigger('click');

        return wrapper;
    }

    const marks = (wrapper: VueWrapper) => wrapper.findAll('[data-testid="period-domain-decision"]');

    it('sem decisão, a célula fica como estava e a legenda não fala nelas', async () => {
        const wrapper = await view(withDecisions({}));

        expect(marks(wrapper)).toHaveLength(0);
        expect(wrapper.text()).not.toContain('(com moldura)');
        expect(wrapper.text()).not.toContain('Prof. 3');
    });

    it('com decisão diferente da proposta, mostra o código e diz as duas coisas no título', async () => {
        const wrapper = await view(
            withDecisions({ '1:1': { proposed: { code: '2', label: 'Insuficiente' }, decided: { code: '3', label: 'Suficiente' } } }),
        );

        expect(marks(wrapper)).toHaveLength(1);
        expect(marks(wrapper)[0].text()).toBe('Prof. 3');
        expect(marks(wrapper)[0].attributes('title')).toBe('Decisão do professor: 3 — Suficiente. Proposta: 2 — Insuficiente.');
        expect(marks(wrapper)[0].attributes('aria-label')).toBe(
            'Oralidade — Decisão do professor: 3 — Suficiente. Proposta: 2 — Insuficiente.',
        );
        // A percentagem calculada continua lá, ao lado.
        expect(wrapper.findAll('tbody td')[0].text()).toContain('77,3');
        expect(wrapper.text()).toContain('(com moldura)');
    });

    it('com decisão igual à proposta, mostra-a na mesma e diz que coincide', async () => {
        const wrapper = await view(
            withDecisions({ '2:2': { proposed: { code: '3', label: 'Suficiente' }, decided: { code: '3', label: 'Suficiente' } } }),
        );

        expect(marks(wrapper)).toHaveLength(1);
        expect(marks(wrapper)[0].attributes('title')).toBe('Decisão do professor: 3 — Suficiente. Igual à proposta.');
    });

    it('só o momento formal conta: uma decisão num intercalar não aparece', async () => {
        const wrapper = await view(withDecisions({}, { interimDecision: true }));

        expect(marks(wrapper)).toHaveLength(0);
    });

    it('a decisão do período na unidade que fecha o ano fica visível na célula desse período', async () => {
        const wrapper = await view(
            withDecisions({ '2:1': { proposed: { code: '2', label: 'Insuficiente' }, decided: { code: '4', label: 'Bom' } } }),
        );

        expect(marks(wrapper)).toHaveLength(1);
        expect(marks(wrapper)[0].text()).toBe('Prof. 4');
        // O bloco final continua a ler a decisão do ANO (aqui, nenhuma): proposta.
        expect(wrapper.findAll('tbody td').some((cell) => cell.text().includes('prof.'))).toBe(false);
    });

    it('a marca distingue-se da autoavaliação pelo texto, não só pela cor', async () => {
        const wrapper = await view(
            withDecisions({ '1:1': { proposed: { code: '2', label: 'Insuficiente' }, decided: { code: '3', label: 'Suficiente' } } }),
        );

        expect(marks(wrapper)[0].text()).toMatch(/^Prof\. /);
        expect(marks(wrapper)[0].classes()).toContain('ring-1');
    });
});
