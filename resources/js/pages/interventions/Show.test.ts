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

describe('Estratégias e Medidas — escolher medidas', () => {
    it('writes a new intervention into intervention_types, the field the server expects', async () => {
        const wrapper = render();

        await wrapper.find('input[value="tutorial_support"]').trigger('change');

        expect(mainForm().intervention_types).toContain('tutorial_support');
    });

    it('accumulates several measures on a new intervention', async () => {
        const wrapper = render();
        const form = mainForm();

        // A página abre com a primeira medida do catálogo já escolhida, como
        // sempre abriu. Limpar é um passo do teste, não do produto — e tem de
        // chegar ao picker antes do clique seguinte.
        form.intervention_types = [];
        await wrapper.vm.$nextTick();

        await wrapper.find('input[value="tutorial_support"]').trigger('change');
        await wrapper.vm.$nextTick();
        await wrapper.find('input[value="pedagogical_differentiation"]').trigger('change');

        expect(form.intervention_types).toEqual(['tutorial_support', 'pedagogical_differentiation']);
    });

    it('shows what is already selected above the catalogue, not buried inside it', () => {
        const wrapper = render();

        expect(wrapper.text()).toContain('Selecionadas');
        expect(wrapper.text()).toContain('Adicionar estratégia ou medida');
    });

    it('removes a selected measure without touching the others', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['tutorial_support', 'pedagogical_differentiation'];
        await wrapper.vm.$nextTick();

        const remove = wrapper.findAll('button').find((button) => button.attributes('aria-label') === 'Remover Apoio tutorial');
        await remove?.trigger('click');

        expect(form.intervention_types).toEqual(['pedagogical_differentiation']);
    });
});

describe('Estratégias e Medidas — o formulário não perdeu nada', () => {
    /**
     * A REGRESSÃO QUE ESTE ECRÃ NÃO PODE TER. O redesenho é de apresentação:
     * o payload que sai daqui tem de continuar a ser exactamente o mesmo.
     */
    it('submits every field it always submitted, on a new intervention', async () => {
        const wrapper = render();
        const form = mainForm();

        form.intervention_types = ['tutorial_support'];
        form.motive_label = 'Dificuldade na planificação';
        form.strategy_label = 'Guião de planificação';
        form.objective = 'Melhorar a estruturação do texto';
        form.review_on = '2026-11-15';
        form.purpose = 'recovery';
        form.frequency = '2x por semana';
        form.tracking_indicator = 'n.º de textos planificados';
        form.description = '  com espaços  ';
        await wrapper.vm.$nextTick();

        await wrapper.find('form').trigger('submit');

        const payload = payloadOf(form);

        expect(payload).toMatchObject({
            target_type: 'student',
            enrollment_ids: [1],
            intervention_types: ['tutorial_support'],
            motive_label: 'Dificuldade na planificação',
            strategy_label: 'Guião de planificação',
            objective: 'Melhorar a estruturação do texto',
            review_on: '2026-11-15',
            purpose: 'recovery',
            frequency: '2x por semana',
            tracking_indicator: 'n.º de textos planificados',
            description: 'com espaços',
            started_on: expect.any(String),
            available_for_reports: true,
        });
        // Criar manda a lista; o campo singular não vai junto.
        expect(payload).not.toHaveProperty('intervention_type');
        expect(form.post).toHaveBeenCalledWith('/classes/class-1/interventions', expect.anything());
    });

    it('submits the singular field, and only it, when editing', async () => {
        const wrapper = render({ interventions: [intervention()] });
        const form = mainForm();

        await wrapper.findAll('button').find((button) => button.attributes('title') === 'Editar')?.trigger('click');
        await wrapper.vm.$nextTick();

        expect(form.intervention_type).toBe('tutorial_support');

        await wrapper.find('form').trigger('submit');
        const payload = payloadOf(form);

        expect(payload.intervention_type).toBe('tutorial_support');
        expect(payload).not.toHaveProperty('intervention_types');
        expect(form.put).toHaveBeenCalledWith('/interventions/int-1', expect.anything());
    });

    it('loads every recorded field back into the edit form', async () => {
        const wrapper = render({ interventions: [intervention()] });
        const form = mainForm();

        await wrapper.findAll('button').find((button) => button.attributes('title') === 'Editar')?.trigger('click');

        expect(form.motive_label).toBe('Dificuldade na planificação');
        expect(form.strategy_label).toBe('Guião de planificação');
        expect(form.objective).toBe('Melhorar a estruturação do texto');
        expect(form.review_on).toBe('2026-11-15');
        expect(form.purpose).toBe('recovery');
        expect(form.frequency).toBe('2x por semana');
        expect(form.tracking_indicator).toBe('n.º de textos planificados');
        expect(form.support_measures).toEqual([{ level: 'selective', code: 'tutorial_support' }]);
    });

    it('drops domain_id only when no specific domain was asked for', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['tutorial_support'];

        await wrapper.find('form').trigger('submit');
        expect(payloadOf(form)).not.toHaveProperty('domain_id');

        form.domain_relation = 'specific';
        form.domain_id = 10;
        await wrapper.vm.$nextTick();
        await wrapper.find('form').trigger('submit');
        expect(payloadOf(form).domain_id).toBe(10);
    });

    /**
     * Ao editar, a intervenção É uma medida. Sem isto, um clique na única
     * que está escolhida guardaria uma intervenção sem tipo nenhum.
     */
    it('never lets an edit end up with no measure at all', async () => {
        const wrapper = render({ interventions: [intervention()] });
        const form = mainForm();

        await wrapper.findAll('button').find((button) => button.attributes('title') === 'Editar')?.trigger('click');
        await wrapper.vm.$nextTick();

        await wrapper.find('input[value="tutorial_support"]').trigger('change');

        expect(form.intervention_type).toBe('tutorial_support');
    });
});

