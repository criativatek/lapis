import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Wizard from './Wizard.vue';

const inertia = vi.hoisted(() => ({
    page: { props: { errors: {} as Record<string, string> } },
    router: { post: vi.fn(), patch: vi.fn(), get: vi.fn(), delete: vi.fn() },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: inertia.router,
    usePage: () => inertia.page,
    useForm: <T extends object>(data: T) => reactive({ ...data, errors: {}, processing: false, patch: vi.fn(), post: vi.fn() }),
}));

const blocked = [
    {
        source_key: 'student:2',
        enrollment_id: 12,
        class_number: 2,
        display_name: 'Bruno Teste',
        reason: 'no_exit_date' as const,
        message: 'Sem data de saída registada: indique-a na página da turma, ou dê uma autorização excecional, para lançar avaliações a este aluno.',
    },
    {
        source_key: 'student:3',
        enrollment_id: 13,
        class_number: 3,
        display_name: 'Carla Teste',
        reason: 'applied_after_exit' as const,
        message: 'Este elemento foi aplicado depois da saída do aluno (02/11/2026): exige uma autorização excecional.',
    },
];

function mountWizard(blockedStudents: typeof blocked | undefined, canConfirm = true) {
    return mount(Wizard, {
        props: {
            correctionImport: {
                ulid: 'import-1',
                status: 'ready',
                statusLabel: 'Pronta',
                originalFilename: 'plickers.csv',
                class: { id: 1, label: '7.º A' },
            },
            preview: {
                source: 'plickers',
                source_label: 'Plickers',
                source_states_participation: true,
                source_result_label: 'Resultado',
                source_needs_describing: false,
                suggested_title: 'Teste',
                mode: 'create_new',
                result_mode: 'per_question',
                instrument_id: null,
                instrument_attributes: { title: 'Teste', applied_on: '2026-11-10' },
                overall_domains: [],
                groups: [],
                reconciliation: { applicable: false },
                overall_item_id: null,
                items: [],
                students: [],
                counts: { students_in_file: 3, questions: 0, left_out: blockedStudents?.length ?? 0, to_import: 3 - (blockedStudents?.length ?? 0) },
                issues: [],
                can_confirm: canConfirm,
                blocked_students: blockedStudents,
                eligible_instruments: [],
            },
            conflicts: [],
            duplicateOfEarlierImport: false,
            catalogue: { instrument_types: [], domains: [], periods: [] },
            tabular: null,
        },
    });
}

async function openReview(wrapper: ReturnType<typeof mountWizard>) {
    const stepButtons = wrapper.findAll('button').filter((button) => button.text().includes('Rever e importar'));
    await stepButtons[0].trigger('click');
}

const confirmButton = (wrapper: ReturnType<typeof mountWizard>) =>
    wrapper.findAll('button').find((button) => button.text() === 'Confirmar importação')!;

beforeEach(() => {
    vi.clearAllMocks();
    inertia.page.props.errors = {};
});

describe('imports/correction/Wizard — rows of students who no longer attend (E09)', () => {
    it('lists each blocked row with its reason, apart from the rest', async () => {
        const wrapper = mountWizard(blocked);
        await openReview(wrapper);

        const rows = wrapper.findAll('[data-testid="blocked-student"]');
        expect(wrapper.get('[data-testid="blocked-students"]').text()).toContain('2 linhas não podem ser importadas');
        expect(rows).toHaveLength(2);
        expect(rows[0].text()).toContain('Bruno Teste');
        expect(rows[0].text()).toContain('Sem data de saída registada');
        expect(rows[1].text()).toContain('Carla Teste');
        expect(rows[1].text()).toContain('aplicado depois da saída do aluno (02/11/2026)');
    });

    it('keeps «Confirmar importação» disabled until the express confirmation is ticked, and sends it explicitly', async () => {
        const wrapper = mountWizard(blocked);
        await openReview(wrapper);

        expect(confirmButton(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.get('[data-testid="skip-blocked-students"]').setValue(true);
        expect(confirmButton(wrapper).attributes('disabled')).toBeUndefined();

        await confirmButton(wrapper).trigger('click');

        expect(inertia.router.post).toHaveBeenCalledWith('/imports/correction/import-1/confirm', { skip_blocked_students: true });
    });

    it('sends nothing extra when there are no blocked rows, and shows no block', async () => {
        const wrapper = mountWizard([]);
        await openReview(wrapper);

        expect(wrapper.find('[data-testid="blocked-students"]').exists()).toBe(false);
        expect(confirmButton(wrapper).attributes('disabled')).toBeUndefined();

        await confirmButton(wrapper).trigger('click');

        expect(inertia.router.post).toHaveBeenCalledWith('/imports/correction/import-1/confirm', {});
    });

    it('shows the server refusal naming how many rows are blocked', async () => {
        inertia.page.props.errors = { skip_blocked_students: '2 linhas não podem ser importadas porque os alunos já não frequentam a turma.' };

        const wrapper = mountWizard(blocked);
        await openReview(wrapper);

        expect(wrapper.get('[data-testid="skip-blocked-error"]').text()).toContain('2 linhas não podem ser importadas');
    });
    it('tells identified, imported and excluded apart, and they add up', async () => {
        const wrapper = mountWizard(blocked);
        await openReview(wrapper);

        const identified = Number(wrapper.get('[data-testid="count-identified"]').text());
        const imported = Number(wrapper.get('[data-testid="count-imported"]').text());
        const excluded = Number(wrapper.get('[data-testid="count-excluded"]').text());

        expect([identified, imported, excluded]).toEqual([3, 1, 2]);
        expect(imported + excluded).toBe(identified);
    });

    it('shows only the identified total when nobody is left out', async () => {
        const wrapper = mountWizard([]);
        await openReview(wrapper);

        expect(wrapper.get('[data-testid="count-identified"]').text()).toBe('3');
        expect(wrapper.find('[data-testid="count-excluded"]').exists()).toBe(false);
    });
});
