import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Show from './Show.vue';

/**
 * «Advertência (G2) associada aos factos» — o ecrã da turma (records/Show.vue):
 * a caixa «Aplicar advertência (G2)» ao registar e as linhas da lista que ligam
 * o facto à advertência.
 */

const router = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), delete: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}), visit: vi.fn(), reload: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router,
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(() => JSON.parse(JSON.stringify(form))),
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        });

        return form;
    },
}));

vi.mock('@/components/records/WarningFactsDialog.vue', () => ({
    default: defineComponent({
        props: { warningUlid: { type: String, required: true }, studentName: { type: String, default: null } },
        setup: (props) => () => h('div', { 'data-test': 'warning-facts-dialog-stub', 'data-student': props.studentName ?? '' }, props.warningUlid),
    }),
}));

type FormLike = {
    kind: string;
    apply_warning: boolean;
    enrollment_ids: number[];
    post: ReturnType<typeof vi.fn>;
};

const KINDS = [
    { value: 'note', label: 'Nota', group: 'other', group_label: 'Outros', warning_eligible: false },
    { value: 'lateness', label: 'Atraso', group: 'attendance', group_label: 'Assiduidade', description_optional: true, warning_eligible: true },
    { value: 'missing_material', label: 'Falta de material', group: 'attendance', group_label: 'Assiduidade', description_optional: true, warning_eligible: true },
    { value: 'equipment_unavailable', label: 'Equipamento indisponível', group: 'attendance', group_label: 'Assiduidade', description_optional: true, warning_eligible: false },
    { value: 'behaviour_observation', label: 'Observação comportamental', group: 'behaviour', group_label: 'Comportamento', description_optional: true, warning_eligible: true },
    { value: 'homework', label: 'TPC', group: 'learning', group_label: 'Aprendizagem', warning_eligible: true },
];

const REASONS = [{ value: 'broken', label: 'Avariado' }];

const wrappers: VueWrapper[] = [];

function mountShow(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(Show, {
        props: {
            schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
            enrollments: [
                { id: 1, name: 'Maria Silva' },
                { id: 2, name: 'Rui Costa' },
            ],
            activeEnrollmentIds: [1, 2],
            domains: [],
            kinds: KINDS,
            // Passo B: a Fase 1 ligada (o passo A prova-se em Show.phaseOneGate.test.ts).
            phaseOneEnabled: true,
            warningHomeworkStatuses: ['not_done', 'partially_done'],
            severities: [],
            materials: [],
            quickPhrases: {},
            unavailabilityReasons: REASONS,
            records: [],
            consultation: { year: 'year-1', class: 'class-1' },
            ai: { available: false, reason: null },
            ...overrides,
        },
        attachTo: document.body,
    });
    wrappers.push(wrapper);

    return wrapper;
}

function formOf(wrapper: VueWrapper): FormLike {
    return (wrapper.vm as unknown as { form: FormLike }).form;
}

async function chooseKind(wrapper: VueWrapper, kind: string) {
    await wrapper.find('select').setValue(kind);
}

async function chooseStudents(wrapper: VueWrapper, ids: number[]) {
    const studentsButton = wrapper.findAll('button').find((button) => button.text() === 'Alunos');
    await studentsButton!.trigger('click');

    for (const id of ids) {
        await wrapper.find(`input[type="checkbox"][value="${id}"]`).setValue(true);
    }
}

function box(wrapper: VueWrapper) {
    return wrapper.find<HTMLInputElement>('[data-test="apply-warning-checkbox"]');
}

function hint(wrapper: VueWrapper) {
    return wrapper.find('[data-test="apply-warning-hint"]').text();
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    router.delete.mockReset();
    vi.restoreAllMocks();
});

