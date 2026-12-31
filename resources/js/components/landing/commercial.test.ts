import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
// The seeder's own source, read at transform time by Vite's `?raw`. See the
// note above the plan lists below for why this file reads PHP.
import seeder from '../../../../database/seeders/EntitlementsSeeder.php?raw';
import { featureFor } from '../marketing/features';
import {
    ANALYSIS_ROWS,
    availability,
    BOUNDARIES,
    COMPARE_ROWS,
    FOUNDER,
    founderTitle,
    PLAN_COPY,
    PRO_HIGHLIGHTS,
} from './commercial';
import aiBand from './LandingAi.vue?raw';
import LandingCompare from './LandingCompare.vue';
import LandingFaq from './LandingFaq.vue';
import LandingPricing from './LandingPricing.vue';
import LandingVoucher from './LandingVoucher.vue';
import { aiLabel } from './offer';
import { testOffer } from './offer.test.fixture';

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
                                    : ((props.href as { url?: string }).url ??
                                      ''),
                        },
                        slots.default?.(),
                    ),
        }),
    };
});

/**
 * jsdom implements no `matchMedia`, and every one of these sections is wrapped
 * in RevealOnScroll, which asks it about `prefers-reduced-motion` on mount.
 * Answering «no preference» with no IntersectionObserver in sight is the
 * branch that shows the content immediately — which is what a test that reads
 * rendered text needs.
 */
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

/**
 * The commercial guarantees, as tests.
 *
 * Every assertion here maps to a line of the commercial brief that would cost
 * real money or real trust if it silently drifted: three plans and no fourth,
 * annual billing only, Fundador as a condition on Pro, no invented counters,
 * and a comparison table derived from the entitlement tables rather than
 * typed in beside them.
 */

/**
 * THE PLAN SHAPES ARE READ FROM THE SEEDER, NOT TYPED BESIDE IT.
 *
 * These three lists used to be written out here by hand, and a hand-written
 * copy of the composition is the one fixture that cannot fail: it moves when
 * somebody remembers to move it, which is precisely when the copy it is
 * checking was already updated too. A row that lost its ✓ in production would
 * have kept it here. So the composition comes out of
 * `database/seeders/EntitlementsSeeder.php` — the same file the deploy runs,
 * and the same one HomeController's payload ultimately derives from — and the
 * assertions below compare the PROMISE (the copy in commercial.ts) against it.
 *
 * Reading PHP from a Vitest file is unusual and deliberate. The alternative
 * that keeps everything in TypeScript is a fixture, and a fixture here is the
 * bug. It arrives through Vite's `?raw`, so the path is resolved by the same
 * resolver as every other import in the project and a moved seeder fails
 * loudly at transform time rather than quietly at runtime.
 */

/**
 * The keys listed by one `const NAME = [ … ];` in the seeder.
 *
 * Comments are stripped first, because they quote key names too («…the
 * advanced import stayed Pro, under 'calendar_import'») and a naive scan would
 * read a sentence about a key as the key itself. A `...self::OTHER` spread
 * carries no quotes and is skipped here; the caller composes the lists, the
 * same way the seeder does.
 *
 * In the catalogue const the entries are `'key' => 'Nome'`, and only the key
 * side survives the pattern: every display name has a capital or a space in
 * it, so none of them looks like a key.
 */
function seededList(source: string, name: string): string[] {
    const opening = source.indexOf(`const ${name} = [`);

    if (opening < 0) {
        throw new Error(`${name} not found in EntitlementsSeeder.php`);
    }

    const body = source
        .slice(opening, source.indexOf('\n    ];', opening))
        .split('\n')
        .map((line) => line.split('//')[0])
        .join('\n');

    return [...body.matchAll(/'([a-z0-9_]+)'/g)].map((match) => match[1]);
}

/** Every key the catalogue defines — what a COMPARE_ROW may legitimately name. */
const CATALOGUE = seededList(seeder, 'MODULES');

const BASE_MODULES = seededList(seeder, 'BASE_MODULES');
const PRO_MODULES = [...BASE_MODULES, ...seededList(seeder, 'PRO_MODULES')];
const INSTITUTIONAL_MODULES = [
    ...PRO_MODULES,
    ...seededList(seeder, 'INSTITUTIONAL_MODULES'),
];

