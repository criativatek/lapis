import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import Grid from './Grid.vue';

/** A correção por questões: teclado, assinalar o inválido, gravar sozinha, rascunho e conflito. */
vi.mock('@inertiajs/vue3', async () => {
    // Dentro da fábrica: o `vi.mock` sobe acima das importações deste ficheiro.
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        Link: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        router: { visit: vi.fn(), on: vi.fn(() => () => undefined) },
        usePage: () => ({ url: '/superior/grelhas/g1', props: {} }),
    };
});

const props = () => ({
    unit: {
        ulid: 'u1',
        name: 'Unidade Fictícia',
        code: 'UF01',
        label: 'A',
        year_label: '2026/2027',
    },
    grid: {
        ulid: 'g1',
        title: 'PE1',
        exam: false,
        applied_on: null,
        total: '30.00',
        scale: '20.00',
        confirmed_at: null,
    },
    items: [
        { ulid: 'q1', group: null, label: 'Q1', max_points: '10.00' },
        { ulid: 'q2', group: null, label: 'Q2', max_points: '8.00' },
        { ulid: 'q3', group: null, label: 'Q3', max_points: '12.00' },
    ],
    students: [
        { enrollment: 'e1', name: 'Ana Fictícia', number: '1', groups: [] },
        { enrollment: 'e2', name: 'Bruno Fictício', number: '2', groups: [] },
    ],
    groups: [],
    cells: {},
    statuses: {},
    scope: { organizationUlid: 'o1', userId: 1, instrumentUlid: 'g1' },
    canEdit: true,
});

let sent: { cells: Record<string, unknown>[] }[] = [];
let wrapper: VueWrapper | null = null;

function reply(result: (cell: Record<string, unknown>) => object) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (_: string, init: RequestInit) => {
            const body = JSON.parse(String(init.body));
            sent.push(body);

            return {
                ok: true,
                json: async () => ({
                    cells: body.cells.map(result),
                    students: [],
                }),
            };
        }),
    );
}

const saved = (cell: Record<string, unknown>) => ({
    ...cell,
    result: 'saved',
    version: (cell.version as number) + 1,
});

const input = (student: string, item: string) =>
    wrapper!.get(`[data-test="cell-${student}-${item}"]`);

async function type(student: string, item: string, text: string) {
    await input(student, item).setValue(text);
    await input(student, item).trigger('change');
}

async function settle() {
    await vi.advanceTimersByTimeAsync(1000);
    await flushPromises();
}

