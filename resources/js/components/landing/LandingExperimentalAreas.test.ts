import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import welcomeSource from '../../pages/Welcome.vue?raw';
import { EXPERIMENTAL_AREAS_NOTE } from './commercial';
import {
    HIGHER_EDUCATION_ONLY_NOTE,
    higherEducationCompareNote,
    SPECIAL_EDUCATION,
    SPECIAL_EDUCATION_ONLY_NOTE,
    specialEducationFaqAnswer,
} from './experimentalAreas';
import type { PublicExperimentalAreas } from './experimentalAreas';
import copySource from './experimentalAreas.ts?raw';
import LandingCompare from './LandingCompare.vue';
import LandingExperimentalAreas from './LandingExperimentalAreas.vue';
import componentSource from './LandingExperimentalAreas.vue?raw';
import LandingFaq from './LandingFaq.vue';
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
    overrides: Partial<PublicExperimentalAreas> = {},
): PublicExperimentalAreas {
    return {
        accompaniment: {
            activation: 'request',
            until: '07/03/2031',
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
        jointUntil: '07/03/2031',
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
        expect(text).toContain('Experimentação gratuita até 07/03/2031.');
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
            props: { areas: areas() },
        }).get('[data-test="special-education-cta"]');

        expect(cta.text()).toBe('Pedir acesso experimental');
        expect(cta.attributes('href')).toBe(HREF);
    });

    it('em ativação pelo próprio, o botão diz «Ativar o acesso experimental»', () => {
        const cta = mount(LandingExperimentalAreas, {
            props: {
                areas: {
                    ...areas(),
                    accompaniment: {
                        ...areas().accompaniment,
                        activation: 'self_service',
                    },
                },
            },
        }).get('[data-test="special-education-cta"]');

        expect(cta.text()).toBe('Ativar o acesso experimental');
        expect(cta.attributes('href')).toBe(HREF);
        expect(
            specialEducationFaqAnswer('07/03/2031', 'self_service'),
        ).toContain('«Ativar o acesso experimental»');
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
            'Experimente gratuitamente estas áreas do Lapispro até 07/03/2031, sem cartão de crédito e sem cobrança automática.',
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

    it('fechada e com o Superior também fechado, a nota de sempre, palavra por palavra', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans, offer: testOffer(), higherEducation: undefined },
        });

        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            'Educação Especial e Inclusão e Ensino Superior estão em fase experimental: não vêm incluídos automaticamente em nenhum plano e o acesso é ativado caso a caso.',
        );
    });

    it('fechada com o Superior aberto, o Superior não é «caso a caso» e diz a data dele', () => {
        const wrapper = mount(LandingCompare, {
            props: {
                plans,
                offer: testOffer(),
                higherEducation: { open: true, until: '31 de julho de 2031' },
            },
        });
        const note = wrapper.get('[data-test="experimental-areas"]').text();

        expect(note).toBe(
            `${SPECIAL_EDUCATION_ONLY_NOTE} ${higherEducationCompareNote('31 de julho de 2031')}`,
        );
        expect(note).toContain(
            'O Ensino Superior está em experimentação gratuita até 31 de julho de 2031',
        );
        expect(note).not.toContain('Ensino Superior estão');
        expect(note.match(/caso a caso/g)).toHaveLength(1);
        expect(
            wrapper
                .find('[data-test="experimental-area-accompaniment-plan"]')
                .exists(),
        ).toBe(false);
    });

    it('fechada com o Superior aberto e já num plano, fica só a nota da Educação Especial', () => {
        const wrapper = mount(LandingCompare, {
            props: {
                plans: [
                    ...plans.slice(0, 2),
                    {
                        key: 'institutional',
                        name: 'Institucional',
                        moduleKeys: ['higher_education'],
                    },
                ],
                offer: testOffer(),
                higherEducation: { open: true, until: '31 de julho de 2031' },
            },
        });

        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            SPECIAL_EDUCATION_ONLY_NOTE,
        );
    });

    it('aberta, diz a data e onde fica depois, sem preço', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans, offer: testOffer(), experimentalAreas: areas() },
        });
        const line = wrapper
            .get('[data-test="experimental-area-accompaniment-plan"]')
            .text();

        expect(line).toBe(
            'Educação Especial e Inclusão — experimentação gratuita até 07/03/2031; depois incluída em Pro e Institucional.',
        );
        expect(line).not.toMatch(/€/);
        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            HIGHER_EDUCATION_ONLY_NOTE,
        );
    });

    it('com o Superior aberto em experimentação, continua a dizer que não está nos planos, com a data dele', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans, offer: testOffer(), experimentalAreas: joint() },
        });

        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            higherEducationCompareNote('7 de março de 2031'),
        );
    });

    it('com o Superior aberto até outra data, a nota diz a data do Superior', () => {
        const wrapper = mount(LandingCompare, {
            props: {
                plans,
                offer: testOffer(),
                experimentalAreas: areas({
                    higherEducation: {
                        until: '31 de julho de 2031',
                        href: '/ensino-superior/ativar',
                    },
                    jointUntil: null,
                }),
            },
        });

        expect(wrapper.get('[data-test="experimental-areas"]').text()).toBe(
            'O Ensino Superior está em experimentação gratuita até 31 de julho de 2031: não vem incluído automaticamente em nenhum plano.',
        );
        expect(
            wrapper
                .get('[data-test="experimental-area-accompaniment-plan"]')
                .text(),
        ).toContain('07/03/2031');
    });

    it('a nota do Superior só desaparece quando ele estiver de facto num plano', () => {
        const wrapper = mount(LandingCompare, {
            props: {
                plans: [
                    ...plans.slice(0, 2),
                    {
                        key: 'institutional',
                        name: 'Institucional',
                        moduleKeys: ['higher_education'],
                    },
                ],
                offer: testOffer(),
                experimentalAreas: joint(),
            },
        });

        expect(wrapper.find('[data-test="experimental-areas"]').exists()).toBe(
            false,
        );
    });
});

