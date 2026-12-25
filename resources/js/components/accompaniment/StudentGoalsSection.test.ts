import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { StudentGoal } from '@/lib/studentGoals';
import StudentGoalsSection from './StudentGoalsSection.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() }),
}));

function goal(overrides: Partial<StudentGoal> = {}): StudentGoal {
    return {
        ulid: 'goal-1',
        active: true,
        full: true,
        can_write: true,
        area: 'reading',
        area_label: 'Leitura',
        starts_on: '2026-09-20',
        due_on: '2026-10-01',
        overdue: true,
        status: 'in_progress',
        status_label: 'Em curso',
        status_changed_on: null,
        shared: false,
        author: 'Docente Fictício',
        indicator: { type: 'narrative', label: 'Sem indicador (narrativa)', unit: null, target: null, target_label: null },
        observations_count: 1,
        description: 'Ler instruções curtas.',
        strategies: null,
        initial_situation: null,
        expected_outcome: null,
        monitoring_criteria: null,
        responsibles: [],
        responsible_ids: [],
        observations: [
            {
                ulid: 'obs-1',
                observed_on: '2026-10-10',
                value: null,
                value_label: null,
                scale_level: null,
                scale_label: null,
                autonomy_level: 'occasional_support',
                autonomy_label: 'Apoio pontual',
                performance: 'as_expected',
                performance_label: 'Dentro do esperado',
                note: 'Leu com ajuda.',
                author: 'Docente Fictício',
                is_own: true,
                can_remove: true,
                session_on: null,
            },
        ],
        reviews: [],
        ...overrides,
    };
}

const options = { scaleLevels: [], autonomyLevels: [{ value: 'independent', label: 'Sem apoio' }], performances: [], today: '2026-10-15' };

describe('StudentGoalsSection', () => {
    it('lists the active goals with the two-tap observation and only the last observation, never a score', () => {
        const wrapper = mount(StudentGoalsSection, { props: { studentUlid: 'stu-1', goals: [goal()], options } });

        expect(wrapper.find('[data-testid="goal-quick-add"]').exists()).toBe(true);
        expect(wrapper.get('[data-testid="goal-last-observation"]').text()).toContain('10/10/2026 · Apoio pontual · Dentro do esperado');
        expect(wrapper.text()).toContain('Prazo 01/10/2026 (passou)');
        expect(wrapper.text()).not.toMatch(/pontuação|média|ranking/i);
        expect(wrapper.get('a').attributes('href')).toBe('/acompanhamento/alunos/stu-1/objetivos/novo');
    });

    it('groups the active goals by area, alphabetically, with «Outra» and no area last and no count or score by area', () => {
        const wrapper = mount(StudentGoalsSection, {
            props: {
                studentUlid: 'stu-1',
                goals: [
                    goal({ ulid: 'g1', area: 'other', area_label: 'Outra', description: 'Um' }),
                    goal({ ulid: 'g2', area: 'reading', area_label: 'Leitura', description: 'Dois' }),
                    goal({ ulid: 'g3', area: null, area_label: null, description: 'Três' }),
                    goal({ ulid: 'g4', area: 'writing', area_label: 'Escrita', description: 'Quatro' }),
                    goal({ ulid: 'g5', area: 'reading', area_label: 'Leitura', description: 'Cinco' }),
                ],
                options,
            },
        });

        const areas = wrapper.findAll('[data-testid="goal-area"]');
        expect(areas.map((area) => area.get('h3').text())).toEqual(['Escrita', 'Leitura', 'Outra', 'Sem área indicada']);
        expect(areas[1].findAll('[data-testid="goal-card"]').map((card) => card.get('a').text())).toEqual(['Dois', 'Cinco']);
    });

    it('keeps the goals of ended accompaniments apart, collapsed and read-only', () => {
        const history = goal({ ulid: 'goal-2', active: false, full: false, can_write: false, description: null, observations: [] });
        const wrapper = mount(StudentGoalsSection, { props: { studentUlid: 'stu-1', goals: [history], options } });

        const details = wrapper.get('[data-testid="goal-history"]');
        expect(details.attributes('open')).toBeUndefined();
        expect(details.text()).toContain('Objetivo de Leitura');
        expect(wrapper.find('[data-testid="goal-quick-add"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Ainda não há objetivos em curso');
    });

    it('opens the history and flags the goals left in progress when an accompaniment ended as «Por rever»', () => {
        const toReview = goal({ ulid: 'goal-2', active: false, full: false, can_write: false, description: null, observations: [], to_review: true });
        const achieved = goal({ ulid: 'goal-3', active: false, full: false, can_write: false, description: null, observations: [], status: 'achieved', status_label: 'Atingido', to_review: false });
        const wrapper = mount(StudentGoalsSection, { props: { studentUlid: 'stu-1', goals: [toReview, achieved], options } });

        const details = wrapper.get('[data-testid="goal-history"]');
        expect(details.attributes('open')).toBeDefined();
        expect(details.text()).toContain('1 por rever');
        expect(wrapper.findAll('[data-testid="goal-to-review"]')).toHaveLength(1);
    });
});
