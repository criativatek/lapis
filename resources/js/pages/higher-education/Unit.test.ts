import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { Props } from './Unit.vue';
import Unit from './Unit.vue';

const forms = vi.hoisted(() => [] as Record<string, any>[]);

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({ url: '/superior/unidades/u1', props: {} }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, any> = {
            ...data,
            errors: reactive({}) as Record<string, string>,
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            setError: vi.fn(),
            defaults: vi.fn(),
            post: vi.fn(),
            put: vi.fn((_url: string, options: Record<string, any>) => {
                form.lastOptions = options;
            }),
        };
        form.transform = vi.fn(
            (callback: (data: Record<string, unknown>) => unknown) => {
                form.transformed = callback(form);

                return form;
            },
        );
        forms.push(form);

        return form;
    },
}));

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

describe('higher-education/Unit', () => {
    it('com regime abre nos resultados e mostra a faixa de simulação e decimais com vírgula', () => {
        const wrapper = mount(Unit, { props: base });

        // Decisão de 23/12: o título e o aviso uniformes, texto exato.
        expect(
            wrapper
                .get('[data-test="simulation-banner"] p.font-semibold')
                .text(),
        ).toBe('Pauta de avaliação — Ensino Superior');
        expect(wrapper.get('[data-test="pauta-notice"]').text()).toBe(
            'Documento de apoio à avaliação. Não substitui a pauta oficial da instituição.',
        );
        expect(wrapper.text()).toContain('9,50');
        expect(wrapper.text()).toContain('Aprovado — 10');
    });

    it('sem regime abre no regime e oferece o modelo', () => {
        const wrapper = mount(Unit, {
            props: { ...base, regime: null, results: [] },
        });

        expect(wrapper.get('[data-test="apply-template"]').text()).toContain(
            'Duas provas escritas',
        );
    });

    it('a faixa mantém-se visível mesmo sem regime', async () => {
        const wrapper = mount(Unit, {
            props: { ...base, regime: null, results: [] },
        });
        await wrapper.get('[data-test="tab-resultados"]').trigger('click');

        expect(wrapper.find('[data-test="simulation-banner"]').exists()).toBe(
            true,
        );
    });

    it('na grelha só envia as células alteradas, cada uma com a revisão que viu', async () => {
        forms.length = 0;
        const wrapper = mount(Unit, {
            props: {
                ...base,
                students: [
                    {
                        enrollment: 'e1',
                        name: 'Estudante Teste A',
                        number: null,
                    },
                    {
                        enrollment: 'e2',
                        name: 'Estudante Teste B',
                        number: null,
                    },
                ],
                scores: {
                    e1: {
                        c1: {
                            score: '12.00',
                            status: 'recorded',
                            portfolio_points: null,
                        },
                    },
                },
                revisions: {
                    regime: 1,
                    scores: { e1: { c1: 5 } },
                    improvements: {},
                    exams: {},
                },
            },
        });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');

        // «12,0» é o mesmo valor que «12.00»: não é uma alteração.
        await wrapper.get('#s-e1-c1').setValue('12,0');
        await wrapper.get('#s-e2-c1').setValue('14,5');
        await wrapper.get('form').trigger('submit');

        const grades = forms.find((form) => 'scores' in form);
        expect(grades?.put).toHaveBeenCalledOnce();
        expect(grades?.transformed.scores).toEqual([
            {
                enrollment: 'e2',
                component: 'c1',
                score: '14.5',
                status: 'recorded',
                portfolio_points: null,
                revision: null,
            },
        ]);
        expect(grades?.transformed.operation).toMatch(
            /^[0-9A-HJKMNP-TV-Z]{26}$/,
        );
    });

    it('o bloqueio das condições diz o motivo, com ligação, e não conta como valor a corrigir', async () => {
        forms.length = 0;
        const wrapper = mount(Unit, { props: base });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
        await wrapper.get('#s-e1-c1').setValue('12');
        await wrapper.get('form').trigger('submit');

        const grades = forms.find((form) => 'scores' in form)!;
        const message = 'É preciso aceitar as condições. Nada foi gravado.';
        grades.errors.conditions = message;
        grades.lastOptions.onError({ conditions: message });
        await wrapper.vm.$nextTick();

        const problem = wrapper.get('[data-test="grades-problem"]');
        expect(problem.text()).toContain(message);
        expect(problem.text()).not.toContain('Corrija');
        const link = wrapper.get('[data-test="grades-conditions-link"]');
        expect(link.attributes('href')).toBe('/superior/condicoes');
        expect(link.attributes('target')).toBe('_blank');
        expect(wrapper.find('[data-test="grades-summary"]').exists()).toBe(
            false,
        );
    });

    it('num conflito mostra o guardado e o seu valor, e o «Guardar» genérico nunca o sobrescreve', async () => {
        forms.length = 0;
        const props = {
            ...base,
            students: [
                { enrollment: 'e1', name: 'Estudante Teste A', number: null },
                { enrollment: 'e2', name: 'Estudante Teste B', number: null },
            ],
            scores: {
                e1: {
                    c1: {
                        score: '14.50',
                        status: 'recorded' as const,
                        portfolio_points: null,
                    },
                },
            },
            revisions: {
                regime: 1,
                scores: { e1: { c1: 7 } },
                improvements: {},
                exams: {},
            },
        };
        const wrapper = mount(Unit, { props });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
        await wrapper.get('#s-e1-c1').setValue('12');
        await wrapper.get('#s-e2-c1').setValue('16');
        await wrapper.get('form').trigger('submit');

        const grades = forms.find((form) => 'scores' in form)!;
        // O servidor recusa: outra janela gravou 15 na célula da Ana (revisão 9).
        await wrapper.setProps({
            scores: {
                e1: {
                    c1: {
                        score: '15.00',
                        status: 'recorded',
                        portfolio_points: null,
                    },
                },
            },
            revisions: {
                regime: 1,
                scores: { e1: { c1: 9 } },
                improvements: {},
                exams: {},
            },
        });
        grades.lastOptions.onError({
            'conflicts.scores.e1.c1': 'Alterada noutra janela.',
        });
        await wrapper.vm.$nextTick();

        const panel = wrapper.get('[data-test="conflict-e1-c1"]').text();
        expect(panel).toContain('Guardado agora');
        expect(panel).toContain('15,00');
        expect(panel).toContain('O seu valor');
        expect(panel).toContain('12');
        expect(
            (wrapper.get('#s-e2-c1').element as HTMLInputElement).value,
        ).toBe('16');

        // O «Guardar» genérico só leva a célula sem conflito.
        grades.put.mockClear();
        await wrapper.get('form').trigger('submit');
        expect(
            grades.transformed.scores.map(
                (score: { enrollment: string }) => score.enrollment,
            ),
        ).toEqual(['e2']);

        // «Substituir pelo meu valor» grava sobre a revisão que a docente acabou de ver.
        await wrapper.get('[data-test="replace-mine-e1-c1"]').trigger('click');
        const replaced = grades.transformed.scores.find(
            (score: { enrollment: string }) => score.enrollment === 'e1',
        );
        expect(replaced).toMatchObject({ score: '12', revision: 9 });
    });

    it('um valor inválido fica assinalado junto da célula e nada é enviado', async () => {
        forms.length = 0;
        const wrapper = mount(Unit, { props: base, attachTo: document.body });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
        await wrapper.get('#s-e1-c1').setValue('9,495');
        await wrapper.get('form').trigger('submit');
        await wrapper.vm.$nextTick();

        expect(wrapper.get('#e-e1-c1').text()).toContain('duas casas decimais');
        expect(wrapper.get('[data-test="grades-summary"]').text()).toContain(
            '1 valor a corrigir',
        );
        expect(
            forms.find((form) => 'scores' in form)?.put,
        ).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('na grelha, Enter leva ao estudante seguinte na mesma prova e «F» marca falta', async () => {
        forms.length = 0;
        const wrapper = mount(Unit, {
            props: {
                ...base,
                students: [
                    {
                        enrollment: 'e1',
                        name: 'Estudante Teste A',
                        number: null,
                    },
                    {
                        enrollment: 'e2',
                        name: 'Estudante Teste B',
                        number: null,
                    },
                ],
            },
            attachTo: document.body,
        });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');

        const first = wrapper.get('#s-e1-c1');
        (first.element as HTMLInputElement).focus();
        await first.trigger('keydown', { key: 'Enter' });
        expect(document.activeElement?.id).toBe('s-e2-c1');

        await wrapper.get('#s-e2-c1').trigger('keydown', { key: 'F' });
        expect(
            (wrapper.get('#s-e2-c1').element as HTMLInputElement).value,
        ).toBe('Falta');
        wrapper.unmount();
    });

    it('ao premir «⋯» com o rato a página não sobe (o clique não se perde); ao entrar numa nota, sobe', async () => {
        const wrapper = mount(Unit, { props: base, attachTo: document.body });
        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
        const scroller = wrapper.get('[data-test="grades-scroller"]')
            .element as HTMLElement;
        const scrollIntoView = vi.fn();
        scroller.scrollIntoView = scrollIntoView;
        scroller.getBoundingClientRect = () => ({ top: 400 }) as DOMRect;

        await wrapper.get('[data-test="details-toggle-e1"]').trigger('focusin');
        expect(scrollIntoView).not.toHaveBeenCalled();

        await wrapper.get('#s-e1-c1').trigger('focusin');
        expect(scrollIntoView).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it('a pauta imprime-se como documento: só a folha, com a unidade identificada no papel', async () => {
        const wrapper = mount(Unit, {
            props: {
                ...base,
                unit: { ...base.unit, institution_name: 'Instituição Teste' },
            },
        });
        await wrapper.get('[data-test="tab-resultados"]').trigger('click');

        const sheet = wrapper.get('#panel-resultados');
        expect(sheet.classes()).toContain('document-print');
        expect(sheet.classes()).toContain('he-pauta-print');
        expect(sheet.get('[data-test="pauta-paper-header"]').text()).toContain(
            'Unidade Teste',
        );
        expect(sheet.get('[data-test="pauta-paper-header"]').text()).toContain(
            'UT1 · 1.º semestre · 2026/2027 · Instituição Teste',
        );
        expect(sheet.text()).toContain('Resultado');
    });

    it('aberto o painel da lista, a explicação da secção não se repete', async () => {
        const wrapper = mount(Unit, { props: base });
        await wrapper.get('[data-test="tab-estudantes"]').trigger('click');
        const section = () => wrapper.get('[data-test="student-import"]');
        expect(section().text()).toContain('Copie as colunas do Excel');

        await wrapper.get('[data-test="open-import"]').trigger('click');

        expect(section().text()).not.toContain('Copie as colunas do Excel');
        expect(section().text()).toContain('Copie a lista do Excel');
    });

    it('cada folha impressa da pauta leva a unidade, o aviso, a página e a data de impressão', async () => {
        const wrapper = mount(Unit, {
            props: {
                ...base,
                unit: { ...base.unit, institution_name: 'Instituição Teste' },
            },
        });
        await wrapper.get('[data-test="tab-resultados"]').trigger('click');

        // A folha desta montagem é a última (outras montagens deste ficheiro podem ter deixado a sua).
        const sheets = document.head.querySelectorAll(
            'style[data-document-print-page]',
        );
        const rule = sheets[sheets.length - 1]?.textContent ?? '';
        expect(rule).toContain(
            '@top-left { content: "Unidade Teste (UT1) · 1.º semestre · 2026/2027 · Instituição Teste"',
        );
        expect(rule).toContain(
            '@bottom-left { content: "Documento de apoio à avaliação. Não substitui a pauta oficial da instituição."',
        );
        expect(rule).toContain('@top-right { content: "Impresso em ');
        expect(rule).toContain('counter(page)');
        wrapper.unmount();
    });
});

describe('retificação', () => {
    it('repõe uma inscrição e uma tentativa anuladas, cada uma no seu endereço', async () => {
        window.history.replaceState({}, '', '/?separador=estudantes');
        const attempt = {
            ulid: 'a1',
            season: 'normal' as const,
            taken_on: null,
            score: '15.00',
            status: 'recorded' as const,
        };
        const wrapper = mount(Unit, {
            props: {
                ...base,
                annulled: [
                    {
                        enrollment: 'e9',
                        name: 'Estudante Teste B',
                        number: 'F9',
                    },
                ],
                annulledExams: { e1: [attempt] },
                revisions: { ...base.revisions, exams: { a1: 7 } },
            } as Props,
        });
        const posted = () =>
            forms.flatMap((form) =>
                form.post.mock.calls.map((call: unknown[]) => call[0]),
            );

        await wrapper.get('[data-test="restore-e9"]').trigger('click');
        expect(posted()).toContain('/superior/unidades/u1/estudantes/e9/repor');

        await wrapper.get('[data-test="tab-classificacoes"]').trigger('click');
        // Sem mudar o filtro: a tentativa anulada está à vista por omissão.
        await wrapper.get('[data-test="restore-exam-a1"]').trigger('click');
        expect(posted()).toContain('/superior/exames/a1/repor');
        window.history.replaceState({}, '', '/');
    });
});

describe('repor com a lista colada aberta', () => {
    it('não fecha o painel nem perde o texto', async () => {
        window.history.replaceState({}, '', '/?separador=estudantes');
        const wrapper = mount(Unit, {
            props: {
                ...base,
                annulled: [
                    {
                        enrollment: 'e9',
                        name: 'Estudante Teste B',
                        number: 'F9',
                    },
                ],
            } as Props,
        });

        await wrapper.get('[data-test="open-import"]').trigger('click');
        await wrapper
            .get('[data-test="student-list-text"]')
            .setValue('Nome\nOutro Estudante');
        await wrapper.get('[data-test="restore-e9"]').trigger('click');
        const call = forms
            .flatMap((form) => form.post.mock.calls)
            .find((args: unknown[]) => String(args[0]).endsWith('e9/repor'));
        (call?.[1] as { onSuccess: () => void }).onSuccess();
        await wrapper.vm.$nextTick();

        expect(
            (
                wrapper.get('[data-test="student-list-text"]')
                    .element as HTMLTextAreaElement
            ).value,
        ).toContain('Outro Estudante');
        wrapper.unmount();
        window.history.replaceState({}, '', '/');
    });
});

describe('repor pela caixa das anuladas com o painel da lista ainda sem pré-visualização', () => {
    it('põe o foco no estudante reposto', async () => {
        vi.useFakeTimers();
        window.history.replaceState({}, '', '/?separador=estudantes');
        const wrapper = mount(Unit, {
            attachTo: document.body,
            props: {
                ...base,
                annulled: [
                    {
                        enrollment: 'e1',
                        name: 'Estudante Teste A',
                        number: null,
                    },
                ],
            } as Props,
        });

        await wrapper.get('[data-test="open-import"]').trigger('click');
        await wrapper.get('[data-test="restore-e1"]').trigger('click');
        const call = forms
            .flatMap((form) => form.post.mock.calls)
            .reverse()
            .find((args: unknown[]) => String(args[0]).endsWith('e1/repor'));
        (call?.[1] as { onSuccess: () => void }).onSuccess();
        await vi.advanceTimersByTimeAsync(2000);

        expect(document.activeElement?.getAttribute('data-test')).toBe(
            'edit-student-e1',
        );
        wrapper.unmount();
        vi.useRealTimers();
        window.history.replaceState({}, '', '/');
    });
});

describe('anular uma tentativa que mudou noutra janela', () => {
    it('fecha o diálogo na recusa e abre o seguinte sem o erro antigo', async () => {
        window.history.replaceState({}, '', '/?separador=classificacoes');
        const attempt = {
            ulid: 'a1',
            season: 'normal' as const,
            taken_on: null,
            score: '15.00',
            status: 'recorded' as const,
        };
        const passthrough = defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        });
        const wrapper = mount(Unit, {
            props: { ...base, exams: { e1: [attempt] } } as Props,
            global: {
                stubs: {
                    Dialog: passthrough,
                    DialogContent: passthrough,
                    DialogDescription: passthrough,
                    DialogFooter: passthrough,
                    DialogHeader: passthrough,
                    DialogTitle: passthrough,
                },
            },
        });

        await wrapper.get('[data-test="annul-exam-a1"]').trigger('click');
        await wrapper.get('[data-test="confirm-annul-exam"]').trigger('click');
        const form = [...forms]
            .reverse()
            .find((candidate) =>
                candidate.post.mock.calls.some((args: unknown[]) =>
                    String(args[0]).endsWith('a1/anular'),
                ),
            )!;
        const options = form.post.mock.calls.at(-1)![1] as {
            onError: () => void;
        };
        options.onError();
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-test="confirm-annul-exam"]').exists()).toBe(
            false,
        );
        form.clearErrors.mockClear();
        await wrapper.get('[data-test="annul-exam-a1"]').trigger('click');
        expect(form.clearErrors).toHaveBeenCalled();
        wrapper.unmount();
        window.history.replaceState({}, '', '/');
    });
});