function plans() {
    return [
        { key: 'base', name: 'Base', moduleKeys: [...BASE_MODULES] },
        { key: 'pro', name: 'Pro', moduleKeys: [...PRO_MODULES] },
        {
            key: 'institutional',
            name: 'Institucional',
            moduleKeys: [...INSTITUTIONAL_MODULES],
        },
    ];
}

/**
 * A secção de preços, com a condição de lançamento AINDA ABERTA salvo quando
 * um teste diz o contrário. Aberta é o estado em que a página vive hoje, e é o
 * estado sobre o qual a maior parte destas afirmações é feita; o caso fechado
 * tem os seus próprios testes, mais abaixo, porque é uma página diferente.
 */
function pricing(contactEmail: string | null = null, founderOpen = true) {
    return mount(LandingPricing, {
        props: {
            plans: plans(),
            authenticated: false,
            contactEmail,
            offer: testOffer(founderOpen),
        },
    });
}

describe('the commercial offer', () => {
    it('describes three plans and no fourth', () => {
        expect(Object.keys(PLAN_COPY)).toEqual([
            'base',
            'pro',
            'institutional',
        ]);

        // «Fundador» is a condition on Pro, never a plan of its own.
        expect(Object.keys(PLAN_COPY)).not.toContain('founder');
        expect(Object.keys(PLAN_COPY)).not.toContain('fundador');
    });

    it('never offers a monthly purchase', () => {
        const text = pricing().text();

        expect(text).toContain('49,90 €');
        expect(text).toContain('/ ano');
        expect(text).toContain('Não existe pagamento mensal');

        // Every monthly figure on the page is introduced as an equivalence,
        // and there is no Mensal/Anual toggle offering one as a purchase.
        expect(text).toContain('equivalente a menos de 4,20 €/mês');

        const withoutEquivalences = text.replace(
            /equivalente a menos de \d,\d{2} €\/mês/g,
            '',
        );

        expect(withoutEquivalences).not.toContain('/mês');
        expect(withoutEquivalences).not.toMatch(/\bMensal\b/);
    });

    it('makes the founder price primary on the Pro card while the condition is open', () => {
        const proCard = pricing().findAll('article')[1];
        const primaryPrice = proCard.find('.text-3xl');

        expect(primaryPrice.text()).toContain('29,90 €');
        expect(proCard.text()).toContain('Preço regular');
        expect(proCard.text()).toContain('49,90 €');
    });

    it('restores the regular Pro price without a founder badge once the condition closes', () => {
        const proCard = pricing(null, false).findAll('article')[1];
        const primaryPrice = proCard.find('.text-3xl');

        expect(primaryPrice.text()).toContain('49,90 €');
        expect(proCard.text()).not.toContain('Membro Fundador');
    });

    it('presents Fundador as the same Pro at a launch price', () => {
        const text = pricing().text();

        expect(text).toContain(founderTitle(testOffer()));
        expect(text).toContain('29,90 €');
        expect(text).toContain('49,90 €');
        expect(text).toContain(FOUNDER.clarification);
        expect(text).toContain('31 de março de 2027');
        expect(text).toContain('250');
    });

    it('invents no scarcity counter', () => {
        const text = pricing().text();

        // Nothing claims a number of places taken or left, because nothing
        // records one. «primeiros 250» is the cap, not a countdown.
        expect(text).not.toMatch(/restam/i);
        expect(text).not.toMatch(/lugares? (disponíve|restante)/i);
        expect(text).not.toMatch(/\d+\s+de\s+250/);
    });

    /**
     * A ÚNICA PROMESSA DESTA PÁGINA QUE DEIXA DE SER VERDADE SOZINHA.
     *
     * «Faça parte dos primeiros 250» e «disponível até 31 de dezembro de 2026»
     * têm duas condições de fim, e a página fazia-as na mesma depois de
     * qualquer uma delas passar: no dia em que os lugares acabassem, um
     * visitante continuaria a ver 29,90 € oferecidos a quem já os não podia
     * ter. Quem decide se ainda está aberta é o servidor, que agora conta os
     * lugares a sério.
     */
    it('stops offering the launch condition once it has closed', () => {
        const text = pricing(null, false).text();

        expect(text).not.toContain(founderTitle(testOffer()));
        expect(text).not.toContain('29,90 €');
        expect(text).not.toContain('31 de março de 2027');

        // E o Pro continua lá, ao preço de tabela: o que fecha é a condição,
        // não o produto.
        expect(text).toContain('49,90 €');
        expect(text).toContain('Não existe pagamento mensal');
    });

    it('drops «Falar connosco» when no address is configured, and mails it when one is', () => {
        expect(pricing().find('a[href^="mailto:"]').exists()).toBe(false);

        const withAddress = pricing('geral@exemplo.pt');

        expect(
            withAddress.find('a[href^="mailto:"]').attributes('href'),
        ).toContain('mailto:geral@exemplo.pt');
    });

    it('never uses the language the brief rules out', () => {
        const text = [pricing().text(), voucher().text()].join(' ');

        for (const banned of [
            'beta tester',
            'versão beta',
            'produto experimental',
            'software em testes',
        ]) {
            expect(text.toLowerCase()).not.toContain(banned);
        }
    });
});

