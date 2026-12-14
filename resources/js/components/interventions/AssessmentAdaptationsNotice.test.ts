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

    it('expands to the student → designations list, and nothing else', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, { props: { adaptations } });

        await wrapper.find('button').trigger('click');

        expect(wrapper.find('button').attributes('aria-expanded')).toBe('true');
        expect(wrapper.text()).toContain('N.º 3 · Ana Costa');
        expect(wrapper.text()).toContain('Tempo suplementar; Leitura de enunciados');
        expect(wrapper.text()).toContain('Rui Pires');
    });

    it('uses the singular for one student and lists class-wide adaptations apart', async () => {
        const wrapper = mount(AssessmentAdaptationsNotice, {
            props: { adaptations: { count: 1, students: [adaptations.students[0]], class_wide: ['Leitura de enunciados'] } },
        });

        expect(wrapper.text()).toContain('1 aluno desta turma tem adaptações à avaliação, e há adaptações para toda a turma');

        await wrapper.find('button').trigger('click');
        expect(wrapper.text()).toContain('Para toda a turma: Leitura de enunciados');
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
