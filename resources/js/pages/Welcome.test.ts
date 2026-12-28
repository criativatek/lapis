import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { testOffer } from '@/components/landing/offer.test.fixture';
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
                PageHero: true,
                PhotoBand: true,
            },
        },
        props: { contactEmail: null, offer: testOffer() },
    });
}

describe('the integrated view of the product', () => {
    it('presents four areas, each linking to its feature pages', () => {
        const wrapper = welcome();
        const text = wrapper.text();

        for (const area of [
            'Planeamento e organização',
            'Avaliação das aprendizagens',
            'Acompanhamento e inclusão',
            'Colaboração entre professores',
        ]) {
            expect(text).toContain(area);
        }

        const hrefs = wrapper
            .findAll('a[href^="/funcionalidades/"]')
            .map((link) => link.attributes('href'));
        expect(new Set(hrefs)).toEqual(
            new Set([
                '/funcionalidades/aulas-e-sumarios',
                '/funcionalidades/turmas',
                '/funcionalidades/importar-e-exportar',
                '/funcionalidades/avaliacao',
                '/funcionalidades/relatorios',
                '/funcionalidades/acompanhamento',
                '/funcionalidades/educacao-especial-e-inclusao',
                '/funcionalidades/colaboracao',
            ]),
        );
        expect(hrefs).toHaveLength(8);
    });

    it('leaves the details of the calculation to the evaluation page', () => {
        const text = welcome().text();

        expect(text).not.toContain('nunca inventa um zero');
        expect(text).not.toContain('denominador');
        expect(text).not.toContain('Saber mais');
    });
});

describe('the public landing account invitation', () => {
    it('has no plan invitation and no fact cards under the hero', () => {
        const wrapper = welcome();

        // The four fact cards went in 0.302.0; what they said lives on
        // /funcionalidades, /seguranca and /planos.
        expect(wrapper.text()).not.toContain('gratuito no ano letivo 2026/27');
        expect(wrapper.text()).not.toContain('3 regras');
        expect(wrapper.text()).not.toContain('2 fatores');
        expect(wrapper.text()).not.toContain('Comparar planos');
        expect(wrapper.text()).not.toContain('sem cartão');
        expect(wrapper.text()).not.toContain('€');
        expect(wrapper.text()).not.toContain('Fundador');
    });
});

describe('the public landing resources', () => {
    it('shows the three guides', () => {
        const wrapper = welcome();
        const text = wrapper.text();

        expect(text).toContain('Recursos para professores');
        expect(wrapper.findAll('a[href^="/recursos/"]')).toHaveLength(3);
        expect(wrapper.find('a[href="/recursos"]').text()).toContain(
            'Ver todos os guias',
        );
    });
});
