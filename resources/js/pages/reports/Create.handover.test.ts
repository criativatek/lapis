import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type * as VueModule from 'vue';
import { defineComponent, h } from 'vue';
import Create from './Create.vue';

type FormLike = {
    type: string;
    class_id: number | null;
    academic_period_id: number | null;
    starts_on: string;
    ends_on: string;
    handover_note: string;
    name_students: boolean;
    sections: string[];
    errors: Record<string, string>;
    post: ReturnType<typeof vi.fn>;
};

const created = vi.hoisted(() => ({ forms: [] as FormLike[] }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await vi.importActual<typeof VueModule>('vue');

    return {
        Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
        Link: defineComponent({
            inheritAttrs: false,
            setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
        }),
        router: { get: vi.fn() },
        useForm: (data: Record<string, unknown>) => {
            const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn() });

            created.forms.push(form as unknown as FormLike);

            return form;
        },
    };
});

const wrappers: VueWrapper[] = [];

const catalogue = [
    { key: 'handover_scope', heading: 'Identificação e período de referência', may_name_students: false, needs_teacher_input: false },
    { key: 'handover_measures', heading: 'Medidas e estratégias em curso', may_name_students: false, needs_teacher_input: false },
    { key: 'handover_note', heading: 'Nota de quem passa a turma', may_name_students: false, needs_teacher_input: true },
].map((row) => ({ ...row, module: null, default_included: true, available: true }));

function handoverProps(overrides: Record<string, unknown> = {}) {
    return {
        type: 'class_handover',
        availableTypes: [
            { value: 'class', label: 'Relatório de turma' },
            { value: 'class_handover', label: 'Passagem de testemunho' },
        ],
        classes: [
            { id: 1, ulid: 'class-a', label: '7.º A', subject: 'Português', academic_year: '2026/2027', can_handover: false },
            { id: 2, ulid: 'class-b', label: '8.º B', subject: 'Português', academic_year: '2026/2027', can_handover: true },
        ],
        catalogue,
        tones: [
            { value: 'objective', label: 'Objetivo', description: 'Factual.' },
            { value: 'formal', label: 'Formal', description: 'Institucional.' },
        ],
        academicYears: [{ id: 1, label: '2026/2027' }],
        recordKinds: [],
        templates: [],
        preferredTemplate: null,
        preselected: null,
        hasSchoolLogo: false,
        today: '2026-10-15',
        ...overrides,
    };
}

function mountCreate(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(Create, { props: handoverProps(overrides) });
    wrappers.push(wrapper);

    return { wrapper, form: created.forms[created.forms.length - 1] };
}

