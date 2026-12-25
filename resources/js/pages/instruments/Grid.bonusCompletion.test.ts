import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

const { post } = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { on: () => () => {}, post, put: vi.fn() },
    useForm: () => ({ reason: '', errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn(), post: vi.fn() }),
    usePage: () => ({ props: { auth: { user: { id: 17 }, organization: { ulid: 'organization-a' } } } }),
}));

const items = [
    { id: 100, group_index: 0, code: 'Q1', label: 'Q1', points_possible: 10, is_bonus: false, domains: [] },
    { id: 101, group_index: 0, code: 'B', label: 'Criatividade', points_possible: 2, is_bonus: true, domains: [] },
];

const student = (id: number, name: string) => ({
    enrollment_id: id,
    name,
    photo_url: null,
    class_number: id,
    enrolled_on: '2026-01-01',
    is_late_entry: false,
    joined_after_instrument: false,
    accepts_scores: true,
});

type Completion = {
    state: 'blocked' | 'bonus_only' | 'ready';
    mandatory_pending_students: number;
    bonus_pending_students: number;
    bonus_pending_cells: number;
    bonus_pending: { item_ulid: string; code: string; label: string | null; students: number; cells: number }[];
    bonus_fingerprint: string | null;
};

type ScoreRow = {
    enrollment_id: number;
    instrument_item_id: number;
    result_state: string;
    points_earned: number | null;
    state_reason: string | null;
    lock_version: number;
};

const bonusOnly: Completion = {
    state: 'bonus_only',
    mandatory_pending_students: 0,
    bonus_pending_students: 2,
    bonus_pending_cells: 2,
    bonus_pending: [{ item_ulid: 'b-ulid', code: 'B', label: 'Criatividade', students: 2, cells: 2 }],
    bonus_fingerprint: 'f'.repeat(64),
};

