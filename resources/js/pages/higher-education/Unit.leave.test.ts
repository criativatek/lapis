import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, shallowRef } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import { installPopstateGate } from '@/lib/popstateGate';
import type { InertiaFake } from '@/testing/inertiaFake';
import type { Props } from './Unit.vue';
import Unit from './Unit.vue';

/** Sair da unidade curricular com notas por guardar pergunta primeiro; gravar não pergunta. */
const inertia = vi.hoisted(() => ({ fake: null as unknown }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();

    inertia.fake = fake;

    return {
        Head: defineComponent({ setup: () => () => null }),
        Link: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        router: fake.router,
        useForm: fake.useForm,
        usePage: () => ({ url: '/superior/unidades/u1', props: {} }),
    };
});

function fake(): InertiaFake {
    return inertia.fake as InertiaFake;
}

const regime = {
    revision: 1,
    global_minimum: '9.50',
    improvement_max: '1.50',
    exam_minimum: '9.50',
    exam_max_score: '20.00',
    portfolio_cap: '5.00',
    criteria: [],
    components: [
        {
            ulid: 'c1',
            label: 'PE1',
            weight: '100.00',
            minimum_value: '8.00',
            minimum_base: '20.00',
            max_score: '20.00',
            allows_portfolio: false,
        },
    ],
};

const base: Props = {
    unit: {
        ulid: 'u1',
        name: 'Unidade Teste',
        code: 'UT1',
        label: '1.º semestre',
        year_label: '2026/2027',
        institution_name: null,
    },
    regime,
    hasRecords: false,
    students: [{ enrollment: 'e1', name: 'Estudante Teste A', number: null }],
    scores: {},
    improvements: {},
    exams: {},
    results: [
        {
            enrollment: 'e1',
            name: 'Estudante Teste A',
            number: null,
            components: [
                {
                    ulid: 'c1',
                    label: 'PE1',
                    score: '9.50',
                    normalized: '9.50',
                    status: 'recorded',
                    meets_minimum: true,
                },
            ],
            average: '9.50',
            improvement: null,
            adjusted: '9.50',
            periodic_state: 'approved' as const,
            reasons: [],
            periodic_final: 10,
            exam_attempts: [],
            exam_state: 'not_needed' as const,
            simulated_final: 10,
            improvement_state: 'zero' as const,
            improvement_applied: '0.00',
            considered_attempt: null,
            exam_decision: null,
            conclusion: 'concluded' as const,
        },
    ],
    revisions: { regime: 1, scores: {}, improvements: {}, exams: {} },
    history: { scores: {}, improvements: {} },
    improvementClosing: {
        counts: {
            assigned: 0,
            zero: 1,
            pending: 0,
            not_applicable: 0,
            awaiting_scores: 0,
        },
        pending: [],
        pending_below_threshold: 0,
        fingerprint: 'f'.repeat(64),
    },
    canEdit: true,
};

const Shell = defineComponent({
    setup: () => () => h('div', [h(Unit, base), h(UnsavedFormsGuard)]),
});

let wrapper: VueWrapper;

function dialogText(): string {
    return (
        document.body.querySelector('[data-testid="unsaved-changes-dialog"]')
            ?.textContent ?? ''
    )
        .replace(/\s+/g, ' ')
        .trim();
}

async function settle(): Promise<void> {
    await flushPromises();
    await nextTick();
    await flushPromises();
}

async function typeGrade(value: string): Promise<void> {
    await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
    await wrapper.get('#s-e1-c1').setValue(value);
}