describe('records Show — «Aplicar advertência (G2)» ao registar', () => {
    it('is not offered for a kind that cannot motivate a warning', async () => {
        const wrapper = mountShow();

        expect(wrapper.find('[data-test="apply-warning"]').exists()).toBe(false);

        await chooseKind(wrapper, 'lateness');
        expect(wrapper.find('[data-test="apply-warning"]').exists()).toBe(true);

        await chooseKind(wrapper, 'note');
        expect(wrapper.find('[data-test="apply-warning"]').exists()).toBe(false);
    });

    it.each(['lateness', 'missing_material', 'behaviour_observation'])('on «%s», with a student chosen, it is enabled and unchecked by default', async (kind) => {
        const wrapper = mountShow();
        await chooseKind(wrapper, kind);
        await chooseStudents(wrapper, [1]);

        expect(box(wrapper).element.disabled).toBe(false);
        expect(box(wrapper).element.checked).toBe(false);
        expect(formOf(wrapper).apply_warning).toBe(false);
        expect(hint(wrapper)).toContain('Nunca é aplicada automaticamente.');
    });

    it('is disabled, with the reason, for the whole class', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');

        expect(box(wrapper).element.disabled).toBe(true);
        expect(hint(wrapper)).toContain('Aplica-se a um aluno');
    });

    it('is disabled while «Alunos» has nobody selected', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');
        await chooseStudents(wrapper, []);

        expect(box(wrapper).element.disabled).toBe(true);
        expect(hint(wrapper)).toContain('Selecione pelo menos um aluno.');
    });

    it('is shown disabled on «Equipamento indisponível», «Não imputável ao aluno.»', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'equipment_unavailable');
        await chooseStudents(wrapper, [1]);

        expect(box(wrapper).element.disabled).toBe(true);
        expect(hint(wrapper)).toBe('Não imputável ao aluno.');
    });

    it('is not shown on «TPC» when creating — the class grid registers homework', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'homework');

        expect(wrapper.find('[data-test="apply-warning"]').exists()).toBe(false);
    });

    it('is not shown when editing a record', async () => {
        const record = {
            ulid: 'R1', kind: 'lateness', kind_label: 'Atraso', enrollment_id: 1, domain_id: null, disciplinary_severity: null, disciplinary_severity_label: null,
            homework_status: null, participation_level: null, activity_evaluation: null, activity_include_in_report: null, detail_label: null,
            description: '', student: 'Maria Silva', domain: null, occurred_at: '2026-12-09T10:00:00+00:00', warning_eligible: true, consequence: null,
        };
        const wrapper = mountShow({ records: [record], editingRecord: record });
        await nextTick();

        expect(formOf(wrapper).kind).toBe('lateness');
        expect(wrapper.find('[data-test="apply-warning"]').exists()).toBe(false);
    });

    it('sends apply_warning when checked, and says one warning goes to each student', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'missing_material');
        await chooseStudents(wrapper, [1, 2]);
        await box(wrapper).setValue(true);

        expect(hint(wrapper)).toContain('a cada aluno selecionado (2)');

        await wrapper.find('form').trigger('submit');

        const sent = formOf(wrapper).post.mock.results[0].value as FormLike;
        expect(sent.apply_warning).toBe(true);
        expect(sent.enrollment_ids).toEqual([1, 2]);
    });

    it('sends apply_warning false when left unchecked', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');
        await chooseStudents(wrapper, [1]);
        await wrapper.find('form').trigger('submit');

        expect((formOf(wrapper).post.mock.results[0].value as FormLike).apply_warning).toBe(false);
    });

    it('unchecks itself when the kind changes', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');
        await chooseStudents(wrapper, [1]);
        await box(wrapper).setValue(true);

        await chooseKind(wrapper, 'missing_material');

        expect(formOf(wrapper).apply_warning).toBe(false);
        expect(box(wrapper).element.checked).toBe(false);
    });

    it('unchecks itself when the students change', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');
        await chooseStudents(wrapper, [1]);
        await box(wrapper).setValue(true);

        await wrapper.find('input[type="checkbox"][value="2"]').setValue(true);

        expect(formOf(wrapper).apply_warning).toBe(false);
    });

    it('unchecks itself after saving', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');
        await chooseStudents(wrapper, [1]);
        await box(wrapper).setValue(true);
        await wrapper.find('form').trigger('submit');

        const options = formOf(wrapper).post.mock.calls[0][1] as { onSuccess: () => void };
        options.onSuccess();
        await nextTick();

        expect(formOf(wrapper).apply_warning).toBe(false);
    });
});

function row(overrides: Record<string, unknown>) {
    return {
        ulid: 'R1', kind: 'lateness', kind_label: 'Atraso', enrollment_id: 1, domain_id: null, disciplinary_severity: null, disciplinary_severity_label: null,
        homework_status: null, participation_level: null, activity_evaluation: null, activity_include_in_report: null, detail_label: null,
        description: '', student: 'Maria Silva', domain: null, occurred_at: '2026-12-09T10:00:00+00:00', warning_eligible: true, consequence: null,
        ...overrides,
    };
}

function warningRow(facts: { ulid: string; kind: string; kind_label: string; occurred_at: string }[], overrides: Record<string, unknown> = {}) {
    return row({
        ulid: 'W1', kind: 'incident', kind_label: 'Ocorrência disciplinar', disciplinary_severity: 'g2', disciplinary_severity_label: 'Advertência (G2)',
        warning_eligible: false, occurred_at: '2026-12-18T10:00:00+00:00', consequence: { role: 'warning', facts }, ...overrides,
    });
}

