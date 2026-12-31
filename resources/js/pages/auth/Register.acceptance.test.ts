// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import Register from './Register.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Form: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('form', slots.default?.({ errors: {}, processing: false })),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h(
                    'a',
                    {
                        ...attrs,
                        href:
                            typeof attrs.href === 'object'
                                ? (attrs.href as { url: string }).url
                                : attrs.href,
                    },
                    slots.default?.(),
                ),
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
    text_hash: 'c'.repeat(64),
    versions: {},
};

describe('Register — caixa única de aceitação', () => {
    afterEach(() => window.sessionStorage.clear());

    it('põe a caixa imediatamente antes de «Criar conta» e tira a frase antiga', () => {
        const wrapper = mount(Register, {
            props: { passwordRules: '', acceptance },
        });
        const box = wrapper.get('[data-test="conditions-acceptance"]');
        const submit = wrapper.get('[data-test="register-user-button"]');

        expect(box.element.nextElementSibling).toBe(submit.element);
        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1);
        expect(wrapper.text()).not.toContain('Ao criar conta aceita os');
    });

    it('sem a versão em vigor, é o formulário de antes', () => {
        const wrapper = mount(Register, { props: { passwordRules: '' } });

        expect(
            wrapper.find('[data-test="conditions-acceptance"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).toContain('Ao criar conta aceita os');
    });

    it('não guarda rascunho nenhum no navegador: os documentos abrem num separador novo', async () => {
        const wrapper = mount(Register, {
            props: { passwordRules: '', acceptance },
        });
        await wrapper.get('#name').setValue('Professora Ensaio');
        await wrapper.get('#email').setValue('ensaio@escola.test');
        await nextTick();

        expect(window.sessionStorage.length).toBe(0);
        expect(window.localStorage.length).toBe(0);
        wrapper
            .findAll('label[for="accept_conditions"] a')
            .forEach((link) =>
                expect(link.attributes('target')).toBe('_blank'),
            );
    });
});
