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
 * Motor v1.2 na grelha: o total e a menção usam o ajuste do bónus que o SERVIDOR deu (BonusSummary),
 * nunca a soma simples das células — 98/100 + 5 de bónus é 100 %, não 103 %. A regra não se refaz aqui.
 */
const items = [
    { id: 1, group_index: 0, code: 'Q1', label: null, points_possible: 100, is_bonus: false, domains: [] },
    { id: 2, group_index: 0, code: 'Q7', label: null, points_possible: 5, is_bonus: true, domains: [] },
    { id: 3, group_index: 0, code: 'Q9', label: null, points_possible: 5, is_bonus: true, domains: [] },
];
const student = (id: number) => ({ enrollment_id: id, name: `Aluno ${id}`, photo_url: null, class_number: id, enrolled_on: '2026-01-01', is_late_entry: false, joined_after_instrument: false });
const score = (enrollment: number, item: number, points: number) => ({
    enrollment_id: enrollment,
    instrument_item_id: item,
    result_state: 'assessed',
    points_earned: points,
    state_reason: null,
    lock_version: 1,
});
const bands = [
    { label: 'Insuficiente', band_min: '0', band_max: '49.999999', sequence: 1, is_negative: true },
    { label: 'Muito Bom', band_min: '90', band_max: '100', sequence: 5, is_negative: false },
];

type Bonus = { awarded: string; applied: string; adjustment: string; deductions: string; items: Array<{ item: string; awarded: string }>; states: string[]; floored_at_zero: boolean; without_domain: string[] };

function bonus(overrides: Partial<Bonus> = {}): Bonus {
    return { awarded: '5.0000', applied: '2.0000', adjustment: '-3.0000', deductions: '0.0000', items: [{ item: 'Q7', awarded: '3.0000' }, { item: 'Q9', awarded: '2.0000' }], states: [], floored_at_zero: false, without_domain: [], ...overrides };
}

const officialCell = { value: '100,0 %', exact: '100.000000', value_precise: null, band: null, below_threshold: null, is_partial: false };

