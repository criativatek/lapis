import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ReportSectionData from './ReportSectionData.vue';

const absences = {
    caption: null,
    headers: ['Data', 'Faltas'],
    rows: [
        ['05/03/2027', '1'],
        ['12/03/2027', '3'],
    ],
};

function mountSection(data: Record<string, unknown> | null, sectionKey = 'student_attendance') {
    return mount(ReportSectionData, { props: { sectionKey, data } });
}

describe('ReportSectionData — assiduidade individual (só as faltas, compostas no servidor)', () => {
    it('desenha a tabela Data | Faltas tal como chega, sem listar presenças', () => {
        const wrapper = mountSection({
            tables: [absences],
            // As linhas completas continuam no payload, mas o ecrã nunca as lista.
            rows: [{ date: '2027-03-15', subject: 'Matemática', status: 'present', context_label: '7.º A' }],
            totals: { recorded: 5, present: 1, absent: 4, not_recorded: 0 },
        });
        const drawn = wrapper.findAll('[data-testid="composed-table"]');

        expect(drawn).toHaveLength(1);
        expect(drawn[0].find('caption').exists()).toBe(false);
        expect(drawn[0].findAll('th').map((header) => header.text())).toEqual(['Data', 'Faltas']);
        expect(drawn[0].findAll('tbody tr').map((row) => row.text().replace(/\s+/g, ''))).toEqual(['05/03/20271', '12/03/20273']);
        expect(wrapper.text()).not.toContain('15/03/2027');
        expect(wrapper.text()).not.toContain('Presente');
    });

    it('alinha à direita a coluna Faltas (cabeçalho e valores) só quando o servidor a declara numérica', () => {
        const wrapper = mountSection({ tables: [{ ...absences, numeric: [1] }], rows: [], totals: { recorded: 4, absent: 4, not_recorded: 0 } });
        const headers = wrapper.findAll('th');
        const first = wrapper.findAll('tbody tr')[0].findAll('td');

        expect(headers[0].classes()).not.toContain('text-right');
        expect(headers[1].classes()).toEqual(expect.arrayContaining(['text-right', 'tabular-nums']));
        expect(first[0].classes()).not.toContain('text-right');
        expect(first[1].classes()).toEqual(expect.arrayContaining(['text-right', 'tabular-nums']));
    });

    it('uma tabela gravada sem `numeric` fica como estava, à esquerda', () => {
        const wrapper = mountSection({ tables: [absences], rows: [], totals: { recorded: 4, absent: 4, not_recorded: 0 } });

        expect(wrapper.findAll('th, td').some((cell) => cell.classes().includes('text-right'))).toBe(false);
    });

    it('desenha tal como está a tabela antiga de três colunas gravada', () => {
        const wrapper = mountSection({
            tables: [{ caption: 'Faltas por data', headers: ['Data', 'Faltas', 'Disciplina e aula'], rows: [['12/03/2027', '2', 'Matemática (7.º A): aulas 14 e 15']] }],
            rows: [],
            totals: { recorded: 2, absent: 2, not_recorded: 0 },
        });

        expect(wrapper.find('caption').text()).toBe('Faltas por data');
        expect(wrapper.findAll('th')).toHaveLength(3);
        expect(wrapper.text()).toContain('Matemática (7.º A): aulas 14 e 15');
    });

    it('não desenha nenhuma tabela quando não há faltas', () => {
        const wrapper = mountSection({ rows: [], totals: { recorded: 2, present: 2, absent: 0, not_recorded: 0 } });

        expect(wrapper.findAll('table')).toHaveLength(0);
    });
});

describe('ReportSectionData — datas em formato português', () => {
    it('no detalhe das aulas', () => {
        const wrapper = mountSection(
            { totals: { planned: 1 }, rows: [{ date: '2026-09-15', context_label: '7.º A', outcome: 'taught' }] },
            'class_lessons',
        );

        expect(wrapper.text()).toContain('15/09/2026');
        expect(wrapper.text()).not.toContain('2026-09-15');
    });

    it('na cronologia de registos', () => {
        const wrapper = mountSection({ rows: [{ occurred_on: '2026-09-15', kind_label: 'Nota', description: 'x' }] }, 'records_timeline');

        expect(wrapper.text()).toContain('15/09/2026');
        expect(wrapper.text()).not.toContain('2026-09-15');
    });
});