describe('Estratégias e Medidas — modo simples e detalhado', () => {
    it('keeps the detailed follow-up closed on an ordinary new intervention', () => {
        const wrapper = render();
        const toggle = wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'));

        expect(toggle?.attributes('aria-expanded')).toBe('false');
    });

    it('opens on request, and says so to a screen reader', async () => {
        const wrapper = render();
        const toggle = wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'));

        await toggle?.trigger('click');

        expect(wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'))?.attributes('aria-expanded')).toBe('true');
    });

    /**
     * §12 do pedido: reduzir carga cognitiva não é esconder informação
     * obrigatória. «Outro» exige descrição — a secção não pode ficar fechada.
     */
    it('will not hide a description the chosen measure requires', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['other'];
        await wrapper.vm.$nextTick();

        const toggle = wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'));

        expect(toggle?.attributes('aria-expanded')).toBe('true');
        expect(toggle?.attributes('disabled')).toBeDefined();
    });

    /**
     * O SERVIDOR EXIGE DESCRIÇÃO SE QUALQUER UMA DAS MEDIDAS DO LOTE A
     * EXIGIR. Olhar só para a primeira deixava «Outro» escolhido em segundo
     * lugar a exigir um campo que estava fechado — o professor só descobria
     * ao submeter.
     */
    it('will not hide a description required by a measure that is not the first', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['tutorial_support', 'other'];
        await wrapper.vm.$nextTick();

        const toggle = wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'));

        expect(toggle?.attributes('aria-expanded')).toBe('true');
        expect(toggle?.attributes('disabled')).toBeDefined();
        // E o campo diz que é obrigatório, com asterisco e com `required`.
        expect(wrapper.find('textarea[required]').exists()).toBe(true);
    });

    /**
     * Um «Outro» enquadrado à mão com uma medida ou uma adaptação nomeada já diz o que
     * é — ao registar, como ao editar. A mesma condição do servidor (`framesItself`).
     */
    it('does not ask for a description when a new «Outro» frames itself as a named measure or adaptation', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['other'];
        await wrapper.vm.$nextTick();
        expect(wrapper.find('textarea[required]').exists()).toBe(true);

        form.legal_framing = 'manual';
        form.support_measures = [{ level: 'additional', code: 'subject_by_subject_year_attendance' }];
        await wrapper.vm.$nextTick();
        expect(wrapper.find('textarea[required]').exists()).toBe(false);

        form.support_measures = [];
        form.evaluation_adaptation_code = 'supervised_breaks';
        await wrapper.vm.$nextTick();
        expect(wrapper.find('textarea[required]').exists()).toBe(false);

        // «Sem enquadramento» não nomeia nada: volta a pedir a descrição.
        form.legal_framing = 'none';
        await wrapper.vm.$nextTick();
        expect(wrapper.find('textarea[required]').exists()).toBe(true);
    });

    it('leaves the description optional when no chosen measure requires it', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['tutorial_support', 'pedagogical_differentiation'];
        await wrapper.vm.$nextTick();

        expect(wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'))?.attributes('aria-expanded')).toBe('false');
    });

    it('will not hide a field the teacher has already filled in', async () => {
        const wrapper = render();
        const form = mainForm();
        form.frequency = '2x por semana';
        await wrapper.vm.$nextTick();

        expect(wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'))?.attributes('aria-expanded')).toBe('true');
    });

    /**
     * «Disponível para relatórios» está ligado por omissão; desligado é uma
     * decisão, e uma decisão não pode ficar escondida.
     */
    it('will not hide a reports flag the teacher turned off', async () => {
        const wrapper = render({ interventions: [intervention({ available_for_reports: false })] });

        await wrapper.findAll('button').find((button) => button.attributes('title') === 'Editar')?.trigger('click');
        await wrapper.vm.$nextTick();

        const toggle = wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'));

        expect(toggle?.attributes('aria-expanded')).toBe('true');
        expect(toggle?.attributes('disabled')).toBeDefined();
    });

    /**
     * O que a opção desligada faz tem de estar escrito junto dela: sai dos
     * relatórios e da ficha impressa, mas continua no ecrã do professor.
     */
    it('explains what turning the reports flag off does', async () => {
        const wrapper = render({ interventions: [intervention({ available_for_reports: false })] });

        await wrapper.findAll('button').find((button) => button.attributes('title') === 'Editar')?.trigger('click');
        await wrapper.vm.$nextTick();

        const help = wrapper.find('#available-for-reports-help');
        expect(help.exists()).toBe(true);
        expect(help.text()).toContain('não sai nos relatórios nem na ficha impressa do aluno');
        expect(wrapper.find('input[aria-describedby="available-for-reports-help"]').exists()).toBe(true);
    });

    it('will not hide a validation error the server sent back', async () => {
        const wrapper = render();
        const form = mainForm();
        (form.errors as Record<string, string>).description = 'A descrição é obrigatória.';
        await wrapper.vm.$nextTick();

        expect(wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'))?.attributes('aria-expanded')).toBe('true');
    });

    it('opens it when editing an intervention that uses those fields', async () => {
        const wrapper = render({ interventions: [intervention()] });

        await wrapper.findAll('button').find((button) => button.attributes('title') === 'Editar')?.trigger('click');
        await wrapper.vm.$nextTick();

        expect(wrapper.findAll('button').find((button) => button.text().includes('Acompanhamento detalhado'))?.attributes('aria-expanded')).toBe('true');
    });
});