describe('the comparison table', () => {
    it('derives every mark from the entitlement keys, not from copy', () => {
        const [base, pro, institutional] = plans();
        const analytics = COMPARE_ROWS.find(
            (row) => row.label === 'Estado 360º',
        )!;

        expect(availability(analytics, base.key, base.moduleKeys)).toBe(
            'absent',
        );
        expect(availability(analytics, pro.key, pro.moduleKeys)).toBe(
            'included',
        );

        // Move it into Base — as the seeder legitimately could — and the table
        // follows without anybody editing a row.
        expect(
            availability(analytics, base.key, [
                ...base.moduleKeys,
                'advanced_analytics',
            ]),
        ).toBe('included');

        expect(
            availability(
                analytics,
                institutional.key,
                institutional.moduleKeys,
            ),
        ).toBe('included');
    });

    /**
     * Base SHOWS positive facts about a student; Pro NAMES them without being
     * asked. One row that read «Pontos fortes e potencialidades → Pro» hid a
     * Base capability (`BuildStudentStrengths`) behind a paywall it does not
     * actually sit behind.
     */
    it('keeps factual positives in Base and only their reading in Pro', () => {
        const [base, pro] = plans();

        const factual = COMPARE_ROWS.find(
            (row) => row.label === 'Registos positivos e evidência factual',
        )!;
        const interpreted = COMPARE_ROWS.find((row) =>
            row.label.startsWith('Identificação automática de pontos fortes'),
        )!;

        expect(availability(factual, base.key, base.moduleKeys)).toBe(
            'included',
        );
        expect(availability(factual, pro.key, pro.moduleKeys)).toBe('included');

        expect(availability(interpreted, base.key, base.moduleKeys)).toBe(
            'absent',
        );
        expect(availability(interpreted, pro.key, pro.moduleKeys)).toBe(
            'included',
        );
    });

    /**
     * The code has two AI features — strategy suggestions and the report
     * writing assistant — and no third one that touches a classification. A
     * row named for one would be a capability invented on the page.
     */
    it('names only the AI the product actually has', () => {
        const aiRows = COMPARE_ROWS.filter((row) =>
            row.label.startsWith('IA '),
        ).map((row) => row.label);

        expect(aiRows).toEqual(['IA pedagógica', 'IA aplicada a relatórios']);
        expect(aiRows).not.toContain('IA aplicada à avaliação');

        // And the page says out loud where the AI stops.
        const text = mount(LandingCompare, {
            props: { plans: plans(), offer: testOffer() },
        }).text();

        expect(text).toContain('Não atribui nem decide classificações.');
    });

    it('marks what the offer defines and the product has not built as «em preparação»', () => {
        const licences = COMPARE_ROWS.find(
            (row) => row.label === 'Gestão de licenças',
        )!;
        const [base, , institutional] = plans();

        expect(
            availability(licences, institutional.key, institutional.moduleKeys),
        ).toBe('planned');
        expect(availability(licences, base.key, base.moduleKeys)).toBe(
            'absent',
        );
    });

    it('renders both a table and a per-plan list, from the same rows', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans: plans(), offer: testOffer() },
        });

        expect(wrapper.findAll('tbody tr')).toHaveLength(COMPARE_ROWS.length);
        // One <details> per plan; the outer one is the «Ver a tabela
        // completa» toggle that hides the whole block by default (0.92.0).
        expect(
            wrapper.findAll('details:not([data-compare-toggle])'),
        ).toHaveLength(plans().length);

        // The three sentences carry the section, so they must be in the DOM.
        expect(wrapper.text()).toContain('Base regista e mostra.');
        expect(wrapper.text()).toContain(
            'Pro cruza, interpreta e ajuda a agir.',
        );
        expect(wrapper.text()).toContain(
            'Institucional coordena, partilha e agrega.',
        );
    });
});

