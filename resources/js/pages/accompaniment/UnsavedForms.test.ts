import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import type { Component } from 'vue';
import GoalObservationQuickAdd from '@/components/accompaniment/GoalObservationQuickAdd.vue';
import MeasureTransitionForm from '@/components/accompaniment/MeasureTransitionForm.vue';
import StudentNotebookEntryForm from '@/components/accompaniment/StudentNotebookEntryForm.vue';
import SupportSessionForm from '@/components/activity-sessions/SupportSessionForm.vue';
import TimetableActivityDialog from '@/components/timetable/TimetableActivityDialog.vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
// Os pedidos de colaboração vivem na entrada transversal «Colaboração» desde a 0.242.0.
import Request from '@/pages/collaboration/Request.vue';
import RequestForm from '@/pages/collaboration/RequestForm.vue';
import type { InertiaFake } from '@/testing/inertiaFake';
import Create from './Create.vue';
import DiaryTags from './DiaryTags.vue';
import Edit from './Edit.vue';
import Goal from './Goal.vue';
import GoalForm from './GoalForm.vue';
import Identification from './Identification.vue';
import PedagogicalProfile from './PedagogicalProfile.vue';
import Reassign from './Reassign.vue';
import ResourceForm from './ResourceForm.vue';
import Synthesis from './Synthesis.vue';
import Terms from './Terms.vue';

/**
 * A PROTEÇÃO DE ALTERAÇÕES POR GUARDAR EM CADA FORMULÁRIO DE «EDUCAÇÃO ESPECIAL E INCLUSÃO»
 * (contributo 2: uma professora perdeu o que escrevia ao carregar em «Novidades»).
 *
 * Para cada formulário, as três garantias pedidas:
 *  1. INTACTO — não avisa;
 *  2. MEXIDO — a navegação fica suspensa e o aviso diz de que formulário se trata; «Continuar
 *     a editar» deixa o texto como estava;
 *  3. GRAVADO com sucesso — volta a não avisar.
 *
 * O Inertia é o de resources/js/testing/inertiaFake.ts (fiel ao `isDirty` e ao evento
 * `before`); a guarda e o diálogo são os verdadeiros (UnsavedFormsGuard). O formulário das
 * medidas do aluno tem o seu caso em pages/interventions/ShowUnsavedGuard.test.ts.
 */
const inertia = vi.hoisted(() => ({ fake: null as unknown, page: { props: { auth: { user: { id: 7 } }, impersonating: false, errors: {} }, url: '/acompanhamento' } }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const { defineComponent: define, h: render } = await import('vue');
    const fake = createInertiaFake();

    inertia.fake = fake;

    return {
        router: fake.router,
        useForm: fake.useForm,
        usePage: () => inertia.page,
        Head: define({ setup: () => () => null }),
        Link: define({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => render('a', attrs, slots.default?.()) }),
    };
});

type Fake = InertiaFake;

function fake(): Fake {
    return inertia.fake as Fake;
}

const area = { organization: false };

const notebookOptions = {
    kinds: [{ value: 'achievement', label: 'Conquista' }],
    scopes: [
        { value: 'private', label: 'Só eu', description: 'Só fica visível para si.' },
        { value: 'student_teachers', label: 'Professores do aluno', description: 'Tu e os professores.' },
    ],
    contexts: [{ value: 'general', label: 'Geral' }],
    default_scope: 'student_teachers',
    today: '2026-10-15',
    max_length: 1000,
};

const goal = {
    ulid: 'goal-1', active: true, full: true, can_write: true, area: 'reading', area_label: 'Leitura',
    starts_on: '2026-09-20', due_on: '2026-12-01', overdue: false, status: 'in_progress', status_label: 'Em curso',
    status_changed_on: null, shared: false, author: 'Docente Fictício',
    indicator: { type: 'narrative', label: 'Sem indicador', unit: null, target: null, target_label: null },
    observations_count: 0, description: 'Ler instruções curtas.', strategies: null, initial_situation: null,
    expected_outcome: null, monitoring_criteria: null, responsibles: ['Docente Fictício'], responsible_ids: [1],
    observations: [], reviews: [],
};

const observationOptions = {
    scaleLevels: [],
    autonomyLevels: [{ value: 'independent', label: 'Sem apoio' }],
    performances: [{ value: 'as_expected', label: 'Dentro do esperado' }],
    today: '2026-10-15',
};

