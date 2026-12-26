import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

const inertia = vi.hoisted(() => ({ put: vi.fn(), post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { on: () => () => {}, post: inertia.post, put: inertia.put },
    useForm: () => ({ reason: '', errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn(), post: vi.fn() }),
    usePage: () => ({ props: { auth: { user: { id: 17 }, organization: { ulid: 'organization-a' } } } }),
}));

const groups = [{ ulid: 'g0', label: 'GRUPO I' }, { ulid: 'g1', label: 'GRUPO II' }];

// Q1..Q5; Q2 já tem conteúdo, Q4 também. Q1–Q3 no grupo I, Q4–Q5 no grupo II.
const items = [
    { id: 100, group_index: 0, code: 'Q1', label: null, points_possible: 5, is_bonus: false, domains: [] },
    { id: 101, group_index: 0, code: 'Q2', label: 'Inferências', points_possible: 5, is_bonus: false, domains: [] },
    { id: 102, group_index: 0, code: 'Q3', label: null, points_possible: 5, is_bonus: false, domains: [] },
    { id: 103, group_index: 1, code: 'Q4', label: 'Gramática', points_possible: 5, is_bonus: false, domains: [] },
    { id: 104, group_index: 1, code: 'Q5', label: null, points_possible: 5, is_bonus: false, domains: [] },
];

const student = { enrollment_id: 1, name: 'Aluno Um', photo_url: null, class_number: 1, enrolled_on: '2026-01-01', is_late_entry: false, joined_after_instrument: false };

let wrapper: VueWrapper;

function build(overrides: Record<string, unknown> = {}) {
    wrapper = mount(Grid, {
        attachTo: document.body,
        props: {
            instrument: {
                ulid: 'i', title: 'Ficha', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false,
                pending_count: 0, applicable_count: 1, completed_count: 0, completed_at: null, pending_students: [], status: 'applied',
                cancellation_reason: null, total_points: 25, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre',
            },
            groups,
            items,
            students: [student],
            scores: [],
            states: [{ value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false }],
            scaleBands: [],
            official: { status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [], students: {} },
            ...overrides,
        },
    });

    return wrapper;
}

const body = () => document.body;
const query = <T extends Element>(selector: string) => body().querySelector<T>(selector)!;

async function openDialog(): Promise<void> {
    await wrapper.get('[data-testid="content-bulk-open"]').trigger('click');
    await flushPromises();
}

async function setSelect(testId: string, value: number): Promise<void> {
    const select = query<HTMLSelectElement>(`[data-testid="${testId}"]`);

    select.value = String(value);
    select.dispatchEvent(new Event('change'));
    await flushPromises();
}

async function typeContent(text: string): Promise<void> {
    const input = query<HTMLInputElement>('[data-testid="content-bulk-text"]');

    input.value = text;
    input.dispatchEvent(new Event('input'));
    await flushPromises();
}

const preview = () => query('[data-testid="content-bulk-preview"]').textContent?.trim();

