import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { PlickersDistribution } from '@/types/resultsAnalysis';
import PlickersResponses from './PlickersResponses.vue';

function distribution(overrides: Partial<PlickersDistribution> = {}): PlickersDistribution {
    return {
        imported_on: '2026-12-01',
        in_file: 3,
        not_in_file: 0,
        notes: [],
        questions: [
            {
                code: 'A', has_answer_key: true, correct: 'B', total: 3,
                options: [
                    { letter: 'A', count: 1, percent: '33.3', is_correct: false },
                    { letter: 'B', count: 1, percent: '33.3', is_correct: true },
                ],
                unanswered: 1, unanswered_percent: '33.3',
            },
        ],
        ...overrides,
    };
}

describe('PlickersResponses', () => {
    it('escreve contagem e % com vírgula, marca a correta com texto e separa «Sem resposta»', () => {
        const wrapper = mount(PlickersResponses, { props: { distribution: distribution() } });
        const rows = wrapper.findAll('[data-testid="plickers-option"]');

        expect(rows).toHaveLength(2);
        expect(rows[0].text()).not.toContain('correta');
        expect(rows[1].text()).toContain('(correta)');
        expect(rows[1].get('[data-testid="plickers-percent"]').text()).toBe('33,3 %');
        expect(wrapper.get('[data-testid="plickers-unanswered"]').text()).toContain('Sem resposta');
        expect(wrapper.find('[data-testid="plickers-no-key"]').exists()).toBe(false);
    });

    it('sem chave: diz que só mostra a distribuição e não marca nenhuma correta', () => {
        const base = distribution();
        const wrapper = mount(PlickersResponses, {
            props: {
                distribution: distribution({
                    questions: [{ ...base.questions[0], has_answer_key: false, correct: null, options: base.questions[0].options.map((o) => ({ ...o, is_correct: false })) }],
                }),
            },
        });

        expect(wrapper.get('[data-testid="plickers-no-key"]').text()).toContain('Sem resposta correta definida');
        expect(wrapper.text()).not.toContain('(correta)');
    });

    it('mostra as notas de integridade e os alunos que não constavam do ficheiro, sem alertas', () => {
        const wrapper = mount(PlickersResponses, {
            props: { distribution: distribution({ not_in_file: 2, notes: ['As notas foram alteradas depois da importação; a distribuição mostra as respostas do ficheiro.'] }) },
        });

        expect(wrapper.get('[data-testid="plickers-note"]').text()).toContain('alteradas depois da importação');
        expect(wrapper.get('[data-testid="plickers-not-in-file"]').text()).toContain('2 não constavam do ficheiro');
        expect(wrapper.html()).not.toMatch(/destructive|red-|amber-|role="alert"/);
    });

    it('com cabeçalhos de coluna e linha e uma legenda por questão', () => {
        const wrapper = mount(PlickersResponses, { props: { distribution: distribution() } });

        expect(wrapper.findAll('thead th[scope="col"]')).toHaveLength(3);
        expect(wrapper.find('caption').text()).toContain('A');
    });
});
