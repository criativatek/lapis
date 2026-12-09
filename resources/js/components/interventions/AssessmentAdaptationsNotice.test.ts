import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AssessmentAdaptationsNotice from './AssessmentAdaptationsNotice.vue';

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
});
