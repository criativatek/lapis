import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import VerifyEmail from './VerifyEmail.vue';

const { passthrough, pageProps } = vi.hoisted(() => ({
    pageProps: { value: {} as Record<string, unknown> },
    passthrough: (tag: string) =>
        defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h(tag, attrs, slots.default?.({ processing: false })) }),
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: passthrough('button'),
    Form: passthrough('form'),
    router: { flushAll: vi.fn(), post: vi.fn() },
    usePage: () => ({ props: pageProps.value }),
}));

vi.mock('@/components/TextLink.vue', () => ({ default: passthrough('button') }));

/**
 * Validação do professor (25/12, ensaiado no browser): «Terminar sessão», no
 * primeiro ecrã depois do registo, tinha 105 × 20 px. Fica com 44 px de altura,
 * como «Entrar» no registo.
 */
describe('auth/VerifyEmail — alvo de toque de «Terminar sessão»', () => {
    it('tem 44 px de altura mínima', () => {
        const button = mount(VerifyEmail).get('[data-test="verify-email-logout"]');

        expect(button.text()).toBe('Terminar sessão');
        expect(button.classes()).toEqual(expect.arrayContaining(['min-h-11', 'items-center']));
    });
});

vi.mock('@/routes/profile', () => ({ edit: () => '/settings/profile' }));

/**
 * A mesma página serve o registo e a mudança de email: o texto não fala só do
 * registo, e há um caminho para corrigir um endereço mal escrito.
 */
describe('auth/VerifyEmail — depois de mudar o email', () => {
    it('leva ao perfil para corrigir o endereço', () => {
        const link = mount(VerifyEmail).get('[data-test="verify-email-fix-address"]');

        expect(link.text()).toBe('Corrigir o endereço');
        expect(link.attributes('href')).toBe('/settings/profile');
    });

    it('a mensagem de reenvio não fala só do registo', () => {
        const text = mount(VerifyEmail, { props: { status: 'verification-link-sent' } }).text();

        expect(text).toContain('da sua conta');
        expect(text).not.toContain('no registo');
    });
});

describe('auth/VerifyEmail — o endereço e o acesso técnico', () => {
    it('mostra para onde foi a ligação', () => {
        pageProps.value = { auth: { user: { email: 'nova@example.test' } } };

        const line = mount(VerifyEmail).get('[data-test="verify-email-address"]');

        expect(line.text()).toBe('Enviámos a ligação para nova@example.test.');
    });

    it('em acesso técnico não oferece «Enviar novamente» e diz porquê', () => {
        pageProps.value = { auth: { user: { email: 'nova@example.test' } }, impersonating: { name: 'Professora Fictícia' } };

        const page = mount(VerifyEmail);

        expect(page.text()).not.toContain('Enviar novamente');
        expect(page.get('[data-test="verify-email-support-session"]').text()).toBe('Em acesso técnico só se pode consultar.');
    });
});
