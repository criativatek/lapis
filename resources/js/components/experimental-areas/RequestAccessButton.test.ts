import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import RequestAccessButton from './RequestAccessButton.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { ...attrs, href: props.href }, slots.default?.()),
        }),
    };
});

describe('RequestAccessButton', () => {
    it('leva ao ecrã do pedido da área, com o texto por omissão', () => {
        const wrapper = mount(RequestAccessButton, {
            props: { area: 'accompaniment' },
        });
        const link = wrapper.find('[data-test="request-experimental-access"]');

        expect(link.attributes('href')).toBe(
            '/areas-experimentais/educacao-especial',
        );
        expect(link.text()).toBe('Pedir acesso experimental');
    });

    it('aceita outro texto', () => {
        const wrapper = mount(RequestAccessButton, {
            props: { area: 'accompaniment', label: 'Experimentar' },
        });

        expect(wrapper.text()).toBe('Experimentar');
    });

    it('uma área sem ecrã de pedido não mostra botão', () => {
        const wrapper = mount(RequestAccessButton, {
            props: { area: 'desconhecida' },
        });

        expect(wrapper.find('a').exists()).toBe(false);
    });
});
