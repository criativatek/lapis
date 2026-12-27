// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import HigherEducationConditions from './HigherEducationConditions.vue';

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

describe('HigherEducationConditions', () => {
    it('só avança com a única caixa, e explica a autenticação em dois passos', async () => {
        const wrapper = mount(HigherEducationConditions, {
            props: {
                conditions: {
                    mode: 'synthetic',
                    version: 'versao-ensaio',
                    items: [{ title: 'É experimental.', body: 'Ensaio.' }],
                    acceptance: 'Li e aceito.',
                },
                twoFactorRequired: true,
            },
        });
        const button = wrapper.find('[data-test="accept-higher-conditions"]');

        expect(wrapper.find('[data-test="two-factor-required"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1);
        expect(button.attributes('disabled')).toBeDefined();
        await wrapper.find('[data-test="accept-conditions"]').setValue(true);
        expect(button.attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');
        expect(post).toHaveBeenCalledWith('/superior/condicoes');
    });
});
