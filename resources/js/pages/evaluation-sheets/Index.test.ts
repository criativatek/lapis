import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

const mocks = vi.hoisted(() => ({ modules: [] as string[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    usePage: () => ({ props: { modules: mocks.modules } }),
}));

describe('evaluation-sheets/Index — o vazio diz o passo seguinte', () => {
    it('sem turmas, explica a pauta e oferece criar a primeira turma', () => {
        mocks.modules.splice(0, mocks.modules.length, 'classes');

        const wrapper = mount(Index, { props: { classes: [] } });

        const empty = wrapper.get('[data-test="sheets-empty"]');
        expect(empty.text()).toContain('Ainda não tem turmas.');
        expect(empty.text()).toContain('a pauta aparece aqui');
        expect(empty.get('a[href="/classes/create"]').text()).toContain('Criar a primeira turma');
    });

    it('sem o módulo de turmas, explica mas não oferece a ação', () => {
        mocks.modules.splice(0);

        const wrapper = mount(Index, { props: { classes: [] } });

        expect(wrapper.get('[data-test="sheets-empty"]').text()).toContain('A pauta reúne');
        expect(wrapper.find('a[href="/classes/create"]').exists()).toBe(false);
    });
});
