import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { PublicExperimentalAreas } from '@/components/landing/experimentalAreas';
import LandingCompare from '@/components/landing/LandingCompare.vue';
import LandingExperimentalAreas from '@/components/landing/LandingExperimentalAreas.vue';
import LandingFaq from '@/components/landing/LandingFaq.vue';
import { testOffer } from '@/components/landing/offer.test.fixture';
import Feature from './Feature.vue';
import Features from './Features.vue';
import Plans from './Plans.vue';

/**
 * Onde a Educação Especial e Inclusão entra no site público: /funcionalidades
 * monta o bloco, /planos passa a área à comparação e às perguntas, e a página
 * da área troca a nota de acesso. Sem a prop do servidor, tudo como antes.
 */

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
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
                                    : '',
                        },
                        slots.default?.(),
                    ),
        }),
    };
});

const areas: PublicExperimentalAreas = {
    accompaniment: {
        activation: 'request',
        until: '7 de março de 2031',
        href: '/experimentar/educacao-especial-e-inclusao',
    },
    higherEducation: null,
    jointUntil: null,
};

const shell = {
    MarketingShell: {
        template: '<div><slot :authenticated="false" /></div>',
    },
};

const plans = [
    { key: 'base', name: 'Base', moduleKeys: [] },
    { key: 'pro', name: 'Pro', moduleKeys: [] },
    { key: 'institutional', name: 'Institucional', moduleKeys: [] },
];

describe('/funcionalidades', () => {
    const features = (experimentalAreas?: PublicExperimentalAreas) =>
        mount(Features, {
            shallow: true,
            global: { stubs: shell },
            props: {
                seoTitle: 'Funcionalidades',
                contactEmail: null,
                offer: testOffer(),
                experimentalAreas,
            },
        });

    it('sem a prop, não monta o bloco', () => {
        expect(
            features().findComponent(LandingExperimentalAreas).exists(),
        ).toBe(false);
    });

    it('com a área aberta, monta o bloco com o que veio do servidor', () => {
        const block = features(areas).findComponent(LandingExperimentalAreas);

        expect(block.exists()).toBe(true);
        expect(block.props('areas')).toEqual(areas);
    });
});

describe('/planos', () => {
    const page = (
        extra: {
            experimentalAreas?: PublicExperimentalAreas;
            higherEducation?: { open: true; until: string };
        } = {},
    ) =>
        mount(Plans, {
            shallow: true,
            global: { stubs: shell },
            props: {
                plans,
                offer: testOffer(),
                seoTitle: 'Planos',
                contactEmail: null,
                ...extra,
            },
        });

    it('sem a prop, a comparação e as perguntas não recebem a área', () => {
        const wrapper = page();

        expect(
            wrapper.findComponent(LandingCompare).props('experimentalAreas'),
        ).toBeUndefined();
        expect(
            wrapper.findComponent(LandingFaq).props('experimentalAreas'),
        ).toBeUndefined();
        expect(
            wrapper.findComponent(LandingCompare).props('higherEducation'),
        ).toBeUndefined();
    });

    it('só com o Superior aberto, a comparação recebe o estado dele', () => {
        const higherEducation = {
            open: true as const,
            until: '31 de julho de 2031',
        };
        const wrapper = page({ higherEducation });

        expect(
            wrapper.findComponent(LandingCompare).props('experimentalAreas'),
        ).toBeUndefined();
        expect(
            wrapper.findComponent(LandingCompare).props('higherEducation'),
        ).toEqual(higherEducation);
    });

    it('passa a área e o estado do Superior à comparação e às perguntas', () => {
        const higherEducation = {
            open: true as const,
            until: '31 de agosto de 2031',
        };
        const wrapper = page({ experimentalAreas: areas, higherEducation });

        expect(
            wrapper.findComponent(LandingCompare).props('experimentalAreas'),
        ).toEqual(areas);
        expect(
            wrapper.findComponent(LandingFaq).props('experimentalAreas'),
        ).toEqual(areas);
        expect(
            wrapper.findComponent(LandingFaq).props('higherEducation'),
        ).toEqual(higherEducation);
    });
});

describe('a página da área', () => {
    const feature = (
        slug: string,
        experimentalAreas?: PublicExperimentalAreas,
    ) =>
        mount(Feature, {
            global: {
                stubs: {
                    ...shell,
                    PageHero: { template: '<div><slot name="note" /></div>' },
                    ColorBand: true,
                    ScreenFrame: true,
                    BenefitCard: true,
                    LandingFinalCta: true,
                },
            },
            props: {
                slug,
                seoTitle: 'Educação Especial e Inclusão',
                contactEmail: null,
                offer: testOffer(),
                experimentalAreas,
            },
        });

    it('fechada, a nota de acesso é a de sempre, com «Falar connosco»', () => {
        const note = feature('educacao-especial-e-inclusao').get(
            '[data-test="feature-access"]',
        );

        expect(note.text()).toContain('o acesso é ativado caso a caso');
        expect(note.get('a').attributes('href')).toBe('/contacto');
    });

    it('aberta, diz a data e leva ao pedido de acesso', () => {
        const note = feature('educacao-especial-e-inclusao', areas).get(
            '[data-test="feature-access"]',
        );

        expect(note.text()).toContain(
            'Esta área está em experimentação gratuita até 7 de março de 2031',
        );
        expect(note.text()).not.toContain('caso a caso');
        const link = note.get('[data-test="feature-access-request"]');
        expect(link.text()).toBe('Pedir acesso experimental');
        expect(link.attributes('href')).toBe(
            '/experimentar/educacao-especial-e-inclusao',
        );
    });
});
