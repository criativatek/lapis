import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type {
    TimetableClassOption,
    TimetableSlot,
} from '@/components/timetable/types';
import Index from './Index.vue';
import {
    assignTurmaTones,
    TURMA_BADGE,
    TURMA_BAR,
    TURMA_TONES,
} from './timetable';

const routerGet = vi.hoisted(() => vi.fn());
const routerDelete = vi.hoisted(() => vi.fn());
const routerPost = vi.hoisted(() => vi.fn());
const routerPut = vi.hoisted(() => vi.fn());
const pageState = vi.hoisted(() => ({
    flash: {} as Record<string, unknown>,
    props: {} as Record<string, unknown>,
}));
const formSubmits = vi.hoisted(
    () =>
        [] as Array<{
            method: string;
            url: string;
            data: Record<string, unknown>;
        }>,
);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { get: routerGet, delete: routerDelete, post: routerPost, put: routerPut },
        usePage: () => pageState,
        // Um useForm mínimo: dados reativos, sem erros, e os pedidos ficam
        // registados em vez de irem para a rede.
        useForm: (initial: Record<string, unknown>) => {
            let transformer = (data: Record<string, unknown>) => data;
            const form: Record<string, unknown> = reactive({
                ...initial,
                errors: {},
                processing: false,
                clearErrors: () => {},
                transform(callback: typeof transformer) {
                    transformer = callback;

                    return form;
                },
                post: (url: string) =>
                    formSubmits.push({
                        method: 'post',
                        url,
                        data: transformer({ ...(form as object) }),
                    }),
                put: (url: string) =>
                    formSubmits.push({
                        method: 'put',
                        url,
                        data: transformer({ ...(form as object) }),
                    }),
            });

            return form;
        },
        Head: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        }),
        Link: defineComponent({
            inheritAttrs: false,
            setup:
                (_, { attrs, slots }) =>
                () =>
                    h('a', attrs, slots.default?.()),
        }),
    };
});

type ClassOption = TimetableClassOption;

function slot(overrides: Partial<TimetableSlot> = {}): TimetableSlot {
    return {
        ulid: 'slot-a',
        day_of_week: 1,
        starts_at: '08:30',
        ends_at: '09:20',
        starts_on: null,
        ends_on: null,
        school_class: { ulid: 'class-a', label: '7.º C' },
        subject: 'Matemática',
        ...overrides,
    };
}

function mountPage(slots: TimetableSlot[], classes: ClassOption[] = []) {
    return mount(Index, { props: { slots, classes } });
}

/**
 * «Horário do Professor» — the teacher's whole week read in one place, plus
 * the two existing, unmodified ways of filling it in. Nothing here writes: the
 * page has no form and no mutating link, and the assertions below are about
 * what it SHOWS — the grouping by weekday, the empty state, and the two entry
 * points pointing at the real routes.
 */
const week = (wrapper: ReturnType<typeof mountPage>) =>
    wrapper.find('section[aria-label="Horário semanal"]');

const agenda = (wrapper: ReturnType<typeof mountPage>) =>
    wrapper.find('section[aria-label="Agenda da semana"]');

const labelsOf = (root: ReturnType<typeof week>) =>
    root.findAll('section[aria-label]').map((s) => s.attributes('aria-label'));

// --------------------------------------------------- o tom de cada turma

/** Os blocos desenhados dentro de uma leitura da semana. */
const blocksOf = (root: ReturnType<typeof week>) => root.findAll('li button');

type Block = ReturnType<typeof blocksOf>[number];

/** A barra vive no próprio bloco; a cápsula, no primeiro <span> lá dentro. */
const barOf = (block: Block) => block.classes();
const badgeOf = (block: Block) => block.find('span').classes();

/**
 * Toda e qualquer classe de tom que existe, seja de que turma for — a lista de
 * que uma coisa «sem tom» tem de estar inteiramente livre. Sai dos próprios
 * mapas exportados, e não de hexadecimais copiados para aqui: o que se afirma é
 * que há ou não há tom, nunca qual é o azul.
 */
const everyAccentClass = [
    'border-l-2',
    ...TURMA_TONES.flatMap((tone) =>
        `${TURMA_BAR[tone]} ${TURMA_BADGE[tone]}`.split(' '),
    ),
];

const expectNoAccent = (classes: string[]) => {
    for (const accent of everyAccentClass) {
        expect(classes).not.toContain(accent);
    }
};

/**
 * Uma semana com uma turma por bloco — o mínimo para poder perguntar que tons a
 * página deu a um conjunto de turmas. O rótulo é o próprio `ulid`, para o tom
 * desenhado poder ser lido de volta e atribuído à turma certa.
 */
function weekOfTurmas(ulids: string[]) {
    return mountPage(
        ulids.map((ulid, index) =>
            slot({
                ulid: `slot-${index}`,
                day_of_week: 1,
                school_class: { ulid, label: ulid },
            }),
        ),
    );
}

/** O tom que a página desenhou para cada turma, lido dos próprios blocos. */
function tonesByTurma(
    wrapper: ReturnType<typeof mountPage>,
): Map<string, string> {
    const tones = new Map<string, string>();

    for (const block of blocksOf(week(wrapper))) {
        const badge = block.find('span');

        tones.set(badge.text(), badge.classes().sort().join(' '));
    }

    return tones;
}

const badgeToneOf = (block: Block) => badgeOf(block).sort().join(' ');
const barToneOf = (block: Block) => barOf(block).sort().join(' ');

/**
 * CINCO TURMAS QUE COLIDIAM. Estes cinco `ulid` caem, na dispersão que antes
 * decidia o tom, nas gavetas 1, 2, 3, 1 e 5: a primeira e a quarta turma
 * ficavam com a MESMA cor enquanto duas das seis não eram usadas por ninguém.
 * É a forma exata do que apareceu na revisão manual — o 7.º D e o 7.º E com o
 * mesmo tom — e é por isso que estão aqui escritos e não gerados ao acaso.
 */
const COLLIDING_UNDER_THE_OLD_HASH = [
    '01K3QF8ZP0JBSFK1VZXDCKTMXC',
    '01K3QF8ZP0NND4FRJ7CMXYTVZT',
    '01K3QF8ZP0GQQG8W9EDH2HWGT0',
    '01K3QF8ZP0N5KEM7R6WNRZN9XH',
    '01K3QF8ZP0WPQE5R2PNDWG8XSH',
];

