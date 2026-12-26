import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { computeStructuralFingerprint } from '@/composables/useGridDraft';
import Grid from './Grid.vue';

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

type ChannelListener = (event: MessageEvent) => void;

class MemoryBroadcastChannel {
    static channels = new Map<string, Set<MemoryBroadcastChannel>>();

    readonly name: string;
    private listeners = new Set<ChannelListener>();

    constructor(name: string) {
        this.name = name;
        const channels = MemoryBroadcastChannel.channels.get(name) ?? new Set();

        channels.add(this);
        MemoryBroadcastChannel.channels.set(name, channels);
    }

    addEventListener(type: string, listener: ChannelListener): void {
        if (type === 'message') {
            this.listeners.add(listener);
        }
    }

    removeEventListener(type: string, listener: ChannelListener): void {
        if (type === 'message') {
            this.listeners.delete(listener);
        }
    }

    postMessage(data: unknown): void {
        for (const channel of MemoryBroadcastChannel.channels.get(this.name) ?? []) {
            if (channel !== this) {
                for (const listener of channel.listeners) {
                    listener(new MessageEvent('message', { data }));
                }
            }
        }
    }

    close(): void {
        MemoryBroadcastChannel.channels.get(this.name)?.delete(this);
    }
}

const item = {
    id: 31,
    code: 'Q1',
    label: 'Questão 1',
    points_possible: 20,
    is_bonus: false,
    domains: [{ domain_id: 4, name: 'Conhecimento', percent: 100 }],
};

function props(instrumentUlid = 'instrument-a') {
    return {
        instrument: {
            ulid: instrumentUlid,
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
                    domains: {
                        d4: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    },
                },
            },
        },
    };
}

function draftKey(instrumentUlid = 'instrument-a', organizationUlid = 'organization-a', userId = 17): string {
    return `lapis:grid-draft:${organizationUlid}:${userId}:${instrumentUlid}`;
}

function storeDraft(options: { instrumentUlid?: string; organizationUlid?: string; userId?: number; fingerprint?: string; points?: number; cells?: Record<string, { state: string; points: number | null; reason: string | null }>; base?: { state: string; points: number | null; reason: string | null } | null } = {}): void {
    const base = options.base === undefined ? { state: 'pending', points: null, reason: null } : options.base;

    localStorage.setItem(
        draftKey(options.instrumentUlid, options.organizationUlid, options.userId),
        JSON.stringify({
            savedAt: '2026-08-24T10:30:00.000Z',
            structuralFingerprint: options.fingerprint ?? computeStructuralFingerprint([item]),
            cells: options.cells ?? {
                '11:31': { state: 'assessed', points: options.points ?? 14, reason: null, ...(base ? { base } : {}) },
            },
        }),
    );
}

function mountGrid(instrumentUlid = 'instrument-a'): VueWrapper {
    return mount(Grid, { props: props(instrumentUlid) });
}

async function editPoints(wrapper: VueWrapper, points: string): Promise<void> {
    await wrapper.get('input[data-cell="0-0"]').setValue(points);
}

function button(wrapper: VueWrapper, label: string) {
    return wrapper.findAll('button').find((candidate) => candidate.text().includes(label));
}

