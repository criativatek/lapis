import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Show from './Show.vue';

type MockForm = Record<string, unknown>;

const mocks = vi.hoisted(() => ({
    forms: [] as MockForm[],
    get: vi.fn(),
    patch: vi.fn(),
    post: vi.fn<(url: string, data: unknown, options?: { onFinish?: () => void }) => void>(),
    on: vi.fn<(event: string, handler: (event: Event) => void) => () => void>(() => vi.fn()),
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: mocks.get, patch: mocks.patch, post: mocks.post, delete: vi.fn(), on: mocks.on },
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            transform(callback: (data: Record<string, unknown>) => Record<string, unknown>) {
                (form as { __transform?: unknown }).__transform = callback;

                return form;
            },
            reset: vi.fn(),
            defaults: vi.fn(),
            clearErrors: vi.fn(),
            put: vi.fn(),
            post: vi.fn(),
        }) as MockForm;

        mocks.forms.push(form);

        return form;
    },
}));

/** O formulário principal é o primeiro que a página cria. */
function mainForm(): MockForm {
    return mocks.forms[0];
}

/** O payload tal como seguiria para o servidor, depois do `transform`. */
function payloadOf(form: MockForm): Record<string, unknown> {
    const transform = (form as { __transform?: (data: Record<string, unknown>) => Record<string, unknown> }).__transform;

    expect(transform).toBeTypeOf('function');

    return transform!({ ...(form as Record<string, unknown>) });
}

const TYPES = [
    {
        value: 'pedagogical_differentiation',
        label: 'Diferenciação pedagógica',
        context: 'learning',
        context_label: 'Aprendizagem',
        requires_description: false,
        legal_mapping: {
            mode: 'direct' as const,
            level: 'universal',
            level_label: 'Medida universal',
            measure: 'pedagogical_differentiation',
            measure_label: 'Diferenciação pedagógica',
            evaluation_adaptation: null,
            evaluation_adaptation_label: null,
        },
    },
    {
        value: 'tutorial_support',
        label: 'Apoio tutorial',
        context: 'learning',
        context_label: 'Aprendizagem',
        requires_description: false,
        legal_mapping: {
            mode: 'direct' as const,
            level: 'selective',
            level_label: 'Medida seletiva',
            measure: 'tutorial_support',
            measure_label: 'Apoio tutorial',
            evaluation_adaptation: null,
            evaluation_adaptation_label: null,
        },
    },
    {
        value: 'other',
        label: 'Outro',
        context: 'other',
        context_label: 'Outro',
        requires_description: true,
        legal_mapping: null,
    },
];

