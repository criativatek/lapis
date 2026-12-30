import { flushPromises, mount } from '@vue/test-utils';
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
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            transform: vi.fn(function (this: MockForm) {
                return this;
            }),
        }) as MockForm;
        mocks.forms.push(form);

        return form;
    },
}));

// O diálogo real teleporta para fora da árvore; aqui renderiza-se inline, e só enquanto está aberto.
vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', slots.default?.()) : null),
        }),
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

const candidate = {
    ulid: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    name: 'Maria João Silva',
    pseudonym: 'ALU-AB12',
    process_number: null,
    origins: [],
    accompanied: false,
    already_in_class: false,
    likeness: 'similar',
};

function stubFetch(data: unknown[]) {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data }) });
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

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

    it('starts on the new student only without classes and without students of its own', () => {
        const checked = (wrapper: ReturnType<typeof mount>, value: string) =>
            (wrapper.find(`input[value="${value}"]`).element as HTMLInputElement).checked;
        const empty = mount(Create, { props: props({ classes: [], hasOwnStudents: false }) });
        const studentsWithoutClass = mount(Create, { props: props({ classes: [], hasOwnStudents: true }) });
        const withClass = mount(Create, { props: props({ hasOwnStudents: true }) });

        expect(checked(empty, 'new')).toBe(true);
        expect(checked(studentsWithoutClass, 'existing')).toBe(true);
        expect(checked(withClass, 'existing')).toBe(true);

        // Sem turmas e com alunos seus, a opção diz o que é: a pesquisa dos alunos fica à vista.
        expect(studentsWithoutClass.text()).toContain('Aluno que já acompanho ou tenho');
        expect(studentsWithoutClass.find('[data-test="own-students-search"]').exists()).toBe(true);
        expect(withClass.text()).toContain('Aluno de uma das minhas turmas');
        expect(empty.text()).toContain('Aluno de uma das minhas turmas');
    });

    it('warns, wherever free text is asked, not to write diagnoses or health data', () => {
        const wrapper = mount(Create, { props: props() });

        expect(wrapper.find('[data-testid="sensitive-text-hint"]').text()).toContain('Não escreva diagnósticos nem dados de saúde');
    });

    it('lets a personal user create a student with no name: pseudonym, initials or name, never required', async () => {
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('input[value="new"]').setValue(true);
        await wrapper.find('input[type="checkbox"][value="direct_support"]').setValue(true);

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

        expect(mocks.get).toHaveBeenCalledWith('/acompanhamento/novo', { turma: 'c-1' }, expect.objectContaining({ only: ['students', 'selectedClass', 'code', 'defaultDates'] }));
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
        // Still nothing chosen as a responsibility: at least one is required.
        expect(submit().attributes('disabled')).toBeDefined();

        await wrapper.find('input[type="checkbox"][value="tutoring"]').setValue(true);
        expect(submit().attributes('disabled')).toBeUndefined();
    });

    it('offers the responsibilities as checkboxes, none preselected, and sends the list in the vocabulary order', async () => {
        const wrapper = mount(Create, { props: props() });
        const boxes = wrapper.findAll('[data-testid="responsibility-checklist"] input[type="checkbox"]');

        expect(boxes.map((box) => box.attributes('value'))).toEqual(['direct_support', 'tutoring']);
        expect(boxes.every((box) => !(box.element as HTMLInputElement).checked)).toBe(true);
        expect(wrapper.find('#responsibility').exists()).toBe(false);
        expect(wrapper.find('[data-testid="responsibility-required"]').exists()).toBe(true);

        await wrapper.find('input[type="checkbox"][value="tutoring"]').setValue(true);
        await wrapper.find('input[type="checkbox"][value="direct_support"]').setValue(true);

        expect(mocks.forms[0].responsibilities).toEqual(['direct_support', 'tutoring']);
        expect(wrapper.find('[data-testid="responsibility-required"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="responsibility-checklist"] label').classes()).toContain('min-h-11');
        expect(wrapper.text()).toContain('A modalidade de cada apoio escolhe-se no próprio apoio');
    });

    it('points to the existing accompaniment instead of creating a second one for the same professional and student', async () => {
        const wrapper = mount(Create, {
            props: props({ selectedClass: 'c-1', students: [{ ulid: 's-1', identification: 'Aluno Fictício', pseudonym: 'ALU-AB12', class_number: 3 }] }),
        });

        expect(wrapper.find('[data-testid="existing-accompaniment"]').exists()).toBe(false);

        mocks.forms[0].errors = {
            student: 'Este profissional já acompanha este aluno nesse período.',
            existing_accompaniment: '01JEXISTINGACCOMPANIMENT00',
        };
        await wrapper.vm.$nextTick();

        const link = wrapper.find('[data-testid="existing-accompaniment"] a');

        expect(link.text()).toContain('Acrescentar a responsabilidade ao acompanhamento existente');
        expect(link.attributes('href')).toBe('/acompanhamento/01JEXISTINGACCOMPANIMENT00/condicoes');
        expect(link.classes()).toContain('min-h-11');
    });

    it('proposes the first and last day of the academic year, editable, with a way to clear the end', async () => {
        const wrapper = mount(Create, { props: props({ defaultDates: { starts_on: '2026-09-14', ends_on: '2027-06-30', label: '2026/2027' } }) });
        const form = mocks.forms[0];

        expect(form.starts_on).toBe('2026-09-14');
        expect(form.ends_on).toBe('2027-06-30');
        expect(wrapper.text()).toContain('calendário do ano letivo 2026/2027');

        const clear = wrapper.findAll('button').find((button) => button.text() === 'Limpar');
        await clear!.trigger('click');

        expect(form.ends_on).toBe('');
        expect(wrapper.findAll('button').some((button) => button.text() === 'Limpar')).toBe(false);
    });

    it('without an academic year keeps today as the start and no end', () => {
        mount(Create, { props: props({ defaultDates: null }) });

        expect(mocks.forms[0].starts_on).toBe('2026-10-15');
        expect(mocks.forms[0].ends_on).toBe('');
    });

    it('follows the year of a newly chosen class only while the teacher has not changed the dates', async () => {
        const wrapper = mount(Create, { props: props({ defaultDates: { starts_on: '2026-09-14', ends_on: '2027-06-30', label: '2026/2027' } }) });
        const form = mocks.forms[0];

        await wrapper.setProps({ defaultDates: { starts_on: '2025-09-15', ends_on: '2026-06-30', label: '2025/2026' } });
        expect(form.starts_on).toBe('2025-09-15');
        expect(form.ends_on).toBe('2026-06-30');

        form.starts_on = '2025-10-01';
        await wrapper.setProps({ defaultDates: { starts_on: '2026-09-14', ends_on: '2027-06-30', label: '2026/2027' } });
        expect(form.starts_on).toBe('2025-10-01');
        expect(form.ends_on).toBe('2026-06-30');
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

    it('offers a personal user a search among the students of the account, with and without a class', async () => {
        const fetchMock = stubFetch([{ ...candidate, name: 'Rui Sem Turma' }]);
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('#own-students-search').setValue('rui');
        await wrapper.find('#own-students-search').trigger('keydown.enter');
        await flushPromises();

        // POST, para o nome nunca ir no endereço.
        expect(fetchMock.mock.calls[0][0]).toBe('/acompanhamento/pesquisa-alunos');
        expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ q: 'rui' });
        expect(wrapper.text()).toContain('Rui Sem Turma');
        expect(wrapper.text()).toContain('sem turma');
        vi.unstubAllGlobals();
    });

    it('never offers the search of the organization in an institution', () => {
        const wrapper = mount(Create, { props: props({ mode: 'institution', canCreateStudent: false }) });

        expect(wrapper.find('[data-test="own-students-search"]').exists()).toBe(false);
    });

    it('warns before creating a student whose name is like an existing one, and lets the teacher choose', async () => {
        stubFetch([candidate]);
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('input[value="new"]').setValue(true);
        await wrapper.find('input[type="checkbox"][value="direct_support"]').setValue(true);
        await wrapper.find('input[value="name"]').setValue(true);
        await wrapper.find('#identification-text').setValue('Maria Silva');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('Já existe um aluno parecido');
        expect(mocks.forms[0].post).not.toHaveBeenCalled();

        const buttons = wrapper.findAll('button');
        await buttons.find((button) => button.text().includes('É outro aluno: criar novo'))!.trigger('click');

        expect(mocks.forms[0].post).toHaveBeenCalledWith('/acompanhamento', expect.anything());
        vi.unstubAllGlobals();
    });

    it('uses the existing student and leaves a refusal visible on the page', async () => {
        stubFetch([candidate]);
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('input[value="new"]').setValue(true);
        await wrapper.find('input[value="name"]').setValue(true);
        await wrapper.find('#identification-text').setValue('Maria Silva');
        await wrapper.find('input[type="checkbox"][value="direct_support"]').setValue(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        await wrapper
            .findAll('button')
            .find((button) => button.text().includes('Acompanhar este aluno'))!
            .trigger('click');

        expect(mocks.forms[0].mode).toBe('existing');
        expect(mocks.forms[0].student).toBe(candidate.ulid);
        expect(mocks.forms[0].post).toHaveBeenCalledWith('/acompanhamento', expect.anything());
        expect(wrapper.find('#own-students-search').exists()).toBe(true);
        vi.unstubAllGlobals();
    });

    it('never warns about a pure pseudonym: there is no name to compare', async () => {
        const fetchMock = stubFetch([candidate]);
        const wrapper = mount(Create, { props: props() });

        await wrapper.find('input[value="new"]').setValue(true);
        await wrapper.find('input[type="checkbox"][value="direct_support"]').setValue(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(mocks.forms[0].post).toHaveBeenCalled();
        vi.unstubAllGlobals();
    });
});
