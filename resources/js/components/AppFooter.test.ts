import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AppFooter from './AppFooter.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    usePage: () => ({ props: { appVersion: '0.0.0' } }),
}));

/**
 * Validação do professor (25/12): «Novidades» tinha 58 × 16 px de alvo, em
 * todas as páginas. A área invisível à volta (8 px de cada lado) leva-o a
 * 74 × 32 px sem mudar o desenho do rodapé.
 */
describe('AppFooter — alvo de toque de «Novidades»', () => {
    it('alarga a área de toque sem mudar o texto nem o tamanho da letra', () => {
        const link = mount(AppFooter).get('[data-test="footer-whats-new"]');

        expect(link.text()).toBe('Novidades');
        expect(link.attributes('href')).toBe('/novidades');
        expect(link.classes()).toEqual(expect.arrayContaining(['relative', 'after:absolute', 'after:-inset-x-2', 'after:-inset-y-2']));
    });
});