const supportSession = {
    key: 'activity-act-1-2026-10-13', session_ulid: null, activity_ulid: 'act-1', title: 'Apoio', kind: 'student_support',
    kind_label: 'Apoio a alunos', occurs_on: '2026-10-13', starts_at: '2026-10-13T10:00:00+01:00', ends_at: '2026-10-13T10:45:00+01:00',
    start_time: '10:00', end_time: '10:45', school_class: null, status: 'planned', presentation: 'planned',
    presentation_label: 'Por realizar', summary: null, has_summary: false, session_number: null, numbering_enabled: false,
    registrable: true, follows_schedule: true, modality: 'individual_support', modality_label: 'Apoio individual', location: null,
    scheduled_minutes: 45, duration_minutes: 45, next_steps: null, share_next_steps: false, not_held_reason: null,
    not_held_reason_label: null, rescheduled_to: null, rescheduled_from: null,
    participants: [{ student: 'stu-1', identification: 'Aluno Um', presence: null, presence_label: null, observation: null, share: false, recorded: false }],
    measure_options: [], measure_ulids: [],
};

const synthesisProps = (body: string) => ({
    synthesis: {
        ulid: 'syn-1', title: 'Síntese de avaliação', status: 'draft', status_label: 'Rascunho', scope_label: '14/09/2026 a 15/10/2026',
        author: 'Docente Fictício', is_own: true, created_at: '2026-10-15T10:00:00+01:00', finalized_at: null, based_on: null,
    },
    student: { ulid: 'stu-1', identification: 'A. B.', href: '/acompanhamento/alunos/stu-1' },
    sections: [{ ulid: 'sec-1', key: 'synthesis_interventions', heading: 'Intervenção realizada', included: true, body, edited: false, can_restore: false, tables: [] }],
    can: { update: true, finalize: true, delete: true, derive: true, export: true },
    area,
});

type Case = {
    /** O formulário, como se lê no inventário. */
    name: string;
    /** O nome com que o aviso o diz. */
    label: string;
    component: Component;
    props: Record<string, unknown>;
    /** Mexe no formulário como a professora mexeria. */
    touch: (wrapper: VueWrapper) => Promise<void>;
    /** Grava e faz o servidor aceitar. */
    save: (wrapper: VueWrapper) => Promise<void>;
};

async function fill(wrapper: VueWrapper, selector: string, value: string): Promise<void> {
    const field = document.body.querySelector(selector) as HTMLInputElement | HTMLTextAreaElement | null;

    expect(field, `campo ${selector}`).not.toBeNull();
    (field as HTMLInputElement).value = value;
    field?.dispatchEvent(new Event('input', { bubbles: true }));
    field?.dispatchEvent(new Event('change', { bubbles: true }));
    await settle();
    void wrapper;
}

/** Submete o formulário e responde «aceite» ao pedido que ele fez. */
async function submitAndAccept(selector = 'form'): Promise<void> {
    (document.body.querySelector(selector) as HTMLFormElement).dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();

    const form = fake().forms.find((candidate) => candidate.processing);

    expect(form, 'o formulário fez o seu pedido').toBeDefined();
    await form?.succeed();
    await settle();
}

/** Responde «aceite» ao último pedido feito diretamente pelo router (formulários sem `useForm`). */
async function acceptLastVisit(): Promise<void> {
    const visit = fake().visits.at(-1);

    expect(visit, 'a página fez o seu pedido').toBeDefined();
    (visit?.options.onSuccess as (() => void) | undefined)?.();
    (visit?.options.onFinish as (() => void) | undefined)?.();
    await settle();
}

const responsibilityOptions = [
    { value: 'direct_support', label: 'Apoio direto' },
    { value: 'co_teaching', label: 'Coadjuvação em sala' },
];

/** Marca ou desmarca uma responsabilidade, como a professora faria: um toque na caixa. */
async function toggleResponsibility(value: string): Promise<void> {
    const box = document.body.querySelector<HTMLInputElement>(`[data-testid="responsibility-checklist"] input[value="${value}"]`);

    expect(box, `responsabilidade ${value}`).not.toBeNull();
    box?.click();
    await settle();
}

