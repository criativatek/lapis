import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { ReadingAnchorView } from '@/lib/studentReading';
import ReadingAnchorBlock from './ReadingAnchorBlock.vue';

/**
 * «O QUE SE VIU QUANDO DECIDIU» — mostra o registo com o aviso do servidor; os valores só quando
 * quem vê os pode ler; «sem dados» nunca é zero; nada se compara nem se conclui.
 */

const NAMES = Array.from({ length: 8 }, (_, index) => ({ id: index + 1, name: `Aluno ${index + 1}` }));

function anchor(over: Partial<ReadingAnchorView> = {}): ReadingAnchorView {
    return {
        source_kind: 'live', source_label: 'Período lido com os dados de hoje', point_label: '1.º Semestre', moment_reference_date: null,
        read_on: '2026-12-16', domain: 'Leitura', criterion: 'below_positive', criterion_label: 'Abaixo do nível positivo', reads_values: true,
        values: [
            { enrollment_id: 1, has_value: true, value: '40.0', band_label: 'Insuficiente' },
            { enrollment_id: 2, has_value: false, value: null, band_label: null },
        ],
        warning: 'Registo do que se viu quando a estratégia foi decidida. Não é uma medida de eficácia.',
        ...over,
    };
}

const mountBlock = (data: ReadingAnchorView) => mount(ReadingAnchorBlock, { props: { anchor: data, names: NAMES } });

describe('ReadingAnchorBlock', () => {
    it('shows the server warning, the origin, the date, the domain and the criterion', () => {
        const text = mountBlock(anchor()).text();

        expect(text).toContain('Não é uma medida de eficácia.');
        expect(text).toContain('1.º Semestre');
        expect(text).toContain('16/12/2026');
        expect(text).toContain('Leitura · Abaixo do nível positivo');
    });

    it('shows values only to who reads them', () => {
        const wrapper = mountBlock(anchor({ reads_values: false, values: null }));

        expect(wrapper.find('[data-testid="reading-anchor-values"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Aluno 1');
        expect(wrapper.text()).not.toContain('valores guardados');
    });

    it('says «sem dados», never zero', () => {
        const text = mountBlock(anchor()).text();

        expect(text).toContain('40,0% · Insuficiente');
        expect(text).toContain('sem dados');
        expect(text).not.toContain('0,0% ·  ');
        expect(text).not.toContain('Aluno 20,0%');
    });

    it('starts closed when the list is long', () => {
        const values = NAMES.map((entry) => ({ enrollment_id: entry.id, has_value: true, value: '50.0', band_label: null }));
        const details = mountBlock(anchor({ values })).find('[data-testid="reading-anchor-values"]');

        expect((details.element as HTMLDetailsElement).open).toBe(false);
        expect((mountBlock(anchor()).find('[data-testid="reading-anchor-values"]').element as HTMLDetailsElement).open).toBe(true);
    });
});
