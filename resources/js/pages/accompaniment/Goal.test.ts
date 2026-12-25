import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { StudentGoal } from '@/lib/studentGoals';
import Goal from './Goal.vue';
import type { Props } from './Goal.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[], router: { delete: vi.fn(), post: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({
    router: mocks.router,
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), reset: vi.fn() });
        mocks.forms.push(form);

        return form;
    },
}));

function goal(overrides: Partial<StudentGoal> = {}): StudentGoal {
    return {
        ulid: 'goal-1', active: true, full: true, can_write: true, area: 'reading', area_label: 'Leitura',
        starts_on: '2026-09-20', due_on: '2026-12-01', overdue: false, status: 'in_progress', status_label: 'Em curso',
        status_changed_on: null, shared: false, author: 'Docente Fictício',
        indicator: { type: 'percentage', label: 'Percentagem', unit: null, target: '80', target_label: '80 %' },
        observations_count: 1, description: 'Ler instruções curtas.', strategies: null, initial_situation: 'Lê com apoio.',
        expected_outcome: null, monitoring_criteria: null, responsibles: ['Docente Fictício'], responsible_ids: [1],
        observations: [
            {
                ulid: 'obs-1', observed_on: '2026-10-10', value: '75', value_label: '75 %', scale_level: null, scale_label: null,
                autonomy_level: 'full_support', autonomy_label: 'Apoio total', performance: 'above_expected', performance_label: 'Acima do esperado',
                note: null, author: 'Docente Fictício', is_own: true, can_remove: true, session_on: null,
            },
        ],
        reviews: [{ ulid: 'rev-1', reviewed_on: '2026-10-11', decision: 'keep', decision_label: 'Manter', grounds: 'Está a evoluir.', reviewer: 'Docente Fictício' }],
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        goal: goal(),
        student: { ulid: 'stu-1', identification: 'A. B.' },
        options: {
            statuses: [
                { value: 'in_progress', label: 'Em curso' },
                { value: 'achieved', label: 'Alcançado' },
            ],
            decisions: [
                { value: 'keep', label: 'Manter' },
                { value: 'conclude', label: 'Concluir' },
            ],
            scaleLevels: [],
            autonomyLevels: [{ value: 'independent', label: 'Sem apoio' }],
            performances: [],
        },
        today: '2026-10-15',
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Goal', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('shows the referenced library resources: title, kind and a safe link, nothing else', () => {
        const wrapper = mount(Goal, {
            props: props({
                goal: goal({
                    resources: [
                        { ulid: 'r1', title: 'Pictogramas da rotina', kind: 'material', kind_label: 'Material', url: 'https://exemplo.test/p', archived: false, private: true, own: false },
                        { ulid: 'r2', title: 'Jogo antigo', kind: 'activity', kind_label: 'Atividade', url: 'javascript:alert(1)', archived: true, private: false, own: true },
                    ],
                }),
            }),
        });

        const block = wrapper.get('[data-testid="goal-resources"]');
        const links = block.findAll('a');
        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('https://exemplo.test/p');
        expect(links[0].attributes('rel')).toBe('noopener noreferrer');
        expect(block.text()).toContain('Material');
        expect(block.text()).toContain('Jogo antigo');
        expect(block.text()).toContain('arquivado');
    });

    it('keeps the title generic and shows the three readings of each observation separately', () => {
        const wrapper = mount(Goal, { props: props() });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe('Educação Especial e Inclusão');
        expect(wrapper.get('[data-testid="goal-observation-list"]').text()).toContain('75 % · Apoio total · Acima do esperado');
        expect(wrapper.text()).toContain('alvo 80 %');
    });

    it('records a review that says the state does not change', async () => {
        const wrapper = mount(Goal, { props: props() });
        const reviewForm = wrapper.get('[data-testid="goal-review-form"]');

        expect(reviewForm.text()).toContain('Registar uma decisão não muda o estado do objetivo.');

        await reviewForm.findAll('button').find((button) => button.text() === 'Concluir')!.trigger('click');
        await reviewForm.trigger('submit');

        const form = mocks.forms.find((candidate) => 'decision' in candidate)!;
        expect(form.decision).toBe('conclude');
        expect(form.post).toHaveBeenCalledWith('/acompanhamento/objetivos/goal-1/revisoes', expect.anything());
    });

    it('changes the state only through its own form', async () => {
        const wrapper = mount(Goal, { props: props() });

        await wrapper.get('#goal-status').setValue('achieved');
        await wrapper.get('[data-testid="goal-status-section"] form').trigger('submit');

        const form = mocks.forms.find((candidate) => 'status_changed_on' in candidate)!;
        expect(form.put).toHaveBeenCalledWith('/acompanhamento/objetivos/goal-1/estado', expect.anything());
    });

    it('shows a goal that is history as read-only, without the private text of another author', () => {
        const history = goal({ active: false, full: false, can_write: false, description: null, initial_situation: null, observations: [], reviews: [] });
        const wrapper = mount(Goal, { props: props({ goal: history }) });

        expect(wrapper.get('[data-testid="goal-history-notice"]').text()).toContain('só se consulta');
        expect(wrapper.find('[data-testid="goal-quick-add"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="goal-review-form"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="goal-status-section"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="goal-observations-section"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Objetivo de Leitura');
    });

    it('links a continued goal to its origin and offers to continue a goal of the history only when allowed', async () => {
        const continued = mount(Goal, {
            props: props({ continuity: { from: { ulid: 'old', href: '/acompanhamento/objetivos/old' }, continued_in: null, can_continue: false } }),
        });
        expect(continued.get('[data-testid="goal-continuity"]').text()).toContain('Continua um objetivo de um acompanhamento anterior');
        expect(continued.find('[data-testid="goal-continue"]').exists()).toBe(false);

        expect(mount(Goal, { props: props({ continuity: { from: null, continued_in: null, can_continue: false } }) }).find('[data-testid="goal-continuity"]').exists()).toBe(false);

        const history = mount(Goal, { props: props({ goal: goal({ active: false }), continuity: { from: null, continued_in: null, can_continue: true } }) });
        const button = history.get('[data-testid="goal-continue"]');
        expect(button.classes()).toContain('min-h-11');
        await button.trigger('click');
        expect(mocks.router.post).toHaveBeenCalledWith('/acompanhamento/objetivos/goal-1/continuar', {}, expect.objectContaining({ preserveScroll: true }));

        const done = mount(Goal, {
            props: props({ goal: goal({ active: false }), continuity: { from: null, continued_in: { ulid: 'new', href: '/acompanhamento/objetivos/new' }, can_continue: false } }),
        });
        expect(done.get('[data-testid="goal-continuity"]').text()).toContain('Continuado num objetivo novo');
        expect(done.find('[data-testid="goal-continue"]').exists()).toBe(false);
    });
});