const cases: Case[] = [
    {
        name: 'novo acompanhamento',
        label: 'Novo acompanhamento',
        component: Create,
        props: {
            mode: 'personal', classes: [], selectedClass: null, code: '', students: [], members: [], canCreateStudent: true,
            responsibilities: [{ value: 'direct_support', label: 'Apoio direto' }], today: '2026-10-15', area,
        },
        touch: (wrapper) => fill(wrapper, '#purpose', 'Apoiar a leitura.'),
        save: () => submitAndAccept(),
    },
    {
        name: 'editar acompanhamento',
        label: 'Editar acompanhamento',
        component: Edit,
        props: { accompaniment: { ulid: 'acc-1', responsibility_label: 'Apoio direto', purpose: null, shared_note: null }, area },
        touch: (wrapper) => fill(wrapper, '#shared-note', 'Nota partilhada.'),
        save: () => submitAndAccept(),
    },
    {
        name: 'condições do acompanhamento',
        label: 'Condições do acompanhamento',
        component: Terms,
        props: {
            accompaniment: { ulid: 'acc-1', responsibilities: ['direct_support'], starts_on: '2026-09-14', ends_on: null },
            responsibilities: [{ value: 'direct_support', label: 'Apoio direto' }], area,
        },
        touch: (wrapper) => fill(wrapper, '#ends-on', '2026-12-31'),
        save: () => submitAndAccept(),
    },
    {
        name: 'novo acompanhamento (só as responsabilidades)',
        label: 'Novo acompanhamento',
        component: Create,
        props: {
            mode: 'personal', classes: [], selectedClass: null, code: '', students: [], members: [], canCreateStudent: true,
            responsibilities: responsibilityOptions, today: '2026-10-15', area,
        },
        touch: () => toggleResponsibility('co_teaching'),
        save: () => submitAndAccept(),
    },
    {
        name: 'condições do acompanhamento (só as responsabilidades)',
        label: 'Condições do acompanhamento',
        component: Terms,
        props: {
            accompaniment: { ulid: 'acc-1', responsibilities: ['direct_support'], starts_on: '2026-09-14', ends_on: null },
            responsibilities: responsibilityOptions, area,
        },
        touch: () => toggleResponsibility('co_teaching'),
        save: () => submitAndAccept(),
    },
    {
        name: 'identificação do aluno',
        label: 'Identificação do aluno',
        component: Identification,
        props: { student: { ulid: 'stu-1', pseudonym: 'Aluno 1', kind: 'initials', text: 'A. B.' }, area },
        touch: (wrapper) => fill(wrapper, '#identification-text', 'A. B. C.'),
        save: () => submitAndAccept(),
    },
    {
        name: 'reatribuir acompanhamento',
        label: 'Reatribuir acompanhamento',
        component: Reassign,
        props: {
            accompaniment: { ulid: 'acc-1', professional: 'Atual', identification: 'Aluno Fictício', responsibility_label: 'Apoio direto', starts_on: '2026-09-14', ends_on: null },
            members: [{ id: 7, name: 'Nova' }], today: '2026-10-15', area: { organization: true },
        },
        touch: (wrapper) => fill(wrapper, '#reassign-starts-on', '2026-10-20'),
        save: async () => {
            (fake().forms[0] as Record<string, unknown>).professional_id = 7;
            await settle();
            await submitAndAccept();
        },
    },
    {
        name: 'objetivo (novo/editar)',
        label: 'Novo objetivo',
        component: GoalForm,
        props: {
            mode: 'create', student: { ulid: 'stu-1', identification: 'A. B.' }, goal: null, suggestions: [], suggestionFilters: { area: null, q: '' },
            responsibles: [{ id: 1, name: 'Docente Fictício' }], defaults: { responsibles: [1], starts_on: '2026-10-15' },
            options: { areas: [{ value: 'reading', label: 'Leitura' }], indicators: [{ value: 'narrative', label: 'Sem indicador (narrativa)' }] }, area,
        },
        touch: (wrapper) => fill(wrapper, '#description', 'Ler instruções curtas.'),
        save: () => submitAndAccept('[data-testid="goal-form"]'),
    },
    {
        name: 'revisão de um objetivo',
        label: 'Revisão do objetivo',
        component: Goal,
        props: {
            goal, student: { ulid: 'stu-1', identification: 'A. B.' },
            options: { statuses: [{ value: 'in_progress', label: 'Em curso' }], decisions: [{ value: 'keep', label: 'Manter' }], ...observationOptions },
            today: '2026-10-15', area,
        },
        touch: (wrapper) => fill(wrapper, '#review-grounds', 'Está a evoluir.'),
        save: () => submitAndAccept('[data-testid="goal-review-form"]'),
    },
    {
        name: 'observação de um objetivo',
        label: 'Observação do objetivo',
        component: GoalObservationQuickAdd,
        props: { goalUlid: 'goal-1', indicator: { type: 'narrative', label: 'Narrativa', unit: null, target: null, target_label: null }, options: observationOptions },
        touch: async () => {
            (document.body.querySelector('[data-testid="chip-performance"]') as HTMLButtonElement).click();
            await settle();
        },
        save: () => submitAndAccept('[data-testid="goal-quick-add"]'),
    },
    {
        name: 'decisão sobre uma medida anterior',
        label: 'Decisão sobre a medida',
        component: MeasureTransitionForm,
        props: {
            measureUlid: 'med-1',
            decisions: [{ value: 'keep', label: 'Manter', requires_grounds: false, continues: true }],
            implementations: [], adequacies: [],
        },
        touch: (wrapper) => fill(wrapper, '[data-testid="transition-notes"]', 'Mantém-se.'),
        save: async () => {
            (fake().forms[0] as Record<string, unknown>).decision = 'keep';
            await settle();
            await submitAndAccept('[data-testid="measure-transition-form"]');
        },
    },
    {
        name: 'perfil pedagógico',
        label: 'Perfil pedagógico',
        component: PedagogicalProfile,
        props: {
            student: { ulid: 'stu-1', identification: 'Aluno Fictício' },
            profile: { student_ulid: 'stu-1', exists: false, interests: null, strengths: null, activities: [], changes: { interests: null, strengths: null, activities: null }, lock_version: 0, edit_href: '/x' },
            backHref: '/acompanhamento/alunos/stu-1', maxActivities: 3,
        },
        touch: (wrapper) => fill(wrapper, '#interests', 'Gosta de futebol.'),
        save: () => submitAndAccept('[data-testid="pedagogical-profile-form"]'),
    },
    {
        name: 'pedido de colaboração',
        label: 'Pedido de colaboração',
        component: RequestForm,
        props: {
            student: { ulid: 'stu-1', identification: 'Aluna Fictícia' }, personal: true,
            contexts: [{ value: 'accompaniment:acc-1', label: 'O meu acompanhamento' }],
            defaults: { context: 'accompaniment:acc-1', kind: null, purpose: '', intervention_ulid: null },
            kinds: [{ value: 'observation', label: 'Observação' }], responsibilities: [], holders: [], members: [], today: '2026-10-15', area,
        },
        touch: (wrapper) => fill(wrapper, '#request-purpose', 'Observar a leitura em aula.'),
        save: () => submitAndAccept('[data-testid="request-form"]'),
    },
    {
        name: 'nota de um gesto num pedido de colaboração',
        label: 'Nota do pedido de colaboração',
        component: Request,
        props: {
            request: {
                ulid: 'req-1', kind: 'observation', kind_label: 'Observação', status: 'sent', status_label: 'Enviado', phase: 'request', external: false,
                student: { identification: 'Aluna Fictícia', href: null }, context_label: '8.º B', requester: 'Diretora de Turma', recipient_label: 'Docente Fictício',
                assignee: null, purpose: 'Observar a leitura.', observations: null, strategies_tried: null, due_on: null,
                created_at: '2026-10-15T10:00:00+01:00', is_requester: false, measure: null, completed_with: null, events: [],
                actions: ['unavailable'], completion_accompaniments: [], blocked_reason: null,
            },
            area,
        },
        touch: async (wrapper) => {
            (document.body.querySelector('[data-testid="action-unavailable"]') as HTMLButtonElement).click();
            await settle();
            await fill(wrapper, '#action-note', 'Sem horário esta semana.');
        },
        save: () => submitAndAccept('[data-testid="action-form"]'),
    },
    {
        name: 'recurso da biblioteca',
        label: 'Novo recurso',
        component: ResourceForm,
        props: {
            mode: 'create', resource: null,
            options: { kinds: [{ value: 'strategy', label: 'Estratégia' }], areas: [], needSuggestions: [] },
            limits: { title: 150, description: 2000, url: 2048, source: 300, licence: 300, tag: 60, perFacet: 10 }, canShare: false, area,
        },
        touch: (wrapper) => fill(wrapper, '#resource-description', 'Leitura a pares com guião.'),
        save: () => submitAndAccept('[data-testid="resource-form"]'),
    },
    {
        name: 'caderneta (registo rápido)',
        label: 'Registo da caderneta',
        component: StudentNotebookEntryForm,
        props: { options: notebookOptions, action: '/acompanhamento/alunos/stu-1/caderneta', method: 'post' },
        touch: (wrapper) => fill(wrapper, '[data-testid="notebook-body"]', 'Leu o texto sem ajuda.'),
        save: () => submitAndAccept('[data-testid="notebook-form"]'),
    },
    {
        name: 'etiqueta nova do diário',
        label: 'Etiqueta nova',
        component: DiaryTags,
        props: { tags: [], areas: [{ value: 'reading', label: 'Leitura' }], limits: { label: 80, sentence: 300 }, area },
        touch: (wrapper) => fill(wrapper, '#tag-sentence', 'Leu-se a pares.'),
        save: async () => {
            (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            await settle();
            await acceptLastVisit();
        },
    },
    {
        name: 'síntese de avaliação (texto de uma secção)',
        label: 'Síntese de avaliação',
        component: Synthesis,
        props: synthesisProps('Texto composto.'),
        touch: (wrapper) => fill(wrapper, '[data-testid="synthesis-body"]', 'Texto revisto pela professora.'),
        save: async (wrapper) => {
            (document.body.querySelector('[data-testid="synthesis-save"]') as HTMLButtonElement).click();
            await settle();
            // O servidor devolve a página com o texto guardado.
            await wrapper.setProps({ pageProps: synthesisProps('Texto revisto pela professora.') });
            await acceptLastVisit();
        },
    },
    {
        name: 'registo de uma sessão de apoio (diário)',
        label: 'Registo da sessão de apoio',
        component: SupportSessionForm,
        props: { session: supportSession, reasons: [] },
        touch: (wrapper) => fill(wrapper, '[data-testid="support-summary"]', 'Trabalhámos a leitura.'),
        save: async (wrapper) => {
            (document.body.querySelector('[data-testid="support-save"]') as HTMLButtonElement).click();
            await settle();
            await wrapper.setProps({ pageProps: { session: { ...supportSession, session_ulid: 'ses-1', summary: 'Trabalhámos a leitura.', has_summary: true }, reasons: [] } });
            await acceptLastVisit();
        },
    },
    {
        name: 'diálogo de um apoio («Horários e apoios»)',
        label: 'Novo apoio',
        component: TimetableActivityDialog,
        props: {
            open: true, activity: null, kinds: [{ value: 'student_support', label: 'Apoio a alunos' }], classes: [], today: '2026-10-15',
            endpoint: '/acompanhamento/horarios/atividades', modalities: [{ value: 'individual_support', label: 'Apoio individual' }],
            candidates: { accompanied: [{ ulid: 'stu-9', identification: 'Aluno Sem Turma' }], classes: [] }, variant: 'support',
        },
        touch: (wrapper) => fill(wrapper, '#timetable-activity-location', 'Sala 12'),
        save: () => submitAndAccept('[data-testid="timetable-activity-form"]'),
    },
];

/** A página dentro do esqueleto: o formulário e a guarda única, como no AppLayout. */
function mountCase(entry: Case): VueWrapper {
    const Shell = defineComponent({
        props: { pageProps: { type: Object, required: true } },
        setup: (props) => () => h('div', [h(entry.component, props.pageProps), h(UnsavedFormsGuard)]),
    });

    return mount(Shell, { props: { pageProps: entry.props }, attachTo: document.body });
}

function leaving(): boolean {
    return fake().router.visit('/changelog');
}

function stayButton(): HTMLButtonElement | null {
    return document.body.querySelector('[data-testid="unsaved-stay"]');
}

function warning(): string {
    return (document.body.querySelector('[data-testid="unsaved-changes-dialog"]')?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

/** Deixa o Vue e o diálogo (que entra e sai por etapas) assentarem. */
async function settle(): Promise<void> {
    await flushPromises();
    await nextTick();
    await flushPromises();
}

let wrapper: VueWrapper;

beforeEach(() => {
    resetUnsavedFormsForTests();
    fake().reset();
    sessionStorage.clear();
});

afterEach(() => {
    wrapper?.unmount();
    document.body.innerHTML = '';
});

describe.each(cases)('alterações por guardar — $name', (entry) => {
    it('intacto: carregar em «Novidades» não avisa', async () => {
        wrapper = mountCase(entry);
        await settle();

        expect(leaving()).toBe(true);
        await settle();
        expect(stayButton()).toBeNull();
    });

    it('mexido: a navegação fica suspensa, o aviso diz o formulário e «Continuar a editar» não perde nada', async () => {
        wrapper = mountCase(entry);
        await settle();
        await entry.touch(wrapper);

        expect(leaving()).toBe(false);
        await settle();

        expect(warning()).toContain('Tem alterações por guardar');
        expect(warning()).toContain(`Em ${entry.label}.`);

        stayButton()?.click();
        await settle();

        expect(stayButton()).toBeNull();
        // Continua mexido: quem ficou não perdeu o que escreveu.
        expect(leaving()).toBe(false);
    });

    it('gravado com sucesso: volta a não avisar', async () => {
        wrapper = mountCase(entry);
        await settle();
        await entry.touch(wrapper);
        await entry.save(wrapper);

        expect(stayButton()).toBeNull();
        expect(leaving()).toBe(true);
        await settle();
        expect(stayButton()).toBeNull();
    });
});

describe('responsabilidades repostas como estavam', () => {
    it('marcar e voltar a desmarcar não deixa nada por guardar; retirar a que havia deixa', async () => {
        wrapper = mountCase(cases.find((entry) => entry.name === 'condições do acompanhamento (só as responsabilidades)')!);
        await settle();

        await toggleResponsibility('co_teaching');
        await toggleResponsibility('co_teaching');

        expect(leaving()).toBe(true);
        await settle();
        expect(stayButton()).toBeNull();

        await toggleResponsibility('direct_support');

        expect(leaving()).toBe(false);
        await settle();
        expect(warning()).toContain('Em Condições do acompanhamento.');
    });
});

describe('fechar o diálogo de um apoio com campos mexidos', () => {
    const entry = cases.find((candidate) => candidate.label === 'Novo apoio') as Case;

    it('«Cancelar» pergunta primeiro; «Sair sem guardar» fecha', async () => {
        wrapper = mountCase(entry);
        await settle();
        await entry.touch(wrapper);

        const cancel = [...document.body.querySelectorAll('form button')].find((button) => button.textContent?.trim() === 'Cancelar') as HTMLButtonElement;
        cancel.click();
        await settle();

        const dialog = wrapper.findComponent(TimetableActivityDialog);
        expect(dialog.emitted('update:open')).toBeUndefined();
        expect(warning()).toContain('Em Novo apoio.');

        (document.body.querySelector('[data-testid="unsaved-leave"]') as HTMLButtonElement).click();
        await settle();

        expect(dialog.emitted('update:open')).toEqual([[false]]);
    });

    it('intacto, «Cancelar» fecha logo', async () => {
        wrapper = mountCase(entry);
        await settle();

        const cancel = [...document.body.querySelectorAll('form button')].find((button) => button.textContent?.trim() === 'Cancelar') as HTMLButtonElement;
        cancel.click();
        await settle();

        expect(wrapper.findComponent(TimetableActivityDialog).emitted('update:open')).toEqual([[false]]);
    });
});

describe('cancelar a edição de um registo da caderneta com texto mexido', () => {
    it('pergunta primeiro e só cancela com «Sair sem guardar»', async () => {
        const entry: Case = {
            name: 'caderneta (edição)',
            label: 'Edição de um registo da caderneta',
            component: StudentNotebookEntryForm,
            props: {
                options: notebookOptions, action: '/acompanhamento/alunos/stu-1/caderneta/ent-1', method: 'put', idPrefix: 'notebook',
                entry: {
                    ulid: 'ent-1', kind: 'achievement', kind_label: 'Conquista', body: 'Texto original.', occurred_on: '2026-10-01', context: 'general',
                    context_label: 'Geral', scope: 'private', scope_label: 'Só eu', author: 'Docente Fictício', is_own: true, edited: false, can_edit: true,
                    can_narrow: true, can_delete: true, context_token: 'general', lock_version: 1,
                },
            },
            touch: (target) => fill(target, '[data-testid="notebook-body"]', 'Texto emendado.'),
            save: async () => {},
        };

        wrapper = mountCase(entry);
        await settle();
        await entry.touch(wrapper);

        (document.body.querySelector('[data-testid="notebook-cancel"]') as HTMLButtonElement).click();
        await settle();

        const form = wrapper.findComponent(StudentNotebookEntryForm);
        expect(form.emitted('cancel')).toBeUndefined();
        expect(warning()).toContain('Em Edição de um registo da caderneta.');

        (document.body.querySelector('[data-testid="unsaved-leave"]') as HTMLButtonElement).click();
        await settle();

        expect(form.emitted('cancel')).toHaveLength(1);
    });
});
