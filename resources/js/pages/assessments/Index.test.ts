import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

/**
 * A lista global de grelhas segue o ano letivo do chip, como «Turmas»: o ano em
 * vista, a ligação para os outros anos e a de regresso (decisão de 2026-12-09).
 */
const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: mocks.get },
    usePage: () => ({ props: { modules: [] } }),
}));

type YearFilter = { label: string | null; showingAll: boolean; otherYearsCount: number };

function mountPage(yearFilter: YearFilter | undefined, assessments: unknown[] = []) {
    return mount(Index, {
        props: {
            assessments,
            filters: { status: null, purpose: null, period: null },
            statusOptions: [{ value: 'draft', label: 'Rascunho' }],
            purposeOptions: [],
            periodOptions: [],
            classOptions: [],
            yearFilter,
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
