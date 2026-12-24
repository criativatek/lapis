import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

/**
 * A lista global de grelhas segue o ano letivo do chip, como «Turmas»: o ano em
 * vista, a ligação para os outros anos e a de regresso (decisão de 2026-12-09).
 */
const mocks = vi.hoisted(() => ({ get: vi.fn(), modules: [] as string[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: mocks.get },
    usePage: () => ({ props: { modules: mocks.modules } }),
}));

type YearFilter = { label: string | null; showingAll: boolean; otherYearsCount: number };

type Filters = { status: string | null; purpose: string | null; period: number | null };

function mountPage(
    yearFilter: YearFilter | undefined,
    assessments: unknown[] = [],
    {
        filters = { status: null, purpose: null, period: null },
        classOptions = [],
        hasClassesInOtherYears = false,
        hasOnlyObservedClasses = false,
    }: { filters?: Filters; classOptions?: { ulid: string; label: string }[]; hasClassesInOtherYears?: boolean; hasOnlyObservedClasses?: boolean } = {},
) {
    return mount(Index, {
        props: {
            assessments,
            filters,
            statusOptions: [{ value: 'draft', label: 'Rascunho' }],
            purposeOptions: [],
            periodOptions: [],
            classOptions,
            yearFilter,
            hasClassesInOtherYears,
            hasOnlyObservedClasses,
        } as never,
    });
}

describe('assessments/Index — ano letivo em vista', () => {
    it('mostra o ano na descrição e oferece «Ver todos os anos letivos» quando há outros', () => {
        const wrapper = mountPage({ label: '2026/2027', showingAll: false, otherYearsCount: 3 });

        expect(wrapper.text()).toContain('— 2026/2027.');
        expect(wrapper.get('[data-test="show-all-years"]').attributes('href')).toBe('/assessments?ano=todos');
        expect(wrapper.find('[data-test="show-selected-year"]').exists()).toBe(false);
    });

    it('sem elementos noutros anos não oferece a ligação', () => {
        const wrapper = mountPage({ label: '2026/2027', showingAll: false, otherYearsCount: 0 });

        expect(wrapper.find('[data-test="show-all-years"]').exists()).toBe(false);
    });

    it('com «todos os anos» diz-o e oferece o regresso ao ano do chip', () => {
        const wrapper = mountPage({ label: '2026/2027', showingAll: true, otherYearsCount: 0 });

        expect(wrapper.text()).toContain('de todos os anos letivos');
        expect(wrapper.get('[data-test="show-selected-year"]').text()).toBe('Só 2026/2027');
        expect(wrapper.get('[data-test="show-selected-year"]').attributes('href')).toBe('/assessments');
    });

    it('sem ano letivo não há filtro de ano', () => {
        const wrapper = mountPage({ label: null, showingAll: true, otherYearsCount: 0 });

        expect(wrapper.find('[data-test="show-all-years"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="show-selected-year"]').exists()).toBe(false);
    });

    it('o estado vazio de um ano sem grelhas diz em que ano está', () => {
        const wrapper = mountPage({ label: '2026/2027', showingAll: false, otherYearsCount: 2 });

        expect(wrapper.text()).toContain('Ainda não tem grelhas de correção em 2026/2027');
    });

    it('os filtros mantêm «todos os anos» quando foi uma escolha expressa', () => {
        const wrapper = mountPage({ label: '2026/2027', showingAll: true, otherYearsCount: 0 });

        wrapper.findAll('select')[0].setValue('draft');

        expect(mocks.get).toHaveBeenCalledWith('/assessments', expect.objectContaining({ ano: 'todos', status: 'draft' }), expect.anything());
    });
});

describe('assessments/Index — o vazio diz o passo seguinte', () => {
    it('com filtros sem resultados, oferece «Limpar filtros» e mantém «todos os anos»', () => {
        const wrapper = mountPage({ label: '2026/2027', showingAll: true, otherYearsCount: 0 }, [], {
            filters: { status: 'draft', purpose: null, period: null },
        });

        const empty = wrapper.get('[data-test="assessments-empty"]');
        expect(empty.text()).toContain('Nenhuma grelha corresponde aos filtros escolhidos.');
        expect(empty.text()).toContain('Pode alterar ou limpar os filtros');
        expect(wrapper.get('[data-test="clear-filters"]').attributes('href')).toBe('/assessments?ano=todos');
    });

    it('sem turmas, oferece «Criar turma» quando o módulo existe', () => {
        mocks.modules.splice(0, mocks.modules.length, 'classes');

        const wrapper = mountPage(undefined);

        expect(wrapper.get('[data-test="assessments-empty"]').text()).toContain('O primeiro passo é criar a turma.');
        expect(wrapper.get('[data-test="create-class"]').attributes('href')).toBe('/classes/create');

        mocks.modules.splice(0);
    });

    it('com as turmas noutro ano letivo, aponta para o seletor e não oferece criar outra', () => {
        mocks.modules.splice(0, mocks.modules.length, 'classes');

        const wrapper = mountPage({ label: '2026/2027', showingAll: false, otherYearsCount: 0 }, [], { hasClassesInOtherYears: true, hasOnlyObservedClasses: true });

        const empty = wrapper.get('[data-test="assessments-empty"]');
        expect(empty.text()).toContain('As turmas existentes são de outro ano letivo: pode mudar de ano no seletor da barra superior.');
        expect(empty.text()).not.toContain('O primeiro passo');
        expect(empty.text()).not.toContain('observador');
        expect(wrapper.find('[data-test="create-class"]').exists()).toBe(false);

        mocks.modules.splice(0);
    });

    it('só com turmas observadas, diz porque não aparecem e mantém «Criar turma»', () => {
        mocks.modules.splice(0, mocks.modules.length, 'classes');

        const wrapper = mountPage(undefined, [], { hasOnlyObservedClasses: true });

        const empty = wrapper.get('[data-test="assessments-empty"]');
        expect(empty.text()).toContain('As turmas que acompanha como observador não aparecem aqui.');
        expect(empty.text()).not.toContain('O primeiro passo');
        expect(wrapper.get('[data-test="create-class"]').attributes('href')).toBe('/classes/create');

        mocks.modules.splice(0);
    });

    it('sem o módulo de turmas, diz só a causa e não promete um passo', () => {
        const wrapper = mountPage(undefined);

        const empty = wrapper.get('[data-test="assessments-empty"]');
        expect(empty.text()).toContain('A gestão de turmas não está incluída no plano desta organização.');
        expect(empty.text()).not.toContain('O primeiro passo');
        expect(empty.find('a').exists()).toBe(false);
        expect(empty.find('button').exists()).toBe(false);
    });

    it('com turmas e sem grelhas, aponta para a «Nova grelha» do topo sem repetir a ação', () => {
        const wrapper = mountPage(undefined, [], { classOptions: [{ ulid: '01CLASS', label: '7.º A' }] });

        const empty = wrapper.get('[data-test="assessments-empty"]');
        expect(empty.text()).toContain('Ainda não tem grelhas de correção.');
        expect(empty.text()).toContain('Pode usar «Nova grelha», acima, e escolher a turma.');
        expect(wrapper.find('[data-test="create-class"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="clear-filters"]').exists()).toBe(false);
    });
});
