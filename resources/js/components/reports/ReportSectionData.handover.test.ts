import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ReportSectionData from './ReportSectionData.vue';

const tables = [
    {
        caption: 'Últimos sumários',
        headers: ['Data', 'Lição', 'Sumário'],
        rows: [
            ['20/10/2026', '11', 'Leitura orientada do capítulo 3.'],
            ['13/10/2026', '10', '<b>Texto narrativo</b>'],
        ],
    },
    { caption: null, headers: ['Indicador', 'Alunos'], rows: [['Alunos ativos', '24']] },
];

function mountSection(sectionKey: string, data: Record<string, unknown> | null) {
    return mount(ReportSectionData, { props: { sectionKey, data } });
}

describe('ReportSectionData — passagem de testemunho (tabelas compostas no servidor)', () => {
    it('desenha cada tabela com a legenda, os cabeçalhos e as linhas tal como chegam', () => {
        const wrapper = mountSection('handover_work', { tables });
        const drawn = wrapper.findAll('[data-testid="composed-table"]');

        expect(drawn).toHaveLength(2);
        expect(drawn[0].find('caption').text()).toBe('Últimos sumários');
        expect(drawn[0].findAll('th').map((cell) => cell.text())).toEqual(['Data', 'Lição', 'Sumário']);
        expect(drawn[0].findAll('tbody tr')).toHaveLength(2);
        // A ordem é a do servidor: nada se reordena no browser.
        expect(drawn[0].findAll('tbody tr')[0].text()).toContain('20/10/2026');
        expect(drawn[1].find('caption').exists()).toBe(false);
        expect(drawn[1].text()).toContain('Alunos ativos');
        expect(drawn[1].text()).toContain('24');
    });

    it('imprime o texto registado como texto, nunca como marcação', () => {
        const wrapper = mountSection('handover_work', { tables });

        expect(wrapper.html()).not.toContain('<b>Texto narrativo</b>');
        expect(wrapper.text()).toContain('<b>Texto narrativo</b>');
    });

    it('não desenha nada sem tabelas, com tabelas vazias ou com dados mal formados', () => {
        expect(mountSection('handover_pending', null).find('[data-testid="composed-table"]').exists()).toBe(false);
        expect(mountSection('handover_pending', {}).find('[data-testid="composed-table"]').exists()).toBe(false);
        expect(
            mountSection('handover_pending', {
                tables: [
                    { caption: 'Sem linhas', headers: ['A'], rows: [] },
                    { caption: 'Sem cabeçalhos', headers: [], rows: [['x']] },
                    'isto não é uma tabela',
                ],
            }).find('[data-testid="composed-table"]').exists(),
        ).toBe(false);
    });

    it('só lê as tabelas compostas nas secções da passagem de testemunho', () => {
        // Um relatório de turma com uma chave `tables` nos dados não ganha tabelas novas.
        expect(mountSection('class_records', { tables }).find('[data-testid="composed-table"]').exists()).toBe(false);
    });
});
