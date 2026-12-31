import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import CheckoutPending from './CheckoutPending.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
}));

type Payment = {
    reference: string | null;
    amount: string;
    status: string;
    statusLabel: string;
    expiresAt: string | null;
    expired: boolean;
    requestedAt: string | null;
};

function page(payment: Partial<Payment>) {
    return mount(CheckoutPending, {
        props: {
            payment: {
                reference: 'LPRO-ABCDEF',
                amount: '29,90 €',
                status: 'pending',
                statusLabel: 'Pendente',
                expiresAt: '2027-01-15 10:00:00',
                expired: false,
                requestedAt: '2026-12-31T10:00:00+00:00',
                ...payment,
            },
            planName: 'Pro',
            bank: {
                beneficiary: 'Entidade Fictícia',
                iban: 'PT50000000000000000000000',
                bic: null,
            },
        },
    });
}

describe('settings/CheckoutPending — prazo de validade do pedido', () => {
    it('mostra a data até quando os dados são válidos, num pedido dentro do prazo', () => {
        const text = page({}).text();

        expect(text).toContain('Estes dados são válidos até 15/01/2027.');
        expect(text).toContain('O plano ainda não mudou.');
        expect(text).toContain('PT50000000000000000000000');
        expect(text).toContain('Transfira o valor abaixo');
        expect(text).not.toContain('expiraram');
    });

    it('diz que os dados expiraram e o que fazer, num pedido com o prazo passado', () => {
        const wrapper = page({ expired: true });
        const text = wrapper.text();

        expect(text).toContain('Estes dados expiraram a 15/01/2027.');
        expect(text).toContain('Se já transferiu, não precisa de fazer nada');
        expect(text).toContain('peça dados novos no plano');
        expect(text).toContain('Pedir dados novos');
        expect(text).toContain('Só se ainda não transferiu.');
        expect(wrapper.find('a[href="/settings/plan/checkout"]').exists()).toBe(
            true,
        );
        expect(text).not.toContain('Estes dados são válidos até');
        // A referência fica (para quem já transferiu); os dados bancários não.
        expect(text).toContain('LPRO-ABCDEF');
        expect(text).not.toContain('escreva-a na descrição');
        expect(text).not.toContain('PT50000000000000000000000');
        expect(text).not.toContain('Transfira o valor abaixo');
        expect(text).not.toContain('Enviámos estes dados também por email');
    });

    it('diz que um pedido marcado como teste não está ativo', () => {
        const text = page({
            status: 'internal_test',
            statusLabel: 'Teste interno',
        }).text();

        expect(text).toContain(
            'Este pedido foi registado como teste e não está ativo.',
        );
        expect(text).toContain('Não transfira para esta referência.');
        expect(text).not.toContain('Este pedido está teste interno');
        expect(text).not.toContain('PT50000000000000000000000');
        expect(text).not.toContain('Transfira o valor abaixo');
    });

    it('mantém a mensagem de um pedido fechado noutros estados', () => {
        const text = page({
            status: 'cancelled',
            statusLabel: 'Anulado',
        }).text();

        expect(text).toContain('Este pedido está anulado.');
    });
});