beforeEach(() => {
    vi.useFakeTimers();
    sent = [];
    localStorage.clear();
    sessionStorage.clear();
    vi.mocked(router.visit).mockClear();
    reply(saved);
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    resetUnsavedFormsForTests();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

function open(overrides: Partial<ReturnType<typeof props>> = {}) {
    wrapper = mount(Grid, {
        props: { ...props(), ...overrides },
        attachTo: document.body,
    });
}

describe('grelha de correção do Ensino Superior', () => {
    it('soma, converte e grava sozinha', async () => {
        open();
        await type('e1', 'q1', '8');
        await type('e1', 'q2', '6');
        expect(wrapper!.get('[data-test="grid-total-e1"]').text()).toContain(
            'por corrigir',
        );
        await type('e1', 'q3', '10');
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Por guardar',
        );
        await settle();

        expect(wrapper!.get('[data-test="grid-total-e1"]').text()).toBe(
            '24 / 30',
        );
        expect(wrapper!.get('[data-test="grid-grade-e1"]').text()).toBe('16');
        expect(sent[0].cells).toHaveLength(3);
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Guardado',
        );
    });

    it('assinala 11 em 10 e não o envia', async () => {
        open();
        await type('e1', 'q1', '11');
        await settle();

        expect(input('e1', 'q1').attributes('aria-invalid')).toBe('true');
        expect(wrapper!.text()).toContain('Máximo desta questão: 10.');
        expect(sent).toHaveLength(0);
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Por guardar',
        );
    });

    it('Enter desce na mesma questão', async () => {
        open();
        const first = input('e1', 'q1').element as HTMLInputElement;
        first.focus();
        await input('e1', 'q1').trigger('keydown', { key: 'Enter' });

        expect(document.activeElement).toBe(input('e2', 'q1').element);
    });

    it('um conflito fica à vista e só o docente decide', async () => {
        reply((cell) => ({
            ...cell,
            result: 'conflict',
            state: 'scored',
            points: '3.00',
            version: 4,
        }));
        open();
        await type('e1', 'q1', '8');
        await settle();

        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Em conflito (1)',
        );
        expect(sent).toHaveLength(1);

        reply(saved);
        await wrapper!.get('[data-test="use-mine"]').trigger('click');
        await settle();

        expect(sent[1].cells[0]).toMatchObject({ points: '8.00', version: 4 });
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Guardado',
        );
    });

    it('recupera o rascunho ao voltar e não sobrepõe um valor mais recente', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => Promise.reject(new Error('sem ligação'))),
        );
        open();
        await type('e1', 'q1', '8');
        await type('e1', 'q2', '6');
        await settle();
        expect(wrapper!.get('[data-test="save-failure"]').text()).toContain(
            'Sem ligação',
        );
        wrapper!.unmount();
        resetUnsavedFormsForTests();

        reply(saved);
        // Entretanto outro aparelho gravou a Q2.
        open({
            cells: { 'e1:q2': { state: 'scored', points: '2.00', version: 3 } },
        });
        await settle();

        expect(wrapper!.get('[data-test="draft-restored"]').text()).toContain(
            '2 alterações',
        );
        expect(sent.at(-1)!.cells).toEqual([
            expect.objectContaining({ item: 'q1', points: '8.00' }),
        ]);
        expect(wrapper!.get('[data-test="grid-conflicts"]').text()).toContain(
            'Manter o guardado (2)',
        );
    });

    /** O primeiro pedido fica em voo até se chamar `release`. */
    function hold() {
        let release!: () => void;
        const gate = new Promise<void>((done) => (release = done));
        let first = true;
        vi.stubGlobal(
            'fetch',
            vi.fn(async (_: string, init: RequestInit) => {
                const body = JSON.parse(String(init.body));
                sent.push(body);

                if (first) {
                    first = false;
                    await gate;
                }

                return {
                    ok: true,
                    json: async () => ({
                        cells: body.cells.map(saved),
                        students: body.students.map(saved),
                    }),
                };
            }),
        );

        return async () => {
            release();
            await flushPromises();
            await settle();
        };
    }

    const stored = (points: string) => ({
        cells: { 'e1:q2': { state: 'scored', points, version: 1 } },
    });

    it('repor o valor enquanto outro vai a caminho não se perde', async () => {
        const release = hold();
        open(stored('6.00'));
        await type('e1', 'q2', '3');
        await vi.advanceTimersByTimeAsync(700);
        await type('e1', 'q2', '6');
        expect(wrapper!.get('[data-test="save-status"]').text()).not.toBe(
            'Guardado',
        );
        await release();

        expect(sent.at(-1)!.cells[0]).toMatchObject({
            points: '6.00',
            version: 2,
        });
        expect((input('e1', 'q2').element as HTMLInputElement).value).toBe('6');
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Guardado',
        );
    });

    it('limpar uma célula cujo valor vai a caminho limpa mesmo', async () => {
        const release = hold();
        open();
        await type('e1', 'q1', '5');
        await vi.advanceTimersByTimeAsync(700);
        await type('e1', 'q1', '');
        await release();

        expect(sent.at(-1)!.cells[0]).toMatchObject({
            state: 'pending',
            version: 1,
        });
        expect((input('e1', 'q1').element as HTMLInputElement).value).toBe('');
    });

    it('F e logo a seguir «—» não deixa a falta gravada', async () => {
        const release = hold();
        open();
        await input('e1', 'q1').trigger('keydown', { key: 'f' });
        await vi.advanceTimersByTimeAsync(700);
        await wrapper!.get('[data-test="grid-status-e1"]').setValue('pending');
        await release();

        expect(sent.at(-1)).toMatchObject({
            students: [{ status: 'pending', version: 1 }],
        });
    });

    it('Ctrl+F, Cmd+F e Alt+F não marcam falta', async () => {
        open();

        for (const modifier of ['ctrlKey', 'metaKey', 'altKey']) {
            await input('e1', 'q1').trigger('keydown', {
                key: 'f',
                [modifier]: true,
            });
        }

        await settle();

        expect(sent).toHaveLength(0);
    });

    it('uma célula inválida não deixa avançar para a conferência', async () => {
        open();
        await type('e1', 'q1', '8');
        await type('e1', 'q2', '99');
        await wrapper!.get('[data-test="open-review"]').trigger('click');
        await settle();

        expect(wrapper!.get('[data-test="review-blocked"]').text()).toContain(
            '1 célula assinalada',
        );
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('o rascunho de outro separador aberto não se toca; o de um fechado recupera-se', async () => {
        const draft = (points: number) =>
            JSON.stringify({
                savedAt: new Date().toISOString(),
                structuralFingerprint: 'x',
                cells: {
                    'e1:q1': {
                        state: 'scored',
                        points,
                        reason: null,
                        base: {
                            state: 'pending',
                            points: null,
                            reason: null,
                        },
                    },
                },
            });
        localStorage.setItem('lapis:grid-draft:o1:1:g1~aberto', draft(4));
        vi.stubGlobal('navigator', {
            locks: {
                request: async (
                    _: string,
                    __: unknown,
                    callback: (lock: unknown) => unknown,
                ) => void callback({}),
                query: async () => ({
                    held: [{ name: 'lapis:he-grid-tab:aberto' }],
                }),
            },
        });
        open();
        await settle();

        expect(sent).toHaveLength(0);
        expect(
            localStorage.getItem('lapis:grid-draft:o1:1:g1~aberto'),
        ).not.toBeNull();
        wrapper!.unmount();
        resetUnsavedFormsForTests();

        localStorage.setItem('lapis:grid-draft:o1:1:g1~fechado', draft(7));
        open();
        await settle();

        expect(sent.at(-1)!.cells[0]).toMatchObject({ points: '7.00' });
        expect(
            localStorage.getItem('lapis:grid-draft:o1:1:g1~fechado'),
        ).toBeNull();
    });

    it('a recusa das condições diz o motivo e guarda o que se escreveu', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 403,
                json: async () => ({
                    reason: 'higher_education_conditions',
                    message:
                        'Antes de alterar, é preciso aceitar as condições.',
                }),
            })),
        );
        open();
        await type('e1', 'q1', '8');
        await settle();

        const failure = wrapper!.get('[data-test="save-failure"]');
        expect(failure.text()).toContain('aceitar as condições');
        expect(failure.text()).not.toContain('Já não pode alterar');
        expect(failure.get('a').attributes('href')).toBe('/superior/condicoes');
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Por guardar',
        );
    });

    it('sem a autenticação em dois passos, a recusa leva a Configurações › Segurança', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 403,
                json: async () => ({
                    reason: 'higher_education_conditions',
                    message:
                        'Para alterar dados do ensino superior é preciso ter a autenticação em dois passos ativa (Configurações › Segurança). Nada foi gravado.',
                    action: {
                        label: 'Ativar a autenticação de dois fatores',
                        href: '/settings/security',
                    },
                }),
            })),
        );
        open();
        await type('e1', 'q1', '8');
        await settle();

        const link = wrapper!.get('[data-test="save-failure-conditions-link"]');
        expect(link.attributes('href')).toBe('/settings/security');
        expect(link.text()).toBe('Ativar a autenticação de dois fatores');
    });

    it('às 00:00 da data das condições de utilização, a recusa diz o motivo e leva a aceitá-las; o rascunho fica', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 403,
                json: async () => ({
                    reason: 'legal_acceptance',
                    message:
                        'Para criar ou alterar informação, aceite primeiro as condições de utilização atualizadas.',
                    action: {
                        label: 'Rever e aceitar',
                        href: '/condicoes-de-utilizacao/atualizacao',
                    },
                }),
            })),
        );
        open();
        await type('e1', 'q1', '8');
        await settle();

        const failure = wrapper!.get('[data-test="save-failure"]');
        expect(failure.text()).toContain('aceite primeiro as condições');
        expect(failure.text()).not.toContain('Já não pode alterar');
        const link = wrapper!.get('[data-test="save-failure-conditions-link"]');
        expect(link.attributes('href')).toBe(
            '/condicoes-de-utilizacao/atualizacao',
        );
        expect(link.attributes('target')).toBe('_blank');
        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Por guardar',
        );
    });

    const conflict = (cell: Record<string, unknown>) => ({
        ...cell,
        result: 'conflict',
        state: 'scored',
        points: '9.00',
        version: 1,
    });
    const other = {
        cells: { 'e1:q1': { state: 'scored', points: '9.00', version: 1 } },
    };

    function reopen(overrides: Partial<ReturnType<typeof props>>) {
        wrapper!.unmount();
        resetUnsavedFormsForTests();
        open(overrides);
    }

    it('um conflito continua em conflito depois de recarregar, uma e outra vez', async () => {
        reply(conflict);
        open();
        await type('e1', 'q1', '4');
        await settle();
        sent = [];
        reply(saved);

        for (let round = 0; round < 2; round++) {
            reopen(other);
            await settle();

            expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
                'Em conflito (1)',
            );
            expect(sent).toHaveLength(0);
        }

        await wrapper!.get('[data-test="use-mine"]').trigger('click');
        await settle();

        expect(sent[0].cells[0]).toMatchObject({ points: '4.00', version: 1 });
    });

    it('o mesmo para o estado do estudante', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async (_: string, init: RequestInit) => {
                const body = JSON.parse(String(init.body));
                sent.push(body);

                return {
                    ok: true,
                    json: async () => ({
                        cells: [],
                        students: body.students.map(
                            (student: Record<string, unknown>) => ({
                                ...student,
                                result: 'conflict',
                                status: 'excused',
                                version: 1,
                            }),
                        ),
                    }),
                };
            }),
        );
        open();
        await wrapper!.get('[data-test="grid-status-e1"]').setValue('absent');
        await settle();
        sent = [];
        reply(saved);
        reopen({ statuses: { e1: { status: 'excused', version: 1 } } });
        await settle();

        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Em conflito (1)',
        );
        expect(sent).toHaveLength(0);
    });

    it('um rascunho sem base restaurado duas vezes nunca se aplica sozinho', async () => {
        localStorage.setItem(
            'lapis:grid-draft:o1:1:g1~antigo',
            JSON.stringify({
                savedAt: new Date().toISOString(),
                structuralFingerprint: 'x',
                cells: {
                    'e1:q1': { state: 'scored', points: 4, reason: null },
                },
            }),
        );
        open();
        await settle();
        reopen({});
        await settle();

        expect(wrapper!.get('[data-test="save-status"]').text()).toBe(
            'Em conflito (1)',
        );
        expect(sent).toHaveLength(0);
    });

    it('conferir com as condições pendentes diz o motivo certo', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 403,
                json: async () => ({
                    reason: 'higher_education_conditions',
                    message: 'É preciso aceitar as condições.',
                }),
            })),
        );
        open();
        await type('e1', 'q1', '8');
        await wrapper!.get('[data-test="open-review"]').trigger('click');
        await settle();

        expect(wrapper!.get('[data-test="review-blocked"]').text()).toContain(
            'aceitar as condições',
        );
        expect(router.visit).not.toHaveBeenCalled();
    });
});
