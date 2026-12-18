import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { dashboard, login, register } from '@/routes';
import PageHero from './PageHero.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: [String, Object], required: true } },
        setup:
            (props, { slots }) =>
            () =>
                h(
                    'a',
                    {
                        href:
                            typeof props.href === 'string'
                                ? props.href
                                : (props.href as { url: string }).url,
                    },
                    slots.default?.(),
                ),
    }),
}));

const required = {
    title: 'Um título',
    lead: 'Uma introdução.',
    authenticated: false,
};

describe('PageHero actions', () => {
    it('uses login by default and offers registration as a discreet link', () => {
        const wrapper = mount(PageHero, { props: required });

        expect(wrapper.get(`a[href="${login().url}"]`).text()).toContain(
            'Entrar na aplicação',
        );
        expect(wrapper.get(`a[href="${register().url}"]`).text()).toBe(
            'Criar conta gratuita',
        );
    });

    it('uses the supplied registration label in register mode', () => {
        const wrapper = mount(PageHero, {
            props: {
                ...required,
                primary: 'register',
                cta: 'Começar gratuitamente',
            },
        });

        expect(wrapper.get(`a[href="${register().url}"]`).text()).toContain(
            'Começar gratuitamente',
        );
        expect(wrapper.find(`a[href="${login().url}"]`).exists()).toBe(false);
    });

    it('sends authenticated visitors to the dashboard without registration copy', () => {
        const wrapper = mount(PageHero, {
            props: { ...required, authenticated: true },
        });

        expect(wrapper.get(`a[href="${dashboard().url}"]`).text()).toContain(
            'Ir para o painel',
        );
        expect(wrapper.text()).not.toContain('Ainda não tem conta?');
    });
});
