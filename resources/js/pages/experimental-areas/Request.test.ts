// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { ExperimentalAreaState } from '@/components/experimental-areas/types';
import Request from './Request.vue';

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
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post }),
}));

// Dados fictícios.
function area(
    overrides: Partial<ExperimentalAreaState> = {},
): ExperimentalAreaState {
    return {
        key: 'accompaniment',
        name: 'Educação Especial e Inclusão',
        requestUrl: '/areas-experimentais/educacao-especial',
        conditionsUrl: '/condicoes-educacao-especial',
        conditionsAvailable: true,
        areaUrl: '/acompanhamento',
        status: 'available',
        requestWindow: 'open',
        endedOn: null,
        canRequest: true,
        needsNewAcceptance: false,
        otherAccess: false,
        until: '30/06/2027',
        untilLabel: '30 de junho de 2027',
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
    it('uma só caixa, nunca pré-selecionada, e o pedido segue com a versão vista', async () => {
        const wrapper = mount(Request, {
            props: { area: area(), conditions, supportSession: false },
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
                        createdAt: '15 de outubro de 2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
            },
        });

        expect(wrapper.find('form').exists()).toBe(false);
        expect(
            wrapper.find('[data-test="experimental-area-status"]').text(),
        ).toContain('Pedido enviado em 15 de outubro de 2026');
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
                        createdAt: '15 de outubro de 2026',
                        decidedAt: '16 de outubro de 2026',
                    },
                }),
                conditions,
                supportSession: false,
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
                    accessUntil: '15 de junho de 2027',
                    request: {
                        status: 'approved',
                        statusLabel: 'Aprovado',
                        createdAt: '15 de outubro de 2026',
                        decidedAt: '16 de outubro de 2026',
                    },
                }),
                conditions,
                supportSession: false,
            },
        });

        expect(wrapper.text()).toContain(
            'A área está disponível até 15 de junho de 2027.',
        );
        expect(wrapper.find('a[href="/acompanhamento"]').exists()).toBe(true);
    });

    it('numa sessão de suporte não se pede em nome do professor', () => {
        const wrapper = mount(Request, {
            props: { area: area(), conditions, supportSession: true },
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
                        createdAt: '15 de outubro de 2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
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
                    endedOn: '30 de junho de 2027',
                    until: null,
                    untilLabel: null,
                    status: 'unavailable',
                    request: {
                        status: 'pending',
                        statusLabel: 'Pendente',
                        createdAt: '15 de outubro de 2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
            },
        });
        const status = wrapper
            .find('[data-test="experimental-area-status"]')
            .text();

        expect(wrapper.find('form').exists()).toBe(false);
        expect(status).toContain(
            'A experimentação terminou em 30 de junho de 2027.',
        );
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
            },
        });
        const far = mount(Request, {
            props: { area: area(), conditions, supportSession: false },
        });

        expect(
            near.find('[data-test="experimental-area-ends-soon"]').text(),
        ).toBe(
            'Os pedidos feitos agora podem não ser decididos antes do fim, a 30 de junho de 2027.',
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
                        createdAt: '15 de outubro de 2026',
                        decidedAt: null,
                    },
                }),
                conditions,
                supportSession: false,
            },
        });

        expect(wrapper.text()).toContain('Não é enviado e-mail');
        expect(wrapper.text()).not.toMatch(/\bemail\b/);
    });
});
