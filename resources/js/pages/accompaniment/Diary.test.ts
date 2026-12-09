import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { SupportSessionItem } from '@/lib/activitySessions';
import Diary from './Diary.vue';
import type { Props } from './Diary.vue';

const router = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), get: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router,
    usePage: () => ({ props: { auth: { user: { id: 7 } }, impersonating: false } }),
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function item(overrides: Partial<SupportSessionItem> = {}): SupportSessionItem {
    return {
        key: 'activity-act-1-2026-10-15',
        session_ulid: null,
        activity_ulid: 'act-1',
        title: 'Apoio Tutorial',
        kind: 'student_support',
        kind_label: 'Apoio a alunos',
        occurs_on: '2026-10-15',
        starts_at: '2026-10-15T10:00:00+01:00',
        ends_at: '2026-10-15T10:45:00+01:00',
        start_time: '10:00',
        end_time: '10:45',
        school_class: null,
        status: 'planned',
        presentation: 'planned',
        presentation_label: 'Por realizar',
        summary: null,
        has_summary: false,
        session_number: null,
        numbering_enabled: false,
        registrable: true,
        follows_schedule: true,
        modality: 'group_support',
        modality_label: 'Apoio em grupo',
        location: null,
        scheduled_minutes: 45,
        duration_minutes: 45,
        next_steps: null,
        share_next_steps: false,
        not_held_reason: null,
        not_held_reason_label: null,
        rescheduled_to: null,
        rescheduled_from: null,
        participants: [{ student: 'stu-1', identification: 'Aluno Um', presence: null, presence_label: null, observation: null, share: false, recorded: false }],
        measure_options: [],
        measure_ulids: [],
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        today: [item()],
        pending: [item({ key: 'activity-act-1-2026-10-13', occurs_on: '2026-10-13' })],
        weekItems: [],
        history: [],
        pagination: { current_page: 1, last_page: 1, total: 0, previous_url: null, next_url: null },
        filters: { student: null, status: null, from: '2026-09-01', to: '2027-06-30' },
        studentOptions: [{ ulid: 'stu-1', identification: 'Aluno Um' }],
        statusOptions: [{ value: 'done', label: 'Realizada' }],
        reasons: [{ value: 'other', label: 'Outra' }],
        week: { start: '2026-10-12', end: '2026-10-18', is_current: true },
        todayDate: '2026-10-15',
        exportUrl: '/acompanhamento/diario/exportar?from=2026-09-01',
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Diary', () => {
    beforeEach(() => {
        router.post.mockClear();
        router.put.mockClear();
        router.get.mockClear();
    });

    it('never puts a student in the page title', () => {
        const wrapper = mount(Diary, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe('Diário de acompanhamento');
    });

    it('lists what is left to register first, then today', () => {
        const wrapper = mount(Diary, { props: props() });

        expect(wrapper.find('[data-testid="diary-pending"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="diary-today"]').exists()).toBe(true);
        const html = wrapper.html();
        expect(html.indexOf('diary-pending')).toBeLessThan(html.indexOf('diary-today'));
    });

    it('registers a session with everybody present in a single tap, straight from the list', async () => {
        const wrapper = mount(Diary, { props: props({ pending: [] }) });

        await wrapper.find('[data-testid="support-quick-done"]').trigger('click');

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith(
            '/acompanhamento/diario/sessoes',
            { activity_ulid: 'act-1', occurs_on: '2026-10-15', action: 'done' },
            expect.anything(),
        );
        expect(router.put).not.toHaveBeenCalled();
    });

    it('does not offer the quick action on a session that is already registered', () => {
        const done = item({ session_ulid: 'ses-1', status: 'done', presentation: 'done', presentation_label: 'Realizada' });
        const wrapper = mount(Diary, { props: props({ pending: [], today: [done] }) });

        expect(wrapper.find('[data-testid="support-quick-done"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="support-open"]').exists()).toBe(true);
    });

    it('filters the history, keeping an emptied period on purpose', async () => {
        const wrapper = mount(Diary, { props: props() });

        await wrapper.find('#diary-student').setValue('stu-1');
        await wrapper.find('#diary-from').setValue('');
        await wrapper.find('form').trigger('submit');

        expect(router.get).toHaveBeenCalledWith(
            '/acompanhamento/diario',
            { student: 'stu-1', status: undefined, from: '', to: '2027-06-30' },
            expect.anything(),
        );
    });

    it('offers the Excel export of the same filter and the tabs of the area', () => {
        const wrapper = mount(Diary, { props: props() });

        expect(wrapper.find('[data-testid="diary-export"]').attributes('href')).toBe('/acompanhamento/diario/exportar?from=2026-09-01');
        expect(wrapper.text()).toContain('Horários e apoios');
        expect(wrapper.find('[aria-current="page"]').text()).toBe('Diário');
    });

    it('shows an empty state that points at the supports when there is nothing', () => {
        const wrapper = mount(Diary, { props: props({ today: [], pending: [], weekItems: [] }) });

        expect(wrapper.text()).toContain('Ainda não há sessões de apoio para registar');
    });
});
