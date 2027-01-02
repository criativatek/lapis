import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';
import { serverPointsFixture } from './serverPointsFixture';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { on: () => () => {}, post: vi.fn() },
    useForm: () => ({ reason: '', errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn(), post: vi.fn() }),
    usePage: () => ({ props: { auth: { user: { id: 17 }, organization: { ulid: 'organization-a' } } } }),
}));

/**
 * Uma ficha importada do Intuitivo: cinco grupos (4+4+4+4+1 perguntas), cotações 16/18/20/22/24 = 100.
 * A grelha mostra, por aluno, cada pergunta, o subtotal de cada grupo e o total com a cotação global.
 */
const groups = ['GRUPO I Oralidade', 'GRUPO II - Leitura', 'GRUPO III - Educação literária', 'GRUPO IV - Gramática', 'GRUPO V - Expressão escrita'].map((label, index) => ({ ulid: `g${index}`, label }));
// Cotações por pergunta: 4,4,4,4 | 4,4,4,6 | 5,5,5,5 | 6,7,4,5 | 24
const maxima = [4, 4, 4, 4, 4, 4, 4, 6, 5, 5, 5, 5, 6, 7, 4, 5, 24];
const groupOf = [0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4];
const items = maxima.map((points, index) => ({
    id: 100 + index,
    group_index: groupOf[index],
    code: `${index + 1}`,
    label: null,
    points_possible: points,
    is_bonus: false,
    domains: [],
}));

const student = (id: number, name: string) => ({ enrollment_id: id, name, photo_url: null, class_number: id, enrolled_on: '2026-01-01', is_late_entry: false, joined_after_instrument: false });
const score = (enrollment: number, itemIndex: number, points: number | null) => ({
    enrollment_id: enrollment,
    instrument_item_id: 100 + itemIndex,
    result_state: points === null ? 'pending' : 'assessed',
    points_earned: points,
    state_reason: null,
    lock_version: 1,
});

