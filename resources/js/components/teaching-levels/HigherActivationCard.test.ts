// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import HigherActivationCard from './HigherActivationCard.vue';

const props = vi.hoisted(() => ({ current: {} as Record<string, unknown> }));
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: props.current }),
    Link: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
}));

describe('HigherActivationCard', () => {
    beforeEach(() => {
        window.localStorage.clear();
        props.current = {
            auth: { user: { id: 7 } },
            teachingLevels: {
                preference: 'higher',
                activationAvailable: true,
            },
        };
    });

    it('não existe sem a disponibilização ligada', async () => {
        props.current = { auth: { user: { id: 7 } } };
        const wrapper = mount(HigherActivationCard);
        await flushPromises();

        expect(wrapper.text()).toBe('');
    });

    it('a quem só leciona no superior diz que não precisa de um ano da escola, e dispensa-se', async () => {
        const wrapper = mount(HigherActivationCard);
        await flushPromises();
        expect(wrapper.text()).toContain('não precisa de criar um ano letivo');

        await wrapper
            .find('[data-test="dismiss-higher-activation"]')
            .trigger('click');
        expect(wrapper.text()).toBe('');

        const again = mount(HigherActivationCard);
        await flushPromises();
        expect(again.text()).toBe('');
    });
});
