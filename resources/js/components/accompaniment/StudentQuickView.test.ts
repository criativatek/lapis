import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import MeasureList from './MeasureList.vue';
import StudentQuickView from './StudentQuickView.vue';

const ROW = {
    ulid: 'a-1', student_name: 'Ana Martins', class_number: 1, class_guidance: 'Enunciados curtos, um de cada vez',
    measures: [{ level: 'Medida seletiva', label: 'Apoio tutorial' }], adaptation: null, status: 'in_progress',
    status_label: 'Em curso', started_on: '2026-09-20', expected_end_on: null, strategy: 'Leitura orientada',
    context: null, subjects: [], responsibles: [], viewer_is_responsible: false,
};

describe('Consulta rápida (E13, incremento F)', () => {
    it('shows the in-class guidance first and every assessment adaptation', () => {
        const wrapper = mount(StudentQuickView, { props: { measures: [ROW], assessmentAdaptations: ['Tempo suplementar', 'Leitura de enunciados'] } });

        const text = wrapper.text();
        expect(text.indexOf('Enunciados curtos')).toBeLessThan(text.indexOf('Apoio tutorial'));
        expect(text).toContain('Tempo suplementar; Leitura de enunciados');
        expect(wrapper.find('button').exists()).toBe(false);
    });

    it('shows only adaptations when there are no accompaniment measures', () => {
        const wrapper = mount(StudentQuickView, { props: { measures: [], assessmentAdaptations: ['Tempo suplementar'] } });

        expect(wrapper.find('ul').exists()).toBe(false);
        expect(wrapper.text()).toContain('Tempo suplementar');
    });
});

describe('Lista de medidas do acompanhamento', () => {
    it('names an anchored measure as «Do acompanhamento», with its scope, instead of a class', () => {
        const wrapper = mount(MeasureList, {
            props: {
                measures: [{
                    ulid: 'm-1', anchor: 'accompaniment' as const, measures: [{ level: null, label: 'Outro' }], adaptation: null,
                    status: 'new', status_label: 'Planeada', started_on: '2026-10-15', expected_end_on: null,
                    class_label: null, subject: null, academic_year: null, class_guidance: 'Sentar perto do quadro',
                    subjects: ['Matemática'], responsibles: ['Professor da Turma'],
                }],
            },
        });

        expect(wrapper.find('[data-testid="anchored-row"]').text()).toContain('Do acompanhamento · Matemática');
        expect(wrapper.text()).toContain('Em aula: Sentar perto do quadro');
        expect(wrapper.text()).toContain('Também a implementam: Professor da Turma');
    });
});
