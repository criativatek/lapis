import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: vi.fn() },
}));

const wrappers: VueWrapper[] = [];

function mountIndex(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(Index, {
        props: {
            reports: [],
            total: 0,
            filters: { type: null, status: null, class_id: null },
            availableTypes: [],
            statuses: [],
            classes: [],
            canOpenMeasuresMap: false,
            ...overrides,
        },
    });
    wrappers.push(wrapper);

    return wrapper;
}

describe('reports/Index.vue — Documentos da turma', () => {
    afterEach(() => {
        wrappers.forEach((wrapper) => wrapper.unmount());
        wrappers.length = 0;
    });

    it('shows the measures map card when the module is open', () => {
        const wrapper = mountIndex({ canOpenMeasuresMap: true });

        expect(wrapper.text()).toContain('Documentos da turma');
        expect(wrapper.text()).toContain('Mapa de Medidas Educativas');
        expect(wrapper.find('a[href="/reports/turma/mapa-de-medidas"]').exists()).toBe(true);
    });

    it('hides the section entirely when it is not available', () => {
        const wrapper = mountIndex({ canOpenMeasuresMap: false });

        expect(wrapper.text()).not.toContain('Documentos da turma');
        expect(wrapper.find('a[href="/reports/turma/mapa-de-medidas"]').exists()).toBe(false);
    });
});

describe('reports/Index.vue — o vazio primeiro, com o passo seguinte', () => {
    afterEach(() => {
        wrappers.forEach((wrapper) => wrapper.unmount());
        wrappers.length = 0;
    });

    it('sem relatórios, mostra o vazio com «Novo relatório» e não repete a ação nem os filtros', () => {
        const wrapper = mountIndex({ availableTypes: [{ value: 'class_period', label: 'Relatório de turma' }] });

        const empty = wrapper.get('[data-test="reports-empty"]');
        expect(empty.text()).toContain('Ainda não criou nenhum relatório.');
        expect(empty.get('a[href="/reports/novo"]').text()).toContain('Novo relatório');
        expect(wrapper.findAll('a[href="/reports/novo"]')).toHaveLength(1);
        expect(wrapper.find('select').exists()).toBe(false);
    });

    it('com filtros sem resultados, oferece «Limpar filtros»', () => {
        const wrapper = mountIndex({ filters: { type: null, status: 'draft', class_id: null }, statuses: [{ value: 'draft', label: 'Rascunho' }] });

        const empty = wrapper.get('[data-test="reports-filtered-empty"]');
        expect(empty.text()).toContain('Nenhum relatório corresponde a estes filtros.');
        expect(empty.get('button').text()).toBe('Limpar filtros');
        // Um só «Limpar»: o da barra de filtros sai quando o vazio já o oferece.
        expect(wrapper.findAll('button').filter((button) => button.text().startsWith('Limpar'))).toHaveLength(1);
        expect(wrapper.find('[data-test="reports-empty"]').exists()).toBe(false);
    });
});

