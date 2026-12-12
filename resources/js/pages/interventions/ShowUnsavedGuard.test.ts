import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import Show from './Show.vue';

/**
 * Estes testes usam o `useForm` REAL do Inertia (só o `router` é substituído),
 * porque o que está em causa é o `isDirty` verdadeiro e o evento `before`.
 */
type BeforeHandler = (event: CustomEvent) => boolean | void;

const mocks = vi.hoisted(() => ({
    beforeHandlers: [] as unknown[],
    patch: vi.fn(),
    get: vi.fn(),
    del: vi.fn(),
    post: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => {
    const actual = await vi.importActual<Record<string, unknown>>('@inertiajs/vue3');

    return {
        useForm: actual.useForm as unknown,
        usePage: () => ({ props: {} }),
        Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
        Link: defineComponent({
            inheritAttrs: false,
            setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
        }),
        router: {
            get: mocks.get,
            patch: mocks.patch,
            delete: mocks.del,
            post: mocks.post,
            on: vi.fn((event: string, handler: unknown) => {
                if (event === 'before') {
                    mocks.beforeHandlers.push(handler);
                }

                return () => {
                    mocks.beforeHandlers.splice(mocks.beforeHandlers.indexOf(handler), 1);
                };
            }),
        },
    };
});

const TYPES = [
    {
        value: 'tutorial_support',
        label: 'Apoio tutorial',
        context: 'learning',
        context_label: 'Aprendizagem',
        requires_description: false,
        legal_mapping: null,
    },
];

function baseIntervention() {
    return {
        ulid: 'int-1',
        created_batch_ulid: null,
        origin_label: null,
        title: 'Apoio tutorial',
        description: null,
        motive_code: null,
        motive: 'Dificuldade',
        strategy_code: null,
        strategy: 'Guião',
        objective: 'Melhorar',
        review_on: '2026-11-15',
        needs_review: false,
        purpose: 'recovery',
        purpose_label: 'Recuperação',
        frequency: null,
        tracking_indicator: null,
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
        concluded_on: null,
        available_for_reports: true,
        legal_framing: null,
        support_measures: [],
        reviews: [],
    };
}

function props(overrides: Record<string, unknown> = {}) {
    return {
        schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
        enrollments: [
            { id: 1, name: 'Ana Martins' },
            { id: 2, name: 'Bruno Costa' },
        ],
        activeEnrollmentIds: [1, 2],
        domains: [],
        periods: [],
        types: TYPES,
        contexts: [{ value: 'learning', label: 'Aprendizagem' }],
        domainRelations: [{ value: 'none', label: 'Sem domínio' }],
        targetTypes: [{ value: 'student', label: 'Aluno' }],
        supportMeasureLevels: [],
        evaluationAdaptations: [],
        effectivenessOptions: [],
        implementationOptions: [],
        adequacyOptions: [],
        decisionOptions: [],
        statusOptions: [
            { value: 'new', label: 'Planeada' },
            { value: 'in_progress', label: 'Em curso' },
        ],
        purposeOptions: [],
        library: { difficulties: [], strategies: {} },
        filters: {},
        bulkStatus: {
            new: { from: 'new', to: 'in_progress', measures: 0, enrollment_ids: [] },
            in_progress: { from: 'in_progress', to: 'concluded', measures: 0, enrollment_ids: [] },
        },
        interventions: [baseIntervention()],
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

/** Simula o `before` do Inertia com uma visita pendente. */
function fireBefore(visit: { method: string; url?: string; preserveState?: boolean | string }): CustomEvent {
    const event = new CustomEvent('inertia:before', {
        cancelable: true,
        detail: {
            visit: {
                method: visit.method,
                url: new URL(visit.url ?? '/classes/class-1/interventions', window.location.origin),
                preserveState: visit.preserveState ?? false,
            },
        },
    });

    for (const handler of mocks.beforeHandlers) {
        (handler as BeforeHandler)(event);
    }

    return event;
}

function buttonByText(wrapper: VueWrapper, text: string) {
    const button = wrapper
        .findAll('button')
        .find((candidate) => candidate.text().trim() === text || candidate.attributes('title') === text);

    expect(button, `botão «${text}»`).toBeDefined();

    return button!;
}

let confirmSpy: ReturnType<typeof vi.spyOn>;

beforeEach(() => {
    mocks.beforeHandlers.length = 0;
    mocks.patch.mockClear();
    mocks.get.mockClear();
    mocks.del.mockClear();
    mocks.post.mockClear();
    window.history.replaceState({}, '', '/classes/class-1/interventions');
    window.scrollTo = vi.fn();
    confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false);
});

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    confirmSpy.mockRestore();
});

/** Escreve no campo «objetivo» do formulário principal (dado realmente introduzido). */
async function typeIntoForm(wrapper: VueWrapper): Promise<void> {
    const field = wrapper.find('textarea');

    expect(field.exists()).toBe(true);

    await field.setValue('Texto escrito pelo professor');
    await nextTick();
}

describe('Intervenções — o aviso de alterações por submeter', () => {
    it('com um tipo que tem enquadramento legal também nasce limpo, e sujo depois de editar', async () => {
        const mapped = [{ ...TYPES[0], legal_mapping: { mode: 'direct', level: 'selective', level_label: 'Seletiva', measure: null, measure_label: null, evaluation_adaptation: null, evaluation_adaptation_label: null } }];
        const wrapper = render({ types: mapped });

        const clean = fireBefore({ method: 'get', url: '/interventions' });
        expect(confirmSpy).not.toHaveBeenCalled();
        expect(clean.defaultPrevented).toBe(false);

        await wrapper.find('textarea').setValue('Texto escrito pelo professor');
        await nextTick();
        fireBefore({ method: 'get', url: '/interventions' });

        expect(confirmSpy).toHaveBeenCalledTimes(1);
    });

    it('nasce limpo: nenhuma visita que sai da página pede confirmação', () => {
        render();

        const event = fireBefore({ method: 'get', url: '/interventions' });

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('«Marcar em curso» com o formulário limpo não pede confirmação', async () => {
        const wrapper = render();

        await buttonByText(wrapper, 'Marcar em curso').trigger('click');

        expect(mocks.patch).toHaveBeenCalledWith('/interventions/int-1', { status: 'in_progress' }, { preserveScroll: true });

        const event = fireBefore({ method: 'patch', url: '/interventions/int-1' });

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it.each(['patch', 'put', 'post', 'delete'])('uma mudança de estado (%s) não pede confirmação nem com o formulário sujo', async (method) => {
        const wrapper = render();

        await typeIntoForm(wrapper);

        const event = fireBefore({ method, url: '/interventions/int-1' });

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('o lote «Concluir todas as medidas» não pede confirmação com o formulário sujo, e a ação individual também não', async () => {
        const wrapper = render({
            bulkStatus: {
                new: { from: 'new', to: 'in_progress', measures: 0, enrollment_ids: [] },
                in_progress: { from: 'in_progress', to: 'concluded', measures: 2, enrollment_ids: [1] },
            },
        });

        await typeIntoForm(wrapper);
        await wrapper.findAll('button').find((button) => button.text().includes('Concluir todas as medidas'))!.trigger('click');
        await wrapper.find('[role="alertdialog"]').findAll('button').find((button) => button.text() === 'Concluir todas')!.trigger('click');

        expect(mocks.post).toHaveBeenCalledWith('/classes/class-1/interventions/bulk-status', { from: 'in_progress' }, expect.anything());
        expect(fireBefore({ method: 'post', url: '/classes/class-1/interventions/bulk-status' }).defaultPrevented).toBe(false);

        await buttonByText(wrapper, 'Suspender').trigger('click');
        expect(fireBefore({ method: 'patch', url: '/interventions/int-1' }).defaultPrevented).toBe(false);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    it('os filtros (GET, mesmo caminho, preserveState) não pedem confirmação com o formulário sujo', async () => {
        const wrapper = render();

        await typeIntoForm(wrapper);

        const event = fireBefore({ method: 'get', url: '/classes/class-1/interventions?status=new', preserveState: true });

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('sair da página com dados realmente introduzidos pede confirmação e cancela se recusada', async () => {
        const wrapper = render();

        await typeIntoForm(wrapper);

        const event = fireBefore({ method: 'get', url: '/interventions' });

        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });

    it('sair da página com dados introduzidos segue se o professor aceitar', async () => {
        confirmSpy.mockReturnValue(true);

        const wrapper = render();

        await typeIntoForm(wrapper);

        const event = fireBefore({ method: 'get', url: '/interventions' });

        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(false);
    });

    it('um GET para outro caminho com preserveState continua a contar como sair', async () => {
        const wrapper = render();

        await typeIntoForm(wrapper);

        const event = fireBefore({ method: 'get', url: '/lessons', preserveState: true });

        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });

    it('beforeunload só avisa com dados reais', async () => {
        const wrapper = render();

        const clean = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(clean);

        expect(clean.defaultPrevented).toBe(false);

        await typeIntoForm(wrapper);

        const dirty = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(dirty);

        expect(dirty.defaultPrevented).toBe(true);
    });

    it('«Editar» carrega o registo sem deixar o aviso a disparar numa mudança de estado', async () => {
        const wrapper = render();

        await buttonByText(wrapper, 'Editar').trigger('click');

        const event = fireBefore({ method: 'patch', url: '/interventions/int-1' });

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    it('«Editar» deixa o formulário com dados reais: sair continua a avisar', async () => {
        const wrapper = render();

        await buttonByText(wrapper, 'Editar').trigger('click');

        const event = fireBefore({ method: 'get', url: '/interventions' });

        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });

    it('«+ Acompanhamento» abre o formulário de acompanhamento sem avisar ao sair nem ao mudar estado', async () => {
        const wrapper = render();

        await buttonByText(wrapper, '+ Acompanhamento').trigger('click');

        const state = fireBefore({ method: 'patch', url: '/interventions/int-1' });
        const leave = fireBefore({ method: 'get', url: '/interventions' });

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(state.defaultPrevented).toBe(false);
        expect(leave.defaultPrevented).toBe(false);
    });
});

/**
 * AS MEDIDAS DO ALUNO (modo «acompanhamento», em «Educação Especial e Inclusão»): o mesmo
 * formulário, mas a proteção é a da guarda única da aplicação (useUnsavedForms) e o aviso é o
 * diálogo «Tens alterações por guardar» — nunca o `window.confirm` das turmas.
 */
describe('Medidas do aluno — alterações por guardar pela guarda única', () => {
    const ANCHOR = {
        kind: 'accompaniment' as const,
        student: { ulid: 'stu-1', identification: 'A. M.' },
        endpoints: { store: '/acompanhamento/alunos/stu-1/medidas', measure: '/acompanhamento/medidas' },
        subjects: [],
        professionals: [],
    };

    function renderAnchored() {
        const Shell = defineComponent({
            setup: () => () =>
                h('div', [
                    h(Show, props({ schoolClass: null, anchor: ANCHOR, enrollments: [], activeEnrollmentIds: [], domains: [], targetTypes: [], domainRelations: [], bulkStatus: {}, interventions: [] }) as never),
                    h(UnsavedFormsGuard),
                ]),
        });
        const wrapper = mount(Shell, { attachTo: document.body });
        wrappers.push(wrapper);

        return wrapper;
    }

    /** Uma visita completa, como o Inertia a entrega à guarda. */
    function leave(url = '/changelog'): CustomEvent {
        const event = new CustomEvent('inertia:before', {
            cancelable: true,
            detail: { visit: { method: 'get', url: new URL(url, window.location.origin), only: [], except: [], prefetch: false, preserveState: false } },
        });

        for (const handler of [...mocks.beforeHandlers]) {
            if ((handler as BeforeHandler)(event) === false) {
                event.preventDefault();
            }
        }

        return event;
    }

    it('intacto, não avisa', () => {
        renderAnchored();

        expect(leave().defaultPrevented).toBe(false);
        expect(confirmSpy).not.toHaveBeenCalled();
        expect(document.body.querySelector('[data-testid="unsaved-changes-dialog"]')).toBeNull();
    });

    it('com texto escrito, «Novidades» fica suspenso e pergunta no diálogo — sem `window.confirm`', async () => {
        const wrapper = renderAnchored();

        await typeIntoForm(wrapper);

        expect(leave().defaultPrevented).toBe(true);
        await nextTick();
        await nextTick();

        expect(confirmSpy).not.toHaveBeenCalled();
        expect(document.body.querySelector('[data-testid="unsaved-changes-dialog"]')?.textContent).toContain('Medida do aluno');

        (document.body.querySelector('[data-testid="unsaved-stay"]') as HTMLButtonElement).click();
        await nextTick();

        expect(wrapper.find('textarea').element.value).toBe('Texto escrito pelo professor');
    });

    it('numa turma continua a ser o aviso de sempre: a guarda única não se mete', async () => {
        const Shell = defineComponent({ setup: () => () => h('div', [h(Show, props() as never), h(UnsavedFormsGuard)]) });
        const wrapper = mount(Shell, { attachTo: document.body });
        wrappers.push(wrapper);

        await typeIntoForm(wrapper);
        leave('/interventions');
        await nextTick();

        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(document.body.querySelector('[data-testid="unsaved-changes-dialog"]')).toBeNull();
    });
});
