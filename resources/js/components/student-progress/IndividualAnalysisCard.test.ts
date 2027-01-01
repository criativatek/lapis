import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { IndividualAnalysisPanel } from '@/lib/individualAnalysis';
import IndividualAnalysisCard from './IndividualAnalysisCard.vue';

const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (...args: unknown[]) => post(...args) },
}));

const evidence = {
    groups: [{ title: 'Resultado global', facts: [{ id: 'F1', text: 'Resultado global no 1.º Semestre: 61,0 %, no nível positivo.' }] }],
    limitations: ['Não há dois momentos comparáveis: não há base para falar de progressos ou regressões.'],
    elements: [{ reference: 'Elemento 1', title: 'Teste', type: 'Teste global', applied_on: '2026-10-02', result: '61,0 %' }],
    reach: 'Há um elemento com resultado: só é possível uma leitura descritiva desse elemento.',
    has_evidence: true,
};

const selections = [
    { value: '', label: 'Todo o ano', evidence },
    { value: 'p2', label: '2.º Semestre', evidence: { ...evidence, groups: [], reach: 'Não há elementos de avaliação com resultado nesta seleção.', has_evidence: false } },
];

function panel(
    over: Partial<IndividualAnalysisPanel> = {},
): IndividualAnalysisPanel {
    return {
        available: true,
        reason: null,
        enrollment_ulid: 'e1',
        action: '/analise',
        selections,
        domains: [],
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
            { period: null, domains: [], with_class: false },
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

    it('describes the chosen selection before anything is asked', async () => {
        const card = mountCard(panel());

        await card.get('[data-test="individual-analysis-period"]').setValue('p2');

        expect(card.get('[data-test="individual-analysis-reach"]').text()).toContain('nesta seleção');
        expect(card.find('[data-test="individual-analysis-run"]').exists()).toBe(false);
    });

    it('marks the answer as generated, says what each line rests on and shows no fact codes', async () => {
        const card = mountCard(panel({ result: reading }));
        const result = card.get('[data-test="individual-analysis-result"]');

        expect(result.attributes('data-ai-generated')).toBe('true');
        expect(result.text()).toContain('Interpretação possível');
        expect(result.text()).toContain('Com base em: Resultado global no 1.º Semestre');
        expect(result.text()).not.toMatch(/\bF1\b/);
        expect(result.text()).toContain('Sugestão');
        expect(result.text()).toContain('6. Limitações');

        await card.get('[data-test="individual-analysis-discard"]').trigger('click');

        expect(card.find('[data-test="individual-analysis-result"]').exists()).toBe(false);
    });

    it('keeps edits unless the teacher agrees to lose them, and copies what was edited', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const card = mountCard(panel({ result: reading }));

        await card.get('[data-test="individual-analysis-edit"]').trigger('click');
        const text = card.get('textarea');
        expect((text.element as HTMLTextAreaElement).value).toContain('Sugestão: Recolher um segundo elemento curto.');
        await text.setValue('O meu texto.');

        post.mockClear();
        await card.get('[data-test="individual-analysis-run"]').trigger('click');
        await card.get('[data-test="individual-analysis-discard"]').trigger('click');

        expect(confirm).toHaveBeenCalledTimes(2);
        expect(post).not.toHaveBeenCalled();
        await card.get('[data-test="individual-analysis-copy"]').trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenCalledWith('O meu texto.');
        expect(card.text()).toContain('Copiado');
        confirm.mockRestore();
    });

    it('says it could not copy instead of claiming it did', async () => {
        Object.defineProperty(navigator, 'clipboard', { value: { writeText: vi.fn().mockRejectedValue(new Error('no')) }, configurable: true });
        const card = mountCard(panel({ result: reading }));

        await card.get('[data-test="individual-analysis-copy"]').trigger('click');
        await flushPromises();

        expect(card.text()).toContain('Não foi possível copiar');
        expect(card.text()).not.toContain('Copiado');
    });

    it('keeps the previous reading when a new request fails', async () => {
        const card = mountCard(panel({ result: reading }));

        await card.setProps({ panel: panel({ result: null, error: { message: 'Falhou.' } }) });

        expect(card.text()).toContain('Falhou.');
        expect(card.text()).toContain('Há um resultado no nível positivo.');
    });

    it('never shows a reading of another enrolment', () => {
        const card = mountCard(panel({ result: { ...reading, enrollment_ulid: 'outro' } }));

        expect(card.find('[data-test="individual-analysis-result"]').exists()).toBe(false);
    });
});