/**
 * THE OFFER, AGAINST THE COMPOSITION IT IS SOLD ON.
 *
 * The block above checks that the table DERIVES its marks. This one checks
 * that the sentences around the table agree with what it derives them from —
 * the seeded plan lists read at the top of this file. A page may describe a
 * capability in any words it likes; what it may not do is place it in a plan
 * the server does not place it in, because the visitor pays for the sentence
 * and gets the entitlement.
 *
 * Every assertion here comes from the Base/Pro realignment, which moved
 * `calendar` into Base, split `calendar_import` out of it, and put restoring a
 * backup behind `data_backup_restore` while leaving the export ungated — a key
 * every plan now holds, with the history of past backups under its own Pro key,
 * `data_backup_history`.
 */
/**
 * Rendered text carries the template's own line breaks and indentation, so a
 * sentence written across two lines in a .vue file is not the sentence a
 * reader sees. Every prose assertion below reads the squished form.
 */
const squish = (text: string): string => text.replace(/\s+/g, ' ');

describe('the offer against the composition', () => {
    it('names only keys the catalogue actually defines', () => {
        // A row naming a key that does not exist renders «não incluído» in
        // every column, silently, and looks exactly like a capability the
        // product decided not to sell.
        const named = [...new Set(COMPARE_ROWS.flatMap((row) => row.modules))];

        expect(named.length).toBeGreaterThan(0);

        for (const key of named) {
            expect(CATALOGUE).toContain(key);
        }
    });

    it('sells the calendar as Base and only its import as Pro', () => {
        const [base, pro] = plans();

        const calendar = COMPARE_ROWS.find((row) =>
            row.modules.includes('calendar'),
        )!;
        const importRow = COMPARE_ROWS.find((row) =>
            row.modules.includes('calendar_import'),
        )!;

        // Not «the fixture says so»: BASE_MODULES came out of the seeder.
        expect(BASE_MODULES).toContain('calendar');
        expect(BASE_MODULES).not.toContain('calendar_import');
        expect(PRO_MODULES).toContain('calendar_import');

        expect(availability(calendar, base.key, base.moduleKeys)).toBe(
            'included',
        );
        expect(availability(importRow, base.key, base.moduleKeys)).toBe(
            'absent',
        );
        expect(availability(importRow, pro.key, pro.moduleKeys)).toBe(
            'included',
        );

        // Two rows, so the table can say both things at once. A single row on
        // `calendar` labelled for the import would tick Base and promise the
        // school's .xlsx with the free plan.
        expect(calendar.label).not.toBe(importRow.label);
        expect(importRow.label).toMatch(/importa/i);
    });

    it('never presents the calendar as something the Pro plan adds', () => {
        // Stated as the rule rather than as today's text: while Base carries
        // `calendar`, a Pro bullet about the calendar is only honest if it is
        // about the import.
        expect(BASE_MODULES).toContain('calendar');

        for (const feature of PLAN_COPY.pro.features) {
            if (/agenda|calendári/i.test(feature)) {
                expect(feature).toMatch(/importa/i);
            }
        }

        // And the Base card says it, because the Base plan has it. A
        // capability nobody is told about is sold to nobody.
        expect(
            PLAN_COPY.base.features.some((feature) =>
                /calendári/i.test(feature),
            ),
        ).toBe(true);
    });

    it('does not deny in prose what the table marks in Base', () => {
        const prose = squish(
            [
                // The «Aulas e sumários» page is where the agenda is described
                // since the one-page landing was split (0.94.0).
                featureFor('aulas-e-sumarios')
                    .benefits.map(
                        (benefit) => `${benefit.title} ${benefit.body}`,
                    )
                    .join(' '),
                mount(LandingFaq, { props: { offer: testOffer() } }).text(),
            ].join(' '),
        );

        // The page and the FAQ both name the agenda; neither may hand it to
        // the Pro plan while the comparison table ticks it for Base.
        expect(prose).toMatch(/agenda do ano letivo/i);
        expect(prose).not.toMatch(
            /quatro capacidades fazem parte do\s+plano Pro/i,
        );
        expect(prose).toMatch(/agenda do ano letivo[^.]*em todos os planos/i);
    });

    it('restores a backup in every plan and keeps only the history in Pro', () => {
        const [base, pro] = plans();

        const restore = COMPARE_ROWS.find((row) =>
            row.modules.includes('data_backup_restore'),
        )!;
        const history = COMPARE_ROWS.find((row) =>
            row.modules.includes('data_backup_history'),
        )!;

        expect(BASE_MODULES).toContain('data_backup_restore');
        expect(BASE_MODULES).not.toContain('data_backup_history');
        expect(PRO_MODULES).toContain('data_backup_history');

        expect(availability(restore, base.key, base.moduleKeys)).toBe(
            'included',
        );
        expect(availability(restore, pro.key, pro.moduleKeys)).toBe('included');
        expect(availability(history, base.key, base.moduleKeys)).toBe('absent');
        expect(availability(history, pro.key, pro.moduleKeys)).toBe('included');

        // Neither label may read as «exporting is paid»: the export has no key
        // behind it and is ticked for every plan.
        expect(restore.label).not.toMatch(/exporta/i);
        expect(history.label).not.toMatch(/exporta/i);
        expect(
            PLAN_COPY.base.features.some((feature) => /exporta/i.test(feature)),
        ).toBe(true);
        expect(
            PLAN_COPY.base.features.some((feature) =>
                /restauro/i.test(feature),
            ),
        ).toBe(true);
        expect(
            PLAN_COPY.pro.features.some((feature) => /restauro/i.test(feature)),
        ).toBe(false);

        const text = squish(
            mount(LandingCompare, {
                props: { plans: plans(), offer: testOffer() },
            }).text(),
        );

        expect(text).toMatch(
            /exportação dos seus próprios dados existe em todos os planos/i,
        );
        expect(text).toMatch(
            /repor uma cópia de segurança também existe em todos os planos/i,
        );
    });

    it('keeps every interpretive reading in Pro', () => {
        const [base, pro] = plans();

        // The realignment's other direction: what Base showed and should not
        // have. Each of these rows is one Matriz line, and all of them hang on
        // the same key the server checks.
        const interpretive = COMPARE_ROWS.filter((row) =>
            row.modules.includes('advanced_analytics'),
        );

        expect(interpretive.length).toBeGreaterThanOrEqual(5);
        expect(BASE_MODULES).not.toContain('advanced_analytics');

        for (const row of interpretive) {
            expect(availability(row, base.key, base.moduleKeys)).toBe('absent');
            expect(availability(row, pro.key, pro.moduleKeys)).toBe('included');
        }
    });
});

