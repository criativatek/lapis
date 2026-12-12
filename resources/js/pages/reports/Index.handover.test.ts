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

function mountIndex(availableTypes: { value: string; label: string }[]) {
    const wrapper = mount(Index, {
        props: {
            reports: [],
            total: 0,
            filters: { type: null, status: null, class_id: null },
            availableTypes,
            statuses: [],
            classes: [],
            canOpenMeasuresMap: false,
        },
    });
    wrappers.push(wrapper);

    return wrapper;
}

describe('reports/Index.vue — passagem de testemunho', () => {
    afterEach(() => {
        wrappers.forEach((wrapper) => wrapper.unmount());
        wrappers.length = 0;
    });

    it('tem uma entrada própria que abre a criação já no tipo certo', () => {
        const wrapper = mountIndex([
            { value: 'class', label: 'Relatório de turma' },
            { value: 'class_handover', label: 'Passagem de testemunho' },
        ]);
        const entry = wrapper.get('[data-testid="handover-entry"]');

        expect(entry.attributes('href')).toBe('/reports/novo?type=class_handover');
        expect(entry.text()).toContain('Passagem de testemunho');
        expect(entry.text()).toContain('para quem a vai assumir');
        // E entra no filtro por tipo, como os outros relatórios.
        expect(wrapper.find('option[value="class_handover"]').exists()).toBe(true);
    });

    it('não aparece quando o plano não inclui o tipo', () => {
        const wrapper = mountIndex([{ value: 'school', label: 'Relatório de escola' }]);

        expect(wrapper.find('[data-testid="handover-entry"]').exists()).toBe(false);
    });
});