describe('timetable/Index', () => {
    it('groups the week by weekday, in Portuguese, only for the days actually taught', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({
                ulid: 'b',
                day_of_week: 3,
                starts_at: '11:00',
                ends_at: '11:50',
            }),
        ]);

        const headings = agenda(wrapper)
            .findAll('h2')
            .map((heading) => heading.text());

        expect(headings).toContain('Segunda-feira');
        expect(headings).toContain('Quarta-feira');
        // In the narrow-screen agenda a day with no aulas is not a line: there
        // is no week to read at a glance on a phone, only a list, and an empty
        // Saturday is not information.
        expect(headings).not.toContain('Terça-feira');
        expect(headings).not.toContain('Sábado');
    });

    // ------------------------------------------- a semana em ecrã largo

    /**
     * A SEXTA-FEIRA NUNCA CAI PARA A LINHA DE BAIXO. Com aulas à segunda,
     * terça, quarta e sexta, um número de colunas que acompanhasse a largura
     * do ecrã punha a sexta sozinha numa segunda linha só porque a quinta
     * estava vazia — e uma semana lida assim deixa de ser uma semana.
     */
    it('holds all five weekdays in place, in order, however wide the ecrã is', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({ ulid: 'b', day_of_week: 2 }),
            slot({ ulid: 'c', day_of_week: 3 }),
            slot({ ulid: 'e', day_of_week: 5 }),
        ]);

        expect(labelsOf(week(wrapper))).toEqual([
            'Segunda-feira',
            'Terça-feira',
            'Quarta-feira',
            'Quinta-feira',
            'Sexta-feira',
        ]);

        // As cinco colunas e o eixo das horas, na grelha partilhada.
        expect(
            week(wrapper)
                .find('[data-testid="week-grid-columns"]')
                .attributes('style'),
        ).toContain('repeat(5, minmax(0, 1fr))');
    });

    it('says «Sem aulas» on a free weekday instead of dropping the column', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({ ulid: 'e', day_of_week: 5 }),
        ]);

        const thursday = week(wrapper).find(
            'section[aria-label="Quinta-feira"]',
        );

        expect(thursday.exists()).toBe(true);
        expect(thursday.text()).toContain('Sem aulas');
    });

    /**
     * O DIA VAZIO É SÓ UM RÓTULO. Não há bloco nenhum por trás dele, nem passa
     * a haver por ser mostrado: a página continua a ser uma leitura.
     */
    it('invents no aula behind an empty weekday: the placeholder is a label and nothing else', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({ ulid: 'b', day_of_week: 2 }),
            slot({ ulid: 'c', day_of_week: 3 }),
            slot({ ulid: 'e', day_of_week: 5 }),
        ]);

        // Four blocks sent, four blocks drawn — the fifth column adds none.
        expect(week(wrapper).findAll('li')).toHaveLength(4);

        const thursday = week(wrapper).find(
            'section[aria-label="Quinta-feira"]',
        );

        expect(thursday.findAll('li')).toHaveLength(0);
        expect(thursday.findAll('a')).toHaveLength(0);
        expect(thursday.findAll('form')).toHaveLength(0);
        // Só horas livres para escolher: nenhum bloco.
        expect(thursday.findAll('button:not([data-free-cell])')).toHaveLength(0);
    });

    it('keeps a rare sábado visible, and never a column reserved for it when it is empty', () => {
        const withSaturday = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({
                ulid: 's',
                day_of_week: 6,
                starts_at: '09:00',
                ends_at: '09:50',
            }),
        ]);

        expect(labelsOf(week(withSaturday))).toEqual([
            'Segunda-feira',
            'Terça-feira',
            'Quarta-feira',
            'Quinta-feira',
            'Sexta-feira',
            'Sábado',
        ]);
        expect(
            week(withSaturday)
                .find('section[aria-label="Sábado"]')
                .findAll('li'),
        ).toHaveLength(1);
        // With no aulas on it, o sábado simply is not there.
        expect(week(mountPage([slot()])).text()).not.toContain('Sábado');
    });

    // ------------------------------------------ a semana em ecrã estreito

    it('still lists only the days actually taught in ecrã estreito, with no «Sem aulas» filler', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({ ulid: 'b', day_of_week: 2 }),
            slot({ ulid: 'c', day_of_week: 3 }),
            slot({ ulid: 'e', day_of_week: 5 }),
        ]);

        expect(labelsOf(agenda(wrapper))).toEqual([
            'Segunda-feira',
            'Terça-feira',
            'Quarta-feira',
            'Sexta-feira',
        ]);
        expect(agenda(wrapper).text()).not.toContain('Sem aulas');
        expect(agenda(wrapper).text()).not.toContain('Quinta-feira');
    });

    it('keeps every block of a day together, in the order the server sent them', () => {
        const wrapper = mountPage([
            slot({
                ulid: 'a',
                day_of_week: 1,
                starts_at: '08:30',
                ends_at: '09:20',
            }),
            slot({
                ulid: 'b',
                day_of_week: 1,
                starts_at: '10:30',
                ends_at: '11:20',
                school_class: { ulid: 'class-b', label: '8.º A' },
            }),
            slot({
                ulid: 'c',
                day_of_week: 5,
                starts_at: '14:00',
                ends_at: '14:50',
            }),
        ]);

        const monday = wrapper.find('section[aria-label="Segunda-feira"]');

        expect(monday.exists()).toBe(true);
        expect(monday.findAll('li')).toHaveLength(2);
        expect(monday.text()).toContain('08:30–09:20');
        expect(monday.text()).toContain('10:30–11:20');
        expect(monday.text()).toContain('7.º C');
        expect(monday.text()).toContain('8.º A');

        expect(
            wrapper.find('section[aria-label="Sexta-feira"]').findAll('li'),
        ).toHaveLength(1);
    });

    it('shows the turma and the disciplina of each block, and never a sala', () => {
        const wrapper = mountPage([slot()]);

        expect(wrapper.text()).toContain('7.º C');
        expect(wrapper.text()).toContain('Matemática');
        // There is no room column anywhere in the schema, so there is nothing
        // honest to show — and nothing invented here either.
        expect(wrapper.text()).not.toContain('Sala');
    });

    // ------------------------------------------------- o tom de cada turma

    /**
     * NUNCA DUAS TURMAS COM A MESMA COR ENQUANTO HOUVER UMA COR POR USAR. O tom
     * saía de uma dispersão do `ulid` sozinho, e com cinco turmas na página duas
     * delas caíam na mesma gaveta — o 7.º D e o 7.º E com a mesma cor — enquanto
     * duas das seis não eram usadas por ninguém. Era estável e determinístico, e
     * não servia para o que o sinal existe: separar turmas.
     */
    it('gives five turmas that used to collide five tones of their own', () => {
        const blocks = blocksOf(
            week(weekOfTurmas(COLLIDING_UNDER_THE_OLD_HASH)),
        );

        expect(blocks).toHaveLength(5);

        // Cinco turmas, cinco cápsulas diferentes e cinco barras diferentes.
        expect(new Set(blocks.map(badgeToneOf)).size).toBe(5);
        expect(new Set(blocks.map(barToneOf)).size).toBe(5);
    });

    /**
     * E A REGRA VALE PARA QUALQUER NÚMERO ATÉ AO TAMANHO DA PALETA, e não só
     * para o caso que a revisão manual apanhou.
     */
    it('never repeats a tone while the visible turmas still fit the palette', () => {
        for (let count = 1; count <= TURMA_TONES.length; count += 1) {
            const ulids = Array.from(
                { length: count },
                (_, index) => `class-${index}`,
            );
            const blocks = blocksOf(week(weekOfTurmas(ulids)));

            expect(blocks).toHaveLength(count);
            expect(new Set(blocks.map(badgeToneOf)).size).toBe(count);
        }
    });

    /**
     * PASSADAS AS SEIS, REPETIR É INEVITÁVEL — e só então. O que continua a não
     * poder acontecer é uma cor por estrear enquanto duas turmas partilham
     * outra.
     */
    it('repeats a tone only once the palette is spent, never leaving one unused', () => {
        const ulids = Array.from(
            { length: TURMA_TONES.length + 2 },
            (_, index) => `class-${index}`,
        );
        const blocks = blocksOf(week(weekOfTurmas(ulids)));

        expect(blocks).toHaveLength(TURMA_TONES.length + 2);
        // Oito turmas, seis tons: os seis usados, e só dois repetidos.
        expect(new Set(blocks.map(badgeToneOf)).size).toBe(TURMA_TONES.length);
    });

    /**
     * A MESMA TURMA, O MESMO TOM, SEMPRE — para o mesmo conjunto de turmas
     * visíveis. O tom é decidido sobre os `ulid` ORDENADOS, e não sobre a ordem
     * em que os blocos chegam: a mesma semana com as aulas noutra ordem, ou
     * espalhada por outros dias, dá exatamente o mesmo mapa. Se dependesse da
     * ordem da lista, bastava marcar mais uma aula à segunda-feira para as
     * turmas todas trocarem de cor.
     */
    it('decides the same tones for the same turmas, however the blocks arrive', () => {
        const forward = tonesByTurma(
            weekOfTurmas(COLLIDING_UNDER_THE_OLD_HASH),
        );
        const backward = tonesByTurma(
            weekOfTurmas([...COLLIDING_UNDER_THE_OLD_HASH].reverse()),
        );

        expect(backward).toEqual(forward);
        expect(forward.size).toBe(5);
    });

    it('decides the same tones however the week spreads the turmas over the days', () => {
        const ulids = COLLIDING_UNDER_THE_OLD_HASH;

        const allOnMonday = tonesByTurma(weekOfTurmas(ulids));
        const oneADay = tonesByTurma(
            mountPage(
                // A mesma turma noutro dia, e os dias por ordem inversa.
                ulids.map((ulid, index) =>
                    slot({
                        ulid: `slot-${index}`,
                        day_of_week: ulids.length - index,
                        school_class: { ulid, label: ulid },
                    }),
                ),
            ),
        );

        expect(oneADay).toEqual(allOnMonday);
    });

    /**
     * E DUAS RENDERIZAÇÕES DA MESMA PÁGINA dizem sempre o mesmo: a decisão é uma
     * função pura do conjunto de `ulid`s, sem estado nenhum entre montagens.
     */
    it('paints a turma in the same tone in two renderings of the same week', () => {
        const week1 = mountPage([slot({ ulid: 'a', day_of_week: 1 })]);
        const week2 = mountPage([slot({ ulid: 'a', day_of_week: 1 })]);

        const first = blocksOf(week(week1))[0] as Block;
        const again = blocksOf(week(week2))[0] as Block;

        expect(barOf(first)).toEqual(barOf(again));
        expect(badgeOf(first)).toEqual(badgeOf(again));
    });

    it('tells two turmas apart, giving them accents that are not the same', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({
                ulid: 'b',
                day_of_week: 1,
                starts_at: '10:30',
                ends_at: '11:20',
                school_class: { ulid: 'class-b', label: '8.º A' },
            }),
        ]);

        const [first, second] = blocksOf(week(wrapper)) as [Block, Block];

        expect(badgeOf(first)).not.toEqual(badgeOf(second));
        expect(barOf(first)).not.toEqual(barOf(second));
    });

    /**
     * E NUNCA PELA POSIÇÃO NA LISTA. Se o tom viesse do índice do cartão, a
     * mesma turma mudava de cor por ser a terceira aula do dia em vez da
     * primeira — e o sinal deixava de servir para nada.
     */
    it('accents a turma by who it is, never by where its card happens to fall', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1, starts_at: '08:30' }),
            slot({
                ulid: 'b',
                day_of_week: 1,
                starts_at: '10:30',
                school_class: { ulid: 'class-b', label: '8.º A' },
            }),
            // A mesma turma do primeiro bloco, em terceiro lugar.
            slot({ ulid: 'c', day_of_week: 1, starts_at: '14:00' }),
        ]);

        const [first, middle, third] = blocksOf(week(wrapper)) as [
            Block,
            Block,
            Block,
        ];

        expect(barOf(third)).toEqual(barOf(first));
        expect(badgeOf(third)).toEqual(badgeOf(first));
        expect(badgeOf(middle)).not.toEqual(badgeOf(first));
    });

    it('reads the same in the agenda de ecrã estreito as in the grelha', () => {
        const wrapper = mountPage([slot({ ulid: 'a', day_of_week: 1 })]);

        const onGrid = blocksOf(week(wrapper))[0] as Block;
        const onPhone = blocksOf(agenda(wrapper))[0] as Block;

        // Na grelha o bloco é mais compacto; o tom é o mesmo.
        expect(barOf(onGrid)).toEqual(expect.arrayContaining(barOf(onPhone).filter((c) => everyAccentClass.includes(c))));
        expect(barOf(onPhone)).toContain('border-l-2');
        expect(badgeOf(onPhone)).toEqual(badgeOf(onGrid));
    });

    /**
     * A COR É REFORÇO, E SÓ. O nome da turma continua escrito, por extenso,
     * dentro da própria cápsula: quem não distingue estes tons não perde
     * informação nenhuma.
     */
    it("keeps the turma's name written out inside the accent, never replaced by it", () => {
        const wrapper = mountPage([slot()]);

        const badge = (blocksOf(week(wrapper))[0] as Block).find('span');

        expect(badge.text()).toBe('7.º C');
        expect(badge.classes()).toContain('text-sm');
        expect(badge.classes()).toContain('font-medium');
    });

    /**
     * O TOM PÁRA NA TURMA E NA MARGEM DO BLOCO. A hora, a disciplina e o fundo
     * do cartão ficam tão neutros como sempre foram — o bloco leva a barra e
     * nada mais.
     */
    it("leaves the hora, the disciplina and the block's own ground untinted", () => {
        const wrapper = mountPage([slot()]);

        const block = blocksOf(week(wrapper))[0] as Block;

        // O bloco leva a barra, mas nenhum dos fundos/textos da cápsula.
        expect(barOf(block)).toContain('border-l-2');

        const painted = TURMA_TONES.flatMap((tone) =>
            TURMA_BADGE[tone].split(' '),
        );

        for (const fill of painted) {
            expect(barOf(block)).not.toContain(fill);
        }

        expectNoAccent(block.find('time').classes());
        expectNoAccent(
            block
                .findAll('span')
                .map((s) => s.classes())
                .slice(1)
                .flat(),
        );
    });

    /**
     * «SEM AULAS» NÃO TEM TURMA, LOGO NÃO TEM TOM. O rótulo do dia vazio
     * continua a ser um rótulo e mais nada.
     */
    it('gives the «Sem aulas» placeholder no turma accent at all', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({ ulid: 'e', day_of_week: 5 }),
        ]);

        const thursday = week(wrapper).find(
            'section[aria-label="Quinta-feira"]',
        );
        const placeholder = thursday.find('p');

        expect(placeholder.text()).toBe('Sem aulas');
        expectNoAccent(placeholder.classes());
    });

    it("derives the accent from the ulid, not from the turma's editable label", () => {
        // O mesmo `ulid` com dois rótulos diferentes é a mesma turma, e o tom
        // não se move; rótulos iguais com `ulid` diferente são duas turmas.
        const sameTurma = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({
                ulid: 'b',
                day_of_week: 1,
                starts_at: '10:30',
                school_class: { ulid: 'class-a', label: '7.º C (turno B)' },
            }),
        ]);

        const [first, renamed] = blocksOf(week(sameTurma)) as [Block, Block];

        expect(barOf(renamed)).toEqual(barOf(first));
        expect(badgeOf(renamed)).toEqual(badgeOf(first));

        const twoTurmas = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({
                ulid: 'b',
                day_of_week: 1,
                starts_at: '10:30',
                school_class: { ulid: 'class-b', label: '7.º C' },
            }),
        ]);

        const [one, other] = blocksOf(week(twoTurmas)) as [Block, Block];

        expect(barOf(other)).not.toEqual(barOf(one));
        expect(badgeOf(other)).not.toEqual(badgeOf(one));
    });

    /**
     * A REPARTIÇÃO É SÓ DAS TURMAS QUE ESTÃO MESMO NA PÁGINA. Uma turma sem
     * aula nenhuma não tem bloco nenhum para pintar, e não gasta um tom: as
     * turmas listadas em «Configurar manualmente» não entram na conta.
     */
    it('shares the palette out among the turmas with blocos, and no others', () => {
        const tones = assignTurmaTones(['class-b', 'class-a', 'class-b']);

        // Duas turmas distintas, dois tons, e a repetição não gasta um terceiro.
        expect(tones.size).toBe(2);
        expect(tones.get('class-a')).not.toBe(tones.get('class-b'));

        // E o mesmo conjunto por outra ordem dá exatamente o mesmo mapa.
        expect(assignTurmaTones(['class-a', 'class-b'])).toEqual(tones);

        // Uma página com blocos de uma só turma, mas com outras turmas
        // configuráveis, continua a repartir tons por uma só.
        const wrapper = mountPage(
            [slot()],
            [
                { ulid: 'class-a', label: '7.º C', subject: 'Matemática' },
                { ulid: 'class-b', label: '8.º A', subject: 'Matemática' },
            ],
        );

        expect(tonesByTurma(wrapper).size).toBe(1);
    });

    it("shows a block's optional validity window only when it has one", () => {
        expect(mountPage([slot()]).text()).not.toContain('Vigência');

        const limited = mountPage([
            slot({ starts_on: '2026-09-14', ends_on: '2026-12-18' }),
        ]);

        expect(limited.text()).toContain('Vigência: 14/09/2026 a 18/12/2026');
        expect(limited.text()).not.toContain('2026-09-14');

        const openEnded = mountPage([slot({ starts_on: '2026-09-14', ends_on: null })]);
        expect(openEnded.text()).toContain('Vigência: 14/09/2026 a fim do ano');
    });

    it('summarises the week from the real blocks, not from an invented total', () => {
        const wrapper = mountPage([
            slot({ ulid: 'a', day_of_week: 1 }),
            slot({ ulid: 'b', day_of_week: 2 }),
            slot({
                ulid: 'c',
                day_of_week: 3,
                school_class: { ulid: 'class-b', label: '8.º A' },
            }),
        ]);

        expect(wrapper.text()).toContain('3 aulas por semana · 2 turmas');
    });

    it('explains both ways forward, above an empty grid ready to fill, when there is no horário yet', () => {
        const wrapper = mountPage(
            [],
            [{ ulid: 'class-a', label: '7.º C', subject: 'Matemática' }],
        );

        expect(wrapper.text()).toContain('Ainda não tens horário configurado');
        expect(wrapper.text()).toContain('importar o PDF');
        expect(wrapper.text()).toContain('definir os blocos à mão');
        // E é na própria grelha que se pode começar (0.267.0).
        expect(week(wrapper).find('[data-free-cell="1-08:00"]').exists()).toBe(true);
    });

    it('offers both configuration paths whether or not a horário already exists', () => {
        for (const wrapper of [mountPage([]), mountPage([slot()])]) {
            expect(wrapper.text()).toContain('Importar horário do professor');
            expect(wrapper.text()).toContain('Configurar manualmente');
        }
    });

    it('the "Importar PDF" link points at the real, unmodified import route', () => {
        const wrapper = mountPage([slot()]);

        const link = wrapper
            .findAll('a')
            .find((a) => a.text().includes('Importar PDF'));

        expect(link).toBeTruthy();
        expect(link!.attributes('href')).toBe('/timetable-imports/create');
    });

    it("the manual path lists the teacher's own turmas, each linking to its own horário", () => {
        const wrapper = mountPage(
            [],
            [
                { ulid: 'class-a', label: '7.º C', subject: 'Matemática' },
                { ulid: 'class-b', label: '8.º A', subject: 'Matemática' },
            ],
        );

        const hrefs = wrapper.findAll('a').map((a) => a.attributes('href'));

        expect(hrefs).toContain('/classes/class-a#horario');
        expect(hrefs).toContain('/classes/class-b#horario');
    });

    it('a block opens the correction dialog instead of leaving the page', async () => {
        const wrapper = mountPage(
            [slot({ school_class: { id: 1, ulid: 'class-a', label: '7.º C' } })],
            [{ id: 1, ulid: 'class-a', label: '7.º C', subject: 'Matemática' }],
        );

        const monday = wrapper.find('section[aria-label="Segunda-feira"]');

        expect(monday.find('a').exists()).toBe(false);
        expect(document.body.textContent).not.toContain('Corrigir aula');

        await monday.find('button').trigger('click');

        expect(document.body.textContent).toContain('Corrigir aula');
        expect(document.body.textContent).toContain('Turma · Disciplina');
        expect(document.body.textContent).toContain('7.º C · Matemática');
        wrapper.unmount();
    });

    it('offers a way to create a turma when there is not even one to configure', () => {
        const wrapper = mountPage([], []);

        expect(wrapper.text()).toContain(
            'Ainda não existem turmas para configurar.',
        );

        const link = wrapper
            .findAll('a')
            .find((a) => a.text().includes('Nova turma'));

        expect(link).toBeTruthy();
        expect(link!.attributes('href')).toBe('/classes/create');
    });

    it('has no form and no input until a dialog is opened, only the buttons that open them', () => {
        const wrapper = mountPage(
            [slot()],
            [{ id: 1, ulid: 'class-a', label: '7.º C', subject: 'Matemática' }],
        );

        expect(wrapper.findAll('form')).toHaveLength(0);
        expect(wrapper.findAll('input')).toHaveLength(0);
        expect(wrapper.find('[data-add-lesson]').exists()).toBe(true);
        expect(wrapper.find('[data-add-activity]').exists()).toBe(true);
    });
});

