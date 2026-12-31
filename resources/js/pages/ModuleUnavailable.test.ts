import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ModuleUnavailable from './ModuleUnavailable.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots }) =>
                () =>
                    h('a', { href: props.href }, slots.default?.()),
        }),
    };
});

describe('ModuleUnavailable', () => {
    it('explica o limite do plano sem linguagem de erro técnico', () => {
        const text = mount(ModuleUnavailable, {
            props: { canManagePlan: true },
        }).text();

        expect(text).toContain(
            'Esta funcionalidade não está incluída no plano atual.',
        );
        expect(text).not.toContain('403');
    });

    it('oferece «Ver planos» a quem pode mudar o plano', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: { canManagePlan: true },
        });

        expect(wrapper.find('a[href="/settings/plan"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/dashboard"]').exists()).toBe(true);
    });

    it('não oferece «Ver planos» a um membro que não gere o plano', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: { canManagePlan: false },
        });

        expect(wrapper.find('a[href="/settings/plan"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('responsável da sua organização');
    });

    it('não convida a mudar de plano quando nenhum plano dá a área', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: { canManagePlan: true, experimental: true },
        });

        expect(wrapper.text()).toContain('fase experimental');
        expect(wrapper.text()).not.toContain('mudar de plano');
        expect(wrapper.find('a[href="/settings/plan"]').exists()).toBe(false);
        expect(wrapper.find('a[href="/support/novo"]').exists()).toBe(true);
    });
});

describe('ModuleUnavailable — pedido de acesso experimental', () => {
    // Dados fictícios.
    const base = {
        key: 'accompaniment',
        name: 'Educação Especial e Inclusão',
        activation: 'request' as const,
        requestUrl: '/areas-experimentais/educacao-especial',
        conditionsUrl: '/condicoes-educacao-especial',
        conditionsAvailable: true,
        areaUrl: '/acompanhamento',
        status: 'available' as const,
        restricted: false,
        requestWindow: 'open' as const,
        endedOn: null,
        canRequest: true,
        canWithdraw: false,
        needsNewAcceptance: false,
        otherAccess: false,
        until: '30/06/2027',
        untilLabel: '30/06/2027',
        endsSoon: false,
        accessUntil: null,
        request: null,
    };

    it('com os pedidos abertos convida a pedir, em vez de «Falar connosco»', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: base,
            },
        });

        expect(
            wrapper
                .find('a[href="/areas-experimentais/educacao-especial"]')
                .text(),
        ).toBe('Pedir acesso experimental');
        expect(wrapper.find('a[href="/support/novo"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('até 30/06/2027');
    });

    it('com uma restrição da administração, diz que contacte o suporte e leva lá', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: {
                    ...base,
                    activation: 'self_service' as const,
                    status: 'unavailable' as const,
                    restricted: true,
                    canRequest: false,
                },
            },
        });

        expect(wrapper.text()).toContain(
            'A ativação desta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.',
        );
        expect(
            wrapper.get('[data-test="experimental-restricted-contact"]').text(),
        ).toBe('Contactar o suporte');
        expect(
            wrapper
                .find('a[href="/areas-experimentais/educacao-especial"]')
                .exists(),
        ).toBe(false);
    });

    it('com um pedido pendente mostra o estado e leva ao pedido', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: {
                    ...base,
                    canRequest: false,
                    request: {
                        status: 'pending' as const,
                        statusLabel: 'Pendente',
                        createdAt: '15/10/2026',
                        decidedAt: null,
                    },
                },
            },
        });

        expect(wrapper.text()).toContain('Pedido enviado em 15/10/2026');
        expect(
            wrapper
                .find('a[href="/areas-experimentais/educacao-especial"]')
                .text(),
        ).toBe('Ver o pedido');
    });

    it('numa instituição explica quem decide, sem botão de pedido', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: false,
                experimental: true,
                experimentalArea: {
                    ...base,
                    status: 'institution' as const,
                    canRequest: false,
                },
            },
        });

        expect(wrapper.text()).toContain(
            'decidido pela administração da instituição',
        );
        expect(
            wrapper
                .find('a[href="/areas-experimentais/educacao-especial"]')
                .exists(),
        ).toBe(false);
    });

    it('recusado: diz que não foi aprovado, deixa pedir novamente e falar connosco', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: {
                    ...base,
                    request: {
                        status: 'declined' as const,
                        statusLabel: 'Recusado',
                        createdAt: '15/10/2026',
                        decidedAt: '16/10/2026',
                    },
                },
            },
        });

        expect(wrapper.text()).toContain(
            'O pedido de 15/10/2026 não foi aprovado.',
        );
        expect(
            wrapper
                .find('a[href="/areas-experimentais/educacao-especial"]')
                .text(),
        ).toBe('Pedir novamente');
        expect(
            wrapper
                .find('[data-test="experimental-declined-contact"]')
                .exists(),
        ).toBe(true);
    });
    it('depois do fim, um pendente diz que terminou e não pede confirmação', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: {
                    ...base,
                    status: 'unavailable' as const,
                    requestWindow: 'ended' as const,
                    endedOn: '30/06/2027',
                    canRequest: false,
                    until: null,
                    untilLabel: null,
                    request: {
                        status: 'pending' as const,
                        statusLabel: 'Pendente',
                        createdAt: '15/10/2026',
                        decidedAt: null,
                    },
                },
            },
        });

        expect(wrapper.text()).toContain(
            'A experimentação terminou em 30/06/2027.',
        );
        expect(wrapper.text()).toContain(
            'A experimentação desta área terminou.',
        );
        expect(wrapper.text()).not.toContain('em fase experimental');
        expect(wrapper.text()).not.toContain('confirme');
        expect(wrapper.text()).not.toContain('Confirmar as condições');
        expect(
            wrapper
                .find('a[href="/areas-experimentais/educacao-especial"]')
                .text(),
        ).toBe('Ver o pedido');
    });

    it('depois de retirar o pedido, diz que o retirou e convida a pedir novamente', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: {
                    ...base,
                    request: {
                        status: 'withdrawn',
                        statusLabel: 'Retirado pelo professor',
                        createdAt: '15/10/2026',
                        decidedAt: '16/10/2026',
                    },
                },
            },
        });

        expect(wrapper.text()).toContain(
            'Retirou o pedido de 15/10/2026. Pode voltar a pedir quando quiser.',
        );
        expect(wrapper.text()).toContain('Pedir novamente');
    });

    it('em ativação pelo próprio, convida a ativar num só passo', () => {
        const wrapper = mount(ModuleUnavailable, {
            props: {
                canManagePlan: true,
                experimental: true,
                experimentalArea: { ...base, activation: 'self_service' },
            },
        });

        expect(wrapper.text()).toContain(
            'Pode ativar o acesso experimental gratuito até 30/06/2027. Leia as condições e ative num só passo: a área fica disponível de imediato.',
        );
        expect(wrapper.text()).toContain('Ativar o acesso experimental');
    });
});
