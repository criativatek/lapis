import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { ItemAnalysis, ItemAnalysisQuestion } from '@/types/resultsAnalysis';
import ItemAnalysisSection from './ItemAnalysisSection.vue';

function question(overrides: Partial<ItemAnalysisQuestion> = {}): ItemAnalysisQuestion {
    return {
        code: 'Q1', content: 'Frações', group_id: 1, quota: '10', is_bonus: false, without_quota: false,
        covered: 24, assessed: 20, mean_points: '7.5', mean_percent: '75.0',
        full: 5, partial: 12, zero: 3, minimum: '0', maximum: '10',
        pending: 1, absent: 2, exempt: 1, not_applicable: 0, other: 0,
        ...overrides,
    };
}

function analysis(overrides: Partial<ItemAnalysis> = {}): ItemAnalysis {
    return {
        covered: 24,
        caution: null,
        note: 'Ausências, dispensas, não aplicáveis e questões por avaliar não contam como zero: ficam fora da média e aparecem na cobertura.',
        domain_note: 'Por domínio: pontos obtidos sobre pontos possíveis.',
        bonus_note: 'Uma questão de bónus pode ultrapassar 100 % da cotação.',
        questions_without_domain: 0,
        questions: [question()],
        groups: [],
        domains: [],
        contents: [],
        signals: [],
        ...overrides,
    };
}

const aggregate = (label: string, mean: string | null, key: string = label) => ({
    key, label, questions: 2, cells: 48, assessed: 40, mean_percent: mean,
    pending: 2, absent: 4, exempt: 2, not_applicable: 0, other: 0,
});