describe('Horário do Professor — a semana consultada', () => {
    const currentWeek = {
        start: '2026-10-12',
        end: '2026-10-18',
        is_current: true,
    };

    function mountWeek(
        slots: TimetableSlot[],
        week: { start: string; end: string; is_current: boolean } = currentWeek,
    ) {
        return mount(Index, {
            props: { slots, classes: [], week, today: '2026-10-14' },
        });
    }

    it('dates each weekday column with the day of the consulted week', () => {
        const wrapper = mountWeek([slot({ day_of_week: 5 })]);

        expect(
            wrapper.find('section[aria-label="Sexta-feira, 16/10"]').exists(),
        ).toBe(true);
        expect(wrapper.text()).toContain('Semana de 12/10 – 18/10');
    });

    it('asks the server for the previous, current and next week — and changes nothing', async () => {
        routerGet.mockClear();
        const wrapper = mountWeek([slot()], {
            start: '2026-10-19',
            end: '2026-10-25',
            is_current: false,
        });
        const button = (label: string) =>
            wrapper
                .findAll('button')
                .find((candidate) => candidate.text().includes(label))!;

        await button('Semana anterior').trigger('click');
        await button('Semana atual').trigger('click');
        await button('Semana seguinte').trigger('click');

        expect(routerGet.mock.calls.map((call) => [call[0], call[1]])).toEqual([
            ['/timetable', { week: '2026-10-12' }],
            ['/timetable', { week: '2026-10-14' }],
            ['/timetable', { week: '2026-10-26' }],
        ]);
        expect(wrapper.findAll('form')).toHaveLength(0);
    });

    it('says a past or future week had no classes instead of claiming there is no timetable', () => {
        const wrapper = mountWeek([], {
            start: '2026-08-03',
            end: '2026-08-09',
            is_current: false,
        });

        expect(wrapper.text()).toContain('Sem aulas nesta semana');
        expect(wrapper.text()).not.toContain(
            'Ainda não tens horário configurado',
        );
    });
});

