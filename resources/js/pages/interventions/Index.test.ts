import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { modules: ['interventions', 'classes'] } }),
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

describe('interventions/Index', () => {
    it('offers «Consultar medidas e adaptações» with and without classes', () => {
        const classes = [{ ulid: 'c1', label: '7.º A', subject: 'Matemática', academic_year: '2026/2027', interventions_count: 2 }];

        for (const wrapper of [mount(Index, { props: { classes: [] } }), mount(Index, { props: { classes } })]) {
            const link = wrapper.find('[data-testid="interventions-measures-reference"]');

            expect(link.attributes('href')).toBe('/medidas-e-adaptacoes');
            expect(link.text()).toContain('Consultar medidas e adaptações');
        }
    });
});
