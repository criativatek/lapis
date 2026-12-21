import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { Props } from './Unit.vue';
import Unit from './Unit.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({ url: '/superior/unidades/u1', props: {} }),
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        reset: vi.fn(),
        clearErrors: vi.fn(),
        setError: vi.fn(),
        transform: vi.fn().mockReturnThis(),
        post: vi.fn(),
        put: vi.fn(),
    }),
}));

const regime = {
    global_minimum: '9.50',
    improvement_max: '1.50',
    exam_minimum: '9.50',
    exam_max_score: '20.00',
    portfolio_cap: '5.00',
    criteria: [],
    components: [{ ulid: 'c1', label: 'PE1', weight: '100.00', minimum_value: '8.00', minimum_base: '20.00', max_score: '20.00', allows_portfolio: false }],
};

const base: Props = {
    unit: { ulid: 'u1', name: 'Unidade Teste', code: 'UT1', label: '1.º semestre', year_label: '2026/2027', institution_name: null },
    regime,
    hasRecords: false,
    students: [{ enrollment: 'e1', name: 'Estudante Teste A', number: null }],
    scores: {},
    improvements: {},
    exams: {},
    results: [
        {
            enrollment: 'e1',
            name: 'Estudante Teste A',
            number: null,
            components: [{ ulid: 'c1', label: 'PE1', score: '9.50', normalized: '9.50', status: 'recorded', meets_minimum: true }],
            average: '9.50',
            improvement: null,
            adjusted: '9.50',
            periodic_state: 'approved' as const,
            reasons: [],
            periodic_final: 10,
            exam_attempts: [],
            exam_state: 'not_needed' as const,
            simulated_final: 10,
        },
    ],
    canEdit: true,
};

describe('higher-education/Unit', () => {
    it('com regime abre nos resultados e mostra a faixa de simulação e decimais com vírgula', () => {
        const wrapper = mount(Unit, { props: base });

        expect(wrapper.get('[data-test="simulation-banner"]').text()).toContain('Simulação — não é uma classificação oficial');
        expect(wrapper.text()).toContain('9,50');
        expect(wrapper.text()).toContain('Aprovado — 10');
    });

    it('sem regime abre no regime e oferece o modelo', () => {
        const wrapper = mount(Unit, { props: { ...base, regime: null, results: [] } });

        expect(wrapper.get('[data-test="apply-template"]').text()).toContain('Duas provas escritas');
    });

    it('a faixa mantém-se visível mesmo sem regime', async () => {
        const wrapper = mount(Unit, { props: { ...base, regime: null, results: [] } });
        await wrapper.get('[data-test="tab-resultados"]').trigger('click');

        expect(wrapper.find('[data-test="simulation-banner"]').exists()).toBe(true);
    });
});