describe('ItemAnalysisSection', () => {
    it('escreve a média com vírgula decimal e a cobertura «x de N»', () => {
        const wrapper = mount(ItemAnalysisSection, { props: { instrumentUlid: 'el', canEdit: true, analysis: analysis() } });

        expect(wrapper.get('[data-testid="mean-percent"]').text()).toBe('75,0 %');
        expect(wrapper.get('[data-testid="mean-points"]').text()).toBe('7,5');
        expect(wrapper.get('[data-testid="coverage"]').text()).toBe('20 de 24');
        expect(wrapper.get('[data-testid="item-analysis-note"]').text()).toContain('não contam como zero');
    });

    it('usa cabeçalhos com scope e não mostra sinais interpretativos', () => {
        const wrapper = mount(ItemAnalysisSection, { props: { instrumentUlid: 'el', canEdit: true, analysis: analysis() } });

        for (const header of wrapper.findAll('thead th')) {
            expect(header.attributes('scope')).toBe('col');
        }

        expect(wrapper.get('tbody th').attributes('scope')).toBe('row');
        expect(wrapper.text()).not.toMatch(/difícil|fácil|refletir/i);
    });

    it('não desenha barra nem inventa zero quando ninguém foi avaliado', () => {
        const wrapper = mount(ItemAnalysisSection, {
            props: { instrumentUlid: 'el', canEdit: true, analysis: analysis({ questions: [question({ assessed: 0, mean_points: null, mean_percent: null, minimum: null, maximum: null, full: 0, partial: 0, zero: 0 })] }) },
        });

        expect(wrapper.get('[data-testid="mean-percent"]').text()).toBe('—');
        expect(wrapper.find('[style*="width"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="item-analysis-nothing-assessed"]').exists()).toBe(true);
    });

    it('mostra os separadores só quando há mais de um grupo, domínio ou conteúdo', () => {
        const single = mount(ItemAnalysisSection, { props: { instrumentUlid: 'el', canEdit: true, analysis: analysis() } });
        expect(single.findAll('button')).toHaveLength(0);

        const several = mount(ItemAnalysisSection, {
            props: {
                instrumentUlid: 'el',
                canEdit: true,
                analysis: analysis({
                    groups: [aggregate('Grupo I', '80.0'), aggregate('Grupo II', '60.5')],
                    domains: [aggregate('Números', '70.0'), aggregate('Geometria', null)],
                }),
            },
        });

        expect(several.findAll('button').map((button) => button.text())).toEqual(['Por questão', 'Por grupo', 'Por domínio']);
    });

    it('troca para o domínio e mostra a nota de como é calculado', async () => {
        const wrapper = mount(ItemAnalysisSection, {
            props: { instrumentUlid: 'el', canEdit: true, analysis: analysis({ domains: [aggregate('Números', '70.5'), aggregate('Geometria', null)] }) },
        });

        expect(wrapper.find('[data-testid="item-analysis-domain-note"]').exists()).toBe(false);

        await wrapper.findAll('button')[1].trigger('click');

        const rows = wrapper.findAll('[data-testid="item-analysis-aggregate"]');
        expect(rows).toHaveLength(2);
        expect(rows[0].get('[data-testid="mean-percent"]').text()).toBe('70,5 %');
        expect(rows[1].get('[data-testid="mean-percent"]').text()).toBe('—');
        expect(wrapper.get('[data-testid="item-analysis-domain-note"]').text()).toContain('Por domínio');
    });

    it('mostra a cautela com poucos alunos', () => {
        const wrapper = mount(ItemAnalysisSection, { props: { instrumentUlid: 'el', canEdit: true, analysis: analysis({ caution: 'Poucos alunos (n = 3): leia com cautela.' }) } });

        expect(wrapper.get('[data-testid="item-analysis-caution"]').text()).toContain('n = 3');
    });

    it('diz claramente quando não há questões ou alunos', () => {
        const noQuestions = mount(ItemAnalysisSection, { props: { instrumentUlid: 'el', canEdit: true, analysis: analysis({ questions: [] }) } });
        expect(noQuestions.get('[data-testid="item-analysis-empty"]').text()).toContain('ainda não tem questões');

        const noStudents = mount(ItemAnalysisSection, { props: { instrumentUlid: 'el', canEdit: true, analysis: analysis({ covered: 0 }) } });
        expect(noStudents.get('[data-testid="item-analysis-empty"]').text()).toContain('Não há alunos');
    });

    it('não duplica chaves quando dois grupos têm o mesmo rótulo', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        const wrapper = mount(ItemAnalysisSection, {
            props: { instrumentUlid: 'el', canEdit: true, analysis: analysis({ groups: [aggregate('Grupo', '50.0', '10'), aggregate('Grupo', '60.0', '11')] }) },
        });

        await wrapper.findAll('button')[1].trigger('click');

        expect(wrapper.findAll('[data-testid="item-analysis-aggregate"]')).toHaveLength(2);
        expect(warn.mock.calls.flat().join(' ')).not.toMatch(/duplicate keys/i);
        warn.mockRestore();
    });

    it('GM-07: só a questão com critérios de correção tem indicador, sem o texto na página, e o texto lê-se ao abrir', async () => {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe = vi.fn();
                unobserve = vi.fn();
                disconnect = vi.fn();
            },
        );
        const fetchNote = vi.fn<(url: string) => Promise<Response>>(async () => new Response(JSON.stringify({ note: 'Audibilidade 5 + dicção 10' }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        vi.stubGlobal('fetch', fetchNote);

        const wrapper = mount(ItemAnalysisSection, {
            attachTo: document.body,
            props: {
                instrumentUlid: 'el',
                canEdit: false,
                analysis: analysis({
                    questions: [
                        question({ code: 'Q1', item_id: 1, item_ulid: 'q1', has_criterion_note: false }),
                        question({ code: 'Q2', item_id: 2, item_ulid: 'q2', has_criterion_note: true }),
                    ],
                }),
            },
        });

        const triggers = wrapper.findAll('[data-testid="criterion-note-trigger"]');
        expect(triggers).toHaveLength(1);
        expect(triggers[0].attributes('aria-label')).toBe('Q2 — com critérios de correção');
        expect(fetchNote).not.toHaveBeenCalled();

        await triggers[0].trigger('click');
        await flushPromises();

        expect(String(fetchNote.mock.calls[0][0])).toContain('/instruments/el/items/q2/note');
        // Quem só vê lê o texto: não há campo nem «Guardar».
        expect(document.body.querySelector('[data-testid="criterion-note-text"]')?.textContent).toContain('Audibilidade 5 + dicção 10');
        expect(document.body.querySelector('[data-testid="criterion-note-input"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="criterion-note-save"]')).toBeNull();

        wrapper.unmount();
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });
});
