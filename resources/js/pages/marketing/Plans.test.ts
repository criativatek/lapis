import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import LandingProHighlights from '@/components/landing/LandingProHighlights.vue';
import { testOffer } from '@/components/landing/offer.test.fixture';
import PageHero from '@/components/marketing/PageHero.vue';
import Plans from './Plans.vue';

/**
 * THE HERO MAY NOT OUTLIVE THE PROMOTION.
 *
 * The badge, the Fundador band and the FAQ answer are gated on the server's
 * `founder.open`; the hero of this page was not, so once the seats or the
 * deadline ran out the first screen still offered 29,90 € to somebody who
 * could no longer have it. Shallow-mounted: what is asserted is the copy this
 * page hands to the hero, not what the hero draws.
 */
const plans = [
    { key: 'base', name: 'Base', moduleKeys: [] },
    { key: 'pro', name: 'Pro', moduleKeys: [] },
    { key: 'institutional', name: 'Institucional', moduleKeys: [] },
];

function hero(open: boolean) {
    const wrapper = mount(Plans, {
        shallow: true,
        global: {
            // The hero lives in MarketingShell's slot; a shallow stub would
            // never render it, and this test is about what the page hands the
            // hero, not about the shell.
            stubs: {
                MarketingShell: {
                    template: '<div><slot :authenticated="false" /></div>',
                },
            },
        },
        props: {
            plans,
            offer: testOffer(open),
            seoTitle: 'Planos e preços para professores | Lapispro',
            contactEmail: null,
        },
    });

    const pageHero = wrapper.findComponent(PageHero);

    return `${pageHero.props('lead')} ${(pageHero.props('chips') as string[]).join(' ')}`;
}

function heroProps(open: boolean) {
    const wrapper = mount(Plans, {
        shallow: true,
        global: {
            stubs: {
                MarketingShell: {
                    template: '<div><slot :authenticated="false" /></div>',
                },
            },
        },
        props: {
            plans,
            offer: testOffer(open),
            seoTitle: 'Planos e preços para professores | Lapispro',
            contactEmail: null,
        },
    });

    return wrapper.findComponent(PageHero).props();
}

/**
 * A ORDEM DA PÁGINA É PARTE DO ARGUMENTO: os cartões dizem o que cada plano é,
 * «Pro em destaque» diz o que o Pro faz com um ano letivo, e só depois vem a
 * tabela (fechada) para quem já está a escolher.
 */
describe('the /planos sections', () => {
    it('puts «Pro em destaque» between the plan cards and the comparison', () => {
        const wrapper = mount(Plans, {
            shallow: true,
            global: {
                stubs: {
                    MarketingShell: {
                        template: '<div><slot :authenticated="false" /></div>',
                    },
                },
            },
            props: {
                plans,
                offer: testOffer(),
                seoTitle: 'Planos e preços para professores | Lapispro',
                contactEmail: null,
            },
        });

        const html = wrapper.html();
        const order = [
            'landing-pricing-stub',
            'landing-pro-highlights-stub',
            'landing-compare-stub',
            'landing-voucher-stub',
            'landing-faq-stub',
        ].map((tag) => html.indexOf(tag));

        expect(order.every((at) => at > -1)).toBe(true);
        expect([...order].sort((a, b) => a - b)).toEqual(order);

        // A versão completa: sem `compact`.
        expect(
            wrapper.findComponent(LandingProHighlights).props('compact'),
        ).toBe(false);
    });
});

describe('the /planos hero', () => {
    it('keeps registration as the primary action on the plans page', () => {
        expect(heroProps(true).primary).toBe('register');
        expect(heroProps(true).cta).toBe('Começar gratuitamente');
    });
    it('names the Membro Fundador condition while it is open', () => {
        expect(hero(true)).toContain('Membro Fundador');
    });

    it('stops naming it — and its price — once it has closed', () => {
        const copy = hero(false);

        expect(copy).not.toContain('Fundador');
        expect(copy).not.toContain('29,90');
        expect(copy).toContain('49,90');
    });

    it('says the subscription does not renew by itself once the Fundador condition has closed', () => {
        expect(hero(false)).toContain('Sem renovação automática');
        expect(hero(false)).not.toContain('Cancela quando quiser');
    });
});