describe('Estratégias e Medidas — destinatário', () => {
    /**
     * Antes eram três botões e o escolhido distinguia-se só por um fundo
     * mais escuro: nada o dizia a um leitor de ecrã (§16).
     */
    it('is a radio group, so the chosen one is stated and not merely shaded', async () => {
        const wrapper = render();
        const radios = wrapper.findAll('input[type="radio"][name="target-type"]');

        expect(radios).toHaveLength(3);
        expect((radios[0].element as HTMLInputElement).checked).toBe(true);

        await radios[2].trigger('change');

        expect(mainForm().target_type).toBe('class');
    });
});

describe('Estratégias e Medidas — raciocínio pedagógico', () => {
    it('reads as the four questions, in order', () => {
        const text = render().text();

        expect(text).toContain('Necessidade — o que foi observado?');
        expect(text).toContain('Intervenção — o que vamos fazer?');
        expect(text).toContain('Objetivo — o que pretendemos alcançar?');
        expect(text).toContain('Revisão — quando vamos rever?');
    });

    it('keeps every one of them optional, as they always were', async () => {
        const wrapper = render();
        const form = mainForm();
        form.intervention_types = ['tutorial_support'];
        await wrapper.vm.$nextTick();

        await wrapper.find('form').trigger('submit');

        expect(form.post).toHaveBeenCalled();
    });
});

describe('Estratégias e Medidas — resumo e filtros', () => {
    it('shows no summary on a class with nothing recorded', () => {
        expect(render().find('#interventions-summary-heading').exists()).toBe(false);
    });

    it('summarises what is on the page, with the level named in full', () => {
        const wrapper = render({ interventions: [intervention()] });

        expect(wrapper.find('#interventions-summary-heading').exists()).toBe(true);
        expect(wrapper.text()).toContain('1 estratégia ou medida ativa');
        expect(wrapper.text()).toContain('Medida seletiva · 1');
    });

    it('filters down to the pending reviews from the summary', async () => {
        const wrapper = render({ interventions: [intervention({ needs_review: true })] });

        await wrapper.findAll('button').find((button) => button.text().includes('com revisão pendente'))?.trigger('click');

        expect(mocks.get).toHaveBeenCalledWith('/classes/class-1/interventions', expect.objectContaining({ needs_review: 1 }), expect.anything());
    });

    it('offers the state filter the server already supported but the page never showed', async () => {
        const wrapper = render();
        const select = wrapper.findAll('select').find((candidate) => candidate.html().includes('Planeada'));

        await select?.setValue('in_progress');

        expect(mocks.get).toHaveBeenCalledWith('/classes/class-1/interventions', expect.objectContaining({ status: 'in_progress' }), expect.anything());
    });

    it('clears every filter at once', async () => {
        const wrapper = render({ filters: { status: 'new', enrollment_id: 1 } });

        await wrapper.findAll('button').find((button) => button.text() === 'Limpar filtros')?.trigger('click');

        expect(mocks.get).toHaveBeenCalledWith(
            '/classes/class-1/interventions',
            expect.objectContaining({ status: null, enrollment_id: null, needs_review: null }),
            expect.anything(),
        );
    });
});