describe('Grid local protection integration', () => {
    const wrappers: VueWrapper[] = [];

    beforeEach(() => {
        vi.useFakeTimers();
        // Um dia depois do `savedAt` dos rascunhos guardados pelos testes: dentro da validade.
        vi.setSystemTime(new Date('2026-08-25T10:30:00.000Z'));
        localStorage.clear();
        inertia.page.props.auth.user.id = 17;
        inertia.page.props.auth.organization.ulid = 'organization-a';
        Object.defineProperty(navigator, 'onLine', { configurable: true, value: true });
        MemoryBroadcastChannel.channels.clear();
        Object.defineProperty(globalThis, 'BroadcastChannel', { configurable: true, value: MemoryBroadcastChannel });
    });

    afterEach(() => {
        for (const wrapper of wrappers.splice(0)) {
            wrapper.unmount();
        }

        vi.useRealTimers();
    });

    function trackedMount(instrumentUlid = 'instrument-a'): VueWrapper {
        const wrapper = mountGrid(instrumentUlid);

        wrappers.push(wrapper);

        return wrapper;
    }

    it('creates a local draft when a cell is edited', async () => {
        const wrapper = trackedMount();

        await editPoints(wrapper, '13');
        vi.advanceTimersByTime(400);

        expect(JSON.parse(localStorage.getItem(draftKey())!)).toMatchObject({
            cells: { '11:31': { state: 'assessed', points: 13, reason: null } },
        });
    });

    it('offers a compatible draft after remount and recovers it as dirty', async () => {
        storeDraft();
        const wrapper = trackedMount();
        await nextTick();

        expect(wrapper.text()).toContain('Encontrámos alterações não guardadas desta grelha');
        expect(wrapper.text()).toContain('1 célula');

        await button(wrapper, 'Recuperar alterações')!.trigger('click');

        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('14');
        expect(wrapper.text()).toContain('Alterações por guardar.');
        expect(wrapper.text()).toContain('1 alteração');
    });

    it('ignores a compatible draft without changing the server-backed cell', async () => {
        storeDraft();
        const wrapper = trackedMount();
        await nextTick();

        await button(wrapper, 'Ignorar rascunho')!.trigger('click');

        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('');
        expect(wrapper.text()).not.toContain('Alterações por guardar');
        expect(localStorage.getItem(draftKey())).toBeNull();
    });

    it.each([
        ['instrumento', { instrumentUlid: 'instrument-b' }],
        ['organização', { organizationUlid: 'organization-b' }],
        ['utilizador', { userId: 99 }],
    ])('does not offer a draft from another %s scope', async (_, scope) => {
        storeDraft(scope);
        const wrapper = trackedMount();
        await nextTick();

        expect(wrapper.text()).not.toContain('Encontrámos alterações não guardadas desta grelha');
    });

    it('shows but never applies a structurally incompatible draft', async () => {
        storeDraft({ fingerprint: 'old-grid', points: 18 });
        const wrapper = trackedMount();
        await nextTick();

        expect(wrapper.text()).toContain('de uma versão anterior do elemento de avaliação');
        expect(wrapper.text()).toContain('confira os valores antes de guardar');
        expect(wrapper.find('[role="status"].bg-amber-50').exists()).toBe(true);
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('');

        await button(wrapper, 'Recuperar alterações')!.trigger('click');

        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).toBe('18');
        expect(wrapper.text()).toContain('Alterações por guardar.');
        expect(wrapper.text()).toContain('1 alteração');
        expect(wrapper.text()).not.toContain('de uma versão anterior do elemento de avaliação');
    });

    it('keeps the discard-only message when no draft cell belongs to the current grid', async () => {
        storeDraft({
            fingerprint: 'old-grid',
            cells: { '999:999': { state: 'assessed', points: 5, reason: null } },
        });
        const wrapper = trackedMount();
        await nextTick();

        expect(wrapper.text()).toContain('rascunho de uma versão anterior desta grelha');
        expect(wrapper.text()).toContain('Descartar rascunho');
        expect(wrapper.text()).not.toContain('Recuperar alterações');
    });

    describe('recovery against what the server has now', () => {
        const value = (points: number | null) => ({ state: points === null ? 'pending' : 'assessed', points, reason: null });

        function mountWithServer(points: number): VueWrapper {
            const initial = props();
            initial.scores[0] = { ...initial.scores[0], result_state: 'assessed', points_earned: points as never };
            const wrapper = mount(Grid, { props: initial });
            wrappers.push(wrapper);

            return wrapper;
        }

        const typed = (wrapper: VueWrapper) => (wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value;
        const storedCell = () => JSON.parse(localStorage.getItem(draftKey())!).cells['11:31'];

        it('records the server value the draft was written over', async () => {
            const wrapper = mountWithServer(10);

            await editPoints(wrapper, '13');
            vi.advanceTimersByTime(400);

            expect(storedCell().base).toEqual(value(10));
        });

        it('applies a cell whose server value is still the one the draft was written over', async () => {
            storeDraft({ base: value(10) });
            const wrapper = mountWithServer(10);
            await nextTick();

            expect(wrapper.find('[data-testid="draft-differences"]').exists()).toBe(false);
            await button(wrapper, 'Recuperar alterações')!.trigger('click');

            expect(typed(wrapper)).toBe('14');
            expect(wrapper.text()).toContain('1 alteração');
        });

        it.each([
            ['changed on the server', value(10)],
            ['in the previous format, without a base', null],
        ])('does not apply a draft cell %s, and says so', async (_, base) => {
            storeDraft({ base });
            const wrapper = mountWithServer(16);
            await nextTick();

            expect(typed(wrapper)).toBe('16');
            expect(button(wrapper, 'Recuperar alterações')).toBeUndefined();
            expect(wrapper.text()).toContain('1 valor diferente do que está gravado');
            expect(wrapper.text()).not.toContain('Alterações por guardar');

            await button(wrapper, 'Ver')!.trigger('click');
            expect(wrapper.text()).toContain('rascunho 14; gravado: 16.');

            // Escrever noutro sítio ou recarregar não apaga o que falta decidir.
            expect(storedCell().points).toBe(14);
        });

        it('lets the teacher take the draft value', async () => {
            storeDraft({ base: value(10) });
            const wrapper = mountWithServer(16);
            await nextTick();
            await button(wrapper, 'Ver')!.trigger('click');
            await button(wrapper, 'Usar o do rascunho')!.trigger('click');
            vi.advanceTimersByTime(400);

            expect(typed(wrapper)).toBe('14');
            expect(wrapper.text()).toContain('1 alteração');
            expect(wrapper.find('[data-testid="draft-differences"]').exists()).toBe(false);
            expect(storedCell()).toMatchObject({ points: 14, base: value(16) });
        });

        it('lets the teacher keep the saved value', async () => {
            storeDraft({ base: value(10) });
            const wrapper = mountWithServer(16);
            await nextTick();
            await button(wrapper, 'Ver')!.trigger('click');
            await button(wrapper, 'Manter o atual')!.trigger('click');

            expect(typed(wrapper)).toBe('16');
            expect(wrapper.text()).not.toContain('Encontrámos alterações');
            expect(localStorage.getItem(draftKey())).toBeNull();
        });

        it('says nothing about a draft that is already saved', async () => {
            storeDraft({ base: value(10) });
            const wrapper = mountWithServer(14);
            await nextTick();

            expect(wrapper.text()).not.toContain('Encontrámos alterações');
            expect(localStorage.getItem(draftKey())).toBeNull();
        });

        it('removes an expired draft instead of offering it', async () => {
            storeDraft({ base: value(10) });
            vi.setSystemTime(new Date('2026-09-08T10:30:00.001Z'));
            const wrapper = mountWithServer(10);
            await nextTick();

            expect(wrapper.text()).not.toContain('Encontrámos alterações');
            expect(typed(wrapper)).toBe('10');
            expect(localStorage.getItem(draftKey())).toBeNull();
        });

        it('does not let the draft overwrite what was typed before deciding', async () => {
            storeDraft({ base: value(10) });
            const wrapper = mountWithServer(10);
            await nextTick();

            await editPoints(wrapper, '18');

            expect(button(wrapper, 'Recuperar alterações')).toBeUndefined();
            expect(wrapper.text()).toContain('1 valor diferente do que está na grelha');
            expect(typed(wrapper)).toBe('18');
        });
    });

    it('updates the offline indicator without preventing edits', async () => {
        const wrapper = trackedMount();

        window.dispatchEvent(new Event('offline'));
        await nextTick();
        expect(wrapper.text()).toContain('Sem ligação');

        await editPoints(wrapper, '12');
        expect(wrapper.text()).toContain('1 alteração protegida neste dispositivo');
        expect(wrapper.get('button[title^="Guardar"]').attributes('disabled')).toBeUndefined();

        window.dispatchEvent(new Event('online'));
        await nextTick();
        expect(wrapper.text()).not.toContain('Sem ligação');
    });

    it('warns both instances editing the same grid and clears on close', async () => {
        const first = trackedMount();
        const second = trackedMount();
        await nextTick();

        expect(first.text()).toContain('também a ser editada noutro separador');
        expect(second.text()).toContain('também a ser editada noutro separador');

        second.unmount();
        wrappers.splice(wrappers.indexOf(second), 1);
        await nextTick();
        expect(first.text()).not.toContain('também a ser editada noutro separador');
    });

    it('does not warn instances editing a different grid scope', async () => {
        const first = trackedMount('instrument-a');
        const second = trackedMount('instrument-b');
        await nextTick();

        expect(first.text()).not.toContain('também a ser editada noutro separador');
        expect(second.text()).not.toContain('também a ser editada noutro separador');
    });

    /**
     * Centred digits shifted sideways as a value's width changed, while the
     * browser's spin arrows stayed pinned to the box's right inner edge — which
     * reads as the arrows moving about. Right-aligned, the last digit holds its
     * position whatever the value. The box is a text field now (no spinners).
     */
    describe('score input alignment', () => {
        function scoreCell(wrapper: VueWrapper) {
            return wrapper.get('input[data-cell="0-0"]');
        }

        it('right-aligns the score instead of centring it', () => {
            const classes = scoreCell(trackedMount()).classes();

            expect(classes).toContain('text-right');
            expect(classes).not.toContain('text-center');
        });

        it('keeps a fixed box width', () => {
            const classes = scoreCell(trackedMount()).classes();

            // w-20, not the original w-16: a manually typed value like
            // "10,25" was clipping inside the narrower box.
            expect(classes).toContain('w-20');
            expect(classes).not.toContain('w-16');
            expect(classes).toContain('px-1.5');
        });

        it.each(['5', '5.5', '5.25', '10', '100'])(
            'keeps "%s" fully in the field value, not just partly typed',
            async (points) => {
                const wrapper = trackedMount();

                await editPoints(wrapper, points);

                // jsdom doesn't lay out or clip text the way a real browser
                // does, so this can only prove the untruncated value reaches
                // the field — pairing it with the wider box above is what
                // actually keeps it visible; a browser check remains the way
                // to confirm that combination renders as expected.
                expect((scoreCell(wrapper).element as HTMLInputElement).value).toBe(points);
            },
        );

        it('is a decimal text box, so a comma can be typed and there are no spin arrows', () => {
            const input = scoreCell(trackedMount());

            expect(input.attributes('type')).toBe('text');
            expect(input.attributes('inputmode')).toBe('decimal');
            expect(input.attributes('autocomplete')).toBe('off');
            expect(input.attributes('step')).toBeUndefined();
        });

        it('keeps the cotação máxima as the ceiling (data-max), now that the browser no longer enforces it', () => {
            // item.points_possible is 20 in this fixture.
            expect(scoreCell(trackedMount()).attributes('data-max')).toBe('20');
        });

        it('still accepts a manually typed value off the 0.5 grid', async () => {
            const wrapper = trackedMount();

            await editPoints(wrapper, '4.25');

            expect((scoreCell(wrapper).element as HTMLInputElement).value).toBe('4.25');
            expect(wrapper.text()).not.toContain('Há classificações inválidas');
        });

        it('still composes with the normal, over-max and disabled styling', async () => {
            const wrapper = trackedMount();

            expect(scoreCell(wrapper).classes()).toContain('border-input');
            expect(scoreCell(wrapper).classes()).toContain('disabled:opacity-40');

            await editPoints(wrapper, '25'); // over the 20-point maximum
            await nextTick();

            // The over-max signal never colours the note itself (house rule:
            // red never touches a grade) — the input keeps its normal border,
            // and a visible badge (not just a hover title) carries the warning.
            expect(scoreCell(wrapper).classes()).toContain('border-input');
            expect(scoreCell(wrapper).classes()).toContain('text-right');
            expect(wrapper.text()).toContain('excede 20 pts');
        });
    });
});
