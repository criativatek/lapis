import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import welcomeSource from '../../pages/Welcome.vue?raw';
import { EXPERIMENTAL_AREAS_NOTE } from './commercial';
import {
    HIGHER_EDUCATION_ONLY_NOTE,
    SPECIAL_EDUCATION,
} from './experimentalAreas';
import type { PublicExperimentalAreas } from './experimentalAreas';
import copySource from './experimentalAreas.ts?raw';
import LandingCompare from './LandingCompare.vue';
import LandingExperimentalAreas from './LandingExperimentalAreas.vue';
import componentSource from './LandingExperimentalAreas.vue?raw';
import { testOffer } from './offer.test.fixture';

/**
 * A Educação Especial e Inclusão no site público, com o texto aprovado.
 *
 * O que o servidor decide (se a área está aberta, a data, o modo) está em
 * `ExperimentalAreaPublicPagesTest`. Aqui: o que cada estado mostra, e que
 * nenhuma data está escrita no código — as datas destes testes são fictícias.
 */

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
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

const HREF = '/experimentar/educacao-especial-e-inclusao';

function areas(
    overrides: Partial<PublicExperimentalAreas> & {
        activation?: 'request' | 'self_service';
    } = {},
): PublicExperimentalAreas {
    return {
        accompaniment: {
            activation: overrides.activation ?? 'request',
            until: '7 de março de 2031',
            href: HREF,
        },
        higherEducation: overrides.higherEducation ?? null,
        jointUntil: overrides.jointUntil ?? null,
    };
}

const joint = (): PublicExperimentalAreas =>
    areas({
        higherEducation: {
            until: '7 de março de 2031',
            href: '/ensino-superior/ativar',
        },
        jointUntil: '7 de março de 2031',
    });

describe('o bloco da Educação Especial e Inclusão', () => {
    it('diz o texto aprovado, com a data que veio do servidor', () => {
        const wrapper = mount(LandingExperimentalAreas, {
            props: { areas: areas() },
        });
        const text = wrapper.text();

        expect(wrapper.find('h2').text()).toBe('Educação Especial e Inclusão');
        expect(text).toContain(
            'Mais tempo para acompanhar. Menos tempo a organizar.',
        );
        expect(text).toContain(
            'Organize o acompanhamento individual dos alunos, planeie os apoios, registe intervenções, defina objetivos e acompanhe a evolução das aprendizagens num único espaço de trabalho.',
        );
        expect(
            wrapper
                .findAll('[data-test="special-education-items"] li')
                .map((item) => item.text()),
        ).toEqual([
            'Agenda e organização dos apoios',
            'Registo das sessões e intervenções',
            'Definição e monitorização de objetivos',
            'Estratégias e medidas de apoio à aprendizagem',
            'Colaboração entre profissionais autorizados',
            'Preparação de sínteses e relatórios pedagógicos',
        ]);
        expect(text).toContain(
            'Experimentação gratuita até 7 de março de 2031.',
        );
        expect(text).toContain(
            'Sem cartão de crédito. Sem compromisso de subscrição. Sem cobrança automática.',
        );
        expect(text).toContain(
            'Após a fase experimental, as funcionalidades especializadas continuarão disponíveis nos planos Pro e Institucional, sem suplemento.',
        );
        expect(
            wrapper.find('[data-test="experimental-areas-joint"]').exists(),
        ).toBe(false);
    });

    it('por pedido, o botão pede o acesso', () => {
        const cta = mount(LandingExperimentalAreas, {
            props: { areas: areas({ activation: 'request' }) },
        }).get('[data-test="special-education-cta"]');

        expect(cta.text()).toBe('Pedir acesso experimental');
        expect(cta.attributes('href')).toBe(HREF);
    });

    it('com ativação pelo próprio, o botão convida a experimentar', () => {
        const cta = mount(LandingExperimentalAreas, {
            props: { areas: areas({ activation: 'self_service' }) },
        }).get('[data-test="special-education-cta"]');

        expect(cta.text()).toBe('Experimentar Educação Especial');
        expect(cta.attributes('href')).toBe(HREF);
    });

    it('não anuncia o que a área não tem', () => {
        const text = mount(LandingExperimentalAreas, {
            props: { areas: areas() },
        }).text();

        expect(text).not.toMatch(/comunicação aumentativa|\bCAA\b/i);
    });
});

