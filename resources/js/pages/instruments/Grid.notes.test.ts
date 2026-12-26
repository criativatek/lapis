import { flushPromises, mount } from '@vue/test-utils';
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

// reka-ui mede o gatilho do tooltip com um ResizeObserver, que o jsdom não tem. Volta a pôr-se em
// cada teste porque o afterEach limpa os globais (o fetch de cada caso).
function stubResizeObserver(): void {
    vi.stubGlobal(
        'ResizeObserver',
        class {
            observe = vi.fn();
            unobserve = vi.fn();
            disconnect = vi.fn();
        },
    );
}

const items = [
    { id: 100, ulid: 'item-q1', group_index: 0, code: 'Q1', label: null, has_criterion_note: false, points_possible: 5, is_bonus: false, domains: [] },
    { id: 101, ulid: 'item-q2', group_index: 0, code: 'Q2', label: null, has_criterion_note: true, points_possible: 5, is_bonus: false, domains: [] },
];

// A grelha só sabe se a questão tem comentário: o texto chega por `GET …/items/{ulid}/note` ao abrir.
function replyWith(note: string | null) {
    return vi.fn<(url: string, init?: RequestInit) => Promise<Response>>(
        async () => new Response(JSON.stringify({ note }), { status: 200, headers: { 'Content-Type': 'application/json' } }),
    );
}

