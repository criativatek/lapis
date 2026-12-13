/**
 * Contributo 3 (2026-12-13) na página das Estratégias e Medidas: as entradas
 * escolhidas pelo nome seguem no pedido como as outras escolhas, a lista mostra a
 * medida legal (grupo · designação · referência) à parte da concretização para o
 * aluno, e a escolha manual da adaptação tem os atalhos e os grupos do servidor.
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Show from './Show.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: vi.fn(), patch: vi.fn(), post: vi.fn(), delete: vi.fn(), on: vi.fn(() => vi.fn()) },
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            transform() {
                return form;
            },
            reset: vi.fn(),
            defaults: vi.fn(),
            clearErrors: vi.fn(),
            put: vi.fn(),
            post: vi.fn(),
        });
        mocks.forms.push(form);

        return form;
    },
}));

const ASSESSMENT = 'Adaptações ao processo de avaliação — artigo 28.º';

const TYPES = [
    {
        value: 'extra_time',
        kind: 'type',
        label: 'Tempo suplementar em situação de avaliação',
        context: 'evaluation',
        context_label: 'Avaliação',
        requires_description: false,
        family: 'evaluation_adaptation',
        legal_mapping: { mode: 'evaluation_only' as const, level: null, level_label: null, measure: null, measure_label: null, evaluation_adaptation: 'extra_time', evaluation_adaptation_label: 'Tempo suplementar' },
        group: 'assessment',
        group_label: ASSESSMENT,
        group_order: 3,
        legal_label: 'Tempo suplementar para realização da prova',
        short_citation: 'art. 28.º, n.º 2, al. e)',
        references: [{ article: '28', number: '2', subparagraph: 'e' }],
        shortcut: 1,
    },
    {
        value: 'other',
        kind: 'type',
        label: 'Outro',
        context: 'other',
        context_label: 'Outro',
        requires_description: true,
        legal_mapping: null,
        group: 'other',
        group_label: 'Outras acomodações e estratégias pedagógicas',
        group_order: 4,
    },
];

const ENTRIES = [
    {
        value: 'measure:subject_by_subject_year_attendance',
        kind: 'measure',
        label: 'Frequência do ano de escolaridade por disciplinas',
        context: 'learning',
        context_label: 'Aprendizagem',
        requires_description: false,
        family: 'support_measure',
        legal_mapping: { mode: 'direct' as const, level: 'additional', level_label: 'Medida adicional', measure: 'subject_by_subject_year_attendance', measure_label: 'Frequência do ano de escolaridade por disciplinas', evaluation_adaptation: null, evaluation_adaptation_label: null },
        group: 'additional',
        group_label: 'Medidas adicionais — artigo 10.º',
        group_order: 2,
        legal_label: 'Frequência do ano de escolaridade por disciplinas',
        short_citation: 'art. 10.º, n.º 4, al. a)',
        references: [{ article: '10', number: '4', subparagraph: 'a' }],
        shortcut: null,
    },
];

function props(overrides: Record<string, unknown> = {}) {
    return {
        schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
        enrollments: [{ id: 1, name: 'Ana Martins' }],
        activeEnrollmentIds: [1],
        domains: [],
        periods: [],
        types: TYPES,
        catalogueEntries: ENTRIES,
        contexts: [],
        domainRelations: [{ value: 'none', label: 'Sem domínio específico' }],
        targetTypes: [{ value: 'student', label: 'Aluno' }],
        supportMeasureLevels: [
            { value: 'additional', label: 'Medida adicional', group_label: 'Medidas adicionais — artigo 10.º', measures: [{ value: 'subject_by_subject_year_attendance', label: 'Frequência do ano de escolaridade por disciplinas', short_citation: 'art. 10.º, n.º 4, al. a)' }] },
        ],
        evaluationAdaptations: [
            { value: 'extra_time', label: 'Tempo suplementar para realização da prova', group: 'assessment', group_label: ASSESSMENT, short_citation: 'art. 28.º, n.º 2, al. e)', shortcut: 1 },
            { value: 'separate_room', label: 'Utilização de sala separada', group: 'assessment', group_label: ASSESSMENT, short_citation: 'art. 28.º, n.º 2, al. h)', shortcut: 3 },
            { value: 'direct_answer_questions', label: 'Questões de resposta direta', group: 'other', group_label: 'Outras acomodações e estratégias pedagógicas', short_citation: null, shortcut: null },
        ],
        effectivenessOptions: [],
        implementationOptions: [],
        adequacyOptions: [],
        decisionOptions: [],
        statusOptions: [{ value: 'new', label: 'Planeada' }],
        purposeOptions: [],
        library: { difficulties: [], strategies: {} },
        filters: {},
        interventions: [],
        bulkStatus: {
            new: { from: 'new', to: 'in_progress', measures: 0, enrollment_ids: [] },
            in_progress: { from: 'in_progress', to: 'concluded', measures: 0, enrollment_ids: [] },
        },
        prefill: null,
        backTo: { label: 'Voltar', href: '/interventions' },
        ...overrides,
    };
}

const wrappers: VueWrapper[] = [];

function render(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(Show, { props: props(overrides) as never });
    wrappers.push(wrapper);

    return wrapper;
}

beforeEach(() => {
    mocks.forms.length = 0;
});

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('Estratégias e Medidas — medidas pela lei', () => {
    it('offers the entries beside the types, and chooses one by name', async () => {
        const wrapper = render();
        const form = mocks.forms[0];
        form.intervention_types = [];
        await wrapper.vm.$nextTick();

        await wrapper.find('input[value="measure:subject_by_subject_year_attendance"]').trigger('change');

        expect(form.intervention_types).toEqual(['measure:subject_by_subject_year_attendance']);
        expect(wrapper.text()).toContain('Medidas adicionais — artigo 10.º · art. 10.º, n.º 4, al. a)');
    });

    it('the shortcut selects the catalogue type, not a copy of it', async () => {
        const wrapper = render();
        const form = mocks.forms[0];
        form.intervention_types = [];
        await wrapper.vm.$nextTick();

        await wrapper.find('[data-shortcut="extra_time"]').trigger('click');

        expect(form.intervention_types).toEqual(['extra_time']);
        expect((wrapper.find('input[value="extra_time"]').element as HTMLInputElement).checked).toBe(true);
    });

    it('shows each recorded measure by group, designation and reference, apart from the concretisation', () => {
        const wrapper = render({
            interventions: [
                {
                    ulid: 'int-1', created_batch_ulid: null, origin_label: null, title: 'Realização de prova em sala à parte', description: null,
                    motive_code: null, motive: null, strategy_code: null, strategy: null, objective: 'Reduzir distrações nos testes',
                    review_on: null, needs_review: false, purpose: null, purpose_label: null, frequency: null, tracking_indicator: null,
                    effectiveness: null, effectiveness_label: null, effectiveness_short: null, last_followup_on: null, followup_count: 0,
                    intervention_type_label: 'Realização de prova em sala à parte', intervention_type: 'separate_room_assessment',
                    context: 'evaluation', context_label: 'Avaliação', target_type: 'student', target_label: 'Ana Martins',
                    target_enrollment_ulid: null, participant_ids: [1], domain_relation: 'none', domain_id: null, domain: null, domain_label: null,
                    status: 'new', status_label: 'Planeada', is_closed: false, creator_name: null, started_on: '2026-12-10',
                    legal_framework_wording: 'DL 54/2018, na redação do DL 62/2023', expected_end_on: null, validity_ended: false,
                    concluded_on: null, available_for_reports: true,
                    legal_framing: { level: null, level_label: null, measure: null, measure_label: null, evaluation_adaptation: 'separate_room', evaluation_adaptation_label: 'Utilização de sala separada', source: 'system_direct', source_label: 'Automático' },
                    support_measures: [],
                    legal_references: [{ kind: 'adaptation', group: 'assessment', group_label: ASSESSMENT, label: 'Utilização de sala separada', level_label: null, reference: 'art. 28.º, n.º 2, al. h)', wording: 'DL 54/2018, na redação do DL 62/2023' }],
                    reviews: [],
                },
            ],
        });

        const block = wrapper.find('[data-testid="legal-references"]');
        expect(block.text()).toContain(ASSESSMENT);
        expect(block.text()).toContain('Utilização de sala separada');
        expect(block.text()).toContain('art. 28.º, n.º 2, al. h)');
        expect(block.text()).not.toContain('Reduzir distrações');
        expect(wrapper.find('[data-testid="concretisation-heading"]').text()).toBe('Concretização para o aluno');
    });
});
