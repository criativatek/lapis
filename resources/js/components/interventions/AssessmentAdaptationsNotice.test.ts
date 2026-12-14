import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AssessmentAdaptationsNotice from './AssessmentAdaptationsNotice.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

const adaptations = {
    count: 2,
    students: [
        { number: 3, name: 'Ana Costa', adaptations: ['Tempo suplementar', 'Leitura de enunciados'] },
        { number: null, name: 'Rui Pires', adaptations: ['Realização da prova em sala à parte'] },
    ],
    class_wide: [],
    by_adaptation: [
        {
            label: 'Leitura de enunciados',
            reference: 'art. 28.º, n.º 2, al. g)',
            curricular: false,
            class_wide: false,
            how: [],
            students: [
                { number: 3, name: 'Ana Costa', how: [] },
                { number: 17, name: 'Marta Luz', how: [] },
            ],
        },
        {
            label: 'Adaptações curriculares não significativas',
            reference: null,
            curricular: true,
            class_wide: false,
            how: [],
            students: [{ number: null, name: 'Rui Pires', how: ['Metade das perguntas.'] }],
        },
    ],
};

describe('AssessmentAdaptationsNotice', () => {
    it('is collapsed by default and says how many students have adaptations', () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations } });

        expect(wrapper.text()).toContain('2 alunos desta turma têm adaptações à avaliação');
        expect(wrapper.find('button').attributes('aria-expanded')).toBe('false');
        expect(wrapper.text()).not.toContain('Ana Costa');
        // Alvo táctil de pelo menos 44 px.
        expect(wrapper.find('button').classes()).toContain('min-h-11');
    });

    it('names the date the reading is about', () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations: { ...adaptations, on: '2027-01-14' } } });

        expect(wrapper.text()).toContain('em vigor a 14/01/2027');
    });

    it('offers the preparation sheet only for a saved element', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations: { ...adaptations, sheet_href: '/instruments/el-1/preparacao' } } });

        await wrapper.find('button').trigger('click');
        expect(wrapper.get('[data-testid="preparation-sheet-link"]').attributes('href')).toBe('/instruments/el-1/preparacao');
    });

    it('expands to the list grouped by adaptation, with how it is assessed beside the student', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations } });

        await wrapper.find('button').trigger('click');

        expect(wrapper.find('button').attributes('aria-expanded')).toBe('true');
        const groups = wrapper.findAll('[data-testid="adaptation-group"]');
        expect(groups).toHaveLength(2);
        expect(groups[0].text()).toContain('Leitura de enunciados · art. 28.º, n.º 2, al. g) — n.º 3 Ana Costa, n.º 17 Marta Luz');
        expect(groups[0].find('[data-testid="adaptation-how"]').exists()).toBe(false);
        expect(groups[1].get('[data-testid="adaptation-how"]').text()).toBe('Como se avalia — Rui Pires: Metade das perguntas.');
    });

    it('uses the singular for one student and lists class-wide adaptations apart', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, {
            props: {
                adaptations: {
                    count: 1,
                    students: [adaptations.students[0]],
                    class_wide: ['Leitura de enunciados'],
                    by_adaptation: [{ ...adaptations.by_adaptation[0], class_wide: true, students: [] }],
                },
            },
        });

        expect(wrapper.text()).toContain('1 aluno desta turma tem adaptações à avaliação, e há adaptações para toda a turma');

        await wrapper.find('button').trigger('click');
        expect(wrapper.text()).toContain('— toda a turma');
    });

    it('is never drawn on paper', () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations } });

        expect(wrapper.find('section').classes()).toContain('print:hidden');
    });

    it('shows no collaboration link nor sentence when the server sends none', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations } });

        await wrapper.find('button').trigger('click');

        expect(wrapper.find('[data-testid="adaptation-collaboration"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="adaptation-independence"]').exists()).toBe(false);
        expect(wrapper.findAll('a')).toHaveLength(0);
    });

    it('offers «Pedir colaboração» per student only where the server sends the link, and says the adaptation never depends on it', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, {
            props: {
                adaptations: {
                    ...adaptations,
                    students: [
                        { ...adaptations.students[0], collaboration: { request_href: '/acompanhamento/alunos/stu-1/pedidos/novo?turma=cls-1&elemento=el-1', requests: [] } },
                        adaptations.students[1],
                    ],
                },
            },
        });

        await wrapper.find('button').trigger('click');

        const links = wrapper.findAll('[data-testid="adaptation-request-new"]');
        expect(links).toHaveLength(1);
        expect(links[0].text()).toBe('Pedir colaboração');
        expect(links[0].attributes('href')).toBe('/acompanhamento/alunos/stu-1/pedidos/novo?turma=cls-1&elemento=el-1');
        // Alvo táctil de pelo menos 44 px.
        expect(links[0].classes()).toContain('min-h-11');
        expect(wrapper.get('[data-testid="adaptation-independence"]').text()).toContain('aplicam-se independentemente da resposta');
    });

    it('gives way to «Ver pedido» with the phase and the state of the viewer’s own request', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, {
            props: {
                adaptations: {
                    ...adaptations,
                    students: [
                        {
                            ...adaptations.students[0],
                            collaboration: {
                                request_href: null,
                                requests: [{ href: '/acompanhamento/pedidos/req-1', status_label: 'Aceite — compromisso assumido', phase: 'commitment' as const }],
                            },
                        },
                    ],
                },
            },
        });

        await wrapper.find('button').trigger('click');

        const request = wrapper.get('[data-testid="adaptation-request"]');
        expect(request.attributes('href')).toBe('/acompanhamento/pedidos/req-1');
        expect(request.text()).toContain('Compromisso assumido');
        expect(request.text()).toContain('Aceite — compromisso assumido');
        expect(request.text()).toContain('Ver pedido');
        expect(request.classes()).toContain('min-h-11');
        expect(wrapper.find('[data-testid="adaptation-request-new"]').exists()).toBe(false);
    });

    it('shows the colleague of a direct request to another account (0.260.0)', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, {
            props: {
                adaptations: {
                    ...adaptations,
                    students: [
                        {
                            ...adaptations.students[0],
                            collaboration: {
                                request_href: null,
                                requests: [{ href: '/colaboracao/diretos/d-1', status_label: 'Enviado — a aguardar resposta', phase: 'request' as const, counterpart: 'Colega Fictícia' }],
                            },
                        },
                    ],
                },
            },
        });

        await wrapper.find('button').trigger('click');

        const request = wrapper.get('[data-testid="adaptation-request"]');
        expect(request.attributes('href')).toBe('/colaboracao/diretos/d-1');
        expect(request.text()).toContain('Enviado — a aguardar resposta · Colega Fictícia');
    });
});
