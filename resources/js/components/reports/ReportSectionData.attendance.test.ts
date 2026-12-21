import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ReportSectionData from './ReportSectionData.vue';

const absences = {
    caption: 'Faltas por data',
    headers: ['Data', 'Faltas', 'Disciplina e aula'],
    rows: [['12/03/2027', '3', 'Matemática (7.º A): aulas 14 e 15; Físico-Química (7.º A): aula 8']],
};

function mountSection(data: Record<string, unknown> | null) {
    return mount(ReportSectionData, { props: { sectionKey: 'student_attendance', data } });
}

describe('ReportSectionData — assiduidade individual (só as faltas, compostas no servidor)', () => {
    it('desenha a tabela de faltas por data tal como chega, sem listar presenças', () => {
        const wrapper = mountSection({
            tables: [absences],
            // As linhas completas continuam no payload, mas o ecrã nunca as lista.
            rows: [{ date: '2027-03-12', subject: 'Matemática', status: 'present', context_label: '7.º A' }],
            totals: { recorded: 4, present: 1, absent: 3, not_recorded: 0 },
        });
        const drawn = wrapper.findAll('[data-testid="composed-table"]');

        expect(drawn).toHaveLength(1);
        expect(drawn[0].find('caption').text()).toBe('Faltas por data');
        expect(drawn[0].findAll('tbody tr')).toHaveLength(1);
        expect(drawn[0].text()).toContain('12/03/2027');
        expect(drawn[0].text()).toContain('3');
        expect(drawn[0].text()).toContain('Matemática (7.º A): aulas 14 e 15; Físico-Química (7.º A): aula 8');
        expect(wrapper.text()).not.toContain('Presente');
        expect(wrapper.text()).not.toContain('Assiduidade não registada');
    });

    it('não desenha nenhuma tabela quando não há faltas', () => {
        const wrapper = mountSection({ rows: [], totals: { recorded: 2, present: 2, absent: 0, not_recorded: 0 } });

        expect(wrapper.findAll('[data-testid="composed-table"]')).toHaveLength(0);
    });
});