/**
 * A ANÁLISE DA AVALIAÇÃO (0.177.0), NA APRESENTAÇÃO COMERCIAL.
 *
 * Cinco linhas novas na tabela, um cartão Pro que as nomeia e uma resposta na
 * FAQ. O que se guarda aqui: cada linha é Pro porque o SEEDER a põe no Pro
 * (`advanced_analytics`), nunca porque o texto o diz; o preço e as três frases
 * não se mexeram; e nada do que descreve a Análise promete IA, previsão ou
 * diagnóstico — a Análise descreve notas e momentos, e é determinística.
 */
describe('the Análise da Avaliação in the commercial copy', () => {
    const labels = ANALYSIS_ROWS.map((row) => row.label);

    it('adds five rows right after «Estado 360º», in the order the section tells them', () => {
        expect(labels).toEqual([
            'Comparação da turma entre períodos ou momentos guardados',
            'Evolução de cada aluno «ao longo do ano»',
            'Pontos fortes e resultados a observar da turma',
            'Tendências e resultados abaixo do nível positivo persistentes',
            'Documento da análise (impressão e PDF)',
        ]);

        const all = COMPARE_ROWS.map((row) => row.label);
        const at = all.indexOf('Estado 360º');

        expect(at).toBeGreaterThan(-1);
        expect(all.slice(at + 1, at + 1 + labels.length)).toEqual(labels);
    });

    it('derives all five from the seeder: Pro and Institucional yes, Base no', () => {
        const [base, pro, institutional] = plans();

        for (const row of ANALYSIS_ROWS) {
            expect(row.modules).toEqual(['advanced_analytics']);
            expect(availability(row, base.key, base.moduleKeys)).toBe('absent');
            expect(availability(row, pro.key, pro.moduleKeys)).toBe('included');
            expect(
                availability(row, institutional.key, institutional.moduleKeys),
            ).toBe('included');
        }

        expect(BASE_MODULES).not.toContain('advanced_analytics');
        expect(PRO_MODULES).toContain('advanced_analytics');
    });

    it('renders them ticked for Pro and Institucional and for nobody in Base', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans: plans(), offer: testOffer() },
        });

        for (const label of labels) {
            const row = wrapper
                .findAll('tbody tr')
                .find((tr) => tr.find('th').text() === label)!;

            expect(row, label).toBeDefined();

            const marks = row.findAll('td').map((td) => td.text());

            expect(marks).toEqual(['não incluído', 'incluído', 'incluído']);
        }

        expect(wrapper.findAll('tbody tr')).toHaveLength(COMPARE_ROWS.length);
    });

    it('keeps the old rows honest: «Estatística da turma com evolução» replaces «tendências automáticas»', () => {
        const all = COMPARE_ROWS.map((row) => row.label);

        expect(all).toContain('Estatística da turma com evolução');
        expect(all).not.toContain('Tendências e análises automáticas');
        expect(all).toContain('Estado 360º');
    });

    it('says under the table where the Análise stops', () => {
        const text = squish(
            mount(LandingCompare, {
                props: { plans: plans(), offer: testOffer() },
            }).text(),
        );

        expect(text).toContain(PRO_HIGHLIGHTS.tableNote);
        expect(PRO_HIGHLIGHTS.tableNote).toBe(
            'A Análise da Avaliação descreve notas e momentos. Não indica causas, não faz previsões e não propõe medidas.',
        );
    });

    it('names the five things on the Pro card, and no longer the vague «análises avançadas»', () => {
        const features = PLAN_COPY.pro.features;

        for (const sentence of [
            'Análise da Avaliação: compare períodos e momentos guardados',
            'Evolução de cada aluno ao longo do ano',
            'Pontos fortes e resultados a observar da turma',
            'Tendências e resultados abaixo do nível positivo persistentes',
            'Documento da análise para imprimir ou guardar em PDF',
        ]) {
            expect(features).toContain(sentence);
        }

        expect(features).not.toContain(
            'Análises avançadas, tendências e regularidade',
        );
    });

    /**
     * «Inteligentes» sugeria IA onde o código faz cálculo determinístico
     * (`BuildStudentInsights`, `BuildStudentFactualAlerts`), e «eficácia»
     * sugeria causa onde o código diz expressamente que não a afirma. Ficam
     * proibidas de voltar.
     */
    it('does not call a deterministic calculation «inteligente», nor claim the efficacy of a strategy', () => {
        const pro = PLAN_COPY.pro.features.join(' ');

        expect(pro).not.toMatch(/inteligent/i);
        expect(pro).not.toMatch(/eficácia/i);
        expect(pro).toContain(
            'Evolução do aluno após o início de cada estratégia',
        );
    });

    it('leaves the prices, the conditions and the three sentences untouched', () => {
        expect(PLAN_COPY.base.price).toBe('0 €');
        expect(PLAN_COPY.pro.priceFootnote).toBe(
            'Preço final. Subscrição anual, sem renovação automática. Não existe pagamento mensal.',
        );
        expect(BOUNDARIES.map((b) => b.sentence)).toEqual([
            'Base regista e mostra.',
            'Pro cruza, interpreta e ajuda a agir.',
            'Institucional coordena, partilha e agrega.',
        ]);
        expect(PLAN_COPY.base.boundary).toBe('Base regista e mostra.');
        expect(PLAN_COPY.pro.boundary).toBe(
            'Pro cruza, interpreta e ajuda a agir.',
        );
    });

    /**
     * «DOCUMENTAR» NO BASE só é verdade porque as pautas, o quadro síntese e
     * os relatórios essenciais estão em módulos do Base. Se algum saísse do
     * seeder, a frase deixava de poder dizer-se.
     */
    it('only says the Base documents what the Base modules carry', () => {
        expect(PLAN_COPY.base.headline).toMatch(/documentar/);
        expect(BASE_MODULES).toContain('results');
        expect(BASE_MODULES).toContain('reports');
        expect(
            PLAN_COPY.base.features.some((f) =>
                /Pautas e quadro síntese/.test(f),
            ),
        ).toBe(true);
        expect(PLAN_COPY.base.features).toContain('Relatórios essenciais');
        // E o Pro não toma o Base por seu: o que o Pro acrescenta é comparar,
        // analisar e compreender.
        expect(PLAN_COPY.pro.body).toMatch(/comparar, analisar e compreender/);
    });

    it('answers «O que acrescenta o Pro na avaliação?» with and without the founder condition', () => {
        for (const founderOpen of [true, false]) {
            const text = squish(
                mount(LandingFaq, {
                    props: { offer: testOffer(founderOpen) },
                }).text(),
            );

            expect(text).toContain('O que acrescenta o Pro na avaliação?');
            expect(text).toContain(
                'Acrescenta a leitura ao longo do tempo: comparar dois períodos ou momentos guardados',
            );
            expect(text).toContain(
                'Nada disto atribui ou altera classificações.',
            );
            // As respostas de preço não se mexeram.
            expect(text).toContain(
                '49,90 € por 12 meses, preço final, sem renovação automática',
            );
            expect(text.includes('Membro Fundador')).toBe(founderOpen);
        }
    });

    /**
     * NADA DE IA, PREVISÃO OU DIAGNÓSTICO À VOLTA DA ANÁLISE. O texto que a
     * descreve é lido por professores que acabam de ouvir falar de «IA que
     * deteta alunos em risco»; a Análise não é isso, e a única frase que
     * pode dizê-lo é a que o nega.
     */
    it('never describes the Análise with AI, prediction or diagnosis words', () => {
        const forbidden =
            /\bIA\b|inteligent|deteta|detecta|prevê|prever|risco|insucesso|diagnóstic/i;

        const faq = squish(
            mount(LandingFaq, { props: { offer: testOffer() } }).text(),
        );

        const described = [
            PRO_HIGHLIGHTS.title,
            PRO_HIGHLIGHTS.lead,
            PRO_HIGHLIGHTS.shortLead,
            ...PRO_HIGHLIGHTS.blocks.flatMap((block) => [
                block.title,
                block.sentence,
                block.evidence,
            ]),
            ...labels,
            ...PLAN_COPY.pro.features.slice(3, 8),
            faq
                .split('O que acrescenta o Pro na avaliação?')[1]
                .split('Existe uma solução')[0],
        ];

        for (const text of described) {
            expect(text, text).not.toMatch(forbidden);
        }

        // As frases que o negam são as únicas autorizadas a nomeá-lo.
        expect(PRO_HIGHLIGHTS.honesty).toContain('Não é um diagnóstico');
        expect(PRO_HIGHLIGHTS.honesty).toContain('não faz previsões');
        expect(PRO_HIGHLIGHTS.honesty).toContain('não sugere medidas');
    });

    it('does not put the Análise under the AI band', () => {
        const ai = aiBand;

        expect(ai).not.toMatch(/Análise da Avaliação/);
        expect(ai).not.toMatch(/abaixo do nível positivo/);
    });
});

