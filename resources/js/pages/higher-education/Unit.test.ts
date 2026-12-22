import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { Props } from './Unit.vue';
import Unit from './Unit.vue';

const forms = vi.hoisted(() => [] as Record<string, any>[]);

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
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, any> = {
            ...data,
            errors: {},
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            setError: vi.fn(),
            defaults: vi.fn(),
            post: vi.fn(),
            put: vi.fn(),
        };
        form.transform = vi.fn(
            (callback: (data: Record<string, unknown>) => unknown) => {
                form.transformed = callback(form);

                return form;
            },
        );
        forms.push(form);

        return form;
    },
}));

const regime = {
    revision: 1,
    global_minimum: '9.50',
    improvement_max: '1.50',
    exam_minimum: '9.50',
    exam_max_score: '20.00',
    portfolio_cap: '5.00',
    criteria: [],
    components: [
        {
            ulid: 'c1',
            label: 'PE1',
            weight: '100.00',
            minimum_value: '8.00',
            minimum_base: '20.00',
            max_score: '20.00',
            allows_portfolio: false,
        },
    ],
};

const base: Props = {
    unit: {
        ulid: 'u1',
        name: 'Unidade Teste',
        code: 'UT1',
        label: '1.º semestre',
        year_label: '2026/2027',
        institution_name: null,
    },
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
            components: [
                {
                    ulid: 'c1',
                    label: 'PE1',
                    score: '9.50',
                    normalized: '9.50',
                    status: 'recorded',
                    meets_minimum: true,
                },
            ],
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
    revisions: { regime: 1, scores: {}, improvements: {}, exams: {} },
    history: { scores: {}, improvements: {} },
    canEdit: true,
};

describe('higher-education/Unit', () => {
    it('com regime abre nos resultados e mostra a faixa de simulação e decimais com vírgula', () => {
        const wrapper = mount(Unit, { props: base });

        expect(wrapper.get('[data-test="simulation-banner"]').text()).toContain(
            'Simulação — não é uma classificação oficial',
        );
        expect(wrapper.text()).toContain('9,50');
        expect(wrapper.text()).toContain('Aprovado — 10');
    });

    it('sem regime abre no regime e oferece o modelo', () => {
        const wrapper = mount(Unit, {
            props: { ...base, regime: null, results: [] },
        });

        expect(wrapper.get('[data-test="apply-template"]').text()).toContain(
            'Duas provas escritas',
        );
    });

    it('a faixa mantém-se visível mesmo sem regime', async () => {
        const wrapper = mount(Unit, {
            props: { ...base, regime: null, results: [] },
        });
        await wrapper.get('[data-test="tab-resultados"]').trigger('click');

        expect(wrapper.find('[data-test="simulation-banner"]').exists()).toBe(
            true,
        );
    });

    it('na grelha só envia as células alteradas, cada uma com a revisão que viu', async () => {
        forms.length = 0;
        const wrapper = mount(Unit, {
            props: {
                ...base,
                students: [
                    {
                        enrollment: 'e1',
                        name: 'Estudante Teste A',
                        number: null,
                    },
                    {
                        enrollment: 'e2',
                        name: 'Estudante Teste B',
                        number: null,
                    },
                ],
                scores: {
                    e1: {
                        c1: {
                            score: '12.00',
                            status: 'recorded',
                            portfolio_points: null,
                        },
                    },
                },
                revisions: {
                    regime: 1,
                    scores: { e1: { c1: 5 } },
                    improvements: {},
                    exams: {},
                },
            },
        });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');

        // «12,0» é o mesmo valor que «12.00»: não é uma alteração.
        await wrapper.get('#s-e1-c1').setValue('12,0');
        await wrapper.get('#s-e2-c1').setValue('14,5');
        await wrapper.get('form').trigger('submit');

        const grades = forms.find((form) => 'scores' in form);
        expect(grades?.put).toHaveBeenCalledOnce();
        expect(grades?.transformed.scores).toEqual([
            {
                enrollment: 'e2',
                component: 'c1',
                score: '14.5',
                status: 'recorded',
                portfolio_points: null,
                revision: null,
            },
        ]);
        expect(grades?.transformed.operation).toMatch(
            /^[0-9A-HJKMNP-TV-Z]{26}$/,
        );
    });

    it('recusa mais de duas casas decimais antes de enviar', async () => {
        forms.length = 0;
        const wrapper = mount(Unit, { props: base });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
        await wrapper.get('#s-e1-c1').setValue('9,495');
        await wrapper.get('form').trigger('submit');

        expect(wrapper.get('[data-test="grades-problem"]').text()).toContain(
            'duas casas decimais',
        );
        expect(
            forms.find((form) => 'scores' in form)?.put,
        ).not.toHaveBeenCalled();
    });
});