describe('as respostas e notas de acesso', () => {
    const closedSpecialEducation =
        'Ainda não vem incluída automaticamente em nenhum plano: está em fase experimental e o acesso é ativado caso a caso. Para saber como ter acesso, fale connosco. As medidas, estratégias e registos das suas turmas fazem parte dos planos.';
    const legacyHigherEducation =
        'Há uma área de Ensino Superior em fase experimental, prevista até 31 de agosto de 2027 e que pode ser prolongada. Não está aberta à ativação direta: o acesso é ativado caso a caso e, salvo autorização expressa, é para dados fictícios. Durante esta fase é gratuita e não há cobrança automática. A continuidade depois desse termo depende de uma subscrição que a inclua, se estiver disponível, nas condições então em vigor, comunicadas com pelo menos 30 dias de antecedência e aplicáveis só a quem as aceitar expressamente. A inteligência artificial não faz parte desta área.';

    it('fechada, a pergunta sobre a Educação Especial responde como sempre', () => {
        const text = mount(LandingFaq, {
            props: { offer: testOffer() },
        }).text();

        expect(text).toContain(closedSpecialEducation);
    });

    it('aberta, diz a forma de acesso de hoje em vez de «fale connosco»', () => {
        const text = mount(LandingFaq, {
            props: { offer: testOffer(), experimentalAreas: areas() },
        }).text();

        expect(text).not.toContain(closedSpecialEducation);
        expect(text).toContain(specialEducationFaqAnswer('07/03/2031'));
        expect(specialEducationFaqAnswer('07/03/2031')).toContain(
            '«Pedir acesso experimental»',
        );
    });

    it('o Superior fechado responde palavra por palavra como hoje, haja ou não data configurada', () => {
        // Fechado, /planos nem recebe a prop: a resposta é a de sempre.
        const text = mount(LandingFaq, {
            props: { offer: testOffer() },
        }).text();

        expect(text).toContain(legacyHigherEducation);
    });

    it('o Superior aberto à ativação autónoma diz onde se ativa e a data dele', () => {
        const text = mount(LandingFaq, {
            props: {
                offer: testOffer(),
                higherEducation: { open: true, until: '7 de março de 2031' },
            },
        }).text();

        expect(text).toContain('gratuita até 7 de março de 2031');
        expect(text).toContain('Configurações › Níveis de ensino');
        expect(text).not.toContain('Não está aberta à ativação direta');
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

    it('a 390 px o título do bloco conjunto é mais curto', () => {
        const title = mount(LandingExperimentalAreas, {
            props: { areas: joint() },
        }).get('[data-test="experimental-areas-joint-title"]');

        expect(title.classes()).toContain('text-2xl');
        expect(title.classes()).toContain('sm:text-4xl');
        expect(title.get('span').classes()).toContain('text-lg');
    });
});