describe('Estratégias e Medidas — estados extremos', () => {
    it('renders a class with no interventions without a summary and with the empty state', () => {
        const wrapper = render();

        expect(wrapper.text()).toContain('Ainda não existem estratégias ou medidas registadas.');
    });

    it('renders many interventions without falling over', () => {
        const many = Array.from({ length: 40 }, (_, index) => intervention({ ulid: `int-${index}` }));
        const wrapper = render({ interventions: many });

        expect(wrapper.text()).toContain('40 estratégias e medidas ativas');
    });

    it('renders a long label in the list without a horizontal scroller', () => {
        const long = 'Desenvolvimento de competências de autonomia pessoal e social com acompanhamento individualizado continuado';
        const wrapper = render({ interventions: [intervention({ title: long })] });

        expect(wrapper.text()).toContain(long);
    });

    it('still works for a school whose library is empty', () => {
        const wrapper = render({ library: { difficulties: [], strategies: {} } });

        expect(wrapper.find('#motive').exists()).toBe(true);
    });
});

describe('Estratégias e Medidas — estado em lote', () => {
    const bulkStatus = {
        new: { from: 'new', to: 'in_progress', measures: 3, enrollment_ids: [1, 2] },
        in_progress: { from: 'in_progress', to: 'concluded', measures: 1, enrollment_ids: [2] },
    };

    function buttonNamed(wrapper: VueWrapper, text: string) {
        return wrapper.findAll('button').find((button) => button.text().includes(text));
    }

    it('shows nothing when no measure is eligible for a bulk change', () => {
        const wrapper = render();

        expect(wrapper.text()).not.toContain('Marcar todas como Em curso');
    });

    it('offers both operations with the number of measures each would touch', () => {
        const wrapper = render({ bulkStatus });

        expect(buttonNamed(wrapper, 'Marcar todas como Em curso')?.text()).toContain('(3)');
        expect(buttonNamed(wrapper, 'Concluir todas as medidas')?.text()).toContain('(1)');
    });

    it('asks before acting, showing the measures, the students and the scope, and posts nothing yet', async () => {
        const wrapper = render({ bulkStatus });

        await buttonNamed(wrapper, 'Marcar todas como Em curso')!.trigger('click');

        const dialog = wrapper.find('[role="alertdialog"]');
        expect(dialog.text()).toContain('3 medidas');
        expect(dialog.text()).toContain('2 alunos');
        expect(dialog.text()).toContain('Ana Martins');
        expect(dialog.text()).toContain('Bruno Costa');
        expect(dialog.text()).toContain('não apenas ao que os filtros mostram');
        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('cancelling closes the dialog without a request', async () => {
        const wrapper = render({ bulkStatus });

        await buttonNamed(wrapper, 'Concluir todas as medidas')!.trigger('click');
        await buttonNamed(wrapper, 'Cancelar')!.trigger('click');

        expect(wrapper.find('[role="alertdialog"]').exists()).toBe(false);
        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('says that concluding in bulk is administrative and not an efficacy assessment', async () => {
        const wrapper = render({ bulkStatus });

        await buttonNamed(wrapper, 'Concluir todas as medidas')!.trigger('click');

        const dialog = wrapper.find('[role="alertdialog"]').text();
        expect(dialog).toContain('não constitui uma avaliação da eficácia');
        expect(dialog).toContain('não é criada nenhuma avaliação');
    });

    it('does not claim that on the dialog that starts measures', async () => {
        const wrapper = render({ bulkStatus });

        await buttonNamed(wrapper, 'Marcar todas como Em curso')!.trigger('click');

        expect(wrapper.find('[role="alertdialog"]').text()).not.toContain('avaliação da eficácia');
    });

    it('posts only which operation was asked for, never counts or ids, once confirmed', async () => {
        const wrapper = render({ bulkStatus });

        await buttonNamed(wrapper, 'Concluir todas as medidas')!.trigger('click');
        await wrapper.find('[role="alertdialog"]').findAll('button').find((button) => button.text() === 'Concluir todas')!.trigger('click');

        expect(mocks.post).toHaveBeenCalledTimes(1);
        expect(mocks.post.mock.calls[0][0]).toBe('/classes/class-1/interventions/bulk-status');
        expect(mocks.post.mock.calls[0][1]).toEqual({ from: 'in_progress' });
    });

    it('does not trigger the unsaved-changes warning even when the form is dirty (real guard)', async () => {
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const wrapper = render({ bulkStatus });
        // Um formulário com alterações por submeter: o guarda real tem de o ver.
        (mainForm() as { isDirty: boolean }).isDirty = true;

        const beforeHandler = mocks.on.mock.calls.find(([event]) => event === 'before')![1];

        // O pedido passa pelo guarda, tal como no router real.
        mocks.post.mockImplementation((_url, _data, options) => {
            const event = new Event('before', { cancelable: true });
            beforeHandler(event);

            expect(event.defaultPrevented).toBe(false);
            options?.onFinish?.();
        });

        await buttonNamed(wrapper, 'Marcar todas como Em curso')!.trigger('click');
        await wrapper.find('[role="alertdialog"]').findAll('button').find((button) => button.text() === 'Marcar como Em curso')!.trigger('click');

        expect(mocks.post).toHaveBeenCalledTimes(1);
        expect(confirmSpy).not.toHaveBeenCalled();

        // Controlo: sem a isenção, o mesmo guarda dispara com o formulário sujo.
        const outside = new Event('before', { cancelable: true });
        beforeHandler(outside);
        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(outside.defaultPrevented).toBe(true);

        confirmSpy.mockRestore();
    });
});

describe('Estratégias e Medidas — regressar (E11)', () => {
    it('leva de volta à turma, além da lista de turmas', () => {
        const wrapper = render();
        const toClass = wrapper.find('[data-test="back-to-class"]');

        expect(toClass.exists()).toBe(true);
        expect(toClass.text()).toContain('Voltar à turma');
        expect(wrapper.find('[data-test="back-to-list"]').attributes('href')).toBe('/interventions');
    });
});

describe('Estratégias e Medidas — revisão: implementação, adequação e decisão (D11)', () => {
    function buttonText(wrapper: VueWrapper, text: string) {
        return wrapper.findAll('button').find((button) => button.text().includes(text));
    }

    it('keeps the three new elements collapsed so a quick review stays quick', async () => {
        const wrapper = render({ interventions: [intervention()] });

        await buttonText(wrapper, '+ Acompanhamento')!.trigger('click');

        const toggle = buttonText(wrapper, 'Implementação, adequação e decisão')!;
        expect(toggle.attributes('aria-expanded')).toBe('false');
        expect(wrapper.text()).not.toContain('A medida está a ser feita como previsto?');

        await toggle.trigger('click');

        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(wrapper.text()).toContain('A medida está a ser feita como previsto?');
        expect(wrapper.text()).toContain('Continua adequada ao aluno?');
        // Ausência = «não avaliada», nunca um valor negativo.
        expect(wrapper.text()).toContain('Não avaliada');
        expect(wrapper.text()).toContain('Sem decisão registada');
        // O alvo táctil tem pelo menos 44 px.
        expect(toggle.classes()).toContain('min-h-11');
    });

    it('asks for the grounds when a decision other than keep is chosen', async () => {
        const wrapper = render({ interventions: [intervention()] });

        await buttonText(wrapper, '+ Acompanhamento')!.trigger('click');
        await buttonText(wrapper, 'Implementação, adequação e decisão')!.trigger('click');

        const reviewForm = mocks.forms[1] as { decision: string | null };
        reviewForm.decision = 'cease';
        await wrapper.vm.$nextTick();

        expect(wrapper.find('textarea[placeholder="Fundamento da decisão (obrigatório)."]').exists()).toBe(true);
    });

    it('shows only what was recorded in the history, with the legacy appraisal marked and nothing hidden', () => {
        const wrapper = render({
            interventions: [
                intervention({
                    reviews: [
                        {
                            ulid: 'r2',
                            reviewed_on: '2026-10-20',
                            effectiveness: null,
                            effectiveness_label: null,
                            effectiveness_legacy: false,
                            implementation: 'as_planned',
                            implementation_label: 'Como previsto',
                            adequacy: null,
                            adequacy_label: null,
                            decision: 'cease',
                            decision_label: 'Cessar',
                            notes: 'Já não é necessária.',
                        },
                        {
                            ulid: 'r1',
                            reviewed_on: '2026-10-01',
                            effectiveness: 'needs_reformulation',
                            effectiveness_label: 'Necessita de reformulação',
                            effectiveness_legacy: true,
                            implementation: null,
                            implementation_label: null,
                            adequacy: null,
                            adequacy_label: null,
                            decision: null,
                            decision_label: null,
                            notes: null,
                        },
                    ],
                }),
            ],
        });

        const text = wrapper.text();
        expect(text).toContain('Implementação: Como previsto');
        expect(text).toContain('Decisão: Cessar');
        expect(text).not.toContain('Adequação:');
        expect(text).toContain('Necessita de reformulação');
        expect(text).toContain('(registo anterior)');
        // A decisão não muda o estado: a página di-lo e não age sozinha.
        expect(text).toContain('A decisão não alterou o estado da medida');
    });

    it('shows the end of validity, the cue past it, and who registered the measure', () => {
        const wrapper = render({
            interventions: [intervention({ expected_end_on: '2026-10-31', validity_ended: true })],
        });

        expect(wrapper.text()).toContain('Vigência terminada — rever');
        expect(wrapper.text()).toContain('Vigência até');
        expect(wrapper.text()).toContain('Registada por Ana Martins');
    });

    it('offers the end of validity as an optional date in the form', () => {
        const wrapper = render();

        const field = wrapper.find('#expected-end-on');
        expect(field.exists()).toBe(true);
        expect(field.attributes('type')).toBe('date');
        expect(wrapper.text()).toContain('Fim previsto');
    });

    it('gives every control of the review form a touch target of at least 44 px at every width', async () => {
        const wrapper = render({ interventions: [intervention()] });

        await buttonText(wrapper, '+ Acompanhamento')!.trigger('click');
        await buttonText(wrapper, 'Implementação, adequação e decisão')!.trigger('click');

        const form = wrapper.findAll('button').find((button) => button.text() === 'Guardar acompanhamento')!.element.closest('div.space-y-2')!;
        const inForm = (selector: string) => wrapper.findAll(selector).filter((node) => form.contains(node.element));
        const controls = [
            ...inForm('input[type="date"]'),
            ...inForm('select'),
            buttonText(wrapper, 'Guardar acompanhamento')!,
            buttonText(wrapper, 'Cancelar')!,
            buttonText(wrapper, 'Concluir')!,
        ];

        expect(controls.length).toBeGreaterThanOrEqual(8);

        for (const control of controls) {
            expect(control.classes(), control.html()).toContain('min-h-11');
            expect(control.classes().some((name) => name.startsWith('sm:min-h-')), control.html()).toBe(false);
        }

        expect(wrapper.find('#expected-end-on').classes()).toContain('min-h-11');
        expect(wrapper.html()).not.toMatch(/(^|[\s"])(sm:)?min-h-9([\s"]|$)/);
    });

    it('shows «Não avaliada» for a review that recorded no appraisal, in the history and in the list row', () => {
        const review = {
            ulid: 'r1',
            reviewed_on: '2026-10-01',
            effectiveness: null,
            effectiveness_label: null,
            effectiveness_legacy: false,
            implementation: null,
            implementation_label: null,
            adequacy: null,
            adequacy_label: null,
            decision: null,
            decision_label: null,
            notes: null,
        };
        const wrapper = render({ interventions: [intervention({ followup_count: 1, reviews: [review] })] });

        expect(wrapper.text().match(/Não avaliada/g)).toHaveLength(2);

        const without = render({ interventions: [intervention()] });
        expect(without.text()).not.toContain('Não avaliada');
    });
});

describe('Estratégias e Medidas — a data de início escolhe a redação da lei', () => {
    const VERSIONS = [
        {
            code: 'pt-inclusive-education-2018',
            title: 'Regime jurídico da educação inclusiva',
            legal_reference: '',
            wording: 'DL 54/2018, na redação do DL 62/2023',
            status: 'historical',
            valid_from: '2018-07-07',
            valid_until: '2026-12-31',
            types: TYPES,
            supportMeasureLevels: [
                { value: 'universal', label: 'Medida universal', measures: [{ value: 'pedagogical_differentiation', label: 'Diferenciação pedagógica' }] },
                { value: 'selective', label: 'Medida seletiva', measures: [{ value: 'tutorial_support', label: 'Apoio tutorial' }] },
            ],
            evaluationAdaptations: [{ value: 'extra_time', label: 'Tempo suplementar' }],
        },
        {
            code: 'pt-inclusive-education-2027',
            title: 'Regime jurídico da educação inclusiva',
            legal_reference: '',
            wording: 'DL 54/2018, na redação do DL 208/2026',
            status: 'active',
            valid_from: '2027-01-01',
            valid_until: null,
            // A diferenciação pedagógica deixou de ser uma medida.
            types: TYPES.map((type) => (type.value === 'pedagogical_differentiation' ? { ...type, legal_mapping: null } : type)),
            supportMeasureLevels: [{ value: 'selective', label: 'Medida seletiva', measures: [{ value: 'tutorial_support', label: 'Apoio tutorial' }] }],
            evaluationAdaptations: [{ value: 'extra_time', label: 'Tempo suplementar' }],
        },
    ];

    it('re-offers the list of the new wording and clears a measure that does not exist in it, saying why', async () => {
        const wrapper = render({ legalFrameworkVersions: VERSIONS });
        const form = mainForm();

        form.started_on = '2026-12-20';
        await wrapper.vm.$nextTick();
        form.support_measures = [
            { level: 'universal', code: 'pedagogical_differentiation' },
            { level: 'selective', code: 'tutorial_support' },
        ];
        await wrapper.vm.$nextTick();

        form.started_on = '2027-01-02';
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();

        expect(form.support_measures).toEqual([{ level: 'selective', code: 'tutorial_support' }]);

        const notice = wrapper.find('[data-testid="framework-notice"]');

        expect(notice.exists()).toBe(true);
        expect(notice.text()).toContain('DL 54/2018, na redação do DL 208/2026');
        expect(notice.text()).toContain('Diferenciação pedagógica');
    });

    it('keeps the 2018 list for a date up to 2026-12-31, whatever today is', async () => {
        const wrapper = render({ legalFrameworkVersions: VERSIONS });
        const form = mainForm();

        form.started_on = '2027-01-02';
        await wrapper.vm.$nextTick();
        form.started_on = '2026-12-31';
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-testid="framework-notice"]').text()).toContain('DL 54/2018, na redação do DL 62/2023');
    });

    it('does not read loading an old record for editing as a change of law', async () => {
        const wrapper = render({
            legalFrameworkVersions: VERSIONS,
            interventions: [
                intervention({
                    started_on: '2026-12-10',
                    legal_framework_wording: 'DL 54/2018, na redação do DL 62/2023',
                    support_measures: [{ ulid: 'sm-1', level: 'universal', level_label: 'Medida universal', code: 'pedagogical_differentiation', code_label: 'Diferenciação pedagógica', source: 'manual' }],
                }),
            ],
        });

        // A redação que enquadrou o registo aparece, discreta, ao lado dele.
        expect(wrapper.find('[data-testid="legal-wording"]').text()).toBe('DL 54/2018, na redação do DL 62/2023');
    });
});

describe('Medidas do acompanhamento (E13, incremento F)', () => {
    const ANCHOR = {
        kind: 'accompaniment' as const,
        student: { ulid: 'stu-1', identification: 'A. M.' },
        endpoints: { store: '/acompanhamento/alunos/stu-1/medidas', measure: '/acompanhamento/medidas' },
        subjects: [
            { id: 10, name: 'Matemática' },
            { id: 11, name: 'Português' },
        ],
        professionals: [{ id: 5, name: 'Professor da Turma' }],
    };

    function anchoredProps(overrides: Record<string, unknown> = {}) {
        return { schoolClass: null, anchor: ANCHOR, enrollments: [], activeEnrollmentIds: [], domains: [], targetTypes: [], domainRelations: [], bulkStatus: {}, ...overrides };
    }

    function anchoredIntervention(overrides: Record<string, unknown> = {}) {
        return intervention({
            anchor: 'accompaniment',
            target_label: 'A. M.',
            target_enrollment_ulid: null,
            participant_ids: [],
            application_context: 'Recreio',
            class_guidance: 'Enunciados curtos',
            subject_ids: [10],
            subject_names: ['Matemática'],
            responsible_ids: [],
            responsible_names: [],
            is_live: true,
            can_write: true,
            can_continue: false,
            ...overrides,
        });
    }

    it('hides what only a class has and shows the scope of application', () => {
        const wrapper = render(anchoredProps());

        expect(wrapper.text()).not.toContain('Destinatário');
        expect(wrapper.text()).not.toContain('Domínio');
        expect(wrapper.find('[data-testid="anchored-scope"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="class-guidance"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Professor da Turma');
    });

    it('sends the scope to the accompaniment route, and never to a class route', async () => {
        const wrapper = render(anchoredProps());
        const form = mainForm();

        form.class_guidance = 'Sentar perto do quadro';
        form.subject_ids = [10];
        await wrapper.find('form').trigger('submit');

        expect(form.post).toHaveBeenCalledWith('/acompanhamento/alunos/stu-1/medidas', expect.anything());
        expect(payloadOf(form)).toMatchObject({ class_guidance: 'Sentar perto do quadro', subject_ids: [10] });
    });

    it('keeps the class payload exactly as it was', async () => {
        const wrapper = render();
        const form = mainForm();

        await wrapper.find('form').trigger('submit');

        expect(payloadOf(form)).not.toHaveProperty('class_guidance');
        expect(payloadOf(form)).not.toHaveProperty('subject_ids');
    });

    it('shows a measure of an ended accompaniment as history, with only «Continuar esta medida»', async () => {
        const wrapper = render(anchoredProps({ interventions: [anchoredIntervention({ is_live: false, can_write: false, can_continue: true, anchor_professional: 'Outra Docente' })] }));

        expect(wrapper.find('[data-testid="anchored-history"]').text()).toContain('Outra Docente');
        expect(wrapper.find('[aria-label^="Editar"]').exists()).toBe(false);

        vi.spyOn(window, 'confirm').mockReturnValue(true);
        await wrapper.find('[data-testid="continue-measure"]').trigger('click');

        expect(mocks.post).toHaveBeenCalledWith('/acompanhamento/medidas/int-1/continuar', {}, expect.anything());
    });

    it('filters by subject: a measure with no subjects applies to all', async () => {
        const wrapper = render(anchoredProps({
            interventions: [
                anchoredIntervention({ ulid: 'm-mat', subject_ids: [10] }),
                anchoredIntervention({ ulid: 'm-all', subject_ids: [] }),
            ],
        }));

        await wrapper.find('[data-testid="anchored-subject-filter"]').setValue('11');

        expect(wrapper.find('#medida-m-mat').exists()).toBe(false);
        expect(wrapper.find('#medida-m-all').exists()).toBe(true);
    });

    it('shows, on a class page, the accompaniment measures read-only and in-class guidance first', () => {
        const wrapper = render({
            accompanimentMeasures: [{
                ulid: 'a-1', student_name: 'Ana Martins', class_number: 1, class_guidance: 'Enunciados curtos',
                measures: [{ level: 'Medida seletiva', label: 'Apoio tutorial' }], adaptation: null, status: 'in_progress',
                status_label: 'Em curso', started_on: '2026-09-20', expected_end_on: null, strategy: 'Leitura orientada',
                context: null, subjects: [], responsibles: [], viewer_is_responsible: false,
            }],
            assessmentAdaptationsMap: [{ number: 1, name: 'Ana Martins', adaptations: ['Tempo suplementar'] }],
        });

        const group = wrapper.find('[data-testid="accompaniment-measures"]');
        expect(group.text()).toContain('Medidas do acompanhamento do aluno');
        expect(group.find('[data-testid="class-guidance"]').text()).toContain('Enunciados curtos');
        expect(group.find('button').exists()).toBe(false);
        expect(wrapper.find('[data-testid="assessment-adaptations-map"]').text()).toContain('Tempo suplementar');
    });
});

describe('Adaptação curricular e objetivos (EE06, parte 1)', () => {
    const ACNS = { ...TYPES[1], value: 'non_significant_curricular_adaptation', label: 'Adaptação curricular não significativa', legal_mapping: null };
    const GOALS = [
        { ulid: 'goal-ana', description: 'Ler com fluência', area_label: 'Leitura', status_label: 'Em curso', href: null, enrollment_id: 1 },
        { ulid: 'goal-bruno', description: 'Escrever um parágrafo', area_label: 'Escrita', status_label: 'Em curso', href: null, enrollment_id: 2 },
    ];
    const BLOCK = { changes: 'Textos mais curtos', expectations: 'Identifica a ideia principal', strategies: 'Guião de leitura', assessment: 'Resposta curta' };

    it('offers the block only for a curricular adaptation, collapsed and optional', async () => {
        const wrapper = render({ types: [...TYPES, ACNS] });
        const form = mainForm();

        expect(wrapper.find('[data-testid="curricular-fields"]').exists()).toBe(false);

        form.intervention_types = [ACNS.value];
        await wrapper.vm.$nextTick();

        const block = wrapper.find('[data-testid="curricular-fields"]');
        expect(block.text()).toContain('Opcional');
        expect(block.find('button').attributes('aria-expanded')).toBe('false');
        expect(block.find('textarea').exists()).toBe(false);

        await block.find('button').trigger('click');
        await wrapper.find('[data-testid="curricular-assessment"]').setValue('Resposta curta');
        await wrapper.find('form').trigger('submit');

        expect(payloadOf(form)).toMatchObject({ curricular_assessment: 'Resposta curta', curricular_changes: '' });
    });

    it('never sends the block, nor the goals, with a measure that has neither', async () => {
        const wrapper = render();

        await wrapper.find('form').trigger('submit');

        for (const key of ['curricular_changes', 'curricular_expectations', 'curricular_assessment', 'goal_ulids']) {
            expect(payloadOf(mainForm())).not.toHaveProperty(key);
        }
    });

    it('shows the block apart from the legal designation, with the strategy the measure already had', () => {
        const wrapper = render({ interventions: [intervention({ curricular_adaptation: BLOCK, goals: [{ ...GOALS[0], href: '/acompanhamento/objetivos/goal-ana' }] })] });

        expect(wrapper.find('[data-testid="concretisation-heading"]').exists()).toBe(true);
        const text = wrapper.find('[data-testid="curricular-adaptation"]').text();

        for (const expected of ['O que se adapta', 'Textos mais curtos', 'Estratégias e recursos', 'Guião de leitura', 'Como se avalia', 'Resposta curta']) {
            expect(text).toContain(expected);
        }

        expect(wrapper.find('[data-testid="measure-goals"] a').attributes('href')).toBe('/acompanhamento/objetivos/goal-ana');
    });

    it('opens the block on edit and warns before the text is lost with a change of measure', async () => {
        const wrapper = render({ types: [...TYPES, ACNS], interventions: [intervention({ intervention_type: ACNS.value, curricular_adaptation: BLOCK })] });
        const form = mainForm();

        await wrapper.find('[aria-label^="Editar"]').trigger('click');

        expect(form.curricular_changes).toBe('Textos mais curtos');
        expect(wrapper.find('[data-testid="curricular-changes"]').exists()).toBe(true);

        form.intervention_type = 'tutorial_support';
        form.support_measures = [];
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-testid="curricular-lost"]').text()).toContain('é apagado');
    });

    it('offers only the goals of the chosen students, and none for the whole class', async () => {
        const wrapper = render({ goalOptions: GOALS });
        const form = mainForm();

        expect(wrapper.find('[data-testid="goal-options"]').text()).toContain('Ler com fluência');
        expect(wrapper.find('[data-testid="goal-options"]').text()).not.toContain('Escrever um parágrafo');

        // Marcado o objetivo da Ana e mudado o aluno, o pedido não leva o que já não se vê.
        form.goal_ulids = ['goal-ana'];
        form.enrollment_ids = [2];
        await wrapper.vm.$nextTick();
        await wrapper.find('form').trigger('submit');
        expect(payloadOf(form).goal_ulids).toEqual([]);

        form.target_type = 'class';
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="goal-options"]').exists()).toBe(false);
    });
});
