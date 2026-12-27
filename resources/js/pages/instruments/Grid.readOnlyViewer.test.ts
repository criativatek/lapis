import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

/**
 * A GRELHA PARA QUEM SÓ A CONSULTA (observador, turma arquivada): o servidor diz
 * `can_edit: false` e a grelha lê-se sem se poder alterar — nem as células, nem
 * os botões, e sobretudo nem a gravação automática, que não pode disparar para
 * quem não pode gravar. A recusa real é do servidor (SchoolClassPolicy::assess).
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

describe('instruments/Grid — leitor sem permissão de escrita', () => {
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

    function mountGrid(canEdit: boolean): VueWrapper {
        const wrapper = mount(Grid, { props: { ...props(), can_edit: canEdit, can_delete: canEdit } });

        wrappers.push(wrapper);

        return wrapper;
    }

    it('mostra as classificações, mas as células são só de leitura e não há botões de escrita', () => {
        const wrapper = mountGrid(false);
        const cell = wrapper.get('input[data-cell="0-0"]');

        expect(cell.attributes('readonly')).toBeDefined();
        // O «Conteúdo avaliado» de cada pergunta também só se lê.
        expect(wrapper.find('[data-testid="content-input"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Concluir correção');
        expect(wrapper.text()).not.toContain('Anular elemento de avaliação');
        expect(wrapper.text()).not.toContain('Editar elemento de avaliação');
        expect(wrapper.findAll('button').some((button) => button.text().includes('Guardar'))).toBe(false);
    });

    it('a gravação automática nunca dispara para quem só consulta', async () => {
        const wrapper = mountGrid(false);
        const cell = wrapper.get('input[data-cell="0-0"]');

        await cell.setValue('13');
        await cell.trigger('blur');
        await vi.advanceTimersByTimeAsync(10000);

        expect(inertia.post).not.toHaveBeenCalled();
    });

    it('quem pode escrever continua a ver os botões e a gravar', async () => {
        const wrapper = mountGrid(true);

        expect(wrapper.get('input[data-cell="0-0"]').attributes('readonly')).toBeUndefined();
        expect(wrapper.text()).toContain('Concluir correção');

        await wrapper.get('input[data-cell="0-0"]').setValue('13');
        await wrapper.get('input[data-cell="0-0"]').trigger('blur');
        await vi.advanceTimersByTimeAsync(3000);

        expect(inertia.post).toHaveBeenCalledTimes(1);
    });
});
