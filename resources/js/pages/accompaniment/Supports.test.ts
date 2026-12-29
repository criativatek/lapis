import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Supports from './Supports.vue';
import type { Props } from './Supports.vue';

const routerPost = vi.hoisted(() => vi.fn());
const formSubmits = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { get: vi.fn(), delete: vi.fn(), post: routerPost },
        usePage: () => ({ props: {}, flash: {} }),
        useForm: (initial: Record<string, unknown>) => {
            let transformer = (data: Record<string, unknown>) => data;
            const form: Record<string, unknown> = reactive({
                ...initial,
                errors: {},
                processing: false,
                clearErrors: () => {},
                transform(callback: typeof transformer) {
                    transformer = callback;

                    return form;
                },
                post: (url: string) => formSubmits.push({ method: 'post', url, data: transformer({ ...(form as object) }) }),
                put: (url: string) => formSubmits.push({ method: 'put', url, data: transformer({ ...(form as object) }) }),
            });

            return form;
        },
        Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
        Link: defineComponent({
            inheritAttrs: false,
            setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
        }),
    };
});

function props(overrides: Partial<Props> = {}): Props {
    return {
        activities: [
            {
                ulid: 'act-1',
                kind: 'student_support',
                kind_label: 'Apoio a alunos',
                title: 'Apoio Tutorial',
                day_of_week: 2,
                starts_at: '10:00',
                ends_at: '10:45',
                starts_on: null,
                ends_on: null,
                school_class: null,
                modality: 'group_support',
                modality_label: 'Apoio em grupo',
                location: 'Sala 12',
                participants: [{ ulid: 'par-1', student: 'stu-1', identification: 'Aluno Um', starts_on: '2026-09-14', ends_on: null }],
            },
        ],
        modalities: [
            { value: 'individual_support', label: 'Apoio individual' },
            { value: 'group_support', label: 'Apoio em grupo' },
        ],
        classes: [],
        candidates: {
            accompanied: [{ ulid: 'stu-9', identification: 'Aluno Acompanhado' }],
            classes: [{ label: '5.º A', students: [{ ulid: 'stu-1', identification: 'Aluno Um' }, { ulid: 'stu-2', identification: 'Aluno Dois' }] }],
        },
        week: { start: '2026-10-12', end: '2026-10-18', is_current: true },
        today: '2026-10-15',
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Supports', () => {
    it('lists the supports by weekday with modality, place and the number of students', () => {
        const wrapper = mount(Supports, { props: props(), attachTo: document.body });

        const day = wrapper.find('[data-testid="support-day"]');
        expect(day.text()).toContain('Terça-feira');
        expect(day.text()).toContain('Apoio Tutorial');
        expect(day.text()).toContain('Apoio em grupo');
        expect(day.text()).toContain('Sala 12');
        expect(day.text()).toContain('1 aluno');
        wrapper.unmount();
    });

    it('creates a support through the accompaniment endpoint with modality, place and students', async () => {
        formSubmits.length = 0;
        const wrapper = mount(Supports, { props: props({ activities: [] }), attachTo: document.body });

        await wrapper.find('[data-add-support]').trigger('click');

        const body = document.body;
        (body.querySelector('#timetable-activity-title') as HTMLInputElement).value = 'Apoio Novo';
        (body.querySelector('#timetable-activity-title') as HTMLInputElement).dispatchEvent(new Event('input'));

        const modality = body.querySelector('#timetable-activity-modality') as HTMLSelectElement;
        modality.value = 'individual_support';
        modality.dispatchEvent(new Event('change'));

        const select = body.querySelector('[data-testid="support-add-select"]') as HTMLSelectElement;
        select.value = 'stu-2';
        select.dispatchEvent(new Event('change'));
        await wrapper.vm.$nextTick();
        (body.querySelector('[data-testid="support-add-button"]') as HTMLButtonElement).click();
        await wrapper.vm.$nextTick();

        expect(body.querySelectorAll('[data-testid="support-participant-row"]')).toHaveLength(1);

        (body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].url).toBe('/acompanhamento/horarios/atividades');
        expect(formSubmits[0].data).toMatchObject({
            kind: 'student_support',
            modality: 'individual_support',
            location: null,
            participants: [{ ulid: null, student: 'stu-2', starts_on: '2026-10-15', ends_on: null }],
        });
        wrapper.unmount();
    });

    it('gives every field and button of the support form a 44 px target at every width', async () => {
        const wrapper = mount(Supports, { props: props({ activities: [] }), attachTo: document.body });

        await wrapper.find('[data-add-support]').trigger('click');

        const form = document.body.querySelector('[data-testid="timetable-activity-form"]') as HTMLFormElement;

        for (const rule of ['[&_button:not([role=checkbox])]:min-h-11', '[&_input:not([type=checkbox])]:min-h-11', '[&_select]:min-h-11']) {
            expect(form.classList.contains(rule)).toBe(true);
        }

        // Na área do Acompanhamento, os alvos não encolhem em ecrãs largos (o Horário mantém-se).
        expect([...form.classList].some((rule) => rule.startsWith('sm:') && rule.includes('min-h-9'))).toBe(false);

        const numbering = document.body.querySelector('label[for="timetable-activity-numbering"]');
        expect(numbering?.classList.contains('min-h-11')).toBe(true);
        expect(numbering?.classList.contains('sm:min-h-0')).toBe(false);
        wrapper.unmount();
    });

    it('edits through the accompaniment endpoint and sends the complete list of students', async () => {
        formSubmits.length = 0;
        const wrapper = mount(Supports, { props: props(), attachTo: document.body });

        await wrapper.find('[data-activity-block]').trigger('click');
        (document.body.querySelector('[data-testid="support-participant-remove"]') as HTMLButtonElement).click();
        await wrapper.vm.$nextTick();
        (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));

        expect(formSubmits[0].method).toBe('put');
        expect(formSubmits[0].url).toBe('/acompanhamento/horarios/atividades/act-1');
        expect(formSubmits[0].data.participants).toEqual([]);
        wrapper.unmount();
    });

    it('lists the supports to schedule and opens a new support with the student and modality, never a time or place', async () => {
        formSubmits.length = 0;
        const wrapper = mount(Supports, {
            props: props({
                activities: [],
                toSchedule: [
                    {
                        ulid: 'hand-1',
                        student: { ulid: 'stu-9', identification: 'Aluno Acompanhado' },
                        modality: 'individual_support',
                        modality_label: 'Apoio individual',
                        since: '2026-10-15',
                        starts_on: '2026-10-15',
                    },
                ],
            }),
            attachTo: document.body,
        });

        const section = wrapper.get('[data-testid="supports-to-schedule"]');
        expect(section.text()).toContain('Apoios por agendar (1)');
        expect(section.get('[data-testid="support-schedule"]').attributes('aria-label')).toContain('Aluno Acompanhado');
        expect(section.text()).toContain('Aluno Acompanhado · Apoio individual · desde 15/10/2026');

        await wrapper.get('[data-testid="support-schedule"]').trigger('click');

        const body = document.body;
        expect((body.querySelector('#timetable-activity-modality') as HTMLSelectElement).value).toBe('individual_support');
        expect((body.querySelector('#timetable-activity-location') as HTMLInputElement).value).toBe('');
        expect((body.querySelector('#timetable-activity-starts-on') as HTMLInputElement).value).toBe('2026-10-15');
        expect(body.querySelectorAll('[data-testid="support-participant-row"]')).toHaveLength(1);
        expect(body.querySelector('[data-testid="support-participant-row"]')?.textContent).toContain('Aluno Acompanhado');

        (body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));

        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].data).toMatchObject({
            kind: 'student_support',
            modality: 'individual_support',
            participants: [{ ulid: null, student: 'stu-9', starts_on: '2026-10-15', ends_on: null }],
        });
        wrapper.unmount();
    });

    it('shows no «Apoios por agendar» section when there is nothing to schedule', () => {
        const wrapper = mount(Supports, { props: props({ toSchedule: [] }) });

        expect(wrapper.find('[data-testid="supports-to-schedule"]').exists()).toBe(false);
        wrapper.unmount();
    });
    it('opens the dialog in the support presentation: «Novo apoio», the accompanied students first', async () => {
        const wrapper = mount(Supports, { props: props({ activities: [] }), attachTo: document.body });

        await wrapper.find('[data-add-support]').trigger('click');

        const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;
        expect(dialog.querySelector('h2')?.textContent).toBe('Novo apoio');
        expect(dialog.textContent).toContain('Não é preciso que tenham turma consigo.');
        expect(dialog.querySelector('form input, form select, form button[role="checkbox"]')?.getAttribute('id')).toBe('support-student-stu-9');
        wrapper.unmount();
    });

    it('«Marcar apoio» from the student page (?aluno=) opens a new support with that student already chosen', async () => {
        window.history.replaceState({}, '', '/acompanhamento/horarios?aluno=stu-9');
        const wrapper = mount(Supports, { props: props({ activities: [] }), attachTo: document.body });
        await wrapper.vm.$nextTick();

        const rows = document.body.querySelectorAll('[data-testid="support-participant-row"]');
        expect(rows).toHaveLength(1);
        expect(rows[0].textContent).toContain('Aluno Acompanhado');
        // O pedido serviu e sai do endereço: recarregar não reabre o diálogo.
        expect(window.location.search).toBe('');
        wrapper.unmount();
    });

    it('ignores ?aluno= for a student the teacher does not accompany today', async () => {
        window.history.replaceState({}, '', '/acompanhamento/horarios?aluno=stu-1');
        const wrapper = mount(Supports, { props: props({ activities: [] }), attachTo: document.body });
        await wrapper.vm.$nextTick();

        expect(document.body.querySelector('[role="dialog"]')).toBeNull();
        window.history.replaceState({}, '', '/acompanhamento/horarios');
        wrapper.unmount();
    });

    // ------------------------------------------------ a grelha (0.267.0)

    const COMMITMENTS = [
        { key: 'activity-act-1', kind: 'support' as const, ulid: 'act-1', day_of_week: 2, starts_at: '10:00', ends_at: '10:45', label: 'Apoio Tutorial', detail: 'Apoio a alunos' },
        { key: 'activity-dt', kind: 'activity' as const, ulid: 'dt', day_of_week: 3, starts_at: '09:00', ends_at: '09:45', label: 'DT 6.º D', detail: 'Direção de turma' },
        { key: 'lesson-1', kind: 'lesson' as const, ulid: null, day_of_week: 4, starts_at: '08:30', ends_at: '09:15', label: '7.º A', detail: 'Matemática' },
    ];

    it('draws each support once, beside the own lessons and activities, told apart by kind', () => {
        const wrapper = mount(Supports, { props: props({ commitments: COMMITMENTS }) });
        const entries = wrapper.findAll('[data-testid="week-entry"]');

        expect(entries.map((entry) => entry.attributes('data-kind'))).toEqual(['support', 'activity', 'lesson']);
        expect(entries[0].text()).toContain('Apoio em grupo · Sala 12 · 1 aluno');
        expect(entries[2].text()).toContain('Aula: 7.º A');
    });

    it('a free hour opens a new support at that day and time; another own activity there is said to be refused', async () => {
        const wrapper = mount(Supports, { props: props({ commitments: COMMITMENTS }), attachTo: document.body });

        await wrapper.get('[data-free-cell="3-09:45"]').trigger('click');
        const start = document.body.querySelector('#timetable-activity-start') as HTMLInputElement;
        expect(start.value).toBe('09:45');
        expect((document.body.querySelector('#timetable-activity-day') as HTMLSelectElement).value).toBe('3');
        expect(document.body.querySelector('[data-testid="schedule-clash"]')).toBeNull();

        start.value = '09:30';
        start.dispatchEvent(new Event('input'));
        await wrapper.vm.$nextTick();
        expect(document.body.querySelector('[data-testid="schedule-clash"]')?.textContent).toContain('Duas atividades suas não podem coincidir');
        wrapper.unmount();
    });

    it('never warns a support about itself', async () => {
        const wrapper = mount(Supports, { props: props({ commitments: COMMITMENTS }), attachTo: document.body });

        await wrapper.get('[data-testid="week-entry"][data-kind="support"]').trigger('click');
        expect(document.body.querySelector('[data-testid="schedule-clash"]')).toBeNull();
        wrapper.unmount();
    });

    it('copy + paste here, from the menu of a support, posts to the accompaniment copy route from today', async () => {
        routerPost.mockClear();
        const wrapper = mount(Supports, { props: props({ defaultValidity: { starts_on: '2026-10-15', ends_on: '2027-06-30', label: '2026/2027' } }), attachTo: document.body });

        await wrapper.get('[data-testid="activity-actions"]').trigger('keydown', { key: 'Enter' });
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        (document.body.querySelector('[data-action="copy"]') as HTMLElement).click();
        await wrapper.vm.$nextTick();

        expect(wrapper.get('[data-testid="paste-bar"]').text()).toContain('Apoio Tutorial');
        await wrapper.get('[data-free-cell="4-11:00"]').trigger('click');

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/acompanhamento/horarios/atividades/act-1/copiar');
        expect(routerPost.mock.calls[0][1]).toEqual({ day_of_week: 4, starts_at: '11:00', ends_at: '11:45', effective_from: '2026-10-15' });
        // Colar não abre o diálogo de um apoio novo.
        expect(document.body.querySelector('#timetable-activity-start')).toBeNull();
        wrapper.unmount();
    });

    it('a new support proposes the school year as its validity', async () => {
        const wrapper = mount(Supports, { props: props({ defaultValidity: { starts_on: '2026-10-15', ends_on: '2027-06-30', label: '2026/2027' } }), attachTo: document.body });

        await wrapper.get('[data-free-cell="3-09:00"]').trigger('click');
        expect((document.body.querySelector('#timetable-activity-starts-on') as HTMLInputElement).value).toBe('2026-10-15');
        expect((document.body.querySelector('#timetable-activity-ends-on') as HTMLInputElement).value).toBe('2027-06-30');
        wrapper.unmount();
    });

    // ------------------------------------------------ registo da sessão a partir da grelha

    const SUPPORT_OCCURRENCE = {
        key: 'activity-act-1-2026-10-13',
        session_ulid: null,
        activity_ulid: 'act-1',
        title: 'Apoio Tutorial',
        kind: 'student_support',
        kind_label: 'Apoio a alunos',
        occurs_on: '2026-10-13',
        starts_at: '2026-10-13T10:00:00+01:00',
        ends_at: '2026-10-13T10:45:00+01:00',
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
        location: 'Sala 12',
        scheduled_minutes: 45,
        duration_minutes: 45,
        next_steps: null,
        share_next_steps: false,
        not_held_reason: null,
        not_held_reason_label: null,
        rescheduled_to: null,
        rescheduled_from: null,
        is_support: true,
        participants: [{ student: 'stu-1', identification: 'Aluno Um', presence: null, presence_label: null, observation: null, share: false, recorded: false }],
        measure_options: [],
        measure_ulids: [],
    };

    it('a support with an occurrence opens the session registration, and «Editar horário» opens the block', async () => {
        const base = props();
        const wrapper = mount(Supports, {
            props: props({
                activities: [{ ...base.activities[0], occurrence: SUPPORT_OCCURRENCE as never }],
                supportReasons: [{ value: 'students_absent', label: 'Aluno(s) ausente(s)' }],
            }),
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="week-entry"][data-kind="support"]').trigger('click');
        expect(document.body.querySelector('[data-testid="support-session-dialog"]')).not.toBeNull();
        expect(document.body.querySelector('#timetable-activity-start')).toBeNull();
        expect(document.body.querySelector('[data-testid="support-session-diary-link"]')?.getAttribute('href')).toBe('/acompanhamento/diario?week=2026-10-13');

        (document.body.querySelector('[data-testid="support-session-edit-schedule"]') as HTMLElement).click();
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        expect((document.body.querySelector('#timetable-activity-start') as HTMLInputElement).value).toBe('10:00');
        wrapper.unmount();
    });

    it('a support without an occurrence still opens the block', async () => {
        const wrapper = mount(Supports, { props: props(), attachTo: document.body });

        await wrapper.get('[data-testid="week-entry"][data-kind="support"]').trigger('click');
        expect(document.body.querySelector('[data-testid="support-session-dialog"]')).toBeNull();
        expect((document.body.querySelector('#timetable-activity-start') as HTMLInputElement).value).toBe('10:00');
        wrapper.unmount();
    });

    it('another own activity with an occurrence opens the session registration, without editing the schedule from here', async () => {
        const occurrence = { ...SUPPORT_OCCURRENCE, activity_ulid: 'dt', title: 'DT 6.º D', kind: 'class_direction', is_support: undefined, participants: undefined };
        const commitments = COMMITMENTS.map((entry) => (entry.ulid === 'dt' ? { ...entry, occurrence: occurrence as never } : entry));
        const wrapper = mount(Supports, { props: props({ commitments }), attachTo: document.body });

        await wrapper.get('[data-testid="week-entry"][data-kind="activity"]').trigger('click');
        expect(document.body.querySelector('[data-testid="activity-session-dialog"]')).not.toBeNull();
        expect(document.body.querySelector('[data-testid="week-entry-dialog"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="session-edit-schedule"]')).toBeNull();
        wrapper.unmount();
    });

    it('a lesson offers «Abrir a aula e o sumário» beside «Marcar apoio durante a aula»', async () => {
        const href = '/lessons?view=semana&week=2026-10-12&classes=cls-1';
        const commitments = COMMITMENTS.map((entry) => (entry.kind === 'lesson' ? { ...entry, class_ulid: 'cls-1', href } : entry));
        const wrapper = mount(Supports, { props: props({ commitments }), attachTo: document.body });

        await wrapper.get('[data-testid="week-entry"][data-kind="lesson"]').trigger('click');
        expect(document.body.querySelector('[data-testid="support-during-lesson"]')).not.toBeNull();
        expect(document.body.querySelector('[data-testid="open-lesson"]')?.getAttribute('href')).toBe(href);
        expect(document.body.querySelector('[data-testid="open-lesson"]')?.textContent).toContain('Abrir a aula e o sumário');
        wrapper.unmount();
    });
});
