import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: vi.fn() },
}));

vi.mock('@/routes/help', () => ({
    search: () => ({ url: '/help/search' }),
    show: (id: string) => ({ url: `/help/${id}` }),
}));

const stubs = { HelpAssistantPanel: true };
const ai = { available: false, reason: null };

describe('help/Index — pesquisa e vazio', () => {
    it('a caixa de pesquisa tem um nome acessível', () => {
        const wrapper = mount(Index, { props: { categories: [], ai }, global: { stubs } });

        expect(wrapper.get('input[type="search"]').attributes('aria-label')).toBe('Pesquisar na ajuda');
    });

    it('sem artigos, oferece o suporte como passo seguinte', () => {
        const wrapper = mount(Index, { props: { categories: [], ai }, global: { stubs } });

        const empty = wrapper.get('[data-test="help-empty"]');
        expect(empty.text()).toContain('Ainda não há artigos de ajuda.');
        expect(empty.get('a[href="/support/novo"]').text()).toBe('Pedir ajuda ao suporte');
    });

    it('com artigos, lista-os sem o vazio', () => {
        const wrapper = mount(Index, {
            props: { categories: [{ category: 'Primeiros passos', articles: [{ id: 'turmas', title: 'Criar turmas', summary: 'Resumo.' }] }], ai },
            global: { stubs },
        });

        expect(wrapper.find('[data-test="help-empty"]').exists()).toBe(false);
        expect(wrapper.get('a[href="/help/turmas"]').text()).toContain('Criar turmas');
    });
});
