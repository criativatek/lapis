import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { ScheduleItem, StudentWeek } from '@/lib/studentProfile';
import StudentSchedule from './StudentSchedule.vue';
import type { Props } from './StudentSchedule.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function item(overrides: Partial<ScheduleItem> = {}): ScheduleItem {
    return {
        key: '2026-10-13#0',
        type: 'lesson',
        starts_at: '10:00',
        ends_at: '10:50',
        label: 'Matemática',
        detail: '7.º A',
        is_own: false,
        in_class: false,
        conflict: false,
        expected_overlap: false,
        ...overrides,
    };
}

function week(overrides: Partial<StudentWeek> = {}): StudentWeek {
    const days = [12, 13, 14, 15, 16].map((day, index) => ({
        date: `2026-10-${day}`,
        weekday: index + 1,
        weekday_label: ['Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira'][index],
        is_today: day === 15,
        non_teaching: false,
        items: [] as ScheduleItem[],
    }));

    days[1].items = [
        item({ conflict: true }),
        item({ key: '2026-10-13#1', type: 'support', starts_at: '10:30', ends_at: '11:15', label: 'Apoio individual', detail: 'Colega Fictícia', conflict: true }),
    ];
    days[4].non_teaching = true;

    return {
        week: { starts_on: '2026-10-12', ends_on: '2026-10-18', previous: '2026-10-05', next: '2026-10-19', is_current: true },
        days,
        conflicts: [
            {
                date: '2026-10-13',
                weekday_label: 'Terça-feira',
                kind: 'lesson',
                expected: false,
                first: { type: 'lesson', label: 'Matemática', detail: '7.º A', starts_at: '10:00', ends_at: '10:50' },
                second: { type: 'support', label: 'Apoio individual', detail: 'Colega Fictícia', starts_at: '10:30', ends_at: '11:15' },
            },
        ],
        counts: { lessons: 1, supports: 1, conflicts: 1, expected: 0 },
        curricular: { available: true, has_classes: true, shown: ['7.º A · Matemática'], hidden: [{ label: '7.º A', subject: 'Português', academic_year: '2026/2027' }] },
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        student: { ulid: 'stu-1', identification: 'Aluno Fictício Um' },
        responsibilityLabel: 'Apoio direto',
        schedule: week(),
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/StudentSchedule', () => {
    it('never puts the student in the page title', () => {
        const head = mount(StudentSchedule, { props: props() }).find('[data-head]').attributes('data-head');

        expect(head).toBe('Horário do aluno');
        expect(head).not.toContain('Fictício');
    });

    it('lists the week day by day, lessons and supports apart, and marks today', () => {
        const wrapper = mount(StudentSchedule, { props: props() });
        const days = wrapper.findAll('[data-testid="schedule-day"]');

        expect(days).toHaveLength(5);
        expect(days[1].text()).toContain('Terça-feira, 13/10');
        expect(days[1].text()).toContain('10:00–10:50 · Aula de Matemática');
        expect(days[1].text()).toContain('10:30–11:15 · Apoio individual');
        expect(days[3].attributes('aria-current')).toBe('date');
        expect(days[3].text()).toContain('hoje');
        expect(days[4].find('[data-testid="non-teaching-day"]').exists()).toBe(true);
    });

    it('shows a visible warning that blocks nothing, and marks both items', () => {
        const wrapper = mount(StudentSchedule, { props: props() });
        const banner = wrapper.find('[data-testid="schedule-conflicts"]');

        expect(banner.attributes('role')).toBe('status');
        expect(banner.text()).toContain('Há 1 sobreposição a rever nesta semana');
        expect(banner.text()).toContain('Terça-feira, 13/10: Aula de Matemática (10:00–10:50, 7.º A) sobrepõe-se a Apoio individual (10:30–11:15, Colega Fictícia).');
        expect(banner.text()).toContain('nada foi alterado');
        expect(wrapper.findAll('[data-conflict="true"]')).toHaveLength(2);
        expect(wrapper.find('button[type="submit"]').exists()).toBe(false);
    });

    it('keeps an expected in-class coincidence out of the warning', () => {
        const schedule = week({
            conflicts: [{ ...week().conflicts[0], expected: true }],
            counts: { lessons: 1, supports: 1, conflicts: 0, expected: 1 },
        });
        const wrapper = mount(StudentSchedule, { props: props({ schedule }) });

        expect(wrapper.find('[data-testid="schedule-conflicts"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="schedule-expected"]').text()).toContain('contexto de sala');
    });

    it('says which classes have no timetable here instead of inventing it', () => {
        const coverage = mount(StudentSchedule, { props: props() }).find('[data-testid="curricular-coverage"]');

        expect(coverage.find('[data-testid="coverage-shown"]').text()).toContain('7.º A · Matemática');
        expect(coverage.find('[data-testid="coverage-hidden"]').text()).toContain('7.º A · Português · 2026/2027');
        expect(coverage.find('[data-testid="coverage-hidden"]').text()).toContain('só o leem os professores que as lecionam');
    });

    it('explains a student without classes and an organization without the timetable', () => {
        const none = mount(StudentSchedule, { props: props({ schedule: week({ curricular: { available: true, has_classes: false, shown: [], hidden: [] } }) }) });
        expect(none.find('[data-testid="coverage-no-classes"]').exists()).toBe(true);

        const off = mount(StudentSchedule, { props: props({ schedule: week({ curricular: { available: false, has_classes: true, shown: [], hidden: [] } }) }) });
        expect(off.find('[data-testid="coverage-unavailable"]').exists()).toBe(true);
    });

    it('navigates week by week with 44 px targets and offers "Esta semana" only away from it', () => {
        const wrapper = mount(StudentSchedule, { props: props() });

        expect(wrapper.find('[data-testid="week-previous"]').attributes('href')).toBe('/acompanhamento/alunos/stu-1/horario?semana=2026-10-05');
        expect(wrapper.find('[data-testid="week-next"]').attributes('href')).toBe('/acompanhamento/alunos/stu-1/horario?semana=2026-10-19');
        expect(wrapper.find('[data-testid="week-current"]').exists()).toBe(false);

        for (const target of wrapper.find('[data-testid="week-nav"]').findAll('a')) {
            expect(target.classes().join(' ')).toContain('min-h-11');
        }

        for (const entry of wrapper.findAll('[data-testid="schedule-item"]')) {
            expect(entry.classes()).toContain('min-h-11');
        }

        const away = mount(StudentSchedule, { props: props({ schedule: week({ week: { ...week().week, is_current: false } }) }) });
        expect(away.find('[data-testid="week-current"]').attributes('href')).toBe('/acompanhamento/alunos/stu-1/horario');
    });

    it('shows an external activity as its own block, and the times of the other current classes', () => {
        const schedule = week();
        schedule.days[2].items = [item({ key: '2026-10-14#0', type: 'external', starts_at: '17:30', ends_at: '19:00', label: 'Atividade externa', detail: 'Futebol no clube' })];
        schedule.curricular = { ...schedule.curricular, times_only: ['7.º A · Português'] };
        const wrapper = mount(StudentSchedule, { props: props({ schedule }) });
        const wednesday = wrapper.findAll('[data-testid="schedule-day"]')[2];

        expect(wednesday.text()).toContain('17:30–19:00 · Atividade externa');
        expect(wednesday.text()).toContain('Futebol no clube');
        expect(wednesday.text()).not.toContain('Aula de');
        expect(wrapper.find('[data-testid="coverage-times-only"]').text()).toContain('7.º A · Português');
        expect(wrapper.find('[data-testid="schedule-conflicts"]').text()).not.toContain('perfil pedagógico');

        const withExternal = week({
            conflicts: [{ ...week().conflicts[0], kind: 'external', second: { type: 'external', label: 'Atividade externa', detail: 'Futebol no clube', starts_at: '10:30', ends_at: '11:15' } }],
        });
        expect(mount(StudentSchedule, { props: props({ schedule: withExternal }) }).find('[data-testid="schedule-conflicts"]').text()).toContain(
            'uma atividade externa ajusta-se no perfil pedagógico do aluno',
        );
    });

    it('lays the days side by side only on a wide screen', () => {
        const list = mount(StudentSchedule, { props: props() }).find('[data-testid="schedule-days"]');

        expect(list.classes()).toContain('lg:grid-cols-5');
        expect(list.classes()).not.toContain('grid-cols-5');
    });
});