/**
 * 0.158.0 — o tom é o GUARDADO para este professor (`class_teachers.identity_tone`),
 * e não um cálculo sobre as turmas visíveis: a mesma turma tem o mesmo tom aqui
 * e em Aulas e Sumários, e acrescentar ou tirar turmas não mexe no das outras.
 */
describe('timetable — tom guardado por professor e turma', () => {
    it('usa o tom guardado de cada turma', () => {
        const wrapper = mountPage([
            slot({ ulid: 'slot-a', school_class: { ulid: 'class-a', label: '7.º C', identity_tone: 'rose' } }),
            slot({ ulid: 'slot-b', day_of_week: 2, school_class: { ulid: 'class-b', label: '8.º B', identity_tone: 'stone' } }),
        ]);
        const [first, second] = blocksOf(week(wrapper));

        expect(badgeOf(first as Block)).toEqual(expect.arrayContaining(TURMA_BADGE.rose.split(' ')));
        expect(badgeOf(second as Block)).toEqual(expect.arrayContaining(TURMA_BADGE.stone.split(' ')));
    });

    it('acrescentar uma turma não muda o tom das que já lá estavam', () => {
        const alone = mountPage([slot({ school_class: { ulid: 'class-z', label: '9.º Z', identity_tone: 'amber' } })]);
        const withAnother = mountPage([
            slot({ ulid: 'slot-new', school_class: { ulid: 'class-a', label: '5.º A', identity_tone: 'blue' } }),
            slot({ ulid: 'slot-z', day_of_week: 2, school_class: { ulid: 'class-z', label: '9.º Z', identity_tone: 'amber' } }),
        ]);

        expect(badgeOf(blocksOf(week(alone))[0] as Block)).toEqual(expect.arrayContaining(TURMA_BADGE.amber.split(' ')));
        expect(badgeOf(blocksOf(week(withAnother))[1] as Block)).toEqual(expect.arrayContaining(TURMA_BADGE.amber.split(' ')));
    });
});


