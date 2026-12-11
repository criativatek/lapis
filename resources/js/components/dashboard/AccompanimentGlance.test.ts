import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AccompanimentGlance from './AccompanimentGlance.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { href: props.href, class: attrs.class }, slots.default?.()),
        }),
    };
});

describe('AccompanimentGlance', () => {
    it('is one discreet line that leads to the overview and repeats no list', () => {
        const wrapper = mount(AccompanimentGlance, { props: { glance: { has_work: true, today: 2, pending: 3, href: '/acompanhamento' } } });

        expect(wrapper.text()).toBe('Educação Especial e Inclusão: 2 apoios hoje · 3 por registar');
        expect(wrapper.find('a').attributes('href')).toBe('/acompanhamento');
        expect(wrapper.find('a').classes()).toContain('min-h-11');
        expect(wrapper.findAll('li')).toHaveLength(0);
    });

    it('says «1 apoio» in the singular', () => {
        const wrapper = mount(AccompanimentGlance, { props: { glance: { has_work: true, today: 1, pending: 0, href: '/acompanhamento' } } });

        expect(wrapper.text()).toBe('Educação Especial e Inclusão: 1 apoio hoje · 0 por registar');
    });

    it('does not exist without the module or without anything to follow', () => {
        expect(mount(AccompanimentGlance, { props: { glance: undefined } }).find('[data-testid="accompaniment-glance"]').exists()).toBe(false);
        expect(mount(AccompanimentGlance, { props: { glance: null } }).find('[data-testid="accompaniment-glance"]').exists()).toBe(false);
        expect(mount(AccompanimentGlance, { props: { glance: { has_work: false, today: 0, pending: 0, href: '/acompanhamento' } } }).find('[data-testid="accompaniment-glance"]').exists()).toBe(false);
    });
});
