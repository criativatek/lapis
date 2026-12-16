import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import Welcome from './Welcome.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        }),
        Link: defineComponent({
            props: { href: { type: [String, Object], default: '' } },
            setup:
                (props, { slots }) =>
                () =>
                    h(
                        'a',
                        {
                            href:
                                typeof props.href === 'string'
                                    ? props.href
                                    : ((props.href as { url?: string }).url ??
                                      ''),
                        },
                        slots.default?.(),
                    ),
        }),
    };
});

beforeAll(() => {
    Object.defineProperty(window, 'matchMedia', {
        configurable: true,
        value: (query: string) => ({
            matches: false,
            media: query,
            addEventListener: () => {},
            removeEventListener: () => {},
        }),
    });
});

function welcome() {
    return mount(Welcome, {
        global: {
            stubs: {
                MarketingShell: {
                    template: '<div><slot :authenticated="false" /></div>',
                },
                ColorBand: {
                    template: '<section><slot /></section>',
                },
                RevealOnScroll: {
                    template: '<div><slot /></div>',
                },
                HeroCard: true,
                LandingAi: true,
                LandingFinalCta: true,
                LandingHowItWorks: true,
                PageHero: true,
                PhotoBand: true,
                ScreenFrame: true,
                TileArt: true,
            },
        },
        props: { contactEmail: null },
    });
}

describe('the landing feature index', () => {
    it('shows all eight areas and removes the Pro highlights', () => {
        const wrapper = welcome();
        const text = wrapper.text();

        expect(text).toContain('Educação Especial e Inclusão');
        expect(text).toContain('Colaboração');
        expect(text).toContain('Importar e exportar');
        expect(
            wrapper
                .findAll('a')
                .filter((link) => link.text().includes('Saber mais')),
        ).toHaveLength(8);
        expect(text).not.toContain('No Pro, vê a turma ao longo do ano');
    });
});

describe('the public landing plan invitation', () => {
    it('states the factual Base offer and links to plan comparison', () => {
        const wrapper = welcome();
        const links = wrapper.findAll('a');

        expect(wrapper.text()).toContain(
            'O plano Base é gratuito no ano letivo 2026/27, sem cartão.',
        );

        const plansLink = links.find((link) =>
            link.text().includes('Comparar planos'),
        );

        expect(plansLink?.attributes('href')).toBe('/planos');
        expect(wrapper.text()).not.toContain('€');
        expect(wrapper.text()).not.toContain('Fundador');
    });
});

describe('the public landing resources', () => {
    it('shows the three guides before the Base plan invitation', () => {
        const wrapper = welcome();
        const text = wrapper.text();

        expect(text).toContain('Recursos para professores');
        expect(wrapper.findAll('a[href^="/recursos/"]')).toHaveLength(3);
        expect(wrapper.find('a[href="/recursos"]').text()).toContain(
            'Ver todos os guias',
        );
        expect(text.indexOf('Recursos para professores')).toBeLessThan(
            text.indexOf('O plano Base é gratuito'),
        );
    });
});
