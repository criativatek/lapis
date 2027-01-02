import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { IndividualAnalysisPanel } from '@/lib/individualAnalysis';
import IndividualAnalysisCard from './IndividualAnalysisCard.vue';

const post = vi.fn();
const reload = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (...args: unknown[]) => post(...args), reload: (...args: unknown[]) => reload(...args) },
}));

const evidence = {
    groups: [
        {
            title: 'Resultado global',
            facts: [{ id: 'F1', text: 'Resultado global no 1.º Semestre: 61,0 %, no nível positivo.', sources: ['01ELEMENTO'] }],
        },
    ],
    table: {
        elements: [
            {
                ulid: '01ELEMENTO',
                url: '/instruments/01ELEMENTO',
                title: 'Teste',
                type: 'Teste global',
                applied_on: '2026-10-02',
                saved_on: '2026-10-09',
                moment: '1.º Semestre',
                initial_assessment: false,
                result: '61,0 %',
                questions: [
                    { code: 'Q1', label: 'Equações', domains: [], state: 'assessed', state_label: 'Avaliado', points: '0', possible: '5', bonus: false },
                    { code: 'Q2', label: null, domains: [], state: 'absent', state_label: 'Ausente', points: null, possible: '5', bonus: false },
                ],
            },
        ],
        domains: [],
        learnings: ['Equações', 'Potências'].map((name, index) => ({
            key: `k${index}`,
            element: '01ELEMENTO',
            element_title: 'Teste',
            applied_on: '2026-10-02',
            value: '61',
            codes: [`Q${index + 1}`],
            result: '61,0 %, no nível positivo',
            same_name_elsewhere: index === 0,
            sent: index === 0,
            name,
            level: 'limited' as const,
            label: 'Evidência limitada',
            reason: 'Recolhida num só dia.',
            days: 1,
            questions: 1,
            elements: ['01ELEMENTO'],
            first_on: '2026-10-02',
            last_on: '2026-10-02',
        })),
    },
    limitations: ['Não há dois momentos comparáveis: não há base para falar de progressos ou regressões.'],
    elements: [{ reference: 'Elemento 1', title: 'Teste', type: 'Teste global', applied_on: '2026-10-02', result: '61,0 %' }],
    reach: 'Há um elemento com resultado: só é possível uma leitura descritiva desse elemento.',
    has_evidence: true,
    scope: 'Todo o ano, todos os domínios, sem média da turma',
    selection: 'a',
    fits: true,
};

function panel(over: Partial<IndividualAnalysisPanel> = {}): IndividualAnalysisPanel {
    return {
        available: true,
        reason: null,
        enrollment_ulid: 'e1',
        action: '/analise',
        periods: [
            { ulid: 'p1', label: '1.º Semestre' },
            { ulid: 'p2', label: '2.º Semestre' },
        ],
        domains: [],
        choice: { period: '', domains: [], with_class: false, learnings: [], without_learnings: false },
        max_learnings: 30,
        purposes: [
            { value: 'general', label: 'Análise pedagógica geral' },
            { value: 'next_lesson', label: 'Preparar a próxima aula' },
        ],
        preview: evidence,
        result: null,
        error: null,
        ...over,
    };
}

const reading = {
    enrollment_ulid: 'e1',
    analysis: {
        sections: [
            { key: 'sintese', title: 'Síntese', lines: [{ text: 'Resultado global: o resultado mais recente está no nível positivo.', facts: ['F1'] }] },
            { key: 'sabe_fazer', title: 'O que sabe fazer', lines: [{ text: 'Álgebra: o resultado mais recente está no nível positivo.', facts: ['F1'] }] },
        ],
        strategies: [
            {
                subject: 'Resultado global',
                facts: ['F1'],
                aim: 'Confirmar com um segundo elemento.',
                activity: 'Recolher um segundo elemento curto.',
                differentiation: null,
                resources: null,
                check: 'Comparar as duas recolhas.',
                next: 'Na próxima aula',
            },
        ],
        checks: ['Resultado global: Comparar as duas recolhas. Na próxima aula.'],
        withheld: 0,
        over_limit: 0,
    },
    purpose: 'Análise pedagógica geral',
    strategies_title: 'Estratégias sugeridas',
    evidence,
};

const mountCard = (value: IndividualAnalysisPanel) =>
    mount(IndividualAnalysisCard, { props: { panel: value, unavailableMessage: 'Não está ativada.' } });

const clipboard = (writeText: unknown) => Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });

describe('IndividualAnalysisCard', () => {
    it('asks only on click, with the teacher’s choice and no class comparison by default', async () => {
        const card = mountCard(panel());
        expect(post).not.toHaveBeenCalled();

        await card.get('[data-test="individual-analysis-run"]').trigger('click');

        expect(post).toHaveBeenCalledWith('/analise', { period: null, domains: [], with_class: false, learnings: [], without_learnings: false, purpose: 'general' }, expect.anything());
    });

    it('asks the server to describe a new choice, without asking the engine', async () => {
        const card = mountCard(panel());
        post.mockClear();

        expect(card.get('[data-test="individual-analysis-reach"]').text()).toContain('Vai ler: Todo o ano');

        await card.get('[data-test="individual-analysis-period"]').setValue('p2');

        expect(reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['individualAnalysis'],
                replace: true,
                data: { analise_periodo: 'p2', analise_dominios: '', analise_turma: '0', analise_aprendizagens: '', analise_sem_aprendizagens: '0' },
            }),
        );

        await card.get('[data-test="individual-analysis-class"]').setValue(true);

        expect(reload).toHaveBeenLastCalledWith(expect.objectContaining({ data: expect.objectContaining({ analise_turma: '1' }) }));
        expect(post).not.toHaveBeenCalled();
    });

    it('cancels the request on its way and asks again when the choice goes back', async () => {
        const cancel = vi.fn();
        reload.mockReset();
        reload.mockImplementation((options: { onCancelToken: (token: { cancel: () => void }) => void; onFinish: () => void }) => {
            options.onCancelToken({ cancel });
        });
        const card = mountCard(panel());
        const select = card.get('[data-test="individual-analysis-period"]');

        await select.setValue('p2');
        expect(card.get('[data-test="individual-analysis-reach"]').text()).toContain('A atualizar');
        expect(card.find('[data-test="individual-analysis-run"]').exists()).toBe(false);

        // Back to the whole year while p2 is still on its way.
        await select.setValue('');

        expect(cancel).toHaveBeenCalledTimes(1);
        expect(reload).toHaveBeenLastCalledWith(expect.objectContaining({ data: expect.objectContaining({ analise_periodo: '' }) }));

        // The cancelled request finishing does not end the wait for the latest one.
        reload.mock.calls[0][0].onFinish();
        await flushPromises();
        expect(card.get('[data-test="individual-analysis-reach"]').text()).toContain('A atualizar');

        reload.mock.calls[1][0].onFinish();
        await flushPromises();
        expect(card.get('[data-test="individual-analysis-reach"]').text()).toContain('Vai ler:');
        reload.mockReset();
    });

    it('has no period selector when there is only one period', () => {
        const card = mountCard(panel({ periods: [{ ulid: 'p1', label: '1.º Semestre' }] }));

        expect(card.find('[data-test="individual-analysis-period"]').exists()).toBe(false);
    });

    it('offers no button when the chosen selection has nothing to read', () => {
        const card = mountCard(panel({ preview: { ...evidence, groups: [], has_evidence: false } }));

        expect(card.find('[data-test="individual-analysis-run"]').exists()).toBe(false);
    });

    it('shows the evidence and no button when unavailable', () => {
        const card = mountCard(panel({ available: false, reason: 'off' }));

        expect(card.text()).toContain('Não está ativada.');
        expect(card.text()).toContain('Resultado global no 1.º Semestre');
        expect(card.find('[data-test="individual-analysis-run"]').exists()).toBe(false);
    });

    it('marks the answer as generated, says what each line rests on and shows no fact codes', async () => {
        const card = mountCard(panel({ result: reading }));
        const result = card.get('[data-test="individual-analysis-result"]');

        expect(result.attributes('data-ai-generated')).toBe('true');
        expect(result.text()).toContain('Resultado global: o resultado mais recente está no nível positivo.');
        expect(result.text()).toContain('Interpretação possível');
        // One element is named at once, with its date.
        expect(result.get('[data-test="individual-analysis-basis"]').findAll('a')).toHaveLength(1);
        expect(result.get('[data-test="individual-analysis-basis"]').text()).toContain('Com base em: Teste (02/10/2026)');
        expect(result.text()).not.toMatch(/\bF1\b/);
        expect(result.text()).toContain('Sugestão');
        expect(result.text()).toContain('Limitações');

        await card.get('[data-test="individual-analysis-discard"]').trigger('click');

        expect(card.find('[data-test="individual-analysis-result"]').exists()).toBe(false);
    });

    it('says what the reading is of, and that parts of the answer were left out', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        clipboard(writeText);
        const card = mountCard(panel({ result: { ...reading, analysis: { ...reading.analysis, withheld: 1 } } }));

        expect(card.get('[data-test="individual-analysis-scope"]').text()).toContain('Leitura de: Todo o ano');
        expect(card.text()).toContain('Algumas partes da resposta não tinham base');
        // A dimension with nothing to say is not shown.
        expect(card.find('[data-test="individual-analysis-section-progressos"]').exists()).toBe(false);

        await card.get('[data-test="individual-analysis-copy"]').trigger('click');
        await flushPromises();
        expect(writeText.mock.calls[0][0]).toContain('Leitura de: Todo o ano');
        expect(writeText.mock.calls[0][0]).toContain('Algumas partes da resposta não tinham base');
    });

    it('keeps edits unless the teacher agrees to lose them, and copies what was edited', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        clipboard(writeText);
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const card = mountCard(panel({ result: reading }));

        await card.get('[data-test="individual-analysis-edit"]').trigger('click');
        const text = card.get('textarea');
        expect((text.element as HTMLTextAreaElement).value).toContain('Atividade: Recolher um segundo elemento curto.');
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

    it('does not throw edits away while the new request has not succeeded', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
        const card = mountCard(panel({ result: reading }));

        await card.get('[data-test="individual-analysis-edit"]').trigger('click');
        await card.get('textarea').setValue('O meu texto.');
        await card.get('[data-test="individual-analysis-run"]').trigger('click');
        await card.setProps({ panel: panel({ result: null, error: { message: 'Falhou.' } }) });

        expect((card.get('textarea').element as HTMLTextAreaElement).value).toBe('O meu texto.');
        confirm.mockRestore();
    });

    it('says it could not copy instead of claiming it did', async () => {
        clipboard(vi.fn().mockRejectedValue(new Error('no')));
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
        expect(card.text()).toContain('o resultado mais recente está no nível positivo');
    });

    it('does not repeat the evidence under a reading of the same choice', async () => {
        const card = mountCard(panel({ result: reading }));

        expect(card.find('[data-test="individual-analysis-preview"]').exists()).toBe(false);

        await card.setProps({ panel: panel({ result: reading, preview: { ...evidence, scope: 'Todo o ano, Álgebra, sem média da turma', selection: 'c' } }) });

        expect(card.find('[data-test="individual-analysis-preview"]').exists()).toBe(true);
    });

    it('never shows a reading of another enrolment', () => {
        const card = mountCard(panel({ result: { ...reading, enrollment_ulid: 'outro' } }));

        expect(card.find('[data-test="individual-analysis-result"]').exists()).toBe(false);
    });

    it('shows the evidence with its dates and links, and says what is not asked about', () => {
        const table = mountCard(panel()).get('[data-test="individual-evidence-table"]');

        expect(table.text()).toContain('realizado em 02/10/2026 · gravado em 09/10/2026');
        // A marked zero is a result; an absence is said, never shown as a number.
        expect(table.text()).toContain('0 de 5');
        expect(table.text()).toContain('Ausente');
        expect(table.text().match(/não confirmada como a mesma/g)).toHaveLength(1);
        expect(table.text()).toContain('Equações †');
        expect(table.text()).toContain('questão Q1');
        expect(table.find('details').exists()).toBe(false);
        expect(table.attributes('open')).toBeUndefined();
        expect(table.get('summary').text()).toContain('Tabela de evidências (2 aprendizagens, 1 elemento)');
        expect(table.text()).toContain('61,0 %, no nível positivo');
        expect(table.text()).toContain('Não entra no pedido.');
        expect(table.get('a').attributes()).toMatchObject({ href: '/instruments/01ELEMENTO', target: '_blank' });
    });

    it('points each line of a reading at the elements it rests on', () => {
        const card = mountCard(panel({ result: reading }));

        expect(card.get('[data-test="individual-analysis-result"]').text()).toContain('Com base em:');
    });

    it('lets the teacher choose which learnings are asked about', async () => {
        const card = mountCard(panel());
        const box = card.get('input[type="checkbox"][value="k1"]');

        await box.setValue(true);

        expect(reload).toHaveBeenCalledWith(expect.objectContaining({ data: expect.objectContaining({ analise_aprendizagens: 'k1' }) }));
    });

    it('counts the chosen learnings, stops at the ceiling and clears the choice', async () => {
        const card = mountCard(panel({ max_learnings: 1 }));

        await card.get('input[type="checkbox"][value="k0"]').setValue(true);

        expect(card.get('[data-test="individual-analysis-learning-count"]').text()).toContain('Escolhidas: 1. Máximo: 1.');
        expect(card.get('input[type="checkbox"][value="k1"]').attributes('disabled')).toBeDefined();

        await card.get('[data-test="individual-analysis-learning-count"] button').trigger('click');

        expect(card.get('[data-test="individual-analysis-learning-count"]').text()).toContain('Escolhidas: 0. Máximo: 1.');
    });

    it('drops a chosen learning the new selection no longer has', async () => {
        const card = mountCard(panel());
        await card.get('input[type="checkbox"][value="k1"]').setValue(true);
        const asked = reload.mock.calls.length;

        await card.setProps({ panel: panel({ preview: { ...evidence, table: { ...evidence.table, learnings: [evidence.table.learnings[0]] } } }) });

        expect(card.get('[data-test="individual-analysis-learning-count"]').text()).toContain('Escolhidas: 0. Máximo: 30.');
        expect(reload.mock.calls.length).toBe(asked);
    });

    it('says before the click that a selection does not fit, and offers no button', () => {
        const card = mountCard(panel({ preview: { ...evidence, fits: false } }));

        expect(card.get('[data-test="individual-analysis-too-big"]').text()).toContain('demasiados dados');
        expect(card.find('[data-test="individual-analysis-run"]').exists()).toBe(false);
    });

    it('shows the other choice beside a reading even when both are worded alike', () => {
        const card = mountCard(panel({ result: reading, preview: { ...evidence, selection: 'b' } }));

        expect(card.find('[data-test="individual-analysis-preview"]').exists()).toBe(true);
    });

    it('puts the table after the actions of a reading, and says how many facts block 4 holds', () => {
        const result = mountCard(panel({ result: reading })).get('[data-test="individual-analysis-result"]');
        const html = result.html();

        expect(html.indexOf('data-test="individual-evidence-table"')).toBeGreaterThan(html.indexOf('data-test="individual-analysis-copy"'));
        expect(result.get('[data-test="individual-analysis-facts"] summary').text()).toContain('(1 facto)');
        expect(result.get('[data-test="individual-analysis-facts"]').find('details').exists()).toBe(false);
    });

    it('asks with the chosen purpose, and opens the first dimensions only', async () => {
        const card = mountCard(panel({ result: reading }));
        post.mockClear();

        expect(card.get('[data-test="individual-analysis-section-sintese"]').element.tagName).toBe('DIV');
        expect(card.get('[data-test="individual-analysis-section-sabe_fazer"]').element.tagName).toBe('DETAILS');

        await card.get('[data-test="individual-analysis-purpose"]').setValue('next_lesson');
        await card.get('[data-test="individual-analysis-run"]').trigger('click');

        expect(post).toHaveBeenCalledWith('/analise', expect.objectContaining({ purpose: 'next_lesson' }), expect.anything());
    });

    it('folds several elements into one line that opens with their dates, in conclusions and suggestions alike', () => {
        const second = { ...evidence.table.elements[0], ulid: '02ELEMENTO', url: '/instruments/02ELEMENTO', title: 'Ficha', applied_on: '2026-11-20' };
        const two = {
            ...evidence,
            groups: [{ title: 'Resultado global', facts: [{ ...evidence.groups[0].facts[0], sources: ['01ELEMENTO', '02ELEMENTO'] }] }],
            table: { ...evidence.table, elements: [evidence.table.elements[0], second] },
        };
        const result = mountCard(panel({ result: { ...reading, evidence: two } })).get('[data-test="individual-analysis-result"]');
        const bases = result.findAll('[data-test="individual-analysis-basis"]');

        // Two conclusions and one suggestion.
        expect(bases).toHaveLength(3);

        for (const basis of bases) {
            expect(basis.element.tagName).toBe('DETAILS');
            expect(basis.attributes('open')).toBeUndefined();
            expect(basis.get('summary').text()).toBe('Com base em 2 elementos');
            expect(basis.get('summary').classes()).toContain('min-h-11');
            expect(basis.findAll('a').map((link) => link.attributes('href'))).toEqual(['/instruments/01ELEMENTO', '/instruments/02ELEMENTO']);
            expect(basis.text()).toContain('Ficha (20/11/2026)');
            expect(basis.findAll('a')[0].classes()).toContain('min-h-11');
        }
    });

    it('opens the difficulties that persist without being asked', () => {
        const analysis = {
            ...reading.analysis,
            sections: [{ key: 'mantem', title: 'Dificuldades que se mantêm', lines: [{ text: 'Álgebra: o resultado mantém-se abaixo.', facts: ['F1'] }] }],
        };
        const card = mountCard(panel({ result: { ...reading, analysis } }));

        expect(card.get('[data-test="individual-analysis-section-mantem"]').element.tagName).toBe('DIV');
    });

    it('says a section was full without calling it unfounded', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        clipboard(writeText);
        const card = mountCard(panel({ result: { ...reading, analysis: { ...reading.analysis, over_limit: 2 } } }));

        expect(card.get('[data-test="individual-analysis-over-limit"]').text()).toContain('ficaram de fora para a leitura não ficar demasiado longa');
        expect(card.text()).not.toContain('não tinham base');

        await card.get('[data-test="individual-analysis-copy"]').trigger('click');
        await flushPromises();
        expect(writeText.mock.calls[0][0]).toContain('ficaram de fora para a leitura não ficar demasiado longa');
    });
});
