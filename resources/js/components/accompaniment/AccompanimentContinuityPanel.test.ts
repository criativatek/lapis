import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { Continuity, ContinuityGoal, ContinuityMeasure } from '@/lib/continuity';
import AccompanimentContinuityPanel from './AccompanimentContinuityPanel.vue';

const mocks = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { post: mocks.post },
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

function measure(overrides: Partial<ContinuityMeasure> = {}): ContinuityMeasure {
    return {
        ulid: 'medida-1',
        title: 'Tutoria fictícia',
        type_label: 'Outra',
        status: 'in_progress',
        status_label: 'Em curso',
        started_on: '2026-09-20',
        expected_end_on: null,
        strategy: null,
        author: 'Profissional Anterior',
        anchor_professional: 'Profissional Anterior',
        anchor_ended_on: '2026-10-15',
        last_review: { reviewed_on: '2026-10-10', implementation_label: 'Como previsto', adequacy_label: 'Adequada', effectiveness_label: null, decision_label: 'Manter', reviewer: 'Profissional Anterior' },
        transition_decision: null,
        to_review: true,
        can_decide: true,
        ...overrides,
    };
}

function goal(overrides: Partial<ContinuityGoal> = {}): ContinuityGoal {
    return {
        ulid: 'objetivo-1',
        href: '/acompanhamento/objetivos/objetivo-1',
        full: false,
        area_label: 'Leitura',
        description: 'Ler um texto curto com autonomia.',
        strategies: null,
        expected_outcome: null,
        status: 'achieved',
        status_label: 'Atingido',
        starts_on: '2026-09-20',
        ended_on: '2026-10-15',
        author: 'Profissional Anterior',
        last_observation: null,
        continued: null,
        to_review: false,
        can_continue: true,
        ...overrides,
    };
}

function continuity(overrides: Partial<Continuity> = {}): Continuity {
    return {
        previous: [{ professional: 'Profissional Anterior', responsibility_label: 'Apoio direto', starts_on: '2026-09-14', ends_on: '2026-10-15' }],
        goals: [goal()],
        measures: [measure()],
        strategies: [],
        synthesis: null,
        decisionOptions: [
            { value: 'maintain', label: 'Manter', requires_grounds: false, continues: true },
            { value: 'reformulate', label: 'Ajustar', requires_grounds: true, continues: true },
            { value: 'cease', label: 'Terminar', requires_grounds: true, continues: false },
        ],
        implementationOptions: [],
        adequacyOptions: [],
        ...overrides,
    };
}