/**
 * 0.168.0 — o Horário do Professor é o sítio onde se corrige o horário depois
 * de uma importação, e onde vivem as atividades que não são aulas.
 */
describe('timetable — corrigir o horário e outras atividades', () => {
    const kinds = [
        { value: 'class_direction', label: 'Direção de turma' },
        { value: 'meeting', label: 'Reunião' },
    ];

    const classes = [
        { id: 1, ulid: 'class-a', label: '7.º C', subject: 'Matemática' },
        { id: 2, ulid: 'class-b', label: '8.º B', subject: 'Ciências' },
    ];

    const activity = {
        ulid: 'act-1',
        kind: 'class_direction',
        kind_label: 'Direção de turma',
        title: 'DT 6.º D',
        day_of_week: 2,
        starts_at: '10:30',
        ends_at: '11:20',
        starts_on: null,
        ends_on: null,
        school_class: { ulid: 'class-a', label: '7.º C' },
    };

    function mountWith(props: Record<string, unknown>) {
        return mount(Index, {
            props: { slots: [], classes, activityKinds: kinds, ...props },
            attachTo: document.body,
        });
    }

    it('draws an activity in the same grid, distinct from a lesson, without a link to a turma', () => {
        const wrapper = mountWith({
            slots: [slot({ day_of_week: 2, starts_at: '09:00', ends_at: '09:50' })],
            activities: [activity],
        });

        const tuesday = wrapper.find('section[aria-label="Terça-feira"]');
        const blocks = tuesday.findAll('li button:not([data-testid="activity-actions"])');

        expect(blocks).toHaveLength(2);
        expect(blocks[0].attributes('data-activity-block')).toBeUndefined();
        expect(blocks[1].attributes('data-activity-block')).toBeDefined();
        expect(blocks[1].text()).toContain('DT 6.º D');
        expect(blocks[1].text()).toContain('Direção de turma');
        expect(blocks[1].text()).toContain('10:30–11:20');
        expect(tuesday.findAll('a')).toHaveLength(0);
        wrapper.unmount();
    });

    // O menu real abre num portal; aqui cada ação é um botão, e o menu tem o seu próprio teste.
    const ActivityActionsStub = defineComponent({
        props: { activity: { type: Object, required: true } },
        emits: ['move', 'copy-to', 'copy', 'duplicate'],
        setup:
            (_, { emit }) =>
            () =>
                h(
                    'div',
                    { 'data-testid': 'activity-actions' },
                    ['move', 'copy-to', 'copy', 'duplicate'].map((name) =>
                        h('button', { type: 'button', 'data-action': name, onClick: () => emit(name as 'move') }, name),
                    ),
                ),
    });

    function mountInteractive(props: Record<string, unknown> = {}) {
        return mount(Index, {
            props: { slots: [], classes, activityKinds: kinds, activities: [activity], today: '2026-10-15', week: { start: '2026-10-12', end: '2026-10-18', is_current: true }, ...props },
            global: { stubs: { ActivityActions: ActivityActionsStub } },
            attachTo: document.body,
        });
    }

    it('offers the activity menu only on activities, and only to who can write', () => {
        pageState.props = {};
        const writable = mountInteractive({ slots: [slot({ day_of_week: 2, starts_at: '09:00', ends_at: '09:50' })] });

        expect(writable.findAll('[data-testid="activity-actions"]')).toHaveLength(1);
        writable.unmount();

        pageState.props = { readOnlyModules: ['lessons'] };
        const readOnly = mountInteractive();
        expect(readOnly.find('[data-testid="activity-actions"]').exists()).toBe(false);
        expect(readOnly.find('[data-testid="week-grid"] [draggable="true"]').exists()).toBe(false);
        readOnly.unmount();
        pageState.props = {};
    });

    it('copy + paste here: the free hours say «colar aqui», paste posts a copy from today, and Esc cancels', async () => {
        pageState.props = {};
        routerPost.mockClear();
        const wrapper = mountInteractive();

        expect(wrapper.find('[data-testid="paste-bar"]').exists()).toBe(false);
        await wrapper.get('[data-action="copy"]').trigger('click');

        expect(wrapper.get('[data-testid="paste-bar"]').text()).toContain('DT 6.º D');
        const cell = wrapper.get('[data-free-cell="3-08:00"]');
        expect(cell.attributes('aria-label')).toContain('colar aqui');

        await cell.trigger('click');
        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/timetable-activities/act-1/copy');
        // A duração é a da atividade (50 minutos), e a data de aplicação é hoje.
        expect(routerPost.mock.calls[0][1]).toEqual({ day_of_week: 3, starts_at: '08:00', ends_at: '08:50', effective_from: '2026-10-15' });
        // Sem o diálogo «O que queres acrescentar?»: colar não pergunta.
        expect(document.body.querySelector('[data-testid="choose-entry"]')).toBeNull();

        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="paste-bar"]').exists()).toBe(false);
        expect(wrapper.get('[data-free-cell="3-08:00"]').attributes('aria-label')).toContain('acrescentar aula ou atividade');
        wrapper.unmount();
    });

    it('«Mover…» opens the day and time dialog with the day and times of the activity', async () => {
        pageState.props = {};
        const wrapper = mountInteractive();

        await wrapper.get('[data-action="move"]').trigger('click');
        await wrapper.vm.$nextTick();

        const dialog = document.body.querySelector('[data-testid="activity-place-dialog"]');
        expect(dialog?.textContent).toContain('Mover «DT 6.º D»');
        expect((document.body.querySelector('#place-start') as HTMLInputElement).value).toBe('10:30');
        expect((document.body.querySelector('#place-from') as HTMLInputElement).value).toBe('2026-10-15');
        wrapper.unmount();
    });

    it('«Duplicar…» opens the creation form already filled in, to edit before saving', async () => {
        pageState.props = {};
        formSubmits.length = 0;
        const wrapper = mountInteractive({ defaultValidity: { starts_on: '2026-10-15', ends_on: '2027-06-30', label: '2026/2027' } });

        await wrapper.get('[data-action="duplicate"]').trigger('click');
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('Duplicar atividade');
        expect((document.body.querySelector('#timetable-activity-title') as HTMLInputElement).value).toBe('DT 6.º D');
        expect((document.body.querySelector('#timetable-activity-starts-on') as HTMLInputElement).value).toBe('2026-10-15');

        (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));
        expect(formSubmits[0]).toMatchObject({ method: 'post', url: '/timetable-activities' });
        wrapper.unmount();
    });

    it('a new lesson proposes the school year as its validity; an existing one keeps its own', async () => {
        pageState.props = {};
        const year = { starts_on: '2026-10-15', ends_on: '2027-06-30', label: '2026/2027' };
        const wrapper = mountInteractive({ defaultValidity: year, slots: [slot({ starts_on: null, ends_on: null })] });

        await wrapper.get('[data-add-lesson]').trigger('click');
        await wrapper.vm.$nextTick();
        expect((document.body.querySelector('#timetable-slot-starts-on') as HTMLInputElement).value).toBe('2026-10-15');
        expect((document.body.querySelector('#timetable-slot-ends-on') as HTMLInputElement).value).toBe('2027-06-30');
        wrapper.unmount();
        document.body.innerHTML = '';

        const editing = mountInteractive({ defaultValidity: year, slots: [slot({ starts_on: null, ends_on: null })] });
        await editing.get('section[aria-label^="Segunda-feira"] li button').trigger('click');
        await editing.vm.$nextTick();
        expect((document.body.querySelector('#timetable-slot-starts-on') as HTMLInputElement).value).toBe('');
        editing.unmount();
    });

    it('dragging an activity onto a free hour moves it there', async () => {
        pageState.props = {};
        routerPost.mockClear();
        const wrapper = mountInteractive();
        const store: Record<string, string> = {};
        const event = (type: string): Event => {
            const e = new Event(type, { bubbles: true, cancelable: true });
            Object.assign(e, { dataTransfer: { setData: (k: string, v: string) => (store[k] = v), getData: (k: string) => store[k] ?? '', effectAllowed: '', dropEffect: '' } });

            return e;
        };

        wrapper.get('[data-testid="grid-block"][draggable="true"]').element.dispatchEvent(event('dragstart'));
        await wrapper.vm.$nextTick();
        wrapper.get('[data-free-cell="4-14:00"]').element.dispatchEvent(event('drop'));

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/timetable-activities/act-1/move');
        expect(routerPost.mock.calls[0][1]).toMatchObject({ day_of_week: 4, starts_at: '14:00', ends_at: '14:50' });
        wrapper.unmount();
    });

    it('shows the grid, not the empty state, when there are only activities', () => {
        const wrapper = mountWith({ activities: [activity] });

        expect(wrapper.text()).not.toContain('Ainda não tens horário configurado');
        expect(wrapper.find('section[aria-label="Terça-feira"]').text()).toContain(
            'DT 6.º D',
        );
        wrapper.unmount();
    });

    it('counts activities apart from lessons in the summary', () => {
        const wrapper = mountWith({
            slots: [slot()],
            activities: [activity, { ...activity, ulid: 'act-2', day_of_week: 3 }],
        });

        expect(wrapper.text()).toContain('1 aula por semana · 1 turma');
        expect(wrapper.text()).toContain('2 outras atividades');
        wrapper.unmount();
    });

    it('adds a non-teaching activity through its own endpoint', async () => {
        formSubmits.length = 0;
        const wrapper = mountWith({});

        await wrapper.find('[data-add-activity]').trigger('click');

        expect(document.body.textContent).toContain('Adicionar outra atividade');
        expect(document.body.textContent).toContain('não geram aulas e cada sessão tem o seu sumário');

        const form = document.body.querySelector('form') as HTMLFormElement;
        await form.dispatchEvent(new Event('submit'));

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].url).toBe('/timetable-activities');
        // Sem turma, a referência vai a null — nunca uma cadeia vazia.
        expect(formSubmits[0].data.class_ulid).toBeNull();
        wrapper.unmount();
    });

    it('edits and deletes an activity, asking before it deletes', async () => {
        formSubmits.length = 0;
        routerDelete.mockClear();
        const wrapper = mountWith({
            activities: [activity],
            week: { start: '2026-10-12', end: '2026-10-18', is_current: true },
        });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.textContent).toContain('Editar outra atividade');

        (document.body.querySelector('[data-remove-activity]') as HTMLElement).click();
        await wrapper.vm.$nextTick();

        expect(routerDelete).not.toHaveBeenCalled();

        (document.body.querySelector('[data-confirm-remove]') as HTMLElement).click();

        expect(routerDelete).toHaveBeenCalledWith(
            '/timetable-activities/act-1',
            expect.anything(),
        );
        wrapper.unmount();
    });

    it('corrects a lesson: a changed turma goes to the server with no group, and the lesson can be added', async () => {
        formSubmits.length = 0;
        const wrapper = mountWith({
            slots: [
                slot({
                    ulid: 'slot-x',
                    class_group_id: 7,
                    class_group_label: 'T1',
                    already_in_vigor: false,
                    requires_versioning: false,
                    school_class: { id: 1, ulid: 'class-a', label: '7.º C' },
                }),
            ],
        });

        await wrapper.find('section[aria-label="Segunda-feira"] li button').trigger('click');

        const select = document.body.querySelector(
            '#timetable-slot-class',
        ) as HTMLSelectElement;
        select.value = '2';
        select.dispatchEvent(new Event('change'));
        await wrapper.vm.$nextTick();

        await (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(
            new Event('submit'),
        );

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('put');
        expect(formSubmits[0].url).toBe('/lesson-slots/slot-x');
        expect(formSubmits[0].data.class_id).toBe(2);
        expect(formSubmits[0].data.class_group_id).toBeNull();
        wrapper.unmount();
    });

    it('asks for the application date when the lesson already has history', async () => {
        const wrapper = mountWith({
            slots: [
                slot({
                    already_in_vigor: true,
                    requires_versioning: true,
                    school_class: { id: 1, ulid: 'class-a', label: '7.º C' },
                }),
            ],
        });

        await wrapper.find('section[aria-label="Segunda-feira"] li button').trigger('click');

        expect(document.body.textContent).toContain('Aplicar alteração a partir de');
        wrapper.unmount();
    });
});


