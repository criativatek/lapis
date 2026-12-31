// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { ExperimentalAreaState } from '@/components/experimental-areas/types';
import Request from './Request.vue';

const post = vi.hoisted(() => vi.fn());
const withdraw = vi.hoisted(() => vi.fn());
const page = vi.hoisted(() => ({
    props: {
        impersonating: null as { name: string } | null,
        errors: {} as Record<string, string>,
    },
}));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post }),
    usePage: () => page,
    router: { delete: withdraw },
}));

// Dados fictícios.
function area(
    overrides: Partial<ExperimentalAreaState> = {},
): ExperimentalAreaState {
    return {
        key: 'accompaniment',
        name: 'Educação Especial e Inclusão',
        activation: 'request',
        requestUrl: '/areas-experimentais/educacao-especial',
        conditionsUrl: '/condicoes-educacao-especial',
        conditionsAvailable: true,
        areaUrl: '/acompanhamento',
        status: 'available',
        restricted: false,
        requestWindow: 'open',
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
        ...overrides,
    };
}

const conditions = {
    version: 'versao-ensaio',
    items: [
        {
            title: 'É gratuita durante a experimentação',
            body: '(até 30/06/2027).',
        },
    ],
    acceptance: 'Li e aceito as condições.',
};

describe('experimental-areas/Request', () => {
    it('a declaração de responsabilidade é um bloco próprio, com título, logo antes da única caixa', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({ activation: 'self_service' }),
                conditions: {
                    ...conditions,
                    declaration: {
                        title: 'Declaração de responsabilidade',
                        body: 'Declaro que exerço a minha atividade (texto de ensaio). Comprometo-me a cumprir o que se aplica.',
                    },
                },
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const block = wrapper.get(
            '[data-test="experimental-area-declaration"]',
        );

        expect(block.get('h2').text()).toBe('Declaração de responsabilidade');
        // Em parágrafos, sem mudar o texto.
        expect(block.findAll('p').map((paragraph) => paragraph.text())).toEqual(
            [
                'Declaro que exerço a minha atividade (texto de ensaio).',
                'Comprometo-me a cumprir o que se aplica.',
            ],
        );
        expect(
            wrapper.get('[data-test="experimental-area-conditions"]').text(),
        ).not.toContain('Declaro que');
        expect(block.element.nextElementSibling?.tagName).toBe('LABEL');
        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1);
    });

    it('com uma restrição, «Contactar o suporte» é um botão, como no ecrã de área indisponível', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    activation: 'self_service',
                    status: 'unavailable',
                    restricted: true,
                    canRequest: false,
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const link = wrapper.get(
            '[data-test="experimental-area-support-link"]',
        );

        expect(link.text()).toBe('Contactar o suporte');
        // O mesmo componente Button (as-child) do ecrã de área indisponível.
        expect(link.classes().join(' ')).toMatch(/inline-flex/);
        expect(wrapper.text()).toContain(
            'Se pensa que é um engano, contacte o suporte.',
        );
    });

    it('uma só caixa, nunca pré-selecionada, e o pedido segue com a versão vista', async () => {
        const wrapper = mount(Request, {
            props: {
                area: area(),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const button = wrapper.find(
            '[data-test="submit-experimental-request"]',
        );
        const box = wrapper.find(
            '[data-test="accept-experimental-conditions"]',
        );

        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1);
        expect((box.element as HTMLInputElement).checked).toBe(false);
        expect(button.attributes('disabled')).toBeDefined();
        expect(
            wrapper.find('a[href="/condicoes-educacao-especial"]').exists(),
        ).toBe(true);

        await box.setValue(true);
        expect(button.attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');
        expect(post).toHaveBeenCalledWith(
            '/areas-experimentais/educacao-especial/pedido',
            expect.anything(),
        );
    });

    it('um pedido pendente mostra o estado, sem formulário', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    canRequest: false,
                    request: {
                        status: 'pending',
                        statusLabel: 'Pendente',
                        createdAt: '15/10/2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(wrapper.find('form').exists()).toBe(false);
        expect(
            wrapper.find('[data-test="experimental-area-status"]').text(),
        ).toContain('Pedido enviado em 15/10/2026');
        // As condições continuam à mão, fora do formulário.
        expect(
            wrapper
                .find('[data-test="experimental-area-conditions-link"]')
                .attributes('href'),
        ).toBe('/condicoes-educacao-especial');
    });

    it('sem condições disponíveis para esta pessoa, não há ligação', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({ canRequest: false, conditionsAvailable: false }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper
                .find('[data-test="experimental-area-conditions-link"]')
                .exists(),
        ).toBe(false);
    });

    it('recusado: diz o passo seguinte e o botão é «Pedir novamente»', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    request: {
                        status: 'declined',
                        statusLabel: 'Recusado',
                        createdAt: '15/10/2026',
                        decidedAt: '16/10/2026',
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper.find('[data-test="experimental-area-status"]').text(),
        ).toContain('Pode voltar a pedir; se precisar de esclarecimentos');
        expect(
            wrapper.find('[data-test="submit-experimental-request"]').text(),
        ).toBe('Pedir novamente');
    });

    it('quem já tem a área por outra via fica a sabê-lo', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({ otherAccess: true }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper.find('[data-test="experimental-area-status"]').text(),
        ).toContain('Já tem acesso a esta área.');
    });

    it('aprovado: diz até quando vai a concessão e abre a área', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    status: 'active',
                    canRequest: false,
                    // A data da concessão, não a da configuração.
                    accessUntil: '15/06/2027',
                    request: {
                        status: 'approved',
                        statusLabel: 'Aprovado',
                        createdAt: '15/10/2026',
                        decidedAt: '16/10/2026',
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(wrapper.text()).toContain(
            'A área está disponível até 15/06/2027.',
        );
        expect(wrapper.find('a[href="/acompanhamento"]').exists()).toBe(true);
    });

    it('numa sessão de suporte não se pede em nome do professor', () => {
        const wrapper = mount(Request, {
            props: {
                area: area(),
                conditions,
                supportSession: true,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper
                .find('[data-test="accept-experimental-conditions"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper
                .find('[data-test="submit-experimental-request"]')
                .attributes('disabled'),
        ).toBeDefined();
    });
    it('um pedido pendente diz onde aparece a resposta', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    canRequest: false,
                    request: {
                        status: 'pending',
                        statusLabel: 'Pendente',
                        createdAt: '15/10/2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper.find('[data-test="experimental-area-status"]').text(),
        ).toContain(
            'a resposta aparece no ecrã do pedido e em Configurações › Plano',
        );
    });

    it('depois do fim, um pendente não pede confirmação e o título diz que terminou', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    canRequest: false,
                    requestWindow: 'ended',
                    endedOn: '30/06/2027',
                    until: null,
                    untilLabel: null,
                    status: 'unavailable',
                    request: {
                        status: 'pending',
                        statusLabel: 'Pendente',
                        createdAt: '15/10/2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const status = wrapper
            .find('[data-test="experimental-area-status"]')
            .text();

        expect(wrapper.find('form').exists()).toBe(false);
        expect(status).toContain('A experimentação terminou em 30/06/2027.');
        expect(status).toContain('já não pode ser aprovado');
        expect(status).not.toContain('confirme');
        expect(wrapper.text()).toContain('a experimentação terminou');
        expect(wrapper.text()).not.toContain('experimentação gratuita');
    });

    it('com os pedidos fechados o título e o estado dizem-no, sem ação impossível', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({ canRequest: false, requestWindow: 'closed' }),
                // Fechados, o servidor não envia o resumo das condições.
                conditions: null,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(wrapper.find('form').exists()).toBe(false);
        expect(
            wrapper.find('[data-test="experimental-area-status"]').text(),
        ).toBe('Os pedidos de acesso estão fechados.');
        expect(wrapper.text()).toContain('pedidos de acesso fechados');
        expect(wrapper.text()).not.toContain('experimentação gratuita');
    });
    it('nos últimos dias avisa que o pedido pode não ser decidido antes do fim', () => {
        const near = mount(Request, {
            props: {
                area: area({ endsSoon: true }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const far = mount(Request, {
            props: {
                area: area(),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(
            near.find('[data-test="experimental-area-ends-soon"]').text(),
        ).toBe(
            'Os pedidos feitos agora podem não ser decididos antes do fim, a 30/06/2027.',
        );
        expect(
            far.find('[data-test="experimental-area-ends-soon"]').exists(),
        ).toBe(false);
    });

    it('as mensagens dizem «e-mail», como no login', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    canRequest: false,
                    request: {
                        status: 'pending',
                        statusLabel: 'Pendente',
                        createdAt: '15/10/2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(wrapper.text()).toContain('Não é enviado e-mail');
        expect(wrapper.text()).not.toMatch(/\bemail\b/);
    });

    const pending = {
        canRequest: false,
        canWithdraw: true,
        request: {
            status: 'pending' as const,
            statusLabel: 'Pendente',
            createdAt: '15/10/2026',
            decidedAt: null,
        },
    };

    it('o próprio pedido pendente retira-se com uma confirmação simples, e o foco acompanha', async () => {
        withdraw.mockClear();
        const wrapper = mount(Request, {
            attachTo: document.body,
            props: {
                area: area(pending),
                conditions: null,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const trigger = wrapper.get('[data-test="withdraw-request"]');

        expect(trigger.text()).toBe('Retirar o pedido');
        expect(trigger.classes()).toContain('min-h-11');

        await trigger.trigger('click');
        const confirmation = wrapper.get(
            '[data-test="withdraw-request-confirmation"]',
        );
        expect(confirmation.text()).toContain(
            'Retirar o pedido? Deixa de aguardar resposta.',
        );
        const confirm = wrapper.get('[data-test="confirm-withdraw-request"]');
        expect(document.activeElement).toBe(confirm.element);
        expect(withdraw).not.toHaveBeenCalled();

        // «Manter o pedido» fecha a confirmação e devolve o foco ao botão de origem.
        await wrapper.get('[data-test="keep-request"]').trigger('click');
        await wrapper.vm.$nextTick();
        expect(
            wrapper
                .find('[data-test="withdraw-request-confirmation"]')
                .exists(),
        ).toBe(false);
        expect(document.activeElement).toBe(
            wrapper.get('[data-test="withdraw-request"]').element,
        );

        await wrapper.get('[data-test="withdraw-request"]').trigger('click');
        await wrapper
            .get('[data-test="confirm-withdraw-request"]')
            .trigger('click');
        expect(withdraw).toHaveBeenCalledWith(
            '/areas-experimentais/educacao-especial/pedido',
            expect.anything(),
        );
        wrapper.unmount();
    });

    it('sem pedido próprio pendente não há «Retirar o pedido»', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({ ...pending, canWithdraw: false }),
                conditions: null,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(wrapper.find('[data-test="withdraw-request"]').exists()).toBe(
            false,
        );
    });

    it('numa sessão de suporte, «Retirar o pedido» fica desativado e diz porquê', () => {
        page.props.impersonating = { name: 'Professora Fictícia' };
        const wrapper = mount(Request, {
            props: {
                area: area(pending),
                conditions: null,
                supportSession: true,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper
                .get('[data-test="withdraw-request"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(wrapper.text()).toContain(
            'Numa sessão de suporte não é possível retirar o pedido em nome do professor.',
        );
        page.props.impersonating = null;
    });

    it('depois de retirado, o botão diz «Pedir novamente»', () => {
        const wrapper = mount(Request, {
            props: {
                area: area({
                    request: {
                        status: 'withdrawn',
                        statusLabel: 'Retirado pelo professor',
                        createdAt: '15/10/2026',
                        decidedAt: '16/10/2026',
                    },
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        expect(
            wrapper.get('[data-test="submit-experimental-request"]').text(),
        ).toBe('Pedir novamente');
        expect(
            wrapper.get('[data-test="experimental-area-status"]').text(),
        ).toBe(
            'Retirou o pedido de 15/10/2026. Pode voltar a pedir quando quiser.',
        );
    });

    it('sem dois fatores, recomenda ativá-los em Configurações › Segurança, sem os exigir', async () => {
        const wrapper = mount(Request, {
            props: {
                area: area(),
                conditions,
                supportSession: false,
                twoFactorEnabled: false,
            },
        });
        const note = wrapper.get('[data-test="experimental-area-two-factor"]');

        expect(note.text()).toContain(
            'Recomendamos que ative a autenticação de dois fatores, em Configurações › Segurança',
        );
        expect(note.find('a').attributes('href')).toBe('/settings/security');
        await wrapper
            .get('[data-test="accept-experimental-conditions"]')
            .setValue(true);
        expect(
            wrapper
                .get('[data-test="submit-experimental-request"]')
                .attributes('disabled'),
        ).toBeUndefined();

        const withTwoFactor = mount(Request, {
            props: {
                area: area(),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        expect(
            withTwoFactor
                .find('[data-test="experimental-area-two-factor"]')
                .exists(),
        ).toBe(false);
    });

    it('em ativação pelo próprio, aceitar e ativar segue para /ativar', async () => {
        post.mockClear();
        const wrapper = mount(Request, {
            props: {
                area: area({ activation: 'self_service' }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const button = wrapper.get('[data-test="submit-experimental-request"]');

        expect(button.text()).toBe('Ativar o acesso experimental');
        expect(wrapper.text()).toContain(
            'Leia as condições e ative o acesso. A área fica disponível de imediato.',
        );

        await wrapper
            .get('[data-test="accept-experimental-conditions"]')
            .setValue(true);
        await wrapper.get('form').trigger('submit');
        expect(post).toHaveBeenCalledWith(
            '/areas-experimentais/educacao-especial/ativar',
            expect.anything(),
        );
    });

    it('em ativação pelo próprio com um pendente, ativar é a ação principal e retirar é discreto e diz «ativar»', async () => {
        withdraw.mockClear();
        const wrapper = mount(Request, {
            props: {
                area: area({
                    ...pending,
                    activation: 'self_service',
                    canRequest: true,
                }),
                conditions,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        const trigger = wrapper.get('[data-test="withdraw-request"]');

        expect(trigger.attributes('data-variant')).toBe('link');
        // Depois do formulário: a primeira ação é ativar.
        const html = wrapper.html();
        expect(html.indexOf('submit-experimental-request')).toBeLessThan(
            html.indexOf('data-test="withdraw-request"'),
        );

        await trigger.trigger('click');
        expect(
            wrapper.get('[data-test="withdraw-request-confirmation"]').text(),
        ).toContain('Pode ativar o acesso quando quiser.');
        expect(
            wrapper.get('[data-test="withdraw-request-confirmation"]').text(),
        ).not.toContain('voltar a pedir');
    });

    it('depois de retirar, o foco vai para o estado novo; um erro vê-se fora do botão', async () => {
        withdraw.mockImplementationOnce(
            (_url: string, options: { onSuccess?: () => void }) =>
                options.onSuccess?.(),
        );
        const wrapper = mount(Request, {
            attachTo: document.body,
            props: {
                area: area(pending),
                conditions: null,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });

        await wrapper.get('[data-test="withdraw-request"]').trigger('click');
        await wrapper
            .get('[data-test="confirm-withdraw-request"]')
            .trigger('click');
        await wrapper.setProps({
            area: area({
                request: {
                    status: 'withdrawn',
                    statusLabel: 'Retirado pelo professor',
                    createdAt: '15/10/2026',
                    decidedAt: '16/10/2026',
                },
            }),
        });
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        expect(document.activeElement).toBe(
            wrapper.get('[data-test="experimental-area-status"]').element,
        );
        wrapper.unmount();

        // O pedido deixou de estar pendente entretanto: o botão some, o erro fica à vista.
        page.props.errors = {
            request:
                'Não há nenhum pedido pendente seu para retirar. O estado atual está nesta página.',
        };
        const failed = mount(Request, {
            props: {
                area: area({ ...pending, canWithdraw: false }),
                conditions: null,
                supportSession: false,
                twoFactorEnabled: true,
            },
        });
        expect(failed.text()).toContain(
            'Não há nenhum pedido pendente seu para retirar.',
        );
        page.props.errors = {};
    });

    it.each([
        ['os pedidos fechados', { requestWindow: 'closed' as const }],
        ['a experimentação terminada', { requestWindow: 'ended' as const }],
        ['a conta sem poder aderir', { status: 'unavailable' as const }],
    ])(
        'com %s, retirar não promete voltar a pedir nem ativar',
        async (_, overrides) => {
            for (const activation of ['request', 'self_service'] as const) {
                const wrapper = mount(Request, {
                    props: {
                        area: area({ ...pending, activation, ...overrides }),
                        conditions: null,
                        supportSession: false,
                        twoFactorEnabled: true,
                    },
                });

                await wrapper
                    .get('[data-test="withdraw-request"]')
                    .trigger('click');
                const text = wrapper
                    .get('[data-test="withdraw-request-confirmation"]')
                    .text();

                expect(text).toContain(
                    'Retirar o pedido? Deixa de aguardar resposta.',
                );
                expect(text).not.toContain('Pode voltar a pedir');
                expect(text).not.toContain('Pode ativar');
            }
        },
    );
});
