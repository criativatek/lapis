import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import LandingFooter from './LandingFooter.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', { ...attrs, href: '#' }, slots.default?.()),
    }),
    usePage: () => ({
        url: '/',
        props: { appVersion: '0.0.0', legalEntity: { name: null } },
    }),
}));

describe('LandingFooter', () => {
    it('assina a marca com o slogan oficial', () => {
        const text = mount(LandingFooter, {
            props: { authenticated: false },
        }).text();

        expect(text).toContain('A tecnologia apoia. O professor transforma.');
        expect(text).not.toContain('Mais simples. Mais tempo.');
    });

    it('liga ao Livro de Reclamações Eletrónico, numa ligação externa', () => {
        const link = mount(LandingFooter, {
            props: { authenticated: false },
        }).find('a[href="https://www.livroreclamacoes.pt"]');

        expect(link.exists()).toBe(true);
        expect(link.text()).toBe('Livro de Reclamações');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.attributes('rel')).toBe('noopener noreferrer');
    });

    it('liga ao contacto e à lista de subcontratantes', () => {
        const text = mount(LandingFooter, {
            props: { authenticated: false },
        }).text();

        expect(text).toContain('Contacto');
        expect(text).toContain('Subcontratantes');
    });
});
