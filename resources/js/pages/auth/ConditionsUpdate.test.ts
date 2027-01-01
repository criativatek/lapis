// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ConditionsUpdate from './ConditionsUpdate.vue';

const forget = vi.hoisted(() => vi.fn());
vi.mock('@/lib/forgetTeacherWorkOnExit', () => ({
    forgetTeacherWorkOnExit: forget,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Form: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h(
                    'form',
                    { action: attrs.action },
                    slots.default?.({ errors: {}, processing: false }),
                ),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', { ...attrs }, slots.default?.()),
    }),
}));

// Dados fictícios.
const acceptance = {
    label: 'Li e aceito.',
    segments: [
        { text: 'Li e aceito os ' },
        { text: 'Termos de Utilização', href: '/termos' },
        { text: '.' },
    ],
    text_hash: 'd'.repeat(64),
    versions: {},
};

describe('ConditionsUpdate — reconfirmação de quem já tem conta', () => {
    it('a mesma caixa única e «Aceitar e continuar», com a alternativa de só consultar', () => {
        const wrapper = mount(ConditionsUpdate, {
            props: {
                acceptance,
                supportSession: false,
                closureRequested: false,
            },
        });

        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1);
        expect(wrapper.get('[data-test="accept-and-continue"]').text()).toBe(
            'Aceitar e continuar',
        );
        expect(wrapper.get('[data-test="continue-read-only"]').text()).toBe(
            'Continuar só para consultar',
        );
        expect(
            wrapper.get('[data-test="conditions-not-now"]').text(),
        ).toContain('pedir o encerramento da conta');
        expect(wrapper.text()).toContain(
            'Os documentos abrem num separador novo.',
        );
        expect(wrapper.get('[data-test="conditions-logout"]').text()).toBe(
            'Terminar sessão',
        );
        expect(wrapper.text()).not.toContain('o que já escreveu');
        expect(
            wrapper.findAll('form').map((form) => form.attributes('action')),
        ).toEqual([
            '/condicoes-de-utilizacao/atualizacao',
            '/condicoes-de-utilizacao/atualizacao/consultar',
        ]);
    });

    it('«Terminar sessão» apaga o que o professor deixou no navegador, como as outras saídas', async () => {
        const wrapper = mount(ConditionsUpdate, {
            props: {
                acceptance,
                supportSession: false,
                closureRequested: false,
            },
        });

        await wrapper.get('[data-test="conditions-logout"]').trigger('click');

        expect(forget).toHaveBeenCalledTimes(1);
    });

    it('numa sessão de suporte não há caixa: quem aceita é o titular', () => {
        const wrapper = mount(ConditionsUpdate, {
            props: {
                acceptance,
                supportSession: true,
                closureRequested: false,
            },
        });

        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="conditions-support-session"]').text(),
        ).toContain('só podem ser aceites pelo titular');
    });
});