describe('o bloco conjunto, com o Ensino Superior também aberto', () => {
    it('diz as condições uma vez, para as duas áreas, com botões independentes', () => {
        const wrapper = mount(LandingExperimentalAreas, {
            props: { areas: joint() },
        });
        const text = wrapper.text();

        expect(
            wrapper.find('[data-test="experimental-areas-joint"]').exists(),
        ).toBe(true);
        expect(wrapper.findAll('h2')).toHaveLength(1);
        expect(wrapper.get('h2').text()).toContain(
            'Duas áreas especializadas para experimentar gratuitamente',
        );
        expect(wrapper.get('h2').text()).toContain(
            'Educação Especial e Inclusão e Ensino Superior',
        );
        expect(text).toContain(
            'Experimente gratuitamente estas áreas do Lapispro até 7 de março de 2031, sem cartão de crédito e sem cobrança automática.',
        );
        expect(text).toContain(
            'Após a fase experimental, ambas estarão incluídas nos planos Pro e Institucional, sem suplementos por especialidade.',
        );
        expect(wrapper.findAll('h3').map((heading) => heading.text())).toEqual([
            'Educação Especial e Inclusão',
            'Ensino Superior',
        ]);
        expect(
            wrapper.find('[data-test="special-education-conditions"]').exists(),
        ).toBe(false);

        expect(
            wrapper
                .get('[data-test="special-education-cta"]')
                .attributes('href'),
        ).toBe(HREF);
        const higher = wrapper.get('[data-test="higher-education-cta"]');
        expect(higher.text()).toBe('Ativar o Ensino Superior');
        expect(higher.attributes('href')).toBe('/ensino-superior/ativar');
    });

    it('sem a mesma data, fica só o bloco da Educação Especial', () => {
        const wrapper = mount(LandingExperimentalAreas, {
            props: {
                areas: areas({
                    higherEducation: {
                        until: '31 de julho de 2031',
                        href: '/ensino-superior/ativar',
                    },
                    jointUntil: null,
                }),
            },
        });

        expect(
            wrapper.find('[data-test="special-education-block"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-test="higher-education-cta"]').exists(),
        ).toBe(false);
    });
});

describe('a linha na comparação de planos', () => {
    const plans = [
        { key: 'base', name: 'Base', moduleKeys: [] },
        { key: 'pro', name: 'Pro', moduleKeys: [] },
        { key: 'institutional', name: 'Institucional', moduleKeys: [] },
    ];

    it('desligada, fica a nota de sempre e mais nada', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans, offer: testOffer() },
        });

        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            EXPERIMENTAL_AREAS_NOTE,
        );
        expect(
            wrapper
                .find('[data-test="experimental-area-accompaniment-plan"]')
                .exists(),
        ).toBe(false);
    });

    it('aberta, diz a data e onde fica depois, sem preço', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans, offer: testOffer(), experimentalAreas: areas() },
        });
        const line = wrapper
            .get('[data-test="experimental-area-accompaniment-plan"]')
            .text();

        expect(line).toBe(
            'Educação Especial e Inclusão — experimentação gratuita até 7 de março de 2031; depois incluída em Pro e Institucional.',
        );
        expect(line).not.toMatch(/€/);
        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            HIGHER_EDUCATION_ONLY_NOTE,
        );
    });

    it('com o Superior aberto ao público, não diz que é ativado caso a caso', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans, offer: testOffer(), experimentalAreas: joint() },
        });

        expect(wrapper.find('[data-test="experimental-areas"]').exists()).toBe(
            false,
        );
    });
});

describe('guardas estruturais', () => {
    it('nenhuma data está escrita no texto nem no bloco', () => {
        for (const source of [copySource, componentSource]) {
            expect(source).not.toMatch(/\b20\d\d\b/);
            expect(source).not.toMatch(
                /\d{1,2} de (janeiro|fevereiro|março|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro)/,
            );
        }
    });

    it('a página inicial só monta o bloco quando o servidor o mandou', () => {
        expect(welcomeSource).toMatch(
            /<LandingExperimentalAreas\s+v-if="experimentalAreas"/,
        );
    });

    it('as páginas públicas são claras: o bloco não traz variantes escuras', () => {
        expect(componentSource).not.toMatch(/\bdark:/);
    });

    it('no telemóvel, os botões ocupam a largura e têm alvo de 44 px', () => {
        const wrapper = mount(LandingExperimentalAreas, {
            props: { areas: joint() },
        });

        for (const selector of [
            '[data-test="special-education-cta"]',
            '[data-test="higher-education-cta"]',
        ]) {
            const classes = wrapper.get(selector).classes();

            expect(classes).toContain('w-full');
            expect(classes).toContain('min-h-11');
            expect(classes).toContain('sm:w-auto');
        }

        expect(SPECIAL_EDUCATION.items).toHaveLength(6);
    });
});