function build(instrument: Record<string, unknown> = {}, overrides: Record<string, unknown> = {}) {
    return mount(Grid, {
        attachTo: document.body,
        props: {
            instrument: {
                ulid: 'i', title: 'Ficha', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false,
                pending_count: 0, applicable_count: 1, completed_count: 0, completed_at: null, pending_students: [], status: 'applied',
                cancellation_reason: null, total_points: 10, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre',
                ...instrument,
            },
            can_edit: true,
            items,
            students: [{ enrollment_id: 1, name: 'Aluno Um', photo_url: null, class_number: 1, enrolled_on: '2026-01-01', is_late_entry: false, joined_after_instrument: false }],
            scores: [],
            states: [
                { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
                { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            ],
            scaleBands: [],
            official: { status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [], students: {} },
            ...overrides,
        },
    });
}

describe('instruments/Grid — comentário por questão', () => {
    beforeEach(() => {
        inertia.put.mockReset();
        stubResizeObserver();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('só a questão com comentário tem indicador; as outras são só o código, mesmo para quem edita (sem «+» em todos os cabeçalhos)', () => {
        for (const canEdit of [true, false]) {
            const wrapper = build({}, { can_edit: canEdit });

            expect(wrapper.findAll('[data-testid="criterion-note-trigger"]')).toHaveLength(1);
            expect(wrapper.get('[data-testid="criterion-note-trigger"]').text()).toBe('Q2');
            expect(wrapper.get('[data-testid="criterion-note-trigger"]').attributes('aria-label')).toBe('Q2 — com critérios de correção');
            expect(wrapper.find('[data-testid="criterion-note-icon-add"]').exists()).toBe(false);
            expect(wrapper.text()).toContain('Q1');
            wrapper.unmount();
        }
    });

    it('a grelha não traz o texto: o comentário lê-se ao abrir, no endpoint da questão', async () => {
        const fetchMock = replyWith('Audibilidade 5 + dicção 10');
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = build({}, { can_edit: false });

        await wrapper.get('[data-testid="criterion-note-trigger"]').trigger('focus');
        await flushPromises();
        expect(document.body.textContent).not.toContain('Audibilidade');
        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.get('[data-testid="criterion-note-trigger"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toBe('/instruments/i/items/item-q2/note');
        expect(document.body.querySelector('[data-testid="criterion-note-text"]')?.textContent).toBe('Audibilidade 5 + dicção 10');
        expect(document.body.querySelector('[data-testid="criterion-note-input"]')).toBeNull();
    });

    it('quem pode editar só grava depois de o texto chegar, e grava com o PUT certo', async () => {
        let release: (reply: Response) => void = () => undefined;
        vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((resolve) => (release = resolve))));
        const wrapper = build();

        await wrapper.get('[data-testid="criterion-note-trigger"]').trigger('click');
        await flushPromises();
        expect(document.body.querySelector('[data-testid="criterion-note-loading"]')).not.toBeNull();
        expect(document.body.querySelector('[data-testid="criterion-note-input"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="criterion-note-save"]')).toBeNull();

        release(new Response(JSON.stringify({ note: 'Audibilidade 5 + dicção 10' }), { status: 200 }));
        await flushPromises();

        const input = document.body.querySelector<HTMLTextAreaElement>('[data-testid="criterion-note-input"]')!;
        expect(input.value).toBe('Audibilidade 5 + dicção 10');
        input.value = '  Nível 4 exige contacto visual  ';
        input.dispatchEvent(new Event('input'));
        await flushPromises();
        document.body.querySelector<HTMLButtonElement>('[data-testid="criterion-note-save"]')!.click();
        await flushPromises();

        expect(inertia.put).toHaveBeenCalledTimes(1);
        expect(inertia.put.mock.calls[0][0]).toBe('/instruments/i/items/notes');
        expect(inertia.put.mock.calls[0][1]).toEqual({ notes: { 101: 'Nível 4 exige contacto visual' } });
        expect(inertia.put.mock.calls[0][2]).toMatchObject({ preserveScroll: true, preserveState: true, only: [] });
    });

    it('«Apagar critérios» envia o texto vazio e a questão volta a ser só o código', async () => {
        vi.stubGlobal('fetch', replyWith('Audibilidade 5 + dicção 10'));
        inertia.put.mockImplementation((_url: string, _data: unknown, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            options.onSuccess?.();
            options.onFinish?.();
        });
        const wrapper = build();

        await wrapper.get('[data-testid="criterion-note-trigger"]').trigger('click');
        await flushPromises();
        document.body.querySelector<HTMLButtonElement>('[data-testid="criterion-note-delete"]')!.click();
        await flushPromises();

        expect(inertia.put.mock.calls[0][1]).toEqual({ notes: { 101: '' } });
        expect(wrapper.find('[data-testid="criterion-note-trigger"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Q2');
    });

    it('se a leitura falhar, diz-o e deixa tentar de novo, sem campo para gravar', async () => {
        const fetchMock = vi
            .fn<(url: string, init?: RequestInit) => Promise<Response>>()
            .mockResolvedValueOnce(new Response('', { status: 500 }))
            .mockResolvedValueOnce(new Response(JSON.stringify({ note: 'Segunda tentativa' }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = build();

        await wrapper.get('[data-testid="criterion-note-trigger"]').trigger('click');
        await flushPromises();

        expect(document.body.querySelector('[data-testid="criterion-note-load-failed"]')?.textContent).toContain('Não foi possível ler os critérios de correção.');
        expect(document.body.querySelector('[data-testid="criterion-note-input"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="criterion-note-save"]')).toBeNull();

        document.body.querySelector<HTMLButtonElement>('[data-testid="criterion-note-retry"]')!.click();
        await flushPromises();

        expect(document.body.querySelector<HTMLTextAreaElement>('[data-testid="criterion-note-input"]')?.value).toBe('Segunda tentativa');
    });

    it('sem can_edit, ou com o elemento anulado, abre só para ler', async () => {
        vi.stubGlobal('fetch', replyWith('Audibilidade 5 + dicção 10'));
        const readOnly = build({}, { can_edit: false });
        await readOnly.get('[data-testid="criterion-note-trigger"]').trigger('click');
        await flushPromises();
        expect(document.body.querySelector('[data-testid="criterion-note-input"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="criterion-note-text"]')).not.toBeNull();
        readOnly.unmount();
        document.body.innerHTML = '';

        const cancelled = build({ status: 'cancelled' });
        await cancelled.get('[data-testid="criterion-note-trigger"]').trigger('click');
        await flushPromises();
        expect(document.body.querySelector('[data-testid="criterion-note-input"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="criterion-note-save"]')).toBeNull();
        expect(cancelled.findAll('[data-testid="criterion-note-trigger"]')).toHaveLength(1);
    });
});