function voucher() {
    return mount(LandingVoucher);
}

/** Wait for the fetch promise chain inside submit() to settle. */
async function flush(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await new Promise((resolve) => setTimeout(resolve, 0));
}

describe('the voucher field', () => {
    it('renders the SERVER answer and only claims what the server said', async () => {
        // O motor existe: a página valida a sério e repete a resposta do
        // servidor — nunca uma frase da sua própria autoria.
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: true,
                json: () =>
                    Promise.resolve({
                        category: 'valid',
                        message:
                            'O código LPRO-1234-5678 é válido. Resgata-o no checkout, depois de entrar na sua conta.',
                    }),
            }),
        );

        const wrapper = voucher();
        await wrapper.find('input').setValue('LPRO-1234-5678');
        await wrapper.find('form').trigger('submit');
        await flush();

        const status = wrapper.find('#voucher-status').text();
        expect(status).toContain('é válido');
        expect(status).toContain('checkout');

        expect(vi.mocked(fetch)).toHaveBeenCalledWith(
            '/voucher/validate',
            expect.objectContaining({ method: 'POST' }),
        );

        vi.unstubAllGlobals();
    });

    it('repeats a refusal verbatim instead of softening it', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: true,
                json: () =>
                    Promise.resolve({
                        category: 'invalid',
                        message: 'Este código não é reconhecido.',
                    }),
            }),
        );

        const wrapper = voucher();
        await wrapper.find('input').setValue('LPRO-XXXX-XXXX');
        await wrapper.find('form').trigger('submit');
        await flush();

        expect(wrapper.find('#voucher-status').text()).toContain(
            'não é reconhecido',
        );

        vi.unstubAllGlobals();
    });

    it('asks for a code before touching the network', async () => {
        const spy = vi.fn();
        vi.stubGlobal('fetch', spy);

        const wrapper = voucher();
        await wrapper.find('form').trigger('submit');

        expect(wrapper.find('#voucher-status').text()).toContain(
            'Introduza o código do voucher.',
        );
        expect(spy).not.toHaveBeenCalled();

        vi.unstubAllGlobals();
    });

    it('admits a network failure instead of inventing an answer', async () => {
        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));

        const wrapper = voucher();
        await wrapper.find('input').setValue('LPRO-1234-5678');
        await wrapper.find('form').trigger('submit');
        await flush();

        expect(wrapper.find('#voucher-status').text()).toContain(
            'Não foi possível verificar agora',
        );

        vi.unstubAllGlobals();
    });
});

