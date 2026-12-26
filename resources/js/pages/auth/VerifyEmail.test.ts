import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import VerifyEmail from './VerifyEmail.vue';

const { passthrough } = vi.hoisted(() => ({
    passthrough: (tag: string) =>
        defineComponent({
            inheritAttrs: false,
            setup:
                (_, { attrs, slots }) =>
                () =>
                    h(tag, attrs, slots.default?.({ processing: false })),
        }),
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: passthrough('button'),
    Form: passthrough('form'),
    router: { flushAll: vi.fn(), post: vi.fn() },
    usePage: () => ({ props: {} }),
}));

vi.mock('@/components/TextLink.vue', () => ({
    default: passthrough('button'),
}));

/**
 * Validação do professor (25/12, ensaiado no browser): «Terminar sessão», no
 * primeiro ecrã depois do registo, tinha 105 × 20 px. Fica com 44 px de altura,
 * como «Entrar» no registo.
 */
describe('auth/VerifyEmail — alvo de toque de «Terminar sessão»', () => {
    it('tem 44 px de altura mínima', () => {
        const button = mount(VerifyEmail).get(
            '[data-test="verify-email-logout"]',
        );

        expect(button.text()).toBe('Terminar sessão');
        expect(button.classes()).toEqual(
            expect.arrayContaining(['min-h-11', 'items-center']),
        );
    });
});
