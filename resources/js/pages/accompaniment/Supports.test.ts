import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Supports from './Supports.vue';
import type { Props } from './Supports.vue';

const formSubmits = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { get: vi.fn(), delete: vi.fn() },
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

    it('gives every field and button of the support form a 44 px target on narrow screens', async () => {
        const wrapper = mount(Supports, { props: props({ activities: [] }), attachTo: document.body });

        await wrapper.find('[data-add-support]').trigger('click');

        const form = document.body.querySelector('[data-testid="timetable-activity-form"]') as HTMLFormElement;

        for (const rule of ['[&_button:not([role=checkbox])]:min-h-11', '[&_input:not([type=checkbox])]:min-h-11', '[&_select]:min-h-11', 'sm:[&_select]:min-h-9']) {
            expect(form.classList.contains(rule)).toBe(true);
        }

        expect(document.body.querySelector('label[for="timetable-activity-numbering"]')?.classList.contains('min-h-11')).toBe(true);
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
});
