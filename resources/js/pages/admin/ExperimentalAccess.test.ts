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
    canApprove: true,
    createdAt: '15/10/2026',
    decidedAt: null,
    deciderName: null,
    grantExpiresAt: null,
};

type AreaOverrides = {
    isOpen?: boolean;
    closedReason?: 'ended' | 'no_end_date' | 'legal_text' | null;
    endsOn?: string | null;
};

function mountPage(
    areaOverrides: AreaOverrides = {},
    rowOverrides: { canApprove?: boolean } = {},
) {
    return mount(ExperimentalAccess, {
        props: {
            requests: {
                data: [{ ...row, ...rowOverrides }],
                links: [],
                total: 1,
            },
            filters: { status: 'pending' },
            statuses: [{ value: 'pending', label: 'Pendentes' }],
            areas: [
                {
                    key: 'accompaniment',
                    name: 'Educação Especial e Inclusão',
                    activation: 'request' as const,
                    isOpen: true,
                    closedReason: null,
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
        const label = mountPage({
            isOpen: false,
            closedReason: 'legal_text',
        }).find('[data-test="experimental-area-activation"]');

        expect(label.text()).toBe('Fechada: falta a versão legal em vigor');
    });

    it('com o modo ligado mas sem data de fim, ou com a data passada, não diz «Pedidos abertos»', () => {
        expect(
            mountPage({
                isOpen: false,
                closedReason: 'no_end_date',
                endsOn: null,
            })
                .get('[data-test="experimental-area-activation"]')
                .text(),
        ).toBe('Fechada: falta a data de fim');
        expect(
            mountPage({ isOpen: false, closedReason: 'ended', endsOn: null })
                .get('[data-test="experimental-area-activation"]')
                .text(),
        ).toBe('Fechada: a experimentação terminou');
    });

    it('com a área fechada, «Aprovar» e «Aprovar todos» não aparecem, e diz-se o que acontece aos pendentes', () => {
        const wrapper = mountPage(
            { isOpen: false, closedReason: 'legal_text' },
            { canApprove: false },
        );
        const labels = wrapper.findAll('button').map((button) => button.text());

        expect(wrapper.find('[data-test="approve-all-pending"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="approve-request"]').exists()).toBe(
            false,
        );
        expect(labels).not.toContain('Aprovar');
        expect(labels).toContain('Recusar');
        expect(labels).toContain('Encerrar sem decisão');
        expect(
            wrapper.get('[data-test="experimental-area-closed-note"]').text(),
        ).toBe(
            'Os pendentes ficam à espera e podem ser aprovados quando a área reabrir.',
        );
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