function build(scores: ReturnType<typeof score>[], studentBonus: Bonus | null) {
    return mount(Grid, {
        props: {
            instrument: {
                ulid: 'i', title: 'Teste', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false,
                pending_count: 0, applicable_count: 1, completed_count: 0, completed_at: null, pending_students: [], status: 'applied',
                cancellation_reason: null, total_points: 100, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre',
            },
            groups: [{ ulid: 'g0', label: '' }],
            items,
            students: [student(1)],
            scores,
            points: serverPointsFixture(items, scores, studentBonus ? { 1: Number(studentBonus.adjustment) } : {}),
            states: [
                { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
                { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            ],
            scaleBands: bands,
            official: {
                status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [],
                students: { '1': { status: 'classified', status_label: 'Classificado', global: officialCell, weighted: officialCell, domains: {}, ...(studentBonus ? { bonus: studentBonus } : {}) } },
            },
        },
    });
}

const totalText = (wrapper: ReturnType<typeof build>) => wrapper.get('[data-testid="total-cell"]').text().replace(/\s+/g, ' ');

describe('instruments/Grid — bónus pelo motor (v1.2)', () => {
    it('98/100 com 5 de bónus mostra 100/100 e 100 %, nunca 103 %', () => {
        const wrapper = build([score(1, 1, 98), score(1, 2, 3), score(1, 3, 2)], bonus());

        expect(totalText(wrapper)).toContain('100/100');
        expect(wrapper.get('[data-testid="total-mention"]').text()).toContain('100,0 %');
        expect(totalText(wrapper)).not.toContain('103');
    });

    it('diz «Bónus atribuído · Aplicado» com até duas casas e os contributos por questão à vista, sem coluna própria', () => {
        const wrapper = build([score(1, 1, 98), score(1, 2, 3), score(1, 3, 2)], bonus({ awarded: '1.3333', applied: '1.5000' }));

        expect(wrapper.get('[data-testid="bonus-summary"]').text()).toBe('Bónus atribuído: 1,33 · Aplicado: 1,5 (Q7: +3 · Q9: +2)');
        expect(wrapper.findAll('th').some((th) => /bónus/i.test(th.text()) && !/Q7|Q9/.test(th.text()))).toBe(false);
    });

    it('um bónus sem domínio no perfil não conta: 10/10 lançados + 2 sem domínio mostra 10/10 e 100 %', () => {
        const wrapper = build([score(1, 1, 10), score(1, 2, 2)], bonus({ awarded: '0.0000', applied: '0.0000', adjustment: '-2.000000', items: [], without_domain: ['Q7'] }));

        expect(totalText(wrapper)).toContain('10 pontos obtidos');
        expect(wrapper.get('[data-testid="bonus-summary"]').text()).toBe('sem domínio no perfil, sem efeito: Q7');
    });

    it('diz porque o bónus ainda não se aplicou, ou não tem efeito', () => {
        expect(build([score(1, 1, 80), score(1, 2, 2)], bonus({ applied: '0.0000', adjustment: '-2.0000', states: ['pending_mandatory'] })).get('[data-testid="bonus-summary"]').text()).toContain(
            'à espera das questões por corrigir',
        );
        expect(build([score(1, 2, 2)], bonus({ applied: '0.0000', adjustment: '-2.0000', states: ['absent'] })).get('[data-testid="bonus-summary"]').text()).toContain(
            'sem efeito: faltou às questões normais',
        );
        expect(build([score(1, 1, 1), score(1, 2, 0)], bonus({ awarded: '0.0000', applied: '0.0000', adjustment: '2.0000', deductions: '-3.0000', items: [], floored_at_zero: true })).get('[data-testid="bonus-summary"]').text()).toBe(
            'o desconto não leva o resultado abaixo de 0',
        );
    });

    it('sem bónus, o total é a soma das células como sempre e não há linha do bónus', () => {
        const wrapper = build([score(1, 1, 73)], null);

        expect(totalText(wrapper)).toContain('73 pontos obtidos · falta só o bónus');
        expect(wrapper.find('[data-testid="bonus-summary"]').exists()).toBe(false);
    });

    it('com bónus e uma alteração por guardar, mostra os pontos lançados «por guardar» e nenhuma percentagem', async () => {
        const wrapper = build([score(1, 1, 98), score(1, 2, 3), score(1, 3, 2)], bonus());

        const input = wrapper.get('input[data-cell="0-0"]');
        await input.setValue('99');
        await input.trigger('change');

        expect(wrapper.get('[data-testid="total-awaiting-save"]').text()).toBe('104 lançados · por guardar');
        expect(wrapper.find('[data-testid="total-mention"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="bonus-summary"]').exists()).toBe(false);
    });

    it('o primeiro bónus escrito, ainda sem nada do servidor, também espera pela gravação', async () => {
        const wrapper = build([score(1, 1, 98)], null);

        expect(totalText(wrapper)).toContain('98 pontos obtidos · falta só o bónus');

        const input = wrapper.get('input[data-cell="0-1"]');
        await input.setValue('5');
        await input.trigger('change');

        // Os pontos lançados, rotulados como tal; nenhuma percentagem nem menção sobre 103.
        expect(wrapper.get('[data-testid="total-awaiting-save"]').text()).toBe('103 lançados · por guardar');
        expect(wrapper.find('[data-testid="total-mention"]').exists()).toBe(false);
        expect(totalText(wrapper)).not.toContain('103/100');
    });

    it('um bónus posto a 0, com o bónus antigo ainda no servidor, espera pela gravação', async () => {
        const wrapper = build([score(1, 1, 98), score(1, 2, 3), score(1, 3, 2)], bonus());

        const input = wrapper.get('input[data-cell="0-1"]');
        await input.setValue('0');
        await input.trigger('change');

        expect(wrapper.find('[data-testid="total-awaiting-save"]').exists()).toBe(true);
    });

    it('sem bónus, uma alteração por guardar não muda nada no total', async () => {
        const wrapper = build([score(1, 1, 73)], null);

        const input = wrapper.get('input[data-cell="0-0"]');
        await input.setValue('74');
        await input.trigger('change');

        expect(wrapper.find('[data-testid="total-awaiting-save"]').exists()).toBe(false);
        expect(totalText(wrapper)).toContain('74 pontos obtidos · falta só o bónus');
    });

    it('um subtotal de grupo com bónus fica só descritivo, e diz porquê', () => {
        const grouped = mount(Grid, {
            props: {
                ...build([score(1, 1, 98), score(1, 2, 3)], bonus()).props(),
                groups: [{ ulid: 'g0', label: 'Grupo I' }, { ulid: 'g1', label: 'Grupo II' }],
                items: [
                    { ...items[0], group_index: 0 },
                    { ...items[1], group_index: 0 },
                    { id: 4, group_index: 1, code: 'Q2', label: null, points_possible: 10, is_bonus: false, domains: [] },
                ],
                scores: [score(1, 1, 98), score(1, 2, 3), score(1, 4, 5)],
            },
        });

        const [withBonus, plain] = grouped.findAll('[data-testid="subtotal-cell"]');
        expect(withBonus.find('[data-testid="subtotal-mention"]').exists()).toBe(false);
        expect(withBonus.get('[data-testid="subtotal-bonus-note"]').text()).toBe('com bónus: só a soma (o bónus conta por domínio)');
        expect(plain.find('[data-testid="subtotal-bonus-note"]').exists()).toBe(false);
    });
});