describe('instruments/Grid — aplicar o conteúdo a várias questões', () => {
    beforeEach(() => {
        inertia.put.mockReset();
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('por intervalo: pré-visualiza e grava só as vazias com um único PUT', async () => {
        build();
        await openDialog();
        await typeContent('  Texto narrativo ');
        await setSelect('content-bulk-from', 100);
        await setSelect('content-bulk-to', 104);

        // Q2 e Q4 já têm outro conteúdo e, por omissão, mantêm-se.
        expect(preview()).toBe('Vai aplicar a 3 questões (Q1, Q3, Q5). 2 têm outro conteúdo e mantêm-se.');
        expect((query('[data-testid="content-bulk-only-empty"]') as HTMLInputElement).checked).toBe(true);

        query<HTMLButtonElement>('[data-testid="content-bulk-apply"]').click();
        await flushPromises();

        expect(inertia.put).toHaveBeenCalledTimes(1);
        expect(inertia.put.mock.calls[0][0]).toBe('/instruments/i/items/labels');
        expect(inertia.put.mock.calls[0][1]).toEqual({ labels: { 100: 'Texto narrativo', 102: 'Texto narrativo', 104: 'Texto narrativo' } });
    });

    it('sem «só nas vazias» avisa o que será substituído e inclui-as no PUT', async () => {
        build();
        await openDialog();
        await typeContent('Texto');
        await setSelect('content-bulk-from', 101);
        await setSelect('content-bulk-to', 103);
        query<HTMLInputElement>('[data-testid="content-bulk-only-empty"]').click();
        await flushPromises();

        expect(preview()).toBe('Vai aplicar a 3 questões (Q2 a Q4). 2 já têm outro conteúdo e serão substituídas.');

        query<HTMLButtonElement>('[data-testid="content-bulk-apply"]').click();
        await flushPromises();

        expect(inertia.put).toHaveBeenCalledTimes(1);
        expect(inertia.put.mock.calls[0][1]).toEqual({ labels: { 101: 'Texto', 102: 'Texto', 103: 'Texto' } });
    });

    it('o intervalo aceita os extremos por qualquer ordem', async () => {
        build();
        await openDialog();
        await typeContent('X');
        await setSelect('content-bulk-from', 104);
        await setSelect('content-bulk-to', 102);

        expect(preview()).toBe('Vai aplicar a 2 questões (Q3, Q5). 1 tem outro conteúdo e mantém-se.');
    });

    it('por grupo inteiro', async () => {
        build();
        await openDialog();
        await typeContent('Oralidade');
        query<HTMLInputElement>('[data-testid="content-bulk-mode-group"]').click();
        await flushPromises();
        await setSelect('content-bulk-group', 1);

        expect(preview()).toBe('Vai aplicar a 1 questão (Q5). 1 tem outro conteúdo e mantém-se.');

        query<HTMLButtonElement>('[data-testid="content-bulk-apply"]').click();
        await flushPromises();

        expect(inertia.put.mock.calls[0][1]).toEqual({ labels: { 104: 'Oralidade' } });
    });

    it('por caixas de seleção individuais', async () => {
        build();
        await openDialog();
        await typeContent('Léxico');
        query<HTMLInputElement>('[data-testid="content-bulk-mode-pick"]').click();
        await flushPromises();

        expect(preview()).toBe('Escolha pelo menos uma questão.');

        const boxes = body().querySelectorAll<HTMLInputElement>('[data-testid="content-bulk-pick"]');

        boxes[0].click();
        await flushPromises();
        boxes[4].click();
        await flushPromises();
        query<HTMLButtonElement>('[data-testid="content-bulk-apply"]').click();
        await flushPromises();

        expect(inertia.put.mock.calls[0][1]).toEqual({ labels: { 100: 'Léxico', 104: 'Léxico' } });
    });

    it('sem conteúdo escrito não se pode aplicar', async () => {
        build();
        await openDialog();

        expect(preview()).toBe('Escreva o conteúdo a aplicar.');
        expect(query<HTMLButtonElement>('[data-testid="content-bulk-apply"]').disabled).toBe(true);
    });

    it('sem grupos não oferece «um grupo inteiro»', async () => {
        build({ groups: [], items: items.map((item) => ({ ...item, group_index: 0 })) });
        await openDialog();

        expect(body().querySelector('[data-testid="content-bulk-mode-group"]')).toBeNull();
    });

    it('com a correção anulada não há ação para aplicar', () => {
        build({ instrument: { ...({} as object), ulid: 'i', title: 'F', applied_on: '2026-10-20', status_label: 'Anulado', is_completed: false, can_complete: false, pending_count: 0, applicable_count: 1, completed_count: 0, completed_at: null, pending_students: [], status: 'cancelled', cancellation_reason: 'x', total_points: 25, class_label: 'c', class_ulid: 'c', period: 'p' } });

        expect(wrapper.find('[data-testid="content-bulk-open"]').exists()).toBe(false);
    });
});

describe('instruments/Grid — atalho e sugestões de conteúdo', () => {
    beforeEach(() => {
        inertia.put.mockReset();
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('Ctrl+Shift+↓ copia o conteúdo para a seguinte vazia num só PUT e passa-lhe o foco', async () => {
        build();
        const inputs = wrapper.findAll<HTMLInputElement>('[data-testid="content-input"]');

        expect(inputs[1].attributes('aria-keyshortcuts')).toBe('Control+Shift+ArrowDown');
        expect(inputs[1].attributes('title')).toContain('Ctrl+Shift+↓');

        // Q2 «Inferências» → Q3 (vazia).
        await inputs[1].trigger('keydown', { key: 'ArrowDown', ctrlKey: true, shiftKey: true });

        expect(inertia.put).toHaveBeenCalledTimes(1);
        expect(inertia.put.mock.calls[0][1]).toEqual({ labels: { 101: 'Inferências', 102: 'Inferências' } });
        expect(inputs[2].element.value).toBe('Inferências');
        expect(document.activeElement).toBe(inputs[2].element);
    });

    it('não substitui a seguinte se já tiver conteúdo, mas passa-lhe o foco', async () => {
        build();
        const inputs = wrapper.findAll<HTMLInputElement>('[data-testid="content-input"]');

        await inputs[2].setValue('Algo');
        inertia.put.mockReset();
        await inputs[2].trigger('keydown', { key: 'ArrowDown', ctrlKey: true, shiftKey: true });

        expect(inputs[3].element.value).toBe('Gramática');
        expect(inertia.put).not.toHaveBeenCalled();
    });

    it('as setas sem as três teclas não disparam o atalho', async () => {
        build();

        await wrapper.findAll('[data-testid="content-input"]')[1].trigger('keydown', { key: 'ArrowDown', ctrlKey: true });

        expect(inertia.put).not.toHaveBeenCalled();
    });

    it('as sugestões do servidor chegam aos inputs por datalist', () => {
        build({ contentSuggestions: ['Texto narrativo', 'Inferências'] });

        const datalist = wrapper.get('[data-testid="content-suggestions"]');

        expect(datalist.findAll('option').map((option) => option.attributes('value'))).toEqual(['Texto narrativo', 'Inferências']);

        for (const input of wrapper.findAll('[data-testid="content-input"]')) {
            expect(input.attributes('list')).toBe(datalist.attributes('id'));
        }
    });

    it('sem sugestões não há datalist nem atributo list', () => {
        build();

        expect(wrapper.find('[data-testid="content-suggestions"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="content-input"]').attributes('list')).toBeUndefined();
    });
});
