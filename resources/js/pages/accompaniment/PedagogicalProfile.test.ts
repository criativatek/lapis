import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { PedagogicalProfile as Profile } from '@/lib/studentProfile';
import PedagogicalProfile from './PedagogicalProfile.vue';
import type { Props } from './PedagogicalProfile.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({ ...data, errors: {}, processing: false, put: vi.fn() });
        form.transform = vi.fn((callback: (input: Record<string, unknown>) => Record<string, unknown>) => {
            form.transformed = callback(JSON.parse(JSON.stringify(form)));

            return form;
        });
        mocks.forms.push(form);

        return form;
    },
}));

function profile(overrides: Partial<Profile> = {}): Profile {
    return {
        student_ulid: 'stu-1',
        exists: true,
        interests: 'Gosta de futebol.',
        strengths: null,
        activities: [
            {
                ulid: 'act-1',
                kind: 'extracurricular',
                kind_label: 'Atividade extraescolar',
                label: 'Natação',
                weekday: 3,
                weekday_label: 'Quarta-feira',
                starts_at: '17:30',
                ends_at: '18:30',
                note: null,
            },
        ],
        changes: { interests: { by: 'Colega Fictícia', on: '2026-10-14' }, strengths: null, activities: null },
        lock_version: 2,
        edit_href: '/acompanhamento/alunos/stu-1/perfil',
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        student: { ulid: 'stu-1', identification: 'Aluno Fictício Um' },
        profile: profile(),
        backHref: '/acompanhamento/alunos/stu-1',
        maxActivities: 3,
        ...overrides,
    };
}

describe('accompaniment/PedagogicalProfile', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('never puts the student in the page title, and says no health information goes here', () => {
        const wrapper = mount(PedagogicalProfile, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe('Perfil pedagógico');
        expect(wrapper.find('[data-testid="no-health-hint"]').text()).toContain('Não registe informação de saúde nem clínica');
        expect(wrapper.text()).toContain('Terapias e intervenções técnicas não se registam aqui.');
    });

    it('fills the form from the profile, with who changed it and when', () => {
        const wrapper = mount(PedagogicalProfile, { props: props() });

        expect((wrapper.find('#interests').element as HTMLTextAreaElement).value).toBe('Gosta de futebol.');
        expect(wrapper.text()).toContain('Atualizado por Colega Fictícia a 14/10/2026');
        expect(wrapper.findAll('[data-testid="activity-row"]')).toHaveLength(1);
        expect(mocks.forms[0].lock_version).toBe(2);
    });

    it('adds and removes activities, up to the maximum, with 44 px targets', async () => {
        const wrapper = mount(PedagogicalProfile, { props: props() });
        const add = wrapper.get('[data-testid="add-activity"]');

        expect(add.classes()).toContain('min-h-11');
        await add.trigger('click');
        await add.trigger('click');
        expect(wrapper.findAll('[data-testid="activity-row"]')).toHaveLength(3);
        expect(wrapper.get('[data-testid="add-activity"]').attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain('No máximo 3 atividades.');

        const remove = wrapper.findAll('[data-testid="remove-activity"]');
        expect(remove[0].classes()).toEqual(expect.arrayContaining(['min-h-11', 'min-w-11']));
        await remove[0].trigger('click');
        expect(wrapper.findAll('[data-testid="activity-row"]')).toHaveLength(2);
    });

    it('sends empty fields as null and the weekday as a number', async () => {
        const wrapper = mount(PedagogicalProfile, { props: props() });

        await wrapper.get('[data-testid="add-activity"]').trigger('click');
        await wrapper.get('[data-testid="pedagogical-profile-form"]').trigger('submit');

        const form = mocks.forms[0];
        const sent = form.transformed as { activities: Record<string, unknown>[] };
        expect(sent.activities[0]).toMatchObject({ ulid: 'act-1', kind: 'extracurricular', weekday: 3, starts_at: '17:30', note: null });
        expect(sent.activities[1]).toMatchObject({ ulid: null, weekday: null, starts_at: null, ends_at: null, note: null });
        expect(form.put).toHaveBeenCalledWith('/acompanhamento/alunos/stu-1/perfil', { preserveScroll: true });
    });

    it('shows the stale-version error as an alert', () => {
        const wrapper = mount(PedagogicalProfile, { props: props() });
        (mocks.forms[0].errors as Record<string, string>).lock_version = 'Este perfil foi alterado entretanto.';

        return wrapper.vm.$nextTick().then(() => {
            expect(wrapper.find('[role="alert"]').text()).toContain('alterado entretanto');
        });
    });
});
