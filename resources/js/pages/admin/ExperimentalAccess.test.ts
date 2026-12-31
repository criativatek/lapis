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
    approvalBlock: null,
    areaActivation: 'request' as 'off' | 'request' | 'self_service',
    closedBySelfActivation: false,
    createdAt: '15/10/2026',
    decidedAt: null,
    deciderName: null,
    canLiftDecline: false,
    declinesToLift: 0,
    declineLiftedAt: null,
    declineLifterName: null,
    grantExpiresAt: null,
};

type AreaOverrides = {
    activation?: 'off' | 'request' | 'self_service';
    isOpen?: boolean;
    closedReason?: 'ended' | 'no_end_date' | 'legal_text' | null;
    endsOn?: string | null;
};

function mountPage(
    areaOverrides: AreaOverrides = {},
    rowOverrides: Partial<{
        canApprove: boolean;
        approvalBlock: 'own_account' | 'conditions_changed' | null;
        status: 'pending' | 'withdrawn' | 'approved' | 'declined';
        statusLabel: string;
        decidedAt: string | null;
        areaActivation: 'off' | 'request' | 'self_service';
        closedBySelfActivation: boolean;
        canLiftDecline: boolean;
        declinesToLift: number;
        declineLiftedAt: string | null;
        declineLifterName: string | null;
    }> = {},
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
    it('um recusado por levantar tem «Levantar a recusa», com confirmação, e um levantado diz quando e quem', () => {
        post.mockClear();
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mountPage(
            {},
            {
                status: 'declined',
                statusLabel: 'Recusado',
                decidedAt: '16/10/2026 10:00',
                canApprove: false,
                canLiftDecline: true,
                declinesToLift: 2,
            },
        );
        expect(
            wrapper.get('[data-test="declines-to-lift-note"]').text(),
        ).toContain('2 recusas por levantar');

        wrapper.get('[data-test="lift-decline"]').trigger('click');
        expect(post).toHaveBeenCalledWith(
            `/admin/experimental-access/${row.ulid}/lift-decline`,
            { expected: 2 },
            expect.anything(),
        );

        const lifted = mountPage(
            {},
            {
                status: 'declined',
                statusLabel: 'Recusado',
                decidedAt: '16/10/2026 10:00',
                canApprove: false,
                declineLiftedAt: '17/10/2026 09:00',
                declineLifterName: 'Operadora Fictícia',
            },
        );
        expect(lifted.find('[data-test="lift-decline"]').exists()).toBe(false);
        expect(lifted.text()).toContain(
            'Recusa levantada: 17/10/2026 09:00 · Operadora Fictícia',
        );
    });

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
            'Os pendentes ficam à espera e podem ser aprovados quando a área reabrir, se as condições não mudarem; se mudarem, o professor é convidado a aceitá-las de novo.',
        );
    });

    it('desligada depois do fim, diz que terminou e não promete aprovação', () => {
        const wrapper = mountPage(
            {
                activation: 'off',
                isOpen: false,
                closedReason: 'ended',
                endsOn: null,
            },
            { canApprove: false },
        );

        expect(
            wrapper.get('[data-test="experimental-area-activation"]').text(),
        ).toBe('Fechada: a experimentação terminou');
        expect(
            wrapper.get('[data-test="experimental-area-closed-note"]').text(),
        ).toBe(
            'Os pendentes já não podem ser aprovados: podem encerrar-se sem decisão.',
        );
    });

    it.each([
        [
            'own_account' as const,
            'É o pedido da sua própria conta: tem de ser aprovado por outra pessoa da plataforma.',
        ],
        [
            'conditions_changed' as const,
            'As condições mudaram desde o pedido: o professor tem de aceitar a versão atual antes da aprovação.',
        ],
    ])(
        'um pendente que o servidor recusaria (%s) não mostra «Aprovar» e diz porquê',
        (approvalBlock, note) => {
            const wrapper = mountPage({}, { canApprove: false, approvalBlock });

            expect(wrapper.find('[data-test="approve-request"]').exists()).toBe(
                false,
            );
            expect(
                wrapper
                    .findAll('[data-test="approval-block-note"]')
                    .map((element) => element.text()),
            ).toEqual([note, note]);
        },
    );

    it('um pedido retirado pelo professor não tem ações e diz quem o fechou', () => {
        const wrapper = mountPage(
            {},
            {
                status: 'withdrawn',
                statusLabel: 'Retirado pelo professor',
                canApprove: false,
                decidedAt: '16/10/2026 10:00',
            },
        );
        const card = wrapper.get('[data-test="experimental-access-card"]');

        expect(card.text()).toContain('Retirado pelo professor');
        expect(card.text()).toContain(
            'Retirado: 16/10/2026 10:00 · pelo professor',
        );
        expect(card.findAll('button')).toHaveLength(0);
        expect(
            wrapper.get('[data-test="experimental-access-row"]').text(),
        ).toContain('pelo professor');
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

    it('um pedido fechado pela ativação do professor diz-se assim, não «Aprovado · —»', () => {
        const wrapper = mountPage(
            {},
            {
                status: 'approved',
                statusLabel: 'Aprovado',
                canApprove: false,
                decidedAt: '16/10/2026 10:00',
                closedBySelfActivation: true,
            },
        );

        expect(
            wrapper.get('[data-test="experimental-access-card"]').text(),
        ).toContain('16/10/2026 10:00 · fechado pela ativação do professor');
        expect(
            wrapper.get('[data-test="experimental-access-row"]').text(),
        ).not.toContain('· —');
    });

    it('em ativação pelo próprio, as notas falam em ativar, não em aceitar a versão atual', () => {
        const wrapper = mountPage(
            { activation: 'self_service' },
            {
                canApprove: false,
                approvalBlock: 'conditions_changed',
                areaActivation: 'self_service',
            },
        );

        expect(wrapper.get('[data-test="approval-block-note"]').text()).toBe(
            'As condições mudaram desde o pedido: já não se aprova daqui, mas o professor pode ativar a área, aceitando as condições atuais.',
        );

        const closed = mountPage(
            {
                activation: 'self_service',
                isOpen: false,
                closedReason: 'legal_text',
            },
            { canApprove: false, areaActivation: 'self_service' },
        );
        expect(
            closed.get('[data-test="experimental-area-closed-note"]').text(),
        ).toContain('o professor pode ativá-la');
    });
});