/**
 * 0.170.0 — as outras atividades têm um sumário por sessão. Clicar numa
 * atividade abre o REGISTO DA SESSÃO dessa data (não o editor do bloco); dentro
 * dele, «Editar horário» abre o bloco. O bloco mostra o estado da sessão.
 */
describe('timetable — registo por sessão das outras atividades', () => {
    // Os diálogos montam-se no <body> e sobrevivem ao `unmount`: sem isto, um
    // teste leria o diálogo (e o estado) do anterior.
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    const kinds = [
        { value: 'class_direction', label: 'Direção de turma' },
        { value: 'club', label: 'Clube' },
    ];

    function occurrence(overrides: Record<string, unknown> = {}) {
        return {
            key: 'activity-act-1-2026-10-13',
            session_ulid: null,
            activity_ulid: 'act-1',
            title: 'DT 6.º D',
            kind: 'class_direction',
            kind_label: 'Direção de turma',
            occurs_on: '2026-10-13',
            starts_at: '2026-10-13T10:30:00+01:00',
            ends_at: '2026-10-13T11:20:00+01:00',
            start_time: '10:30',
            end_time: '11:20',
            school_class: null,
            status: 'planned',
            presentation: 'planned',
            presentation_label: 'Por realizar',
            summary: null,
            has_summary: false,
            session_number: null,
            numbering_enabled: false,
            registrable: true,
            follows_schedule: true,
            ...overrides,
        };
    }

    function activityWith(occurrenceOverrides: Record<string, unknown> | null) {
        return {
            ulid: 'act-1',
            kind: 'class_direction',
            kind_label: 'Direção de turma',
            title: 'DT 6.º D',
            day_of_week: 2,
            starts_at: '10:30',
            ends_at: '11:20',
            starts_on: null,
            ends_on: null,
            school_class: null,
            numbering_enabled: false,
            numbering_start: 1,
            records_count: 0,
            occurrence: occurrenceOverrides === null ? null : occurrence(occurrenceOverrides),
        };
    }

    function mountWith(props: Record<string, unknown>) {
        formSubmits.length = 0;
        pageState.props = {};

        return mount(Index, {
            props: { slots: [], classes: [], activityKinds: kinds, ...props },
            attachTo: document.body,
        });
    }

    it('shows the state and the number of the session on the block', () => {
        const wrapper = mountWith({
            activities: [
                activityWith({
                    session_ulid: 'ses-1',
                    status: 'done',
                    presentation: 'done',
                    presentation_label: 'Realizada',
                    session_number: 3,
                    has_summary: true,
                    summary: 'Texto.',
                }),
            ],
        });

        const block = wrapper.find('[data-activity-block]');

        expect(block.text()).toContain('Realizada');
        expect(block.text()).toContain('Sessão 3');
        wrapper.unmount();
    });

    it('shows no state on an occurrence nobody registered', () => {
        const wrapper = mountWith({ activities: [activityWith({})] });

        const block = wrapper.find('[data-activity-block]');

        expect(block.text()).not.toContain('Por realizar');
        expect(block.find('[data-testid="activity-session-state"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('opens the session record, not the block editor, when the activity is clicked', async () => {
        const wrapper = mountWith({
            activities: [activityWith({})],
            week: { start: '2026-10-12', end: '2026-10-18', is_current: true },
        });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.querySelector('[data-testid="activity-session-dialog"]')).not.toBeNull();
        expect(document.body.textContent).toContain('Sumário');
        expect(document.body.textContent).not.toContain('Editar outra atividade');
        expect(document.body.textContent).toContain('Ver histórico desta atividade');
        wrapper.unmount();
    });

    it('opens the block editor from «Editar horário» inside the record', async () => {
        const wrapper = mountWith({ activities: [activityWith({})] });

        await wrapper.find('[data-activity-block]').trigger('click');
        (document.body.querySelector('[data-testid="activity-session-edit-schedule"]') as HTMLElement).click();
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('Editar outra atividade');
        wrapper.unmount();
    });

    it('creates the session for the date with the typed summary and the chosen action', async () => {
        const wrapper = mountWith({ activities: [activityWith({})] });

        await wrapper.find('[data-activity-block]').trigger('click');

        const textarea = document.body.querySelector('[data-testid="activity-session-summary"]') as HTMLTextAreaElement;
        textarea.value = 'Visita de estudo.';
        textarea.dispatchEvent(new Event('input'));
        await wrapper.vm.$nextTick();

        (document.body.querySelector('[data-testid="activity-session-done"]') as HTMLElement).click();

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].url).toBe('/activity-sessions');
        expect(formSubmits[0].data).toEqual(
            expect.objectContaining({
                summary: 'Visita de estudo.',
                action: 'done',
                activity_ulid: 'act-1',
                occurs_on: '2026-10-13',
            }),
        );
        wrapper.unmount();
    });

    /**
     * Decisão de 2026-12-09: um apoio COM PARTICIPANTES (a linha veio com o que o
     * Diário precisa) abre no Horário o MESMO registo do Diário, pelo mesmo pedido.
     */
    function supportOccurrence(overrides: Record<string, unknown> = {}) {
        return {
            kind: 'student_support',
            kind_label: 'Apoio a alunos',
            title: 'Apoio Tutorial',
            is_support: true,
            modality: 'group_support',
            modality_label: 'Apoio em pequeno grupo',
            location: null,
            scheduled_minutes: 50,
            duration_minutes: 50,
            next_steps: null,
            share_next_steps: false,
            not_held_reason: null,
            not_held_reason_label: null,
            rescheduled_to: null,
            rescheduled_from: null,
            participants: [
                { student: 'stu-1', identification: 'Aluno Fictício Um', presence: null, presence_label: null, observation: null, share: false, recorded: false },
                { student: 'stu-2', identification: 'Aluna Fictícia Dois', presence: null, presence_label: null, observation: null, share: false, recorded: false },
            ],
            measure_options: [],
            measure_ulids: [],
            ...overrides,
        };
    }

    it('opens the diary registration for a support with participants and sends the diary request', async () => {
        routerPost.mockClear();
        const wrapper = mountWith({
            activities: [{ ...activityWith(supportOccurrence()), kind: 'student_support', occurrence: { ...occurrence(), ...supportOccurrence() } }],
            supportReasons: [{ value: 'student_absent', label: 'Aluno ausente' }],
        });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.querySelector('[data-testid="support-session-dialog"]')).not.toBeNull();
        expect(document.body.querySelector('[data-testid="activity-session-dialog"]')).toBeNull();
        expect(document.body.querySelectorAll('[data-testid="support-participant"]')).toHaveLength(2);
        expect(document.body.textContent).toContain('Realizada — todos presentes');
        expect(document.body.querySelector('[data-testid="support-session-edit-schedule"]')).not.toBeNull();

        (document.body.querySelector('[data-testid="support-all-present"]') as HTMLElement).click();

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/acompanhamento/diario/sessoes');
        expect(routerPost.mock.calls[0][1]).toEqual({ action: 'done', activity_ulid: 'act-1', occurs_on: '2026-10-13' });
        wrapper.unmount();
    });

    it('keeps the old dialog for an activity without participants', async () => {
        const wrapper = mountWith({ activities: [activityWith({})], supportReasons: [] });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.querySelector('[data-testid="activity-session-dialog"]')).not.toBeNull();
        expect(document.body.querySelector('[data-testid="support-session-dialog"]')).toBeNull();
        wrapper.unmount();
    });

    it('edits an existing session by its ulid and offers to reopen it', async () => {
        const wrapper = mountWith({
            activities: [
                activityWith({
                    session_ulid: 'ses-1',
                    status: 'done',
                    presentation: 'done',
                    presentation_label: 'Realizada',
                    has_summary: true,
                    summary: 'Texto.',
                }),
            ],
        });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.querySelector('[data-testid="activity-session-done"]')).toBeNull();

        (document.body.querySelector('[data-testid="activity-session-reopen"]') as HTMLElement).click();

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('put');
        expect(formSubmits[0].url).toBe('/activity-sessions/ses-1');
        expect(formSubmits[0].data).toEqual({ summary: 'Texto.', action: 'reopen' });
        wrapper.unmount();
    });

    it('does not offer to save an empty text for a session that does not exist yet', async () => {
        const wrapper = mountWith({ activities: [activityWith({})] });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(
            (document.body.querySelector('[data-testid="activity-session-save"]') as HTMLButtonElement).disabled,
        ).toBe(true);
        wrapper.unmount();
    });

    it('disables the writes under technical access, keeping the record readable', async () => {
        const wrapper = mountWith({ activities: [activityWith({ summary: 'Texto.', has_summary: true })] });
        pageState.props = { impersonating: { name: 'Professor' } };

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.textContent).toContain('Em acesso técnico só se pode consultar');

        for (const id of ['save', 'done', 'not-held']) {
            expect(
                (document.body.querySelector(`[data-testid="activity-session-${id}"]`) as HTMLButtonElement).disabled,
            ).toBe(true);
        }

        wrapper.unmount();
    });

    it('says the day is non-teaching and blocks creating the session there', async () => {
        const wrapper = mountWith({ activities: [activityWith({ registrable: false })] });

        await wrapper.find('[data-activity-block]').trigger('click');

        expect(document.body.querySelector('[data-testid="activity-session-non-teaching"]')).not.toBeNull();
        expect(
            (document.body.querySelector('[data-testid="activity-session-done"]') as HTMLButtonElement).disabled,
        ).toBe(true);
        wrapper.unmount();
    });

    it('draws a session that left the schedule on its own day and opens it without «Editar horário»', async () => {
        const detached = occurrence({
            key: 'session-ses-9',
            session_ulid: 'ses-9',
            activity_ulid: null,
            title: 'Apoio antigo',
            occurs_on: '2026-10-15',
            start_time: '14:00',
            end_time: '14:50',
            status: 'not_held',
            presentation: 'not_held',
            presentation_label: 'Não realizada',
            follows_schedule: false,
        });
        const wrapper = mountWith({ detachedSessions: [detached] });

        const thursday = wrapper.find('section[aria-label="Quinta-feira"]');

        expect(thursday.text()).toContain('Apoio antigo');
        expect(thursday.text()).toContain('Não realizada');

        await thursday.find('li button').trigger('click');

        expect(document.body.querySelector('[data-testid="activity-session-dialog"]')).not.toBeNull();
        expect(document.body.querySelector('[data-testid="activity-session-edit-schedule"]')).toBeNull();
        expect(document.body.textContent).toContain('ficou na data e hora');
        wrapper.unmount();
    });

    it('offers the Clube kind, the numbering and the history link', async () => {
        const wrapper = mountWith({});

        expect(wrapper.find('[data-activity-history]').attributes('href')).toBe('/activity-sessions');

        await wrapper.find('[data-add-activity]').trigger('click');

        expect(document.body.textContent).toContain('Clube');
        expect(document.body.textContent).toContain('Numerar as sessões');
        expect(document.body.textContent).not.toContain('Número inicial');

        (document.body.querySelector('[data-numbering-enabled]') as HTMLElement).click();
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('Número inicial');
        wrapper.unmount();
    });

    it('says the block is closed, not deleted, when it has sessions with records', async () => {
        routerDelete.mockClear();
        const wrapper = mountWith({
            today: '2026-10-14',
            activities: [{ ...activityWith({}), records_count: 3 }],
        });

        // O editor do bloco abre-se por «Editar horário».
        await wrapper.find('[data-activity-block]').trigger('click');
        (document.body.querySelector('[data-testid="activity-session-edit-schedule"]') as HTMLElement).click();
        await wrapper.vm.$nextTick();

        (document.body.querySelector('[data-remove-activity]') as HTMLElement).click();
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('3 sessões com registos: não é apagada');
        expect(document.body.textContent).toContain('Deixa de vigorar a partir de');

        (document.body.querySelector('[data-confirm-remove]') as HTMLElement).click();

        expect(routerDelete).toHaveBeenCalledWith(
            '/timetable-activities/act-1',
            expect.objectContaining({ data: { effective_from: '2026-10-14' } }),
        );
        wrapper.unmount();
    });
});


