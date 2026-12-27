import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import Grid from './Grid.vue';

/** A correção por questões: teclado, assinalar o inválido, gravar sozinha, rascunho e conflito. */
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
    router: { visit: vi.fn(), on: vi.fn(() => () => undefined) },
    usePage: () => ({ url: '/superior/grelhas/g1', props: {} }),
}));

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
        expect(
            wrapper!.get('[data-test="save-failure"]').text(),
        ).toContain('Sem ligação');
        wrapper!.unmount();
        resetUnsavedFormsForTests();

        reply(saved);
        // Entretanto outro aparelho gravou a Q2.
        open({
            cells: { 'e1:q2': { state: 'scored', points: '2.00', version: 3 } },
        });
        await settle();

        expect(
            wrapper!.get('[data-test="draft-restored"]').text(),
        ).toContain('2 alterações');
        expect(sent.at(-1)!.cells).toEqual([
            expect.objectContaining({ item: 'q1', points: '8.00' }),
        ]);
        expect(wrapper!.get('[data-test="grid-conflicts"]').text()).toContain(
            'Manter o guardado (2)',
        );
    });
});