const FACTS = [
    { ulid: 'F1', kind: 'missing_material', kind_label: 'Falta de material', occurred_at: '2026-12-09T10:00:00+00:00' },
    { ulid: 'F2', kind: 'missing_material', kind_label: 'Falta de material', occurred_at: '2026-12-14T10:00:00+00:00' },
];

describe('records Show — advertência e factos na lista', () => {
    it('a standalone fact shows nothing about warnings', () => {
        const wrapper = mountShow({ records: [row({})] });

        expect(wrapper.find('[data-test="record-linked-warning"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="record-warning-facts"]').exists()).toBe(false);
    });

    it('a linked fact says so and jumps to the warning when it is in the list', async () => {
        const wrapper = mountShow({ records: [warningRow(FACTS), row({ ulid: 'F1', consequence: { role: 'fact', warning_ulid: 'W1' } })] });
        const line = wrapper.find('[data-test="record-linked-warning"]');

        expect(line.text()).toContain('Associado a uma advertência');

        const target = document.getElementById('record-W1')!;
        await line.find('button').trigger('click');
        expect(document.activeElement).toBe(target);
    });

    it('a linked fact whose warning is not listed shows the line as text', () => {
        const wrapper = mountShow({ records: [row({ ulid: 'F1', consequence: { role: 'fact', warning_ulid: 'W-older' } })] });
        const line = wrapper.find('[data-test="record-linked-warning"]');

        expect(line.text()).toContain('Associado a uma advertência');
        expect(line.findAll('button').map((button) => button.text())).toEqual(['Retirar']);
    });

    it('a warning lists the facts that motivated it, each with «Retirar»', () => {
        const wrapper = mountShow({ records: [warningRow(FACTS)] });

        expect(wrapper.find('[data-test="record-motivated-by"]').text()).toMatch(/^Motivada por: 2 registos — Falta de material \(.+, .+\)$/);
        expect(wrapper.find('[data-unlink="F1"]').exists()).toBe(true);
        expect(wrapper.find('[data-unlink="F2"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="record-warning-standalone"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="record-link-facts"]').text()).toBe('Associar a registos anteriores');
    });

    it('«Retirar» asks first and then deletes only the link', async () => {
        const wrapper = mountShow({ records: [warningRow(FACTS)] });
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);

        await wrapper.find('[data-unlink="F2"]').trigger('click');
        expect(confirm).toHaveBeenCalledWith('Retirar este registo da advertência? Os dois registos mantêm-se.');
        expect(router.delete).not.toHaveBeenCalled();

        confirm.mockReturnValue(true);
        await wrapper.find('[data-unlink="F2"]').trigger('click');
        expect(router.delete).toHaveBeenCalledWith('/records/W1/advertencia/factos/F2', expect.objectContaining({ preserveScroll: true }));
    });

    it('a warning without facts says so and offers to link earlier records', async () => {
        const wrapper = mountShow({ records: [warningRow([])] });

        expect(wrapper.find('[data-test="record-warning-standalone"]').text()).toBe('Advertência sem registos associados');
        expect(wrapper.find('[data-test="warning-facts-dialog-stub"]').exists()).toBe(false);

        await wrapper.find('[data-test="record-link-facts"]').trigger('click');

        expect(wrapper.find('[data-test="warning-facts-dialog-stub"]').text()).toBe('W1');
    });

    it('D-7: com os nomes ocultos, nem o botão nem o diálogo de associar dizem o nome do aluno', async () => {
        const row = warningRow([]);
        const wrapper = mountShow({ records: [row] });
        const link = wrapper.get('[data-test="record-link-facts"]');

        expect(link.attributes('aria-label')).toBe('Associar a advertência de um aluno a registos anteriores');
        // A lista de registos não nomeia ninguém (o formulário de registar tem a sua própria lista de alunos).
        expect(wrapper.get('ul.space-y-2').html()).not.toContain(String(row.student));

        await link.trigger('click');
        expect(wrapper.get('[data-test="warning-facts-dialog-stub"]').attributes('data-student')).toBe('');

        await wrapper.get('[data-test="names-toggle"]').trigger('click');
        expect(wrapper.get('[data-test="record-link-facts"]').attributes('aria-label')).toBe(`Associar a advertência de ${row.student} a registos anteriores`);
        expect(wrapper.get('[data-test="warning-facts-dialog-stub"]').attributes('data-student')).toBe(String(row.student));
    });

    it('a whole-class G2 cannot be linked (there is no student)', () => {
        const wrapper = mountShow({ records: [warningRow([], { enrollment_id: null, student: null })] });

        expect(wrapper.find('[data-test="record-warning-standalone"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="record-link-facts"]').exists()).toBe(false);
    });
});
