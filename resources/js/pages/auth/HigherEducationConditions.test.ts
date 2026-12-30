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
    // Fora de uma sessão de suporte técnico (`impersonating` ausente).
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post }),
}));

describe('HigherEducationConditions', () => {
    it('só avança com a única caixa, e uma versão nova desmarca-a', async () => {
        const wrapper = mount(HigherEducationConditions, {
            props: {
                conditions: {
                    mode: 'synthetic',
                    version: 'versao-ensaio',
                    items: [{ title: 'É experimental.', body: 'Ensaio.' }],
                    acceptance: 'Li e aceito.',
                },
                twoFactorRequired: false,
                acceptedOn: null,
            },
        });
        const button = wrapper.find('[data-test="accept-higher-conditions"]');

        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1);
        expect(button.attributes('disabled')).toBeDefined();
        await wrapper.find('[data-test="accept-conditions"]').setValue(true);
        expect(button.attributes('disabled')).toBeUndefined();

        await wrapper.setProps({
            conditions: {
                mode: 'synthetic',
                version: 'versao-seguinte',
                items: [],
                acceptance: 'Li e aceito.',
            },
        });
        expect(
            wrapper
                .find('[data-test="accept-higher-conditions"]')
                .attributes('disabled'),
        ).toBeDefined();

        await wrapper.find('form').trigger('submit');
        expect(post).toHaveBeenCalledWith('/superior/condicoes');
    });

    it('sem a autenticação em dois passos só explica como ativar, sem caixa', () => {
        const wrapper = mount(HigherEducationConditions, {
            props: {
                conditions: {
                    mode: 'real_data',
                    version: 'v',
                    items: [],
                    acceptance: 'Li e aceito.',
                },
                twoFactorRequired: true,
                acceptedOn: null,
            },
        });

        expect(wrapper.find('[data-test="two-factor-required"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
    });

    it('uma conta só de consulta lê, sem caixa', () => {
        const wrapper = mount(HigherEducationConditions, {
            props: {
                conditions: {
                    mode: 'synthetic',
                    version: 'v',
                    items: [],
                    acceptance: 'Li e aceito.',
                },
                twoFactorRequired: false,
                acceptedOn: null,
                readOnly: true,
            },
        });

        expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Voltar ao ensino superior');
    });
});