describe('reports/Create.vue — passagem de testemunho', () => {
    beforeEach(() => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue(
            new Response(
                JSON.stringify({
                    periods: [{ id: 10, label: '1.º Período' }],
                    enrollments: [],
                    interimAssessments: [{ id: 5, name: 'Intercalar', reference_date: '2026-10-10' }],
                }),
                { status: 200 },
            ),
        );
    });

    afterEach(() => {
        wrappers.forEach((wrapper) => wrapper.unmount());
        wrappers.length = 0;
        created.forms.length = 0;
        vi.restoreAllMocks();
    });

    it('só oferece as turmas que se leciona sem ser observador, e começa na primeira delas', () => {
        const { wrapper, form } = mountCreate();
        const options = wrapper.findAll('#class option').map((option) => option.text());

        expect(options).toHaveLength(1);
        expect(options[0]).toContain('8.º B');
        expect(form.class_id).toBe(2);
    });

    it('ignora uma turma pré-selecionada onde só se é observador', () => {
        const { form } = mountCreate({ preselected: { class_id: 1, enrollment_id: null, academic_period_id: null } });

        expect(form.class_id).toBe(2);
    });

    it('explica quando não há nenhuma turma onde a preparar e não deixa submeter', () => {
        const { wrapper, form } = mountCreate({
            classes: [{ id: 1, ulid: 'class-a', label: '7.º A', subject: 'Português', academic_year: '2026/2027', can_handover: false }],
        });

        expect(form.class_id).toBeNull();
        expect(wrapper.find('[data-testid="handover-no-classes"]').exists()).toBe(true);
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();
    });

    it('diz o que entra e o que nunca entra', () => {
        const { wrapper } = mountCreate();
        const intro = wrapper.get('[data-testid="handover-intro"]').text();

        expect(intro).toContain('sem inteligência artificial');
        expect(intro).toContain('Nunca entram lembretes pessoais');
        expect(intro).toContain('acompanhamento individual');
    });

    it('pede o intervalo por período ou por datas, com hoje como limite, e nunca uma intercalar', async () => {
        const { wrapper } = mountCreate();

        await vi.waitFor(() => expect(wrapper.find('#period option[value="10"]').exists()).toBe(true));

        expect(wrapper.find('label[for="period"]').text()).toBe('Período de referência');
        expect(wrapper.find('#period option').text()).toBe('Do início do ano letivo até hoje');
        expect(wrapper.get('#handover-ends-on').attributes('max')).toBe('2026-10-15');
        expect(wrapper.get('#handover-starts-on').attributes('max')).toBe('2026-10-15');
        expect(wrapper.find('#interim').exists()).toBe(false);
    });

    it('pergunta sempre se os alunos são identificados, desligado por omissão, sem marcar secção alguma', async () => {
        const { wrapper, form } = mountCreate();

        // Nenhuma secção deste tipo leva a marca «Pode identificar alunos»: ligadas por
        // omissão, só contam. A escolha é esta, e é do autor.
        expect(wrapper.text()).not.toContain('Pode identificar alunos');
        expect(wrapper.text()).toContain('Permitir identificar alunos pelo nome');
        expect(wrapper.text()).toContain('as medidas e os alertas saem contados');
        expect(form.name_students).toBe(false);

        await wrapper.get('input[type="checkbox"][class="size-4"]').setValue(true);

        expect(form.name_students).toBe(true);
    });

    it('não pede o tom nem o modelo, e traz o campo da nota', () => {
        const { wrapper } = mountCreate();

        expect(wrapper.text()).not.toContain('Registo');
        expect(wrapper.find('select[aria-label="Modelo de relatório"]').exists()).toBe(false);
        expect(wrapper.find('#handover-note').exists()).toBe(true);
        expect(wrapper.text()).toContain('nunca é enviado a um motor de inteligência artificial');
        expect(wrapper.text()).toContain('Sem nota, a secção não aparece.');
    });

    it('mostra os erros do intervalo junto das datas', async () => {
        const { wrapper, form } = mountCreate();

        form.errors.ends_on = 'O período de referência termina, no máximo, hoje.';
        await wrapper.vm.$nextTick();

        expect(wrapper.get('#handover-ends-on').attributes('aria-invalid')).toBe('true');
        expect(wrapper.text()).toContain('O período de referência termina, no máximo, hoje.');
    });

    it('envia o tipo, a turma, as datas, a nota e a decisão sobre os nomes', async () => {
        const { wrapper, form } = mountCreate();

        await wrapper.get('#handover-starts-on').setValue('2026-09-21');
        await wrapper.get('#handover-ends-on').setValue('2026-10-09');
        await wrapper.get('#handover-note').setValue('A turma responde bem a trabalho de pares.');
        await wrapper.get('form').trigger('submit');

        expect(form.post).toHaveBeenCalledWith('/reports');
        expect(form.type).toBe('class_handover');
        expect(form.class_id).toBe(2);
        expect(form.starts_on).toBe('2026-09-21');
        expect(form.ends_on).toBe('2026-10-09');
        expect(form.handover_note).toBe('A turma responde bem a trabalho de pares.');
        expect(form.name_students).toBe(false);
        expect(form.sections).toEqual(['handover_scope', 'handover_measures', 'handover_note']);
    });

    it('um relatório de turma continua a oferecer todas as turmas e o tom', () => {
        const { wrapper, form } = mountCreate({ type: 'class' });

        expect(wrapper.findAll('#class option')).toHaveLength(2);
        expect(form.class_id).toBe(1);
        expect(wrapper.find('#handover-note').exists()).toBe(false);
        expect(wrapper.find('[data-testid="handover-intro"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Registo');
    });
});