/**
 * Enquanto o servidor der a IA como suspensa, nenhuma linha que a venda sai sem
 * o aviso; quando a der como disponível, o aviso sai sozinho.
 */
describe('AI is not offered as available while it is suspended', () => {
    const planAndTable = (aiAvailable: boolean): string =>
        [
            mount(LandingPricing, {
                props: {
                    plans: plans(),
                    authenticated: false,
                    contactEmail: null,
                    offer: testOffer(true, aiAvailable),
                },
            }).text(),
            mount(LandingCompare, {
                props: {
                    plans: plans(),
                    offer: testOffer(true, aiAvailable),
                },
            }).text(),
        ].join(' ');

    it('tags every plan feature and comparison row that sells it', () => {
        const sold = [
            ...(PLAN_COPY.pro.aiFeatures ?? []),
            ...COMPARE_ROWS.filter((row) => row.ai).map((row) => row.label),
        ];

        expect(sold).toHaveLength(3);

        const suspended = planAndTable(false);
        const restored = planAndTable(true);

        sold.forEach((text) => {
            expect(suspended).toContain(aiLabel(text, testOffer()));
            expect(restored).not.toContain(aiLabel(text, testOffer()));
        });
    });
});

describe('what the comparison and the questions say about access', () => {
    const rowsFor = (label: string) => {
        const [base, pro] = plans();
        const row = COMPARE_ROWS.find((r) => r.label === label)!;

        return [
            availability(row, base.key, base.moduleKeys),
            availability(row, pro.key, pro.moduleKeys),
        ];
    };

    it('lists the Pro capabilities that used to be missing, from the seeder', () => {
        for (const label of [
            'Ligações para a autoavaliação dos alunos',
            'Importação de grelhas de correção',
            'Preenchimento da grelha do INOVAR',
            'Convidar colegas e iniciar pedidos diretos',
            'Partilha da configuração de avaliação',
        ]) {
            expect(rowsFor(label), label).toEqual(['absent', 'included']);
        }

        expect(
            rowsFor(
                'Receber e responder a pedidos de colaboração, ou prepará-los para enviar por fora',
            ),
        ).toEqual(['included', 'included']);
    });

    it('says the two experimental areas come with no plan', () => {
        const text = squish(
            mount(LandingCompare, {
                props: { plans: plans(), offer: testOffer() },
            }).text(),
        );

        expect(text).toContain(
            'não vêm incluídos automaticamente em nenhum plano',
        );
    });

    it('answers about Ensino Superior without promising an open door', () => {
        const text = squish(
            mount(LandingFaq, { props: { offer: testOffer() } }).text(),
        );

        expect(text).toContain('31 de agosto de 2027');
        expect(text).toContain('Não está aberta à ativação direta');
        expect(text).toContain('não há cobrança automática');
    });

    it('does not call the report rewriting unavailable when only it is on', () => {
        const offer = {
            ...testOffer(),
            aiStrategies: false,
            aiReports: true,
        };
        const text = squish(
            mount(LandingCompare, {
                props: { plans: plans(), offer },
            }).text(),
        );

        expect(text).toContain('IA pedagógica (temporariamente indisponível)');
        expect(text).not.toContain(
            'IA aplicada a relatórios (temporariamente indisponível)',
        );
    });

    it('keeps the experimental note outside the collapsed table', () => {
        const wrapper = mount(LandingCompare, {
            props: { plans: plans(), offer: testOffer() },
        });
        const note = wrapper.get('[data-test="experimental-areas"]').element;

        expect(note.closest('details')).toBeNull();
    });
});
