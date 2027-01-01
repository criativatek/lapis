import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { IndividualAnalysisPanel } from '@/lib/individualAnalysis';
import IndividualAnalysisCard from './IndividualAnalysisCard.vue';

const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (...args: unknown[]) => post(...args) },
}));

const evidence = {
    facts: [
        {
            id: 'F1',
            text: 'Resultado global no 1.º Semestre: 61,0 %, no nível positivo.',
        },
    ],
    limitations: [
        'Não há dois momentos comparáveis: não há base para falar de progressos ou regressões.',
    ],
    elements: [
        {
            reference: 'Elemento 1',
            title: 'Teste',
            type: 'Teste global',
            applied_on: '2026-10-02',
            result: '61,0 %',
        },
    ],
    reach: 'Há um elemento com resultado: só é possível uma leitura descritiva desse elemento.',
};

function panel(
    over: Partial<IndividualAnalysisPanel> = {},
): IndividualAnalysisPanel {
    return {
        available: true,
        reason: null,
        enrollment_ulid: 'e1',
        action: '/analise',
        evidence,
        options: { moments: [], domains: [] },
        result: null,
        error: null,
        ...over,
    };
}

const reading = {
    enrollment_ulid: 'e1',
    analysis: {
        summary: 'Há um resultado no nível positivo.',
        progress: [],
        to_consolidate: [
            { text: 'Confirmar com um segundo elemento.', facts: ['F1'] },
        ],
        strategies: ['Recolher um segundo elemento curto.'],
        withheld: 0,
    },
    evidence,
};

const mountCard = (value: IndividualAnalysisPanel) =>
    mount(IndividualAnalysisCard, {
        props: { panel: value, unavailableMessage: 'Não está ativada.' },
    });

describe('IndividualAnalysisCard', () => {
    it('asks only on click, with the teacher’s choice and no class comparison by default', async () => {
        const card = mountCard(panel());
        expect(post).not.toHaveBeenCalled();

        await card
            .get('[data-test="individual-analysis-run"]')
            .trigger('click');

        expect(post).toHaveBeenCalledWith(
            '/analise',
            { from: null, to: null, domains: [], with_class: false },
            expect.anything(),
        );
    });

    it('shows the evidence and no button when unavailable', () => {
        const card = mountCard(panel({ available: false, reason: 'off' }));

        expect(card.text()).toContain('Não está ativada.');
        expect(card.text()).toContain('Resultado global no 1.º Semestre');
        expect(
            card.find('[data-test="individual-analysis-run"]').exists(),
        ).toBe(false);
    });

    it('marks the answer as generated, labels it and lets the teacher discard it', async () => {
        const card = mountCard(panel({ result: reading }));
        const result = card.get('[data-test="individual-analysis-result"]');

        expect(result.attributes('data-ai-generated')).toBe('true');
        expect(result.text()).toContain('Interpretação possível');
        expect(result.text()).toContain('Facto F1');
        expect(result.text()).toContain('Sugestão');
        expect(result.text()).toContain('6. Limitações');

        await card
            .get('[data-test="individual-analysis-discard"]')
            .trigger('click');

        expect(
            card.find('[data-test="individual-analysis-result"]').exists(),
        ).toBe(false);
    });

    it('never shows a reading of another enrolment', () => {
        const card = mountCard(
            panel({ result: { ...reading, enrollment_ulid: 'outro' } }),
        );

        expect(
            card.find('[data-test="individual-analysis-result"]').exists(),
        ).toBe(false);
    });
});
