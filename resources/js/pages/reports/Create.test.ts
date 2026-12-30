import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type * as VueModule from 'vue';
import { defineComponent, h } from 'vue';
import Create from './Create.vue';

type FormLike = {
    class_id: number;
    enrollment_id: number | null;
    academic_period_id: number | null;
    interim_assessment_id: number | null;
    moment: string | null;
};

// Captured as the mocked useForm() creates it, rather than reached for via
// wrapper.vm.$.setupState — the same reactive proxy Create.vue holds as `form`.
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
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                post: vi.fn(),
            });

            created.forms.push(form as unknown as FormLike);

            return form;
        },
    };
});

const wrappers: VueWrapper[] = [];

function contextPayload(overrides: Record<string, unknown> = {}) {
    return {
        periods: [{ id: 10, label: '1º período' }],
        enrollments: [{ id: 20, class_number: 3, name: 'Ana Silva' }],
        interimAssessments: [],
        ...overrides,
    };
}

function baseProps(overrides: Record<string, unknown> = {}) {
    return {
        type: 'student',
        availableTypes: [{ value: 'student', label: 'Aluno' }],
        classes: [
            { id: 1, ulid: 'class-a', label: '5ºA', subject: 'Matemática', academic_year: '2025/2026' },
            { id: 2, ulid: 'class-b', label: '6ºB', subject: 'Matemática', academic_year: '2025/2026' },
        ],
        catalogue: [],
        tones: [{ value: 'objective', label: 'Objetivo' }],
        academicYears: [{ id: 1, label: '2025/2026' }],
        recordKinds: [],
        templates: [],
        preferredTemplate: null,
        preselected: null,
        hasSchoolLogo: false,
        ...overrides,
    };
}