describe('AccompanimentContinuityPanel', () => {
    beforeEach(() => {
        mocks.post.mockReset();
    });

    it('names the previous accompaniments and counts the measures to review', () => {
        const wrapper = mount(AccompanimentContinuityPanel, {
            props: { continuity: continuity({ measures: [measure(), measure({ ulid: 'medida-2' }), measure({ ulid: 'medida-3', to_review: false, can_decide: false })] }) },
        });

        expect(wrapper.get('[data-testid="continuity-previous"]').text()).toContain('Profissional Anterior (Apoio direto, 14/09/2026 a 15/10/2026)');
        expect(wrapper.get('[data-testid="continuity-to-review-count"]').text()).toBe('2 por rever');
        expect(wrapper.findAll('[data-testid="continuity-measure-to-review"]')).toHaveLength(2);
        expect(wrapper.findAll('[data-testid="measure-transition-form"]')).toHaveLength(2);
        expect(wrapper.get('[data-testid="continuity-measures-decided"]').text()).toContain('Já decididas ou fechadas (1)');
    });

    it('shows the last review of a measure to review and the decision taken on a decided one', () => {
        const decided = measure({
            ulid: 'medida-2',
            to_review: false,
            can_decide: false,
            transition_decision: { reviewed_on: '2026-10-16', implementation_label: null, adequacy_label: null, effectiveness_label: null, decision_label: 'Terminar', reviewer: 'Docente Fictício' },
        });
        const wrapper = mount(AccompanimentContinuityPanel, { props: { continuity: continuity({ measures: [measure(), decided] }) } });

        expect(wrapper.get('[data-testid="continuity-measure-last-review"]').text()).toContain('Implementação: Como previsto · Adequação: Adequada · Decisão: Manter');
        const decidedText = wrapper.get('[data-testid="continuity-measures-decided"]').text();
        expect(decidedText).toContain('Decisão na transição:');
        expect(decidedText).toContain('Terminar · 16/10/2026 · Docente Fictício');
    });

    it('offers no decision when there is nothing to review', () => {
        const wrapper = mount(AccompanimentContinuityPanel, { props: { continuity: continuity({ measures: [] }) } });

        expect(wrapper.find('[data-testid="continuity-to-review-count"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="measure-transition-form"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Não há medidas de acompanhamentos anteriores.');
    });

    it('continues a goal only by an express tap, through the one route', async () => {
        const wrapper = mount(AccompanimentContinuityPanel, { props: { continuity: continuity() } });

        expect(mocks.post).not.toHaveBeenCalled();
        const button = wrapper.get('[data-testid="continuity-goal-continue"]');
        expect(button.classes()).toContain('min-h-11');

        await button.trigger('click');
        expect(mocks.post).toHaveBeenCalledWith('/acompanhamento/objetivos/objetivo-1/continuar', {}, expect.objectContaining({ preserveScroll: true }));
    });

    it('says when a goal was not shared, and links to the continuation once there is one', () => {
        const wrapper = mount(AccompanimentContinuityPanel, {
            props: {
                continuity: continuity({
                    goals: [
                        goal({ ulid: 'objetivo-1', description: null, can_continue: false }),
                        goal({ ulid: 'objetivo-2', continued: { ulid: 'novo', href: '/acompanhamento/objetivos/novo' }, can_continue: false }),
                    ],
                }),
            },
        });

        const [notShared, continued] = wrapper.findAll('[data-testid="continuity-goal"]');
        expect(notShared.find('[data-testid="continuity-goal-not-shared"]').exists()).toBe(true);
        expect(notShared.text()).toContain('Leitura');
        expect(notShared.find('[data-testid="continuity-goal-continue"]').exists()).toBe(false);
        expect(continued.get('[data-testid="continuity-goal-continued"]').attributes('href')).toBe('/acompanhamento/objetivos/novo');
        expect(continued.find('[data-testid="continuity-goal-continue"]').exists()).toBe(false);
    });

    it('shows the last observation of an own goal', () => {
        const wrapper = mount(AccompanimentContinuityPanel, {
            props: {
                continuity: continuity({
                    goals: [
                        goal({
                            full: true,
                            last_observation: {
                                ulid: 'obs-1', observed_on: '2026-09-25', value: null, value_label: null, scale_level: null, scale_label: null,
                                autonomy_level: 'independent', autonomy_label: 'Sem apoio', performance: null, performance_label: null,
                                note: null, author: 'Docente Fictício', is_own: true, can_remove: false, session_on: null,
                            },
                        }),
                    ],
                }),
            },
        });

        expect(wrapper.get('[data-testid="continuity-goal-last-observation"]').text()).toContain('25/09/2026');
        expect(wrapper.get('[data-testid="continuity-goal-last-observation"]').text()).toContain('Sem apoio');
    });

    it('lists useful strategies and links the last finalized synthesis, with a way to prepare a new one', () => {
        const wrapper = mount(AccompanimentContinuityPanel, {
            props: {
                continuity: continuity({
                    strategies: [{ text: 'Leitura a pares.', source: 'measure', source_label: 'Medida que continua adequada', context: 'Outra' }],
                    synthesis: { ulid: 'sintese-1', href: '/acompanhamento/sinteses/sintese-1', starts_on: '2026-09-14', ends_on: '2026-10-15', author: 'Profissional Anterior', finalized_on: '2026-10-15' },
                }),
            },
        });

        expect(wrapper.get('[data-testid="continuity-strategies"]').text()).toContain('Leitura a pares.');
        expect(wrapper.get('[data-testid="continuity-synthesis-link"]').attributes('href')).toBe('/acompanhamento/sinteses/sintese-1');
        expect(wrapper.get('[data-testid="continuity-prepare-synthesis"]').attributes('href')).toBe('#seccao-sinteses');
    });

    it('flags goals left in progress as «Por rever», explains it, and counts them with the measures', () => {
        const wrapper = mount(AccompanimentContinuityPanel, {
            props: {
                continuity: continuity({
                    measures: [measure()],
                    goals: [goal({ ulid: 'objetivo-2', status: 'in_progress', status_label: 'Em curso', to_review: true }), goal()],
                }),
            },
        });

        expect(wrapper.get('[data-testid="continuity-to-review-count"]').text()).toBe('2 por rever');
        expect(wrapper.findAll('[data-testid="continuity-goal-to-review"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-testid="continuity-goal"]')[0].text()).toContain('Por rever');
        expect(wrapper.get('[data-testid="continuity-goals-to-review-note"]').text()).toContain('Terminar não os concluiu');
    });

    it('shows no «Por rever» note when no goal was left in progress', () => {
        const wrapper = mount(AccompanimentContinuityPanel, { props: { continuity: continuity({ measures: [] }) } });

        expect(wrapper.find('[data-testid="continuity-goals-to-review-note"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="continuity-to-review-count"]').exists()).toBe(false);
    });

    it('labels a partly adequate strategy and shows the limitations recorded in that review', () => {
        const wrapper = mount(AccompanimentContinuityPanel, {
            props: {
                continuity: continuity({
                    strategies: [
                        { text: 'Leitura a pares.', source: 'measure', source_label: 'Medida que continua adequada', context: 'Outra', adequacy: 'adequate', limitations: null },
                        {
                            text: 'Tempo extra nas fichas.',
                            source: 'measure',
                            source_label: 'Medida adequada em parte',
                            context: 'Outra',
                            adequacy: 'partly_adequate',
                            limitations: 'Só resulta com enunciados curtos.',
                        },
                    ],
                }),
            },
        });

        expect(wrapper.find('[data-testid="continuity-strategy"] [data-testid="continuity-strategy-limitations"]').exists()).toBe(false);
        const partly = wrapper.get('[data-testid="continuity-strategy-partly"]');
        expect(partly.text()).toContain('Medida adequada em parte');
        expect(partly.get('[data-testid="continuity-strategy-limitations"]').text()).toBe('Limitações registadas na revisão: Só resulta com enunciados curtos.');
    });

    it('without a finalized synthesis or strategies, says so plainly', () => {
        const wrapper = mount(AccompanimentContinuityPanel, { props: { continuity: continuity() } });

        expect(wrapper.find('[data-testid="continuity-strategies"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="continuity-synthesis-link"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Ainda não há uma síntese finalizada deste aluno.');
    });
});
