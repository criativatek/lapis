import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Goals from './Goals.vue';
import type { GoalRow, Props } from './Goals.vue';

const router = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router,
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function row(overrides: Partial<GoalRow> = {}): GoalRow {
    return {
        ulid: 'goal-1',
        student_ulid: 'stu-1',
        identification: 'A. B.',
        description: 'Ler instruções curtas.',
        area_label: 'Leitura',
        due_on: '2026-11-10',
        overdue: false,
        status: 'in_progress',
        status_label: 'Em curso',
        indicator_label: 'Frequência',
        shared: false,
        observations_count: 7,
        last_observed_on: '2026-10-10',
        author: 'Você',
        href: '/acompanhamento/objetivos/goal-1',
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        goals: [row()],
        truncated: false,
        students: [{ ulid: 'stu-1', identification: 'A. B.' }],
        filters: { student: null, status: null },
        statuses: [{ value: 'in_progress', label: 'Em curso' }],
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Goals', () => {
    beforeEach(() => router.get.mockClear());

    it('keeps the page title generic and marks the «Objetivos» tab', () => {
        const wrapper = mount(Goals, { props: props() });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe('Acompanhamento');
        expect(wrapper.get('[aria-current="page"]').text()).toBe('Objetivos');
    });

    it('lists each goal with its state and deadline and the last observation date, never a count', () => {
        const wrapper = mount(Goals, { props: props() });
        const list = wrapper.get('[data-testid="goal-list"]').text();

        expect(list).toContain('A. B.');
        expect(list).toContain('Em curso');
        expect(list).toContain('Prazo 10/11/2026');
        expect(list).toContain('Última observação a 10/10/2026');
        expect(list).not.toContain('7');
    });

    it('filters by student and state through the server', async () => {
        const wrapper = mount(Goals, { props: props() });

        await wrapper.get('#filter-student').setValue('stu-1');
        await wrapper.get('#filter-status').setValue('in_progress');

        expect(router.get).toHaveBeenLastCalledWith('/acompanhamento/objetivos', { aluno: 'stu-1', estado: 'in_progress' }, expect.anything());
    });

    it('says what to do when there are no goals', () => {
        const wrapper = mount(Goals, { props: props({ goals: [], students: [] }) });

        expect(wrapper.text()).toContain('Sem objetivos');
        expect(wrapper.find('[data-testid="goal-filters"]').exists()).toBe(false);
    });
});
