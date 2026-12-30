// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ExperimentalAccess from './ExperimentalAccess.vue';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { get: vi.fn(), post },
    usePage: () => ({ props: { errors: {} } }),
}));

// Dados fictícios.
const row = {
    ulid: '01JTESTE00000000000000000A',
    organizationUlid: '01JTESTE00000000000000000B',
    organizationName: 'Conta Fictícia',
    ownerEmail: 'professora.ficticia@example.test',
    areaName: 'Educação Especial e Inclusão',
    status: 'pending' as const,
    statusLabel: 'Pendente',
    createdAt: '15/10/2026',
    decidedAt: null,
    deciderName: null,
    grantExpiresAt: null,
};

function mountPage(areaOverrides: { legalTextInForce?: boolean } = {}) {
    return mount(ExperimentalAccess, {
        props: {
            requests: { data: [row], links: [], total: 1 },
            filters: { status: 'pending' },
            statuses: [{ value: 'pending', label: 'Pendentes' }],
            areas: [
                {
                    key: 'accompaniment',
                    name: 'Educação Especial e Inclusão',
                    activation: 'request' as const,
                    legalTextInForce: true,
                    endsOn: '30/06/2027',
                    pending: 1,
                    lastPendingUlid: row.ulid,
                    ...areaOverrides,
                },
            ],
        },
    });
}

describe('admin/ExperimentalAccess', () => {
    it('com pedidos e a versão legal em vigor, o resumo diz que os pedidos estão abertos', () => {
        const label = mountPage().find(
            '[data-test="experimental-area-activation"]',
        );

        expect(label.text()).toBe('Pedidos abertos');
    });

    it('sem a versão legal em vigor, o resumo diz que a área está fechada e porquê', () => {
        const label = mountPage({ legalTextInForce: false }).find(
            '[data-test="experimental-area-activation"]',
        );

        expect(label.text()).toBe('Fechada: falta a versão legal em vigor');
    });

    it('no telemóvel, cada pedido é um cartão com o estado e as três ações', () => {
        const card = mountPage().find('[data-test="experimental-access-card"]');

        expect(card.text()).toContain('Pendente');
        expect(card.findAll('button').map((button) => button.text())).toEqual([
            'Aprovar',
            'Recusar',
            'Encerrar sem decisão',
        ]);
        // A lista de cartões só existe abaixo de `sm`; a tabela, a partir daí.
        expect(card.element.parentElement?.className).toContain('sm:hidden');
    });

    it('«Recusar» e «Encerrar sem decisão» explicam-se; nenhum se chama «Anular»', () => {
        const wrapper = mountPage();
        const legend = wrapper.find('[data-test="experimental-access-legend"]');

        expect(legend.text()).toContain('Recusar');
        expect(legend.text()).toContain('Encerrar sem decisão');
        expect(
            wrapper
                .findAll('button')
                .some((button) => button.text() === 'Anular'),
        ).toBe(false);
    });

    it('«Aprovar todos os pendentes» é uma ação secundária', () => {
        const button = mountPage().find('[data-test="approve-all-pending"]');

        expect(button.attributes('data-variant')).toBe('outline');
    });

    it('«Aprovar todos» envia o último pedido pendente que estava à vista', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mountPage();

        await wrapper
            .find('[data-test="approve-all-pending"]')
            .trigger('click');

        expect(post).toHaveBeenCalledWith(
            '/admin/experimental-access/approve-pending',
            { area: 'accompaniment', up_to: row.ulid },
            expect.anything(),
        );
    });
});
