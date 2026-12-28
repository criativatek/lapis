import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import GridReview from './GridReview.vue';

/** A conferência: só o que muda, erros todos à vista e nada escondido é confirmado. */
const page = reactive({ props: {} as { errors?: Record<string, string> } });
const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
    router: { post: (...args: unknown[]) => post(...args) },
    usePage: () => page,
}));

const row = (
    name: string,
    action: 'create' | 'relaunch' | 'same' | 'none',
    status = 'complete',
    extra = {},
) => ({
    enrollment: name,
    name,
    number: null,
    status,
    obtained: '10.00',
    applicable: '20.00',
    corrected: '20.00',
    pending: '0.00',
    value: '10.00',
    key: `k-${name}`,
    current: null,
    revision: null,
    action,
    reason: action === 'none' ? 'motivo' : null,
    ...extra,
});

const open = (rows?: ReturnType<typeof row>[]) =>
    mount(GridReview, {
        props: {
            unit: { ulid: 'u', name: 'U', label: 'A', year_label: '2026/2027' },
            grid: {
                ulid: 'g',
                title: 'PE1',
                scale: '20.00',
                total: '20.00',
                confirmed_at: null,
            },
            rows: rows ?? [
                row('Nova', 'create'),
                row('Apagada', 'relaunch'),
                row('Igual', 'same'),
                row('Porcorrigir', 'none', 'not_started'),
                row('Carteira', 'none'),
            ],
            closed: null,
            canEdit: true,
        },
    });

describe('conferência da grelha', () => {
    it('mostra por omissão só o que muda, com o resumo do resto', () => {
        const wrapper = open();
        const body = wrapper.get('tbody').text();

        expect(body).toContain('Nova');
        expect(body).toContain('Carteira');
        expect(body).not.toContain('Igual');
        expect(body).not.toContain('Porcorrigir');
        expect(wrapper.get('[data-test="review-summary"]').text()).toContain(
            '1 por corrigir',
        );
        expect(wrapper.get('[data-test="review-summary"]').text()).toContain(
            '1 já coincidem',
        );
    });

    it('não pré-marca o apagado à mão nem confirma linhas escondidas', async () => {
        post.mockClear();
        const wrapper = open();
        await wrapper.get('[data-test="confirm-grid"]').trigger('click');

        expect(post.mock.calls[0][1]).toEqual({
            rows: [
                expect.objectContaining({ enrollment: 'Nova', replace: false }),
            ],
        });
        await wrapper.get('[data-test="review-view"]').setValue('pending');
        expect(wrapper.find('[data-test="confirm-grid"]').exists()).toBe(false);
    });

    it('mostra todos os erros da gravação', async () => {
        page.props.errors = {
            'scores.e1.c1': 'Ana: os pontos de carteira não são válidos.',
        };
        const wrapper = open();

        expect(wrapper.get('[data-test="review-error"]').text()).toContain(
            'carteira',
        );
        page.props.errors = {};
    });

    it('sem nada a transferir não há tabela vazia nem «Confirmar 0»', () => {
        const wrapper = open([row('Igual', 'same')]);

        expect(wrapper.find('table').exists()).toBe(false);
        expect(wrapper.find('[data-test="confirm-grid"]').exists()).toBe(false);
        expect(wrapper.get('[data-test="review-empty"]').text()).toContain(
            'Não há nada por transferir',
        );
    });

    it('um dispensado com nota na pauta vê-se logo', () => {
        const wrapper = open([
            row('Dispensada', 'none', 'excused', {
                current: {
                    status: 'recorded',
                    value: '12.00',
                    origin: 'grid',
                    by: null,
                    at: null,
                },
            }),
            row('SemNota', 'none', 'excused'),
        ]);

        expect(wrapper.get('tbody').text()).toContain('Dispensada');
        expect(wrapper.get('tbody').text()).not.toContain('SemNota');
    });
});
