import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Create from './Create.vue';
import type { Props } from './Create.vue';

type MockForm = Record<string, unknown> & { errors: Record<string, string>; post: ReturnType<typeof vi.fn> };

const mocks = vi.hoisted(() => ({ forms: [] as MockForm[], get: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: mocks.get },
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn() }) as MockForm;
        mocks.forms.push(form);

        return form;
    },
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        mode: 'personal',
        classes: [{ ulid: 'c-1', label: '7.º A', subject: 'Português', academic_year: '2026/2027' }],
        selectedClass: null,
        code: '',
        students: [],
        members: [],
        canCreateStudent: true,
        responsibilities: [
            { value: 'direct_support', label: 'Apoio direto' },
            { value: 'tutoring', label: 'Tutoria' },
        ],
        today: '2026-10-15',
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Create', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
        mocks.get.mockReset();
    });

    it('warns, wherever free text is asked, not to write diagnoses or health data', () => {
        const wrapper = mount(Create, { props: props() });

        expect(wrapper.find('[data-testid="sensitive-text-hint"]').text()).toContain('Não escreva diagnósticos nem dados de saúde');
    });

    it('lets a personal user create a student with no name: pseudonym, initials or name, never required', async () => {
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('input[value="new"]').setValue(true);

        expect(wrapper.text()).toContain('Só o pseudónimo');
        expect(wrapper.text()).toContain('Iniciais');
        expect(wrapper.text()).toContain('O nome nunca é obrigatório');
        // Pseudonym is the default: no text field, and the form can be submitted as it stands.
        expect(wrapper.find('#identification-text').exists()).toBe(false);
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.find('input[value="initials"]').setValue(true);

        expect(wrapper.find('#identification-text').exists()).toBe(true);
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();

        await wrapper.find('#identification-text').setValue('A. B.');

        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('asks the server for the roster of a chosen class instead of searching the organization', async () => {
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('#class-picker').setValue('c-1');

        expect(mocks.get).toHaveBeenCalledWith('/acompanhamento/novo', { turma: 'c-1' }, expect.objectContaining({ only: ['students', 'selectedClass', 'code'] }));
    });

    it('in an institution offers the professional and the exact pseudonym, never new students or texts', () => {
        const wrapper = mount(Create, {
            props: props({ mode: 'institution', canCreateStudent: false, members: [{ id: 7, name: 'Profissional Fictícia' }] }),
        });

        expect(wrapper.text()).toContain('Profissional Fictícia');
        expect(wrapper.find('#code-lookup').exists()).toBe(true);
        expect(wrapper.find('input[value="new"]').exists()).toBe(false);
        expect(wrapper.find('#purpose').exists()).toBe(false);
        expect(wrapper.find('#shared-note').exists()).toBe(false);
    });

    it('keeps «Criar acompanhamento» disabled in an institution until a student and a professional are chosen', async () => {
        const wrapper = mount(Create, {
            props: props({
                mode: 'institution',
                canCreateStudent: false,
                members: [{ id: 7, name: 'Profissional Fictícia' }],
                selectedClass: 'c-1',
                students: [{ ulid: 's-1', identification: 'Aluno Fictício', pseudonym: 'ALU-AB12', class_number: 3 }],
            }),
        });
        const submit = () => wrapper.find('button[type="submit"]');

        expect(submit().attributes('disabled')).toBeDefined();

        await wrapper.find('input[type="radio"][value="s-1"]').setValue(true);
        expect(submit().attributes('disabled')).toBeDefined();

        await wrapper.find('select[aria-label="Profissional"]').setValue('7');
        expect(submit().attributes('disabled')).toBeUndefined();
    });

    it('submits to the one creation route', async () => {
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('form').trigger('submit');

        expect(mocks.forms[0].post).toHaveBeenCalledWith('/acompanhamento', expect.anything());
    });

    it('keeps every control tall enough to touch', () => {
        const wrapper = mount(Create, { props: props() });

        expect(wrapper.find('button[type="submit"]').classes()).toContain('min-h-11');
        expect(wrapper.find('#class-picker').classes()).toContain('h-11');
    });
});