function props(overrides: Record<string, unknown> = {}) {
    return {
        schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
        enrollments: [
            { id: 1, name: 'Ana Martins' },
            { id: 2, name: 'Bruno Costa' },
        ],
        activeEnrollmentIds: [1, 2],
        domains: [{ id: 10, name: 'Leitura' }],
        periods: [{ id: 1, label: '1.º período' }],
        types: TYPES,
        contexts: [{ value: 'learning', label: 'Aprendizagem' }],
        domainRelations: [
            { value: 'none', label: 'Sem domínio específico' },
            { value: 'specific', label: 'Um domínio específico' },
        ],
        targetTypes: [
            { value: 'student', label: 'Aluno' },
            { value: 'group', label: 'Grupo' },
            { value: 'class', label: 'Turma' },
        ],
        supportMeasureLevels: [
            { value: 'universal', label: 'Medida universal', measures: [{ value: 'pedagogical_differentiation', label: 'Diferenciação pedagógica' }] },
            { value: 'selective', label: 'Medida seletiva', measures: [{ value: 'tutorial_support', label: 'Apoio tutorial' }] },
        ],
        evaluationAdaptations: [{ value: 'extra_time', label: 'Tempo suplementar' }],
        effectivenessOptions: [{ value: 'effective', label: 'Evolução favorável observada', short_label: 'Evolução favorável' }],
        implementationOptions: [
            { value: 'as_planned', label: 'Como previsto' },
            { value: 'undetermined', label: 'Ainda não é possível dizer' },
        ],
        adequacyOptions: [{ value: 'adequate', label: 'Continua adequada às necessidades' }],
        decisionOptions: [
            { value: 'maintain', label: 'Manter', requires_grounds: false },
            { value: 'cease', label: 'Cessar', requires_grounds: true },
        ],
        statusOptions: [
            { value: 'new', label: 'Planeada' },
            { value: 'in_progress', label: 'Em curso' },
        ],
        purposeOptions: [
            { value: 'recovery', label: 'Recuperação', description: 'Repor uma aprendizagem em falta.' },
            { value: 'consolidation', label: 'Consolidação', description: 'Manter e reforçar.' },
        ],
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

function intervention(overrides: Record<string, unknown> = {}) {
    return {
        ulid: 'int-1',
        created_batch_ulid: null,
        origin_label: null,
        title: 'Apoio tutorial',
        description: null,
        motive_code: null,
        motive: 'Dificuldade na planificação',
        strategy_code: null,
        strategy: 'Guião de planificação',
        objective: 'Melhorar a estruturação do texto',
        review_on: '2026-11-15',
        needs_review: false,
        purpose: 'recovery',
        purpose_label: 'Recuperação',
        frequency: '2x por semana',
        tracking_indicator: 'n.º de textos planificados',
        effectiveness: null,
        effectiveness_label: null,
        effectiveness_short: null,
        last_followup_on: null,
        followup_count: 0,
        intervention_type_label: 'Apoio tutorial',
        intervention_type: 'tutorial_support',
        context: 'learning',
        context_label: 'Aprendizagem',
        target_type: 'student',
        target_label: 'Ana Martins',
        target_enrollment_ulid: 'enr-1',
        participant_ids: [1],
        domain_relation: 'none',
        domain_id: null,
        domain: null,
        domain_label: null,
        status: 'new',
        status_label: 'Planeada',
        is_closed: false,
        creator_name: 'Ana Martins',
        started_on: '2026-09-01',
        expected_end_on: null,
        validity_ended: false,
        concluded_on: null,
        available_for_reports: true,
        legal_framing: {
            level: 'selective',
            level_label: 'Medida seletiva',
            measure: 'tutorial_support',
            measure_label: 'Apoio tutorial',
            evaluation_adaptation: null,
            evaluation_adaptation_label: null,
            source: 'system_direct',
            source_label: 'Automático',
        },
        support_measures: [{ ulid: 'sm-1', level: 'selective', level_label: 'Medida seletiva', code: 'tutorial_support', code_label: 'Apoio tutorial', source: 'system_direct' }],
        reviews: [],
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
    mocks.get.mockClear();
    mocks.patch.mockClear();
    mocks.post.mockReset();
    mocks.on.mockClear();
});

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

/**
 * A ESTRATÉGIA QUE NASCE DE UMA LEITURA (E17): o formulário abre sem enquadramento legal, diz de que
 * leitura nasce, envia só as chaves e deixa retirar a ligação. Sem leitura, o pedido é o de sempre.
 */
const KEYS = { leitura: 'period:p1', criterio: 'below_positive', dominio: null };

const PREFILL = {
    target_type: 'group',
    enrollment_ids: [1, 2],
    name: null,
    domain_relation: 'none',
    domain_id: null,
    legal_framing: 'none',
    reading_anchor: KEYS,
    reading_summary: { source: 'Período «1.º Semestre», com os dados de hoje', domain: 'Resultado global', criterion_label: 'Abaixo do nível positivo', date: '2026-12-16' },
};

async function submittedBy(wrapper: VueWrapper): Promise<Record<string, unknown>> {
    await wrapper.find('form').trigger('submit');

    return payloadOf(mainForm());
}

describe('Estratégias e Medidas — nasce de uma leitura', () => {
    it('says where it comes from, frames nothing and sends only the keys', async () => {
        const wrapper = render({ prefill: PREFILL });
        const notice = wrapper.find('[data-testid="reading-origin"]').text();

        expect(notice).toContain('Nasce desta leitura');
        expect(notice).toContain('1.º Semestre');
        expect(notice).toContain('Resultado global');
        expect(notice).toContain('Abaixo do nível positivo');
        expect(notice).toContain('16/12/2026');
        expect(mainForm().legal_framing).toBe('none');
        expect(wrapper.find('[data-testid="no-framing-notice"]').exists()).toBe(true);
        expect(wrapper.text()).not.toContain('Enquadramento sugerido pelo sistema');

        const payload = await submittedBy(wrapper);

        expect(payload.reading_anchor).toEqual(KEYS);
        expect(payload.legal_framing).toBe('none');
    });

    it('lets the teacher remove the link before saving', async () => {
        const wrapper = render({ prefill: PREFILL });

        await wrapper.find('[data-testid="remove-reading"]').trigger('click');

        expect(wrapper.find('[data-testid="reading-origin"]').exists()).toBe(false);
        expect(await submittedBy(wrapper)).not.toHaveProperty('reading_anchor');
    });

    it('keeps no framing for several strategies, until the teacher asks for the suggestion', async () => {
        const wrapper = render({ prefill: PREFILL });
        mainForm().intervention_types = ['pedagogical_differentiation', 'tutorial_support'];
        await wrapper.vm.$nextTick();

        expect(mainForm().legal_framing).toBe('none');

        await wrapper.find('[data-testid="no-framing-notice"] button').trigger('click');

        expect(mainForm().legal_framing).toBe('auto');
    });

    it('leaves the usual form as it was without a reading', async () => {
        const wrapper = render();

        expect(wrapper.find('[data-testid="reading-origin"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="no-framing-notice"]').exists()).toBe(false);
        expect(mainForm().legal_framing).toBe('auto');
        expect(await submittedBy(wrapper)).not.toHaveProperty('reading_anchor');
    });

    it('shows on an existing measure what was seen when it was decided', () => {
        const anchor = {
            source_kind: 'live', source_label: 'Período lido com os dados de hoje', point_label: '1.º Semestre', moment_reference_date: null,
            read_on: '2026-12-16', domain: null, criterion: 'free_selection', criterion_label: 'Escolha livre', reads_values: true,
            values: [{ enrollment_id: 1, has_value: false, value: null, band_label: null }], warning: 'Não é uma medida de eficácia.',
        };
        const wrapper = render({ interventions: [intervention({ reading_anchor: anchor }), intervention({ ulid: 'int-2' })] });
        const blocks = wrapper.findAll('[data-testid="reading-anchor"]');

        expect(blocks).toHaveLength(1);
        expect(blocks[0].text()).toContain('Ana Martins');
        expect(blocks[0].text()).toContain('sem dados');
    });
});

/** E17, P3 e P5: o antes e depois só onde o servidor o oferece; o registado ao lado da revisão. */
describe('Estratégias e Medidas — antes e depois, e ao lado da revisão', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('offers the comparison only where the server does, and reads nothing before it is opened', () => {
        vi.stubGlobal('fetch', vi.fn());
        const wrapper = render({
            interventions: [intervention({ comparison_href: '/interventions/int-1/antes-e-depois' }), intervention({ ulid: 'int-2', comparison_href: null })],
        });

        expect(wrapper.findAll('[data-testid="comparison-disclosure"]')).toHaveLength(1);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('reads what is registered only when a review is opened', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve({ comparison: null, exceptions: [], sessions: [] }) }));
        const wrapper = render({ interventions: [intervention({ review_context_href: '/interventions/int-1/apoio-revisao' })] });

        expect(fetch).not.toHaveBeenCalled();

        await wrapper.findAll('button').find((button) => button.text() === '+ Acompanhamento')!.trigger('click');

        expect(fetch).toHaveBeenCalledOnce();
    });
});
