import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AccompanimentTabs from './AccompanimentTabs.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

describe('AccompanimentTabs', () => {
    it('offers only the tabs that exist, with no placeholder for the next increments', () => {
        const wrapper = mount(AccompanimentTabs, { props: { current: 'students', area: { organization: false } } });

        const labels = wrapper.findAll('a').map((link) => link.text());

        expect(labels).toEqual(['Visão geral', 'Alunos acompanhados', 'Horários e apoios', 'Diário', 'Medidas e adaptações', 'Objetivos e progresso', 'Pedidos', 'Biblioteca']);

        for (const later of ['Agenda e pendências', 'em breve']) {
            expect(wrapper.text()).not.toContain(later);
        }
    });

    it('wraps on narrow screens instead of hiding tabs in a sideways strip', () => {
        const wrapper = mount(AccompanimentTabs, { props: { current: 'overview', area: { organization: true } } });
        const list = wrapper.get('[data-testid="accompaniment-tabs"]');

        expect(list.classes()).toContain('flex-wrap');
        expect(list.classes()).not.toContain('min-w-max');
        expect(wrapper.get('nav').classes()).not.toContain('overflow-x-auto');
    });

    it('makes the overview the area entry and keeps the students list on its own address', () => {
        const wrapper = mount(AccompanimentTabs, { props: { current: 'overview', area: { organization: false } } });

        expect(wrapper.find('[aria-current="page"]').text()).toBe('Visão geral');
        expect(wrapper.findAll('a').map((link) => link.attributes('href'))).toEqual([
            '/acompanhamento',
            '/acompanhamento/alunos',
            '/acompanhamento/horarios',
            '/acompanhamento/diario',
            '/acompanhamento/medidas',
            '/acompanhamento/objetivos',
            '/colaboracao/pedidos',
            '/acompanhamento/biblioteca',
        ]);
    });

    it('adds the organization tab only for whoever manages the assignments', () => {
        const wrapper = mount(AccompanimentTabs, { props: { current: 'organization', area: { organization: true } } });

        expect(wrapper.findAll('a').map((link) => link.text())).toContain('Acompanhamentos da organização');
        expect(wrapper.find('[aria-current="page"]').text()).toBe('Acompanhamentos da organização');
    });

    it('marks the current tab and keeps every target at least 44 px tall', () => {
        const wrapper = mount(AccompanimentTabs, { props: { current: 'measures', area: { organization: false } } });

        expect(wrapper.find('[aria-current="page"]').text()).toBe('Medidas e adaptações');

        for (const link of wrapper.findAll('a')) {
            expect(link.classes()).toContain('min-h-11');
        }
    });

    // Desde a 0.231.0 os separadores passam à linha seguinte (todos à vista), em vez de
    // deslizarem numa faixa sem indicação: o teste acompanha o componente.
    it('wraps to the next line on a narrow screen instead of hiding tabs in a scrolling strip', () => {
        const wrapper = mount(AccompanimentTabs, { props: { current: 'students', area: { organization: true } } });

        expect(wrapper.get('[data-testid="accompaniment-tabs"]').classes()).toContain('flex-wrap');
        expect(wrapper.find('nav').classes()).not.toContain('overflow-x-auto');
    });
});
