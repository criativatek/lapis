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
        until: '07/03/2031',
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
                    PageHero: {
                        template:
                            '<div><div data-test="hero-actions"><slot name="actions" :spaced="true">ações de sempre</slot></div><slot name="note" /></div>',
                    },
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

    it('fechada, o primeiro ecrã fica com as ações de sempre', () => {
        const page = feature('educacao-especial-e-inclusao');

        expect(page.get('[data-test="hero-actions"]').text()).toBe(
            'ações de sempre',
        );
        expect(page.find('[data-test="feature-access-request"]').exists()).toBe(
            false,
        );
    });

    it('noutra página, mesmo com a prop, as ações são as de sempre', () => {
        expect(
            feature('avaliacao', areas)
                .get('[data-test="hero-actions"]')
                .text(),
        ).toBe('ações de sempre');
    });

    it('aberta, diz a data e leva ao pedido de acesso', () => {
        const note = feature('educacao-especial-e-inclusao', areas).get(
            '[data-test="feature-access"]',
        );

        expect(note.text()).toContain(
            'Esta área está em experimentação gratuita até 07/03/2031',
        );
        expect(note.text()).not.toContain('caso a caso');
        expect(note.find('a').exists()).toBe(false);
    });

    it('em ativação pelo próprio, o botão principal diz «Ativar o acesso experimental»', () => {
        const button = feature('educacao-especial-e-inclusao', {
            ...areas,
            accompaniment: {
                ...areas.accompaniment,
                activation: 'self_service',
            },
        }).get('[data-test="feature-access-request"]');

        expect(button.text()).toBe('Ativar o acesso experimental');
    });

    it('aberta, pedir acesso é o botão principal (44 px) e entrar na aplicação o secundário', () => {
        const actions = feature('educacao-especial-e-inclusao', areas).get(
            '[data-test="hero-actions"]',
        );
        const buttons = actions.findAll('a');

        expect(buttons).toHaveLength(2);
        expect(buttons[0].attributes('data-test')).toBe(
            'feature-access-request',
        );
        expect(buttons[0].text()).toBe('Pedir acesso experimental');
        expect(buttons[0].attributes('href')).toBe(
            '/experimentar/educacao-especial-e-inclusao',
        );
        expect(buttons[0].classes()).toEqual(
            expect.arrayContaining(['h-11', 'bg-blue-600', 'w-full']),
        );
        expect(buttons[1].attributes('data-test')).toBe('feature-access-login');
        expect(buttons[1].text()).toBe('Entrar na aplicação');
        expect(buttons[1].classes()).toEqual(
            expect.arrayContaining(['h-11', 'border-blue-200', 'w-full']),
        );
        expect(buttons[1].classes()).not.toContain('bg-blue-600');
    });
});