/**
 * 0.168.0 — o aviso persistente do que o horário NÃO mudou: aulas com registos
 * que ficaram na turma ou nas horas anteriores. Vem na flash `scheduleNotice` e
 * só desaparece quando o professor o fecha.
 */
describe('timetable — aviso do que ficou preservado', () => {
    const message =
        'Horário guardado. 2 aulas com registos (sumário, plano, assiduidade ou número da lição indicado pelo professor) ficaram na 7.º C às 09:20 — 12/10 e 14/10 — para não se perder o que lá está. As restantes passam a seguir o horário novo.';

    function mountPageWithFlash(flash: Record<string, unknown>) {
        pageState.flash = flash;

        return mount(Index, { props: { slots: [], classes: [] } });
    }

    it('shows the explanation at the top of the page', () => {
        const wrapper = mountPageWithFlash({ scheduleNotice: { message } });
        const notice = wrapper.find('[data-schedule-notice]');

        expect(notice.exists()).toBe(true);
        expect(notice.text()).toContain('Alteração ao horário');
        expect(notice.text()).toContain('2 aulas com registos');
        expect(notice.text()).toContain('na 7.º C às 09:20 — 12/10 e 14/10 —');
        // O primeiro elemento da página, antes de tudo o resto.
        expect(wrapper.find('main').element.firstElementChild).toBe(notice.element);
        pageState.flash = {};
    });

    it('stays until the teacher closes it', async () => {
        const wrapper = mountPageWithFlash({ scheduleNotice: { message } });

        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-schedule-notice]').exists()).toBe(true);

        await wrapper.find('[data-dismiss-schedule-notice]').trigger('click');

        expect(wrapper.find('[data-schedule-notice]').exists()).toBe(false);
        pageState.flash = {};
    });

    it('draws nothing when no lesson was preserved', () => {
        const wrapper = mountPageWithFlash({});

        expect(wrapper.find('[data-schedule-notice]').exists()).toBe(false);
    });
});

