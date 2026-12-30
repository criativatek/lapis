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
    it('an actions slot replaces the buttons and the registration line', () => {
        const wrapper = mount(PageHero, {
            props: required,
            slots: {
                actions: '<a href="/outro" data-test="own">Outra ação</a>',
            },
        });

        expect(wrapper.get('[data-test="own"]').text()).toBe('Outra ação');
        expect(wrapper.find(`a[href="${login().url}"]`).exists()).toBe(false);
        expect(wrapper.find(`a[href="${register().url}"]`).exists()).toBe(
            false,
        );
    });

    it('uses login by default and offers registration as a discreet link', () => {
        const wrapper = mount(PageHero, { props: required });

        expect(wrapper.get(`a[href="${login().url}"]`).text()).toContain(
            'Entrar na aplicação',
        );
        expect(wrapper.get(`a[href="${register().url}"]`).text()).toBe(
            'Criar conta',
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

describe('PageHero heading', () => {
    const image = { src: '/x.png', alt: 'Captura', width: 10, height: 10 };

    it('keeps both sizes of the title inside the one H1, as one sentence', () => {
        const wrapper = mount(PageHero, {
            props: {
                title: 'Plataforma de apoio aos professores',
                titleSecondary: 'na organização e gestão do trabalho letivo',
                titleHighlight: 'professores',
                image,
                imageKind: 'screenshot',
                authenticated: false,
            },
        });

        expect(wrapper.findAll('h1')).toHaveLength(1);
        expect(wrapper.get('h1').text().replace(/\s+/g, ' ')).toBe(
            'Plataforma de apoio aos professores na organização e gestão do trabalho letivo',
        );
        expect(wrapper.get('h1 span.underline').text()).toBe('professores');
    });

    it('renders no lead paragraph when there is none', () => {
        const wrapper = mount(PageHero, {
            props: {
                title: 'Um título',
                image,
                imageKind: 'screenshot',
                authenticated: false,
            },
        });

        expect(wrapper.text()).not.toContain('Uma introdução.');
        expect(wrapper.findAll('p.max-w-xl')).toHaveLength(0);
    });
});
