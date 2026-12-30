import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import VerifyEmail from './VerifyEmail.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Form: defineComponent({
        setup:
            (_props, { slots }) =>
            () =>
                h('form', {}, slots.default?.({ processing: false })),
    }),
    Link: defineComponent({
        props: { href: { type: [String, Object], default: '' } },
        setup:
            (props, { slots, attrs }) =>
            () =>
                h(
                    'a',
                    {
                        ...attrs,
                        href:
                            typeof props.href === 'string'
                                ? props.href
                                : (props.href as { url: string }).url,
                    },
                    slots.default?.(),
                ),
    }),
}));

vi.mock('@/routes', () => ({
    logout: () => ({ url: '/logout', method: 'post' }),
}));

vi.mock('@/routes/profile', () => ({
    edit: () => ({ url: '/settings/profile', method: 'get' }),
}));

vi.mock('@/routes/verification', () => ({
    send: {
        form: () => ({
            action: '/email/verification-notification',
            method: 'post',
        }),
    },
}));

describe('Verificação do email', () => {
    it('leva ao perfil para corrigir um endereço mal escrito', () => {
        const page = mount(VerifyEmail);

        const link = page.get('[data-test="verify-email-fix-address"]');
        expect(link.text()).toBe('Corrigir o endereço');
        expect(link.attributes('href')).toBe('/settings/profile');
    });

    it('a mensagem de reenvio serve também para uma mudança de email', () => {
        const page = mount(VerifyEmail, {
            props: { status: 'verification-link-sent' },
        });

        expect(page.text()).toContain('da sua conta');
        expect(page.text()).not.toContain('no registo');
    });
});
