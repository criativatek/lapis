import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Measures from './Measures.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

const measure = {
    ulid: 'm-1',
    measures: [{ level: 'Medida seletiva', label: 'Apoio tutorial' }],
    adaptation: 'Tempo suplementar',
    status: 'in_progress',
    status_label: 'Em curso',
    started_on: '2026-09-20',
    expected_end_on: '2027-01-31',
    class_label: '7.º A',
    subject: 'Português',
    academic_year: '2026/2027',
};

describe('accompaniment/Measures', () => {
    it('groups the active measures and adaptations by student, read-only', () => {
        const wrapper = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 0, area: { organization: false } },
        });

        expect(wrapper.text()).toContain('A. B.');
        expect(wrapper.text()).toContain('Apoio tutorial');
        expect(wrapper.text()).toContain('Tempo suplementar');
        expect(wrapper.text()).toContain('vigência até 31/01/2027');
        expect(wrapper.find('form, input, textarea').exists()).toBe(false);
        expect(wrapper.find('a[href="/acompanhamento/alunos/s-1"]').exists()).toBe(true);
    });

    it('does not show the motive or objective unless the server sent them for a class the viewer teaches', () => {
        const without = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 0, area: { organization: false } },
        });
        const withDetail = mount(Measures, {
            props: {
                groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [{ ...measure, detail: { motive: 'Dificuldade de leitura', objective: 'Ler com fluência' } }] }],
                withoutMeasures: 0,
                area: { organization: false },
            },
        });

        expect(without.text()).not.toContain('Motivo');
        expect(withDetail.text()).toContain('Motivo: Dificuldade de leitura');
        expect(withDetail.text()).toContain('Objetivo: Ler com fluência');
    });

    it('says plainly when there is nothing, and counts no volume', () => {
        const wrapper = mount(Measures, { props: { groups: [], withoutMeasures: 0, area: { organization: false } } });

        expect(wrapper.text()).toContain('Não há medidas, estratégias ou adaptações ativas para mostrar.');
    });

    it('mentions the accompanied students that have none, in the plural or singular', () => {
        const one = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 1, area: { organization: false } },
        });
        const many = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 3, area: { organization: false } },
        });

        expect(one.text()).toContain('1 aluno acompanhado não tem');
        expect(many.text()).toContain('3 alunos acompanhados não têm');
    });
});