describe('marcar a partir da grelha (0.267.0)', () => {
    const WEEK = { start: '2026-10-12', end: '2026-10-18', is_current: true };
    const CLASS = { id: 7, ulid: 'class-a', label: '7.º C', subject: 'Matemática' };
    const field = (id: string) => (document.body.querySelector(id) as HTMLInputElement).value;

    function page(props: Record<string, unknown> = {}) {
        return mount(Index, { props: { slots: [slot({ ends_at: '09:15' })], classes: [CLASS], week: WEEK, today: '2026-10-15', ...props }, attachTo: document.body });
    }

    it('a free hour asks what to add and opens the lesson dialog with the day and the times', async () => {
        const wrapper = page();

        await wrapper.get('[data-free-cell="3-11:00"]').trigger('click');
        expect(document.body.querySelector('[data-testid="choose-entry"]')?.textContent).toContain('Quarta-feira, 14/10, 11:00–11:45');

        (document.body.querySelector('[data-choose-lesson]') as HTMLButtonElement).click();
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        expect([field('#timetable-slot-day'), field('#timetable-slot-start'), field('#timetable-slot-end')]).toEqual(['3', '11:00', '11:45']);
        wrapper.unmount();
    });

    it('opens the other-activity dialog the same way, and the plain buttons still open it empty', async () => {
        const wrapper = page();

        await wrapper.get('[data-free-cell="5-15:00"]').trigger('click');
        (document.body.querySelector('[data-choose-activity]') as HTMLButtonElement).click();
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        expect([field('#timetable-activity-day'), field('#timetable-activity-start')]).toEqual(['5', '15:00']);
        wrapper.unmount();

        const plain = page();
        await plain.get('[data-add-activity]').trigger('click');
        expect(field('#timetable-activity-start')).toBe('');
        plain.unmount();
    });

    it('a class only observed is read, never edited nor offered', async () => {
        const observed = { ...CLASS, can_update: false };
        const wrapper = page({ classes: [observed], slots: [slot({ school_class: { id: 7, ulid: 'class-a', label: '7.º C', can_update: false } })] });

        expect(wrapper.get('[data-add-lesson]').attributes('disabled')).toBeDefined();
        await week(wrapper).get('li button').trigger('click');
        expect(document.body.querySelector('[data-testid="week-entry-dialog"]')?.textContent).toContain('só consulta');
        expect(document.body.querySelector('form')).toBeNull();
        wrapper.unmount();
    });

    it('offers no free hours on a read-only plan', () => {
        pageState.props = { readOnlyModules: ['lessons'] };
        const wrapper = page();

        expect(wrapper.find('[data-free-cell]').exists()).toBe(false);
        pageState.props = {};
        wrapper.unmount();
    });
});