function build(overrides: Record<string, unknown> = {}, scores: ReturnType<typeof score>[] = []) {
    return mount(Grid, {
        props: {
            instrument: {
                ulid: 'i', title: 'Ficha de Português', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false,
                pending_count: 0, applicable_count: 2, completed_count: 0, completed_at: null, pending_students: [], status: 'applied',
                cancellation_reason: null, total_points: 100, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre',
            },
            groups,
            items,
            students: [student(1, 'Aluno Um'), student(2, 'Aluno Dois')],
            scores,
            points: serverPointsFixture(items, scores),
            states: [
                { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
                { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            ],
            scaleBands: [],
            official: { status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [], students: {} },
            ...overrides,
        },
    });
}

/** Aluno 1: todas as perguntas com valores de duas casas; aluno 2: nada registado. */
const fullRow = [4, 0, 4, 4, 3.33, 3.33, 3.34, 6, 2.5, 5, 5, 0, 6, 7, 4, 5, 19.5];
const scoresOfOne = fullRow.map((points, index) => score(1, index, points));

describe('instruments/Grid — grupos, subtotais e total', () => {
    it('desenha uma fila com os cinco grupos e a cotação de cada um, e um subtotal no fim de cada grupo', () => {
        const wrapper = build({}, scoresOfOne);

        const headers = wrapper.findAll('[data-testid="group-header"]').map((th) => th.findAll('div').map((line) => line.text()).join('|'));
        expect(headers).toEqual([
            'GRUPO I Oralidade|16 pts',
            'GRUPO II - Leitura|18 pts',
            'GRUPO III - Educação literária|20 pts',
            'GRUPO IV - Gramática|22 pts',
            'GRUPO V - Expressão escrita|24 pts',
        ]);
        expect(wrapper.findAll('[data-testid="subtotal-header"]')).toHaveLength(5);
        // 17 perguntas, cada uma com a sua cotação no cabeçalho.
        expect(wrapper.findAll('thead tr')[1].findAll('th').filter((th) => /pts/.test(th.text()) && !th.attributes('data-testid')).length).toBe(17);
    });

    it('sem cotação global declarada (uma ficha importada) o total usa a soma das cotações: 82/100', () => {
        const wrapper = build({ instrument: { ulid: 'i', title: 'Ficha', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false, pending_count: 0, applicable_count: 2, completed_count: 0, completed_at: null, pending_students: [], status: 'applied', cancellation_reason: null, total_points: null, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre' } }, scoresOfOne);

        expect(wrapper.findAll('tbody tr')[0].get('[data-testid="total-cell"]').text().replace(/\s+/g, '').startsWith('82/100')).toBe(true);
    });

    it('mostra, para o aluno, os cinco subtotais obtidos/máximo (soma exata das classificações, com decimais)', () => {
        const wrapper = build({}, scoresOfOne);

        const row = wrapper.findAll('tbody tr')[0];
        const subtotals = row.findAll('[data-testid="subtotal-cell"]').map((td) => td.text().replace(/\s+/g, ''));

        // 4+0+4+4=12 · 3.33+3.33+3.34+6=16 · 2.5+5+5+0=12.5 · 6+7+4+5=22 · 19.5
        expect(subtotals.map((text) => text.split('·')[0])).toEqual(['12/16', '16/18', '12,5/20', '22/22', '19,5/24']);
    });

    it('o total é a soma dos cinco subtotais, com a cotação global, sem ruído de vírgula flutuante', () => {
        const wrapper = build({}, scoresOfOne);

        const total = wrapper.findAll('tbody tr')[0].get('[data-testid="total-cell"]').text().replace(/\s+/g, '');

        // 12 + 16 + 12,5 + 22 + 19,5 = 82 — e 3,33 + 3,33 + 3,34 não pode aparecer como 9,99999999.
        expect(total.startsWith('82/100')).toBe(true);
    });

    it('mostra cada classificação individual no seu campo, incluindo os zeros reais', () => {
        const wrapper = build({}, scoresOfOne);

        const values = wrapper.findAll('tbody tr')[0].findAll('input[data-cell]').map((input) => (input.element as HTMLInputElement).value);

        expect(values).toEqual(fullRow.map((points) => String(points).replace('.', ',')));
        expect(values.filter((value) => value === '0')).toHaveLength(2);
    });

    it('uma pergunta sem classificação fica vazia (não é zero), e um grupo sem nenhuma mostra «—», não 0', () => {
        const wrapper = build({}, scoresOfOne);

        const empty = wrapper.findAll('tbody tr')[1];
        const inputs = empty.findAll('input[data-cell]').map((input) => (input.element as HTMLInputElement).value);
        expect(inputs.every((value) => value === '')).toBe(true);
        expect(empty.findAll('[data-testid="subtotal-cell"]').map((td) => td.text().trim())).toEqual(['—', '—', '—', '—', '—']);
        expect(empty.get('[data-testid="total-cell"]').text().trim()).toBe('—');
    });

    it('um subtotal parcial soma só o que está classificado (a pergunta em falta não conta como zero)', () => {
        const wrapper = build({}, [score(1, 0, 4), score(1, 1, 3), score(1, 2, null), score(1, 3, null)]);

        const first = wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[0].text().replace(/\s+/g, '');

        expect(first.startsWith('7/16')).toBe(true);
    });

    it('um teste simples (um só grupo) continua uma só fila de perguntas, sem grupos nem subtotais', () => {
        const wrapper = build({ groups: [{ ulid: 'g', label: null }] }, scoresOfOne.slice(0, 2));

        expect(wrapper.find('[data-testid="group-header-row"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="subtotal-cell"]').exists()).toBe(false);
        expect(wrapper.findAll('thead tr:not([data-testid="content-row"])')).toHaveLength(1);
    });
});

const scaleBands = [
    { label: 'Insuficiente', band_min: '0', band_max: '49.49', sequence: 1, is_negative: true },
    { label: 'Suficiente', band_min: '49.5', band_max: '74.99', sequence: 2, is_negative: false },
    { label: 'Bom', band_min: '75', band_max: '89.99', sequence: 3, is_negative: false },
    { label: 'Muito Bom', band_min: '90', band_max: '100', sequence: 4, is_negative: false },
];
const flat = (text: string) => text.replace(/\s+/g, ' ').trim();
/** Aluno 2 com a linha completa a zeros: uma secção ou um total a meio não têm menção nem cor, nem entram na média. */
const scoresOfTwo = fullRow.map((_, index) => score(2, index, 0));

describe('instruments/Grid — menções indicativas e cores', () => {
    it('cada subtotal mostra pontos/cotação, percentagem e menção da escala numa só linha', () => {
        const wrapper = build({ scaleBands }, scoresOfOne);

        const cells = wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]').map((td) => flat(td.text()));

        expect(cells[0]).toContain('12/16 · 75,0 % · Bom');
        expect(cells[1]).toContain('16/18 · 88,8 % · Bom');
        expect(cells[2]).toContain('12,5/20 · 62,5 % · Suficiente');
        expect(cells[3]).toContain('22/22 · 100,0 % · Muito Bom');
    });

    it('a menção é indicativa: tem title explicativo e não é uma badge', () => {
        const wrapper = build({ scaleBands }, scoresOfOne);

        const mention = wrapper.get('[data-testid="subtotal-mention"]');

        expect(mention.attributes('title')).toContain('Menção indicativa pela escala do perfil');
        expect(mention.classes()).toContain('text-xs');
        expect(wrapper.get('[data-testid="subtotal-cell"]').find('[class*="bg-"]').exists()).toBe(false);
    });

    it('o total mostra pontos/cotação, percentagem e menção', () => {
        const wrapper = build({ scaleBands }, scoresOfOne);

        expect(flat(wrapper.findAll('tbody tr')[0].get('[data-testid="total-cell"]').text())).toContain('82/100 · 82,0 % · Bom');
    });

    it('sem bandas (turma sem perfil) mostra a percentagem sem menção', () => {
        const wrapper = build({ scaleBands: [] }, scoresOfOne);

        const text = flat(wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[0].text());

        expect(text).toContain('12/16 · 75,0 %');
        expect(text).not.toContain('Bom');
    });

    it('negativo (abaixo de 49,5 %) em tom neutro com símbolo e texto, nunca vermelho; verde acima da média da turma', () => {
        const wrapper = build({ scaleBands }, [...scoresOfOne, ...scoresOfTwo]);
        const rows = wrapper.findAll('tbody tr');

        const first = rows[0].get('[data-testid="subtotal-mention"]');
        const second = rows[1].get('[data-testid="subtotal-mention"]');
        expect(first.classes()).toContain('text-green-700');
        expect(second.classes()).not.toContain('text-red-700');
        expect(second.classes()).toContain('text-foreground');
        expect(second.text()).toContain('▼');
        expect(rows[1].get('[data-testid="subtotal-cell"]').text()).toContain('Inferior a 49,5 %');
        expect(rows[0].get('[data-testid="subtotal-cell"]').text()).toContain('Superior à média da turma');

        expect(rows[0].get('[data-testid="total-mention"]').classes()).toContain('text-green-700');
        expect(rows[1].get('[data-testid="total-mention"]').classes()).not.toContain('text-red-700');
        expect(rows[1].get('[data-testid="total-mention"]').text()).toContain('▼');
        expect(rows[1].get('[data-testid="total-cell"]').html()).not.toMatch(/red-/);
    });

    it('um valor igual à média da turma não é verde', () => {
        const wrapper = build({ scaleBands }, [...scoresOfOne, ...fullRow.map((points, index) => score(2, index, points))]);

        expect(wrapper.findAll('tbody tr')[0].get('[data-testid="subtotal-mention"]').classes()).not.toContain('text-green-700');
        expect(wrapper.findAll('tbody tr')[0].get('[data-testid="total-mention"]').classes()).not.toContain('text-green-700');
    });

    it('colore o valor da coluna oficial pelo valor exato e pela média exata entre os alunos com valor', () => {
        const cell = (exact: string) => ({ value: Number(exact).toFixed(1), value_precise: null, exact, band: null, below_threshold: null, is_partial: false });
        const official = {
            status: 'official',
            label: 'Desempenho por domínio',
            threshold: null,
            domains: [{ key: 'd1', id: 1, name: 'Leitura' }],
            students: {
                1: { status: 'classified', status_label: 'Classificado', global: cell('49.499999'), weighted: cell('49.499999'), domains: { d1: cell('80.000000') } },
                2: { status: 'classified', status_label: 'Classificado', global: cell('90.000000'), weighted: cell('90.000000'), domains: { d1: cell('60.000000') } },
            },
        };
        const wrapper = build({ official });

        const rows = wrapper.findAll('tbody tr');
        expect(rows[0].get('[data-testid="official-global-value"]').classes()).not.toContain('text-red-700');
        expect(rows[0].get('[data-testid="official-global-value"]').text()).toContain('▼');
        expect(rows[0].html()).not.toMatch(/(text|bg)-red-/);
        expect(rows[1].get('[data-testid="official-global-value"]').classes()).toContain('text-green-700');
        expect(rows[0].get('[data-testid="official-value-d1"]').classes()).toContain('text-green-700');
        expect(rows[1].get('[data-testid="official-value-d1"]').classes()).not.toContain('text-green-700');
        expect(rows[0].text()).toContain('Inferior a 49,5 %');
    });
    it('uma linha parcial não mostra «41/100»: diz os pontos obtidos e as questões por corrigir (singular e plural)', () => {
        const all = scoresOfOne.filter((entry) => entry.instrument_item_id !== 116);
        const wrapper = build({}, all);

        const cell = wrapper.findAll('tbody tr')[0].get('[data-testid="total-cell"]');
        expect(cell.get('[data-testid="total-partial"]').text()).toBe('62,5 pontos obtidos · 1 questão por corrigir');
        expect(cell.text()).not.toContain('/100');

        const two = build({}, scoresOfOne.filter((entry) => entry.instrument_item_id < 114));
        expect(two.findAll('tbody tr')[0].get('[data-testid="total-partial"]').text()).toMatch(/pontos obtidos · 3 questões por corrigir$/);

        const one = build({}, [score(1, 0, 1)]);
        expect(one.findAll('tbody tr')[0].get('[data-testid="total-partial"]').text()).toBe('1 ponto obtido · 16 questões por corrigir');
    });

    it('com a linha completa o total fica como sempre (soma/cotação)', () => {
        const wrapper = build({}, scoresOfOne);
        const cell = wrapper.findAll('tbody tr')[0].get('[data-testid="total-cell"]');

        expect(cell.find('[data-testid="total-partial"]').exists()).toBe(false);
        expect(cell.text().replace(/\s+/g, '').startsWith('82/100')).toBe(true);
    });
});

describe('instruments/Grid — subtotal com uma questão «Não aplicável»', () => {
    // Dois grupos: «Leitura» (Q1 10 + Q2 10) e a composta «Q6» por parâmetros (P1 4 + P2 8 + P3 4 + P4 4 = 20).
    const naGroups = [{ ulid: 'g0', label: 'Leitura' }, { ulid: 'g1', label: 'Q6' }];
    const naItems = [10, 10, 4, 8, 4, 4].map((points, index) => ({
        id: 200 + index,
        group_index: index < 2 ? 0 : 1,
        code: index < 2 ? `Q${index + 1}` : `P${index - 1}`,
        label: null,
        points_possible: points,
        is_bonus: false,
        domains: [],
    }));
    const cell = (enrollment: number, itemIndex: number, state: string, points: number | null) => ({
        enrollment_id: enrollment,
        instrument_item_id: 200 + itemIndex,
        result_state: state,
        points_earned: points,
        state_reason: null,
        lock_version: 1,
    });
    const states = [
        { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
        { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
        { value: 'not_applicable', label: 'Não aplicável', carries_value: false, resolves: true },
    ];
    // P1 é «Não aplicável»: o motor conta 13 sobre 16 (81,25 %), não 13 sobre 20 (65 %).
    const withNa = [cell(1, 0, 'assessed', 8), cell(1, 1, 'assessed', 9), cell(1, 2, 'not_applicable', null), cell(1, 3, 'assessed', 6), cell(1, 4, 'assessed', 4), cell(1, 5, 'assessed', 3)];

    function buildNa(scores: ReturnType<typeof cell>[], items: typeof naItems = naItems) {
        return build({ groups: naGroups, items, scores, points: serverPointsFixture(items, scores), states, scaleBands });
    }

    it('mostra a cotação que o motor conta (13/16 · 81,2 %) e diz à vista sobre quanto é, sem confirmação', () => {
        const wrapper = buildNa(withNa);
        const subtotal = wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[1];

        expect(flat(subtotal.text())).toContain('13/16 · 81,2 %');
        expect(subtotal.text()).not.toContain('/20');
        expect(subtotal.text()).not.toContain('65');
        const note = subtotal.get('[data-testid="subtotal-effective-note"]');
        // A mesma formulação do total, e basta sem o `title` (ecrã tátil).
        expect(note.text()).toBe('sobre 16 pts avaliados (de 20)');
        expect(note.classes()).toContain('whitespace-normal');
        expect(note.attributes('title')).toContain('«Q6»');
        expect(note.attributes('title')).toContain('Não aplicável');
        // O aviso é passivo: nada a confirmar, e a base já está no denominador — sem repetir a nota.
        expect(subtotal.find('button').exists()).toBe(false);
        expect(subtotal.find('[data-testid="subtotal-percent-note"]').exists()).toBe(false);
    });

    it('sem «Não aplicável» o subtotal fica como sempre, sem aviso', () => {
        const full = withNa.map((entry) => (entry.result_state === 'not_applicable' ? cell(1, 2, 'assessed', 2) : entry));
        const wrapper = buildNa(full);
        const subtotal = wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[1];

        expect(flat(subtotal.text())).toContain('15/20 · 75,0 %');
        expect(subtotal.find('[data-testid="subtotal-effective-note"]').exists()).toBe(false);
        // O outro grupo nunca teve nada fora do denominador.
        expect(wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[0].find('[data-testid="subtotal-effective-note"]').exists()).toBe(false);
    });

    it('com o grupo ainda por corrigir não antecipa a cotação: fica a do grupo', () => {
        const partial = withNa.map((entry) => (entry.instrument_item_id === 205 ? cell(1, 5, 'pending', null) : entry));
        const wrapper = buildNa(partial);
        const subtotal = wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[1];

        expect(subtotal.text().replace(/\s+/g, '').startsWith('10/20')).toBe(true);
        expect(subtotal.find('[data-testid="subtotal-effective-note"]').exists()).toBe(false);
    });

    it('um bónus por avaliar no grupo não faz voltar o 13/20', () => {
        const withBonus = [...naItems, { id: 206, group_index: 1, code: 'B', label: null, points_possible: 2, is_bonus: true, domains: [] }];
        const wrapper = buildNa([...withNa, cell(1, 6, 'pending', null)], withBonus);
        const subtotal = wrapper.findAll('tbody tr')[0].findAll('[data-testid="subtotal-cell"]')[1];

        expect(subtotal.text().replace(/\s+/g, '').startsWith('13/16')).toBe(true);
        expect(subtotal.get('[data-testid="subtotal-effective-note"]').text()).toBe('sobre 16 pts avaliados (de 20)');
    });
});
