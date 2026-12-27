import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import Grid from './Grid.vue';

/**
 * ANULAR / REFAZER NA GRELHA (E16 — Produtividade docente).
 *
 * O histórico vive na página; anular escreve o valor pelo mesmo caminho da edição
 * (célula por guardar + gravação automática/«Guardar»), nunca por fora.
 */

const inertia = vi.hoisted(() => ({
    page: {
        props: {
            auth: {
                user: { id: 17 },
                organization: { ulid: 'organization-a' },
            },
        },
    },
    post: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { on: () => () => {}, post: inertia.post },
    useForm: () => ({
        reason: '',
        errors: {},
        processing: false,
        reset: vi.fn(),
        clearErrors: vi.fn(),
        post: vi.fn(),
    }),
    usePage: () => inertia.page,
}));

const item = {
    id: 31,
    code: 'Q1',
    label: 'Questão 1',
    points_possible: 20,
    is_bonus: false,
    domains: [{ domain_id: 4, name: 'Conhecimento', percent: 100 }],
};

function props() {
    return {
        instrument: {
            ulid: 'instrument-a',
            title: 'Teste',
            applied_on: '2026-08-24',
            status_label: 'Em correção',
            is_completed: false,
            can_complete: false,
            pending_count: 1,
            applicable_count: 1,
            completed_count: 0,
            completed_at: null,
            pending_students: ['Aluno Teste'],
            status: 'applied',
            cancellation_reason: null,
            total_points: 20,
            class_label: '7.º A',
            class_ulid: 'class-a',
            period: '1.º período',
        },
        items: [item],
        students: [{
            enrollment_id: 11,
            name: 'Aluno Teste',
            photo_url: null,
            class_number: 1,
            enrolled_on: '2026-01-01',
            is_late_entry: false,
            joined_after_instrument: false,
        }],
        scores: [{
            enrollment_id: 11,
            instrument_item_id: 31,
            result_state: 'pending',
            points_earned: null,
            state_reason: null,
            lock_version: 7,
        }],
        states: [
            { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
            { value: 'assessed', label: 'Avaliado', carries_value: true, resolves: true },
            { value: 'absent', label: 'Faltou', carries_value: false, resolves: true },
        ],
        scaleBands: [
            { label: 'Insuficiente', band_min: '0', band_max: '49.4', sequence: 1, is_negative: true },
            { label: 'Suficiente', band_min: '49.5', band_max: '100', sequence: 2, is_negative: false },
        ],
        official: {
            status: 'official' as 'official' | 'provisional',
            label: 'Desempenho por domínio',
            threshold: '49.5' as string | null,
            domains: [{ key: 'd4', id: 4, name: 'Conhecimento' }],
            students: {
                11: {
                    status: 'classified',
                    status_label: 'Classificado',
                    global: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    weighted: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    domains: {
                        d4: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    },
                },
            },
        },
    };
}

type PostOptions = {
    onSuccess: (page: unknown) => void;
    onError: (errors: Record<string, string>) => void;
    onFinish: () => void;
};

type PostCall = { url: string; data: { cells: Record<string, unknown>[]; autosave: boolean }; options: PostOptions };

function postCalls(): PostCall[] {
    return inertia.post.mock.calls.map((call) => ({ url: call[0] as string, data: call[1] as PostCall['data'], options: call[2] as PostOptions }));
}

/** O servidor aceitou: as versões novas chegam na flash, como no controlador. */
function resolveSaved(call: PostCall, lockVersion: number): void {
    call.options.onSuccess({
        flash: {
            scoreSaveResult: {
                written: call.data.cells.length,
                versions: call.data.cells.map((cell) => ({ enrollment_id: cell.enrollment_id, instrument_item_id: cell.instrument_item_id, lock_version: lockVersion })),
                stale: [],
            },
        },
    });
    call.options.onFinish();
}

async function typePoints(wrapper: VueWrapper, points: string, leave = true): Promise<void> {
    const input = wrapper.get('input[data-cell="0-0"]');

    await input.setValue(points);

    if (leave) {
        await input.trigger('blur');
    }
}


function undoButton(wrapper: VueWrapper) {
    return wrapper.get('[data-testid="grid-undo"]');
}

function redoButton(wrapper: VueWrapper) {
    return wrapper.get('[data-testid="grid-redo"]');
}

function pressOn(target: Element, init: KeyboardEventInit): KeyboardEvent {
    const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init });

    target.dispatchEvent(event);

    return event;
}