describe('higher-education/Unit — sair com alterações por guardar', () => {
    beforeEach(() => {
        fake().reset();
        resetUnsavedFormsForTests();
        wrapper = mount(Shell, { attachTo: document.body });
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('sem nada escrito, sai sem perguntar', async () => {
        expect(fake().router.visit('/superior')).toBe(true);
    });

    it('com uma nota por guardar, trava a saída e pergunta', async () => {
        await typeGrade('14');

        expect(fake().router.visit('/superior')).toBe(false);
        await settle();

        expect(dialogText()).toContain('Classificações');
        expect(
            (wrapper.get('#s-e1-c1').element as HTMLInputElement).value,
        ).toBe('14');
    });

    it('o «Guardar» da própria grelha não é interrogado', async () => {
        await typeGrade('14');
        await wrapper.get('form').trigger('submit');
        await settle();

        const grades = fake().forms.find((form) => 'scores' in form)!;
        expect(grades.requests).toHaveLength(1);
        expect(dialogText()).toBe('');
    });

    it('a recusa pelo limite experimental diz-se junto do formulário', async () => {
        await wrapper.get('[data-test="tab-estudantes"]').trigger('click');
        await wrapper.get('#student-name').setValue('Estudante Fictício B');
        await wrapper
            .get('#student-name')
            .element.closest('form')!
            .dispatchEvent(new Event('submit'));
        await settle();

        fake()
            .forms.find((form) => 'name' in form)!
            .fail({ limit: 'Atingiu o limite de 500 estudantes.' });
        await settle();

        expect(wrapper.get('[data-test="student-limit-error"]').text()).toBe(
            'Atingiu o limite de 500 estudantes.',
        );
    });

    it('juntar um estudante nesta página não pergunta: a grelha não se perde', async () => {
        await typeGrade('14');
        await wrapper.get('[data-test="tab-estudantes"]').trigger('click');
        await wrapper.get('#student-name').setValue('Estudante Fictício B');
        await wrapper
            .get('#student-name')
            .element.closest('form')!
            .dispatchEvent(new Event('submit'));
        await settle();

        const student = fake().forms.find((form) => 'name' in form)!;
        expect(student.requests).toHaveLength(1);
        expect(dialogText()).toBe('');
    });
});

/** As props da página, que o teste muda como o servidor as mudaria depois de gravar. */
const served = shallowRef<Props>(base);

const Served = defineComponent({
    setup: () => () => h('div', [h(Unit, served.value), h(UnsavedFormsGuard)]),
});

function gradesForm() {
    return fake().forms.find((form) => 'scores' in form)!;
}

function stored(score: string, revision: number): Props {
    return {
        ...base,
        scores: {
            e1: { c1: { score, status: 'recorded', portfolio_points: null } },
        },
        revisions: {
            regime: 1,
            scores: { e1: { c1: revision } },
            improvements: {},
            exams: {},
        },
    };
}

function button(label: string): HTMLButtonElement {
    return [...document.body.querySelectorAll('button')].find(
        (item) => item.textContent?.trim() === label,
    )!;
}

function grade(): string {
    return (wrapper.get('#s-e1-c1').element as HTMLInputElement).value;
}

async function serverSaves(score: string, revision: number): Promise<void> {
    served.value = stored(score, revision);
    await settle();
    await gradesForm().succeed();
    await settle();
}

describe('higher-education/Unit — gravar, sair, «voltar» e terminar sessão', () => {
    beforeEach(() => {
        fake().reset();
        resetUnsavedFormsForTests();
        installPopstateGate();
        served.value = base;
        wrapper = mount(Served, { attachTo: document.body });
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('uma nota corrigida durante o pedido não se perde, e segue depois sobre a revisão nova', async () => {
        await typeGrade('14');
        await wrapper.get('form').trigger('submit');
        await wrapper.get('#s-e1-c1').setValue('15');

        await serverSaves('14.00', 3);

        expect(grade()).toBe('15');
        await wrapper.get('form').trigger('submit');
        expect(gradesForm().requests.at(-1)?.data).toMatchObject({
            scores: [{ score: '15', revision: 3 }],
        });
    });

    it('durante a gravação, a saída espera sem perguntar e segue quando acaba', async () => {
        await typeGrade('14');
        await wrapper.get('form').trigger('submit');

        expect(fake().router.visit('/superior')).toBe(false);
        await settle();
        expect(dialogText()).toBe('');
        expect(fake().visits).toHaveLength(0);

        await serverSaves('14.00', 1);

        expect(dialogText()).toBe('');
        expect(fake().visits).toHaveLength(1);
        expect(gradesForm().requests).toHaveLength(1);
    });

    it('se a gravação que se esperava falhar, pergunta', async () => {
        await typeGrade('14');
        await wrapper.get('form').trigger('submit');
        fake().router.visit('/superior');

        gradesForm().fail({ scores: 'recusado' });
        await settle();

        expect(dialogText()).toContain('perde o que escreveu');
        expect(fake().visits).toHaveLength(0);
    });

    it('«Guardar e continuar» grava e só depois sai', async () => {
        await typeGrade('14');
        fake().router.visit('/superior');
        await settle();
        button('Guardar e continuar').click();
        await settle();
        expect(fake().visits).toHaveLength(0);

        await serverSaves('14.00', 1);

        expect(fake().visits).toHaveLength(1);
    });

    it('«Guardar e continuar» que não pode gravar leva ao separador das classificações, com a mensagem', async () => {
        await typeGrade('abc');
        await wrapper.get('[data-test="tab-estudantes"]').trigger('click');
        fake().router.visit('/superior');
        await settle();
        button('Guardar e continuar').click();
        await settle();

        expect(wrapper.get('[data-test="grades-problem"]').text()).toContain(
            'Nada foi gravado',
        );
        expect(fake().visits).toHaveLength(0);
    });

    it('«Sair sem guardar» sai e repõe o que o servidor tem', async () => {
        await typeGrade('14');
        fake().router.visit('/superior');
        await settle();
        button('Sair sem guardar').click();
        await settle();

        expect(fake().visits).toHaveLength(1);
        expect(grade()).toBe('');
    });

    it('o «voltar» do browser pergunta, e «Sair sem guardar» repete o passo', async () => {
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => {});
        await typeGrade('14');

        window.dispatchEvent(new PopStateEvent('popstate'));
        window.dispatchEvent(new PopStateEvent('popstate'));
        await settle();
        expect(dialogText()).toContain('Classificações');
        expect(go).toHaveBeenLastCalledWith(1);

        button('Sair sem guardar').click();
        await settle();
        expect(go).toHaveBeenLastCalledWith(-1);
    });

    it('o «voltar» durante a gravação espera por ela e depois repete o passo', async () => {
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => {});
        await typeGrade('14');
        await wrapper.get('form').trigger('submit');

        window.dispatchEvent(new PopStateEvent('popstate'));
        window.dispatchEvent(new PopStateEvent('popstate'));
        await settle();
        expect(go.mock.calls).toEqual([[1]]);
        expect(dialogText()).toBe('');

        await serverSaves('14.00', 1);
        expect(go).toHaveBeenLastCalledWith(-1);
    });

    it('ao terminar sessão com notas por guardar, diz que a sessão não terminou', async () => {
        await typeGrade('14');

        expect(fake().router.post('/logout')).toBe(false);
        await settle();

        expect(dialogText()).toContain('a sessão não terminou');
    });
});

describe('higher-education/Unit — avisos ao registar uma tentativa de exame', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('avisa que já há uma tentativa na época e que o aprovado não muda de resultado', async () => {
        resetUnsavedFormsForTests();
        const view = mount(Unit, {
            props: {
                ...base,
                exams: {
                    e1: [
                        {
                            ulid: 'x1',
                            season: 'normal',
                            taken_on: null,
                            score: '8.00',
                            status: 'recorded',
                        },
                    ],
                },
            },
            attachTo: document.body,
        });
        await view.get('[data-test="tab-classificacoes"]').trigger('click');
        await view
            .get(
                '[aria-label="Registar tentativa de exame de Estudante Teste A"]',
            )
            .trigger('click');
        await settle();

        expect(
            document.body.querySelector('[data-test="exam-same-season"]')
                ?.textContent,
        ).toContain('8,00');
        expect(
            document.body.querySelector('[data-test="exam-already-approved"]'),
        ).not.toBeNull();
        view.unmount();
    });
});