describe('sair da página com o foco ainda por pôr', () => {
    it('cancela as tentativas pendentes e não agenda novas', async () => {
        vi.useFakeTimers();
        window.history.replaceState({}, '', '/?separador=classificacoes');
        const attempt = {
            ulid: 'a1',
            season: 'normal' as const,
            taken_on: null,
            score: '15.00',
            status: 'recorded' as const,
        };
        const passthrough = defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        });
        const selector = '[data-test="exam-status-error"]';
        const querySelector = vi.spyOn(document, 'querySelector');

        try {
            // Sem attachTo: o alvo nunca aparece no documento e as tentativas continuariam ~1 s.
            const wrapper = mount(Unit, {
                props: { ...base, exams: { e1: [attempt] } } as Props,
                global: {
                    stubs: {
                        Dialog: passthrough,
                        DialogContent: passthrough,
                        DialogDescription: passthrough,
                        DialogFooter: passthrough,
                        DialogHeader: passthrough,
                        DialogTitle: passthrough,
                    },
                },
            });

            await wrapper.get('[data-test="annul-exam-a1"]').trigger('click');
            await wrapper
                .get('[data-test="confirm-annul-exam"]')
                .trigger('click');
            const form = [...forms]
                .reverse()
                .find((candidate) =>
                    candidate.post.mock.calls.some((args: unknown[]) =>
                        String(args[0]).endsWith('a1/anular'),
                    ),
                )!;
            const options = form.post.mock.calls.at(-1)![1] as {
                onError: () => void;
            };
            const lookups = () =>
                querySelector.mock.calls.filter(
                    ([argument]) => argument === selector,
                ).length;

            options.onError();
            await vi.advanceTimersByTimeAsync(120);
            expect(lookups()).toBe(2);

            // Ao desmontar, a tentativa pendente sai da fila (clearTimeout), sem esperar por ela.
            const pendingBeforeUnmount = vi.getTimerCount();
            wrapper.unmount();
            expect(vi.getTimerCount()).toBe(pendingBeforeUnmount - 1);

            const afterUnmount = lookups();
            await vi.advanceTimersByTimeAsync(2000);

            expect(lookups()).toBe(afterUnmount);

            // Uma resposta que chega depois de sair também não agenda nada.
            const pendingAfterUnmount = vi.getTimerCount();
            options.onError();
            expect(vi.getTimerCount()).toBe(pendingAfterUnmount);
            await vi.advanceTimersByTimeAsync(2000);

            expect(lookups()).toBe(afterUnmount);
        } finally {
            querySelector.mockRestore();
            vi.useRealTimers();
            window.history.replaceState({}, '', '/');
        }
    });
});