describe('instruments/Grid — anular e refazer', () => {
    const wrappers: VueWrapper[] = [];

    beforeEach(() => {
        vi.useFakeTimers();
        inertia.post.mockReset();
        localStorage.clear();
        Object.defineProperty(navigator, 'onLine', { configurable: true, value: true });
    });

    afterEach(() => {
        for (const wrapper of wrappers.splice(0)) {
            wrapper.unmount();
        }

        vi.useRealTimers();
    });

    function mountGrid(extra: Record<string, unknown> = {}): VueWrapper {
        const wrapper = mount(Grid, { props: { ...props(), ...extra }, attachTo: document.body });

        wrappers.push(wrapper);

        return wrapper;
    }

    function twoItems() {
        const base = props();

        return {
            items: [item, { ...item, id: 32, code: 'Q2', label: 'Questão 2' }],
            scores: [
                ...base.scores,
                { enrollment_id: 11, instrument_item_id: 32, result_state: 'pending', points_earned: null, state_reason: null, lock_version: 3 },
            ],
        };
    }

    it('começa sem nada a anular nem a refazer', () => {
        const wrapper = mountGrid();

        expect(undoButton(wrapper).attributes('disabled')).toBeDefined();
        expect(redoButton(wrapper).attributes('disabled')).toBeDefined();
        expect(undoButton(wrapper).attributes('aria-keyshortcuts')).toContain('Control+Z');
        expect(redoButton(wrapper).attributes('aria-keyshortcuts')).toContain('Control+Y');
    });

    // N6 (revisão crítica): «Desfazer», nunca «Anular» — a mesma barra tem «Anular elemento de avaliação».
    it('chama «Desfazer» ao botão de desfazer, para não se confundir com anular o elemento', () => {
        const wrapper = mountGrid();

        expect(undoButton(wrapper).text()).toBe('Desfazer');
        expect(undoButton(wrapper).attributes('title')).toBe('Nada para desfazer (Ctrl+Z)');
        expect(wrapper.find('[aria-label="Desfazer e refazer classificações"]').exists()).toBe(true);
    });

    it('anula e refaz uma classificação pelo botão, deixando a célula por guardar', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '13');
        expect(undoButton(wrapper).attributes('disabled')).toBeUndefined();

        await undoButton(wrapper).trigger('click');
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('');
        expect(wrapper.get('[data-testid="undo-notice"]').text()).toContain('Anulado');
        expect(redoButton(wrapper).attributes('disabled')).toBeUndefined();

        await redoButton(wrapper).trigger('click');
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('13');
    });

    it('anula depois de a gravação automática ter levado o valor: grava o anterior pelo mesmo pedido', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '13');
        await vi.advanceTimersByTimeAsync(3000);
        resolveSaved(postCalls()[0], 8);
        await nextTick();

        await undoButton(wrapper).trigger('click');
        await vi.advanceTimersByTimeAsync(3000);

        const calls = postCalls();
        expect(calls).toHaveLength(2);
        expect(calls[1].url).toBe('/instruments/instrument-a/scores');
        expect(calls[1].data.cells).toEqual([
            expect.objectContaining({ enrollment_id: 11, instrument_item_id: 31, result_state: 'pending', points_earned: null, lock_version: 8 }),
        ]);
    });

    it('Ctrl+Z e Ctrl+Y / Ctrl+Shift+Z / Cmd+Shift+Z atuam quando o foco não está a escrever texto', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '13');
        (document.activeElement as HTMLElement | null)?.blur();

        expect(pressOn(document.body, { key: 'z', ctrlKey: true }).defaultPrevented).toBe(true);
        await nextTick();
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('');

        expect(pressOn(document.body, { key: 'y', ctrlKey: true }).defaultPrevented).toBe(true);
        await nextTick();
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('13');

        pressOn(document.body, { key: 'z', metaKey: true });
        await nextTick();
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('');

        pressOn(document.body, { key: 'Z', metaKey: true, shiftKey: true });
        await nextTick();
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('13');

        pressOn(document.body, { key: 'z', ctrlKey: true });
        await nextTick();
        pressOn(document.body, { key: 'Z', ctrlKey: true, shiftKey: true });
        await nextTick();
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('13');
    });

    it('não rouba o Ctrl+Z nativo a quem está a escrever na caixa, nem em outros campos de texto', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '13');
        const input = wrapper.get('input[data-cell="0-0"]');

        // A meio da escrita (nada confirmado): o Ctrl+Z é da caixa.
        await input.setValue('14');
        expect(pressOn(input.element, { key: 'z', ctrlKey: true }).defaultPrevented).toBe(false);
        expect(wrapper.get('[data-testid="undo-notice"]').text()).toBe('');

        // Outro campo de texto da página (aqui, um textarea qualquer): nunca.
        const textarea = document.createElement('textarea');
        document.body.appendChild(textarea);
        expect(pressOn(textarea, { key: 'z', ctrlKey: true }).defaultPrevented).toBe(false);
        textarea.remove();
    });

    it('com a caixa focada mas sem texto por confirmar, o atalho atua sobre a grelha', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '13');
        const input = wrapper.get('input[data-cell="0-0"]');

        await input.trigger('focus');
        expect(pressOn(input.element, { key: 'z', ctrlKey: true }).defaultPrevented).toBe(true);
        await nextTick();
        expect((input.element as HTMLInputElement).value).toBe('');
    });

    it('uma ação nova depois de anular descarta o refazer; várias alterações anulam-se por ordem', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '10');
        await typePoints(wrapper, '12');
        await typePoints(wrapper, '15');

        await undoButton(wrapper).trigger('click');
        await undoButton(wrapper).trigger('click');
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('10');

        await typePoints(wrapper, '7');
        expect(redoButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('«Faltou» a toda a linha é uma só entrada: anula e refaz em conjunto', async () => {
        const wrapper = mountGrid(twoItems());

        await wrapper.get('select[aria-label="Estado de Aluno Teste em toda a avaliação"]').setValue('absent');

        const states = () => wrapper.findAll('select[aria-label^="Estado de Aluno Teste em Q"]').map((select) => (select.element as HTMLSelectElement).value);
        expect(states()).toEqual(['absent', 'absent']);

        await undoButton(wrapper).trigger('click');
        expect(states()).toEqual(['pending', 'pending']);
        expect(undoButton(wrapper).attributes('disabled')).toBeDefined();

        await redoButton(wrapper).trigger('click');
        expect(states()).toEqual(['absent', 'absent']);
    });

    it('não anula quando a célula mudou entretanto (resposta do servidor) e avisa', async () => {
        const wrapper = mountGrid();

        await typePoints(wrapper, '13');
        await vi.advanceTimersByTimeAsync(3000);

        postCalls()[0].options.onSuccess({
            flash: {
                scoreSaveResult: {
                    written: 0,
                    versions: [],
                    stale: [{ enrollment_id: 11, instrument_item_id: 31, result_state: 'assessed', points_earned: 5, state_reason: null, lock_version: 9 }],
                },
            },
        });
        postCalls()[0].options.onFinish();
        await nextTick();

        await undoButton(wrapper).trigger('click');

        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('5');
        expect(wrapper.get('[data-testid="undo-notice"]').text()).toContain('mudou entretanto');
        expect(undoButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('com a correção concluída não há controlos nem atalho', async () => {
        const base = props();
        const wrapper = mountGrid({ instrument: { ...base.instrument, is_completed: true } });

        expect(wrapper.find('[data-testid="grid-undo"]').exists()).toBe(false);
        expect(pressOn(document.body, { key: 'z', ctrlKey: true }).defaultPrevented).toBe(false);
    });

    it('ao sair da página o atalho deixa de estar ligado', async () => {
        const wrapper = mountGrid();

        wrapper.unmount();
        wrappers.pop();

        expect(pressOn(document.body, { key: 'z', ctrlKey: true }).defaultPrevented).toBe(false);
    });
});
