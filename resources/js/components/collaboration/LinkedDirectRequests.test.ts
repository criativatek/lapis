import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import LinkedDirectRequests from './LinkedDirectRequests.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

describe('collaboration/LinkedDirectRequests', () => {
    it('lists the type, the state, the colleague and a link — never text', () => {
        const wrapper = mount(LinkedDirectRequests, {
            props: {
                requests: [{ href: '/colaboracao/diretos/d-1', kind_label: 'Consultoria', status_label: 'Enviado — a aguardar resposta', phase: 'request', counterpart: 'Colega Fictícia' }],
            },
        });

        const item = wrapper.get('[data-testid="linked-direct-request"]');
        expect(item.attributes('href')).toBe('/colaboracao/diretos/d-1');
        expect(item.text()).toContain('Consultoria');
        expect(item.text()).toContain('Colega Fictícia');
        expect(item.text()).toContain('Ver pedido');
        expect(item.attributes('class')).toContain('min-h-11');
        expect(wrapper.text()).toContain('Esta ligação só fica visível para si');
    });

    it('renders nothing without requests', () => {
        const wrapper = mount(LinkedDirectRequests, { props: { requests: [] } });

        expect(wrapper.find('[data-testid="linked-direct-requests"]').exists()).toBe(false);
    });
});