describe('reports/Create.vue — client', () => {
    afterEach(() => {
        wrappers.forEach((wrapper) => wrapper.unmount());
        wrappers.length = 0;
        created.forms.length = 0;
        vi.restoreAllMocks();
    });

    it('loads the context for the starting class once mounted in the browser', async () => {
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(
            new Response(JSON.stringify(contextPayload()), { status: 200 }),
        );

        const wrapper = mount(Create, { props: baseProps() });
        wrappers.push(wrapper);

        await vi.waitFor(() => expect(fetchSpy).toHaveBeenCalledTimes(1));

        expect(fetchSpy).toHaveBeenCalledWith('/reports/contexto/class-a', {
            headers: { Accept: 'application/json' },
        });
    });

    it('names the adaptation exceptions as the assessment element screen does', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue(
            new Response(JSON.stringify(contextPayload()), { status: 200 }),
        );

        const wrapper = mount(Create, { props: baseProps() });
        wrappers.push(wrapper);
        const [form] = created.forms as unknown as { sections: string[] }[];
        form.sections = [...form.sections, 'student_measures'];
        await vi.waitFor(() => expect(wrapper.find('[data-testid="report-exception-notes"]').exists()).toBe(true));

        const label = wrapper.get('[data-testid="report-exception-notes"]').text();
        expect(label).toContain('Incluir as notas das exceções à aplicação');
        expect(label).not.toContain('de adaptações');
    });

    it('reloads the context and resets período/aluno when the class changes', async () => {
        const fetchSpy = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(new Response(JSON.stringify(contextPayload()), { status: 200 }))
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify(contextPayload({ periods: [{ id: 99, label: '2º período' }] })),
                    { status: 200 },
                ),
            );

        const wrapper = mount(Create, {
            props: baseProps({ preselected: { class_id: 1, enrollment_id: 20, academic_period_id: 10 } }),
        });
        wrappers.push(wrapper);

        await vi.waitFor(() => expect(fetchSpy).toHaveBeenCalledTimes(1));

        // The preselected fields survive the initial load — nothing resets them.
        const [form] = created.forms;
        expect(form.enrollment_id).toBe(20);
        expect(form.academic_period_id).toBe(10);

        form.class_id = 2;
        await wrapper.vm.$nextTick();

        expect(form.enrollment_id).toBeNull();
        expect(form.academic_period_id).toBeNull();

        await vi.waitFor(() => expect(fetchSpy).toHaveBeenCalledTimes(2));
        expect(fetchSpy).toHaveBeenLastCalledWith('/reports/contexto/class-b', {
            headers: { Accept: 'application/json' },
        });
    });

    it('says the period has a consolidated moment and where it is, without getting in the way', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue(
            new Response(
                JSON.stringify(contextPayload({ periods: [{ id: 10, label: '1º período', consolidated: { reference_date: '2026-12-15', href: '/historico#momento-x' } }, { id: 11, label: '2º período', consolidated: null }] })),
                { status: 200 },
            ),
        );
        const wrapper = mount(Create, { props: baseProps() });
        wrappers.push(wrapper);
        await vi.waitFor(() => expect(wrapper.text()).toContain('2º período'));
        expect(wrapper.find('[data-testid="report-consolidated"]').exists()).toBe(false);

        const [form] = created.forms;
        form.academic_period_id = 10;
        await wrapper.vm.$nextTick();
        const notice = wrapper.get('[data-testid="report-consolidated"]');
        expect(notice.text()).toContain('Este período tem um momento consolidado a 15/12/2026.');
        expect(notice.get('a').attributes('href')).toBe('/historico#momento-x');

        form.academic_period_id = 11;
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="report-consolidated"]').exists()).toBe(false);
    });

    describe('a base do relatório (M5)', () => {
        const moments = [
            { ulid: 'm-final', label: 'Final do 1.º período', kind_label: 'Final de período', reference_date: '2026-12-15', version: 2, interim_assessment_id: null, usable: true, unavailable: null },
            { ulid: 'm-old', label: 'Antigo', kind_label: 'Personalizado', reference_date: '2026-10-01', version: 1, interim_assessment_id: null, usable: false, unavailable: 'Sem leitura estatística guardada: consolidado antes desta versão.' },
            { ulid: 'm-interim', label: 'Intercalar', kind_label: 'Intercalar', reference_date: '2026-11-10', version: 1, interim_assessment_id: 7, usable: true, unavailable: null },
        ];

        function mountClass(periods: unknown[] = [{ id: 10, label: '1º período' }]) {
            vi.spyOn(globalThis, 'fetch').mockResolvedValue(
                new Response(JSON.stringify(contextPayload({ periods, moments, interimAssessments: [{ id: 7, name: 'Intercalar', reference_date: '2026-11-10' }] })), { status: 200 }),
            );
            const wrapper = mount(Create, { props: baseProps({ type: 'class' }) });
            wrappers.push(wrapper);

            return wrapper;
        }

        it('offers «Situação atual» and «Momento consolidado», and the moments in the history order with type, date and version', async () => {
            const wrapper = mountClass();
            await vi.waitFor(() => expect(wrapper.find('[data-testid="report-base"]').exists()).toBe(true));

            expect(wrapper.get('[data-testid="report-base"]').text()).toContain('Situação atual');
            expect(wrapper.find('#moment').exists()).toBe(false);

            await wrapper.get('[data-testid="report-base"] input[type="radio"]:not(:checked)').setValue(true);
            const options = wrapper.findAll('#moment option').map((option) => option.text());

            expect(options[1]).toBe('Final do 1.º período · Final de período · 15/12/2026 · versão 2');
            expect(options[2]).toContain('Sem leitura estatística guardada: consolidado antes desta versão.');
            expect(wrapper.findAll('#moment option')[2].attributes('disabled')).toBeDefined();
        });

        it('sends the moment, never the period, and an interim moment goes the existing interim way', async () => {
            const wrapper = mountClass();
            await vi.waitFor(() => expect(wrapper.find('[data-testid="report-base"]').exists()).toBe(true));
            const [form] = created.forms;
            form.academic_period_id = 10;

            await wrapper.get('[data-testid="report-base"] input[type="radio"]:not(:checked)').setValue(true);
            await wrapper.get('#moment').setValue('m-final');
            expect(form.moment).toBe('m-final');
            expect(form.interim_assessment_id).toBeNull();
            expect(form.academic_period_id).toBeNull();

            await wrapper.get('#moment').setValue('m-interim');
            expect(form.moment).toBeNull();
            expect(form.interim_assessment_id).toBe(7);
        });

        it('never forces the moment: the consolidated notice only offers it, with an action', async () => {
            const wrapper = mountClass([{ id: 10, label: '1º período', consolidated: { reference_date: '2026-12-15', href: '/h#m', moment: 'm-final' } }]);
            await vi.waitFor(() => expect(wrapper.find('[data-testid="report-base"]').exists()).toBe(true));
            const [form] = created.forms;

            form.academic_period_id = 10;
            await wrapper.vm.$nextTick();
            expect(form.moment).toBeNull();

            await wrapper.get('[data-testid="report-use-consolidated"]').trigger('click');
            expect(form.moment).toBe('m-final');
            expect(wrapper.find('[data-testid="report-consolidated"]').exists()).toBe(false);
        });

        it('does not offer the action when the moment kept no reading', async () => {
            const wrapper = mountClass([{ id: 10, label: '1º período', consolidated: { reference_date: '2026-12-15', href: '/h#m', moment: null } }]);
            await vi.waitFor(() => expect(wrapper.find('[data-testid="report-base"]').exists()).toBe(true));
            created.forms[0].academic_period_id = 10;
            await wrapper.vm.$nextTick();

            expect(wrapper.find('[data-testid="report-consolidated"]').exists()).toBe(true);
            expect(wrapper.find('[data-testid="report-use-consolidated"]').exists()).toBe(false);
        });
    });

    describe('o relatório de fim de ano', () => {
        const catalogue = [
            { key: 'class_identification', heading: 'Identificação', module: null, default_included: true, needs_teacher_input: false, may_name_students: false, available: true, year_end_only: false, year_end_included: null, year_end_heading: null },
            { key: 'overall_assessment', heading: 'Síntese da avaliação global', module: null, default_included: true, needs_teacher_input: false, may_name_students: false, available: true, year_end_only: false, year_end_included: false, year_end_heading: 'Síntese da avaliação global — estatística do {period} (último período)' },
            { key: 'year_end_continuous', heading: 'Avaliação contínua do ano (registada no encerramento)', module: null, default_included: true, needs_teacher_input: false, may_name_students: false, available: true, year_end_only: true, year_end_included: null, year_end_heading: null },
            { key: 'year_end_students', heading: 'Avaliação contínua do ano por aluno', module: null, default_included: false, needs_teacher_input: false, may_name_students: true, available: true, year_end_only: true, year_end_included: null, year_end_heading: null },
        ];

        const moments = [
            { ulid: 'm-period', label: 'Final do 1.º período', kind: 'period_final', kind_label: 'Final de período', reference_date: '2026-12-15', version: 1, interim_assessment_id: null, usable: true, unavailable: null },
            { ulid: 'm-year', label: 'Final do ano letivo', kind: 'year_final', kind_label: 'Final do ano', reference_date: '2027-06-16', version: 1, interim_assessment_id: null, usable: true, unavailable: null },
        ];

        function mountYearEnd(search = '', extra: Record<string, unknown> = {}) {
            window.history.pushState({}, '', `/reports/novo${search}`);
            vi.spyOn(globalThis, 'fetch').mockResolvedValue(
                new Response(JSON.stringify(contextPayload({ periods: [{ id: 10, label: '1.º Semestre' }, { id: 11, label: '2.º Semestre', consolidated: { reference_date: '2027-06-16', href: '/h', moment: 'm-year' } }], moments })), { status: 200 }),
            );
            const wrapper = mount(Create, { props: baseProps({ type: 'class', catalogue, ...extra }) });
            wrappers.push(wrapper);

            return wrapper;
        }

        afterEach(() => {
            window.history.pushState({}, '', '/');
        });

        it('hides the year-end sections until the chosen moment is the year final, and resets the defaults when it becomes one', async () => {
            const wrapper = mountYearEnd();
            await vi.waitFor(() => expect(wrapper.find('[data-testid="report-base"]').exists()).toBe(true));
            const [form] = created.forms as unknown as { sections: string[] }[];

            expect(wrapper.find('#section-year_end_continuous').exists()).toBe(false);
            expect(form.sections).toEqual(['class_identification', 'overall_assessment']);

            await wrapper.get('[data-testid="report-base"] input[type="radio"]:not(:checked)').setValue(true);
            await wrapper.get('#moment').setValue('m-period');
            expect(wrapper.find('#section-year_end_continuous').exists()).toBe(false);

            await wrapper.get('#moment').setValue('m-year');
            expect(wrapper.find('#section-year_end_continuous').exists()).toBe(true);
            expect(form.sections).toEqual(['class_identification', 'year_end_continuous']);
            expect(wrapper.get('label[for="section-overall_assessment"]').text()).toContain('Síntese da avaliação global — estatística do 2.º Semestre (último período)');

            await wrapper.get('#moment').setValue('m-period');
            expect(wrapper.find('#section-year_end_continuous').exists()).toBe(false);
            expect(form.sections).toEqual(['class_identification', 'overall_assessment']);
            expect(wrapper.get('label[for="section-overall_assessment"]').text()).not.toContain('último período');
        });

        it('opens on the year-end moment, with its sections selected, when the link brings «momento»', async () => {
            const wrapper = mountYearEnd('?type=class&class=class-a&momento=m-year');
            await vi.waitFor(() => expect((created.forms[0] as unknown as { moment: string | null }).moment).toBe('m-year'));
            const [form] = created.forms as unknown as { sections: string[] }[];

            expect(wrapper.get('#moment').element).toHaveProperty('value', 'm-year');
            expect(form.sections).toEqual(['class_identification', 'year_end_continuous']);
            expect(wrapper.find('#section-year_end_students').exists()).toBe(true);
        });

        it('uses the year-end selection even when a period template is preselected', async () => {
            const template = { ulid: 't-default', name: 'Padrão', description: null, kind: 'system', kind_label: 'Lapispro', is_default: true, included: ['class_identification', 'overall_assessment'] };
            const wrapper = mountYearEnd('?type=class&class=class-a&momento=m-year', { templates: [template], preferredTemplate: 't-default' });
            await vi.waitFor(() => expect((created.forms[0] as unknown as { moment: string | null }).moment).toBe('m-year'));
            const [form] = created.forms as unknown as { sections: string[]; template: string }[];

            expect(form.template).toBe('t-default');
            expect(form.sections).toEqual(['class_identification', 'year_end_continuous']);
            expect(wrapper.find('#section-year_end_continuous').exists()).toBe(true);
        });

        it('ignores a «momento» that does not exist for the class', async () => {
            const wrapper = mountYearEnd('?momento=desconhecido');
            await vi.waitFor(() => expect(wrapper.find('[data-testid="report-base"]').exists()).toBe(true));

            expect((created.forms[0] as unknown as { moment: string | null }).moment).toBeNull();
        });
    });
});
