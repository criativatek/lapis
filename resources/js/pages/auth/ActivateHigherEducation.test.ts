// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import ActivateHigherEducation from './ActivateHigherEducation.vue';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post }),
}));

describe('ActivateHigherEducation', () => {
    it('só deixa ativar depois de aceitar as condições', async () => {
        const wrapper = mount(ActivateHigherEducation, {
            props: {
                conditions: {
                    version: 'versao-ensaio',
                    items: [
                        {
                            title: 'Use apenas dados fictícios.',
                            body: 'Até 31/08/2027.',
                        },
                    ],
                    acceptance: 'Li e aceito.',
                },
            },
        });
        const button = wrapper.find('[data-test="activate-higher"]');

        expect(wrapper.text()).toContain('dados fictícios');
        expect(wrapper.text()).toContain('31/08/2027');
        expect(button.attributes('disabled')).toBeDefined();

        await wrapper.find('[data-test="accept-conditions"]').setValue(true);
        expect(button.attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');
        expect(post).toHaveBeenCalledWith('/ensino-superior/ativar');
    });
});