function build(completion: Completion, instrumentExtra: Record<string, unknown> = {}, scores: ScoreRow[] = []) {
    return mount(Grid, {
        attachTo: document.body,
        props: {
            instrument: {
                ulid: 'i', title: 'Ficha', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false,
                can_complete: completion.state !== 'blocked', pending_count: 0, applicable_count: 2, completed_count: 0,
                completed_at: null, pending_students: [], status: 'applied', cancellation_reason: null, total_points: 10,
                class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre', completion, ...instrumentExtra,
            },
            can_edit: true,
            groups: [{ ulid: 'g0', label: 'GRUPO I' }],
            items,
            students: [student(1, 'Aluno Um'), student(2, 'Aluno Dois')],
            scores: scores.length > 0 ? scores : [
                { enrollment_id: 1, instrument_item_id: 100, result_state: 'assessed', points_earned: 7, state_reason: null, lock_version: 1 },
                { enrollment_id: 2, instrument_item_id: 100, result_state: 'assessed', points_earned: 9, state_reason: null, lock_version: 1 },
            ],
            states: [
                { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
                { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            ],
            scaleBands: [],
            official: { status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [], students: {} },
        },
    });
}

function completeButton(wrapper: ReturnType<typeof build>) {
    return wrapper.findAll('button').find((button) => button.text().includes('Concluir correção'))!;
}

afterEach(() => {
    document.body.innerHTML = '';
    post.mockReset();
});

describe('instruments/Grid — conclusão quando só faltam bónus', () => {
    it('keeps «Concluir correção» available and opens the bonus confirmation with the per-item synthesis', async () => {
        const wrapper = build(bonusOnly);

        expect(completeButton(wrapper).attributes('disabled')).toBeUndefined();
        await completeButton(wrapper).trigger('click');
        await flushPromises();

        const dialog = document.body.querySelector('[data-testid="bonus-completion-dialog"]')!;
        expect(dialog.textContent).toContain(
            'Existem 2 alunos sem pontuação atribuída no item de bónus «Criatividade». Pretende concluir a correção considerando que estes alunos não receberam bónus?',
        );
        expect(dialog.querySelector('[data-testid="bonus-pending-summary"]')!.textContent).toContain('2 alunos · 2 células por preencher');
        wrapper.unmount();
    });

    it('sends the confirmation and the fingerprint the server computed', async () => {
        const wrapper = build(bonusOnly);
        await completeButton(wrapper).trigger('click');
        await flushPromises();

        const confirm = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Concluir sem atribuir bónus'))!;
        confirm.click();

        expect(post).toHaveBeenCalledWith('/instruments/i/complete', { confirm_empty_bonus: true, bonus_fingerprint: 'f'.repeat(64) }, expect.anything());
        wrapper.unmount();
    });

    it('«Voltar à correção» closes the dialog without posting and focuses the first empty bonus cell', async () => {
        vi.useFakeTimers();
        const wrapper = build(bonusOnly);
        await completeButton(wrapper).trigger('click');
        await flushPromises();

        const back = [...document.body.querySelectorAll('button')].find((button) => button.textContent?.includes('Voltar à correção'))!;
        back.click();
        await flushPromises();
        vi.advanceTimersByTime(100);

        expect(post).not.toHaveBeenCalled();
        expect((document.activeElement as HTMLElement | null)?.getAttribute('data-cell')).toBe('0-1');
        vi.useRealTimers();
        wrapper.unmount();
    });

    it('keeps the ordinary confirmation, posting nothing extra, when the grid is complete', async () => {
        const wrapper = build({ ...bonusOnly, state: 'ready', bonus_pending_students: 0, bonus_pending_cells: 0, bonus_pending: [], bonus_fingerprint: null });
        await completeButton(wrapper).trigger('click');
        await flushPromises();

        expect(document.body.querySelector('[data-testid="bonus-completion-dialog"]')).toBeNull();
        const confirm = [...document.body.querySelectorAll('[role="dialog"] button')].find((button) => button.textContent?.trim() === 'Concluir correção')!;
        (confirm as HTMLButtonElement).click();

        expect(post).toHaveBeenCalledWith('/instruments/i/complete', {}, expect.anything());
        wrapper.unmount();
    });

    it('keeps the button disabled while mandatory questions are pending', () => {
        const wrapper = build({ ...bonusOnly, state: 'blocked', mandatory_pending_students: 1 }, { pending_count: 1 });

        expect(completeButton(wrapper).attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain('Falta resolver 1 resultado antes de concluir a correção.');
        wrapper.unmount();
    });

    it('marks a zero written by the assisted completion discreetly as «sem bónus»', () => {
        const wrapper = build({ ...bonusOnly, state: 'ready', bonus_pending: [] }, { is_completed: true, can_complete: false, status: 'completed' }, [
            { enrollment_id: 1, instrument_item_id: 100, result_state: 'assessed', points_earned: 7, state_reason: null, lock_version: 1 },
            { enrollment_id: 1, instrument_item_id: 101, result_state: 'assessed', points_earned: 0, state_reason: 'lapis:bonus_not_awarded', lock_version: 2 },
            { enrollment_id: 2, instrument_item_id: 100, result_state: 'assessed', points_earned: 9, state_reason: null, lock_version: 1 },
            { enrollment_id: 2, instrument_item_id: 101, result_state: 'assessed', points_earned: 0, state_reason: null, lock_version: 2 },
        ]);

        // Só o zero marcado; um 0 introduzido pelo professor continua a ser só 0.
        const markers = wrapper.findAll('[data-testid="no-bonus-marker"]');
        expect(markers).toHaveLength(1);
        // Frase completa para o leitor de ecrã, ligada à própria célula.
        expect(markers[0].get('.sr-only').text()).toBe('0 pontos, sem bónus atribuído na conclusão da correção.');
        expect(wrapper.get('input[data-cell="0-1"]').attributes('aria-describedby')).toBe(markers[0].attributes('id'));
        expect(wrapper.get('input[data-cell="1-1"]').attributes('aria-describedby')).toBeUndefined();
        wrapper.unmount();
    });
});
