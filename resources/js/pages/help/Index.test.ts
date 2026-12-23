import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import HelpIndex from './Index.vue';

const mocks = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: { get: vi.fn() },
    usePage: () => ({ props: mocks.props }),
}));

vi.mock('@/routes/help', () => ({
    search: () => ({ url: '/help/search' }),
    show: (id: string) => ({ url: `/help/${id}` }),
}));

vi.mock('@/components/ai/HelpAssistantPanel.vue', () => ({
    default: defineComponent({
        setup: () => () => h('div', { 'data-testid': 'help-assistant' }),
    }),
}));

function page(higherEducation?: { active: boolean; href: string }) {
    mocks.props = higherEducation ? { higherEducation } : {};

    return mount(HelpIndex, {
        props: { categories: [], ai: { available: true, reason: null } },
    });
}

describe('Centro de Ajuda e o assistente de IA', () => {
    it('na escola o assistente aparece como sempre', () => {
        expect(page().find('[data-testid="help-assistant"]').exists()).toBe(
            true,
        );
        expect(
            page({ active: false, href: '/superior' })
                .find('[data-testid="help-assistant"]')
                .exists(),
        ).toBe(true);
    });

    it('no contexto do ensino superior a ajuda é só os artigos, sem o assistente', () => {
        expect(
            page({ active: true, href: '/superior' })
                .find('[data-testid="help-assistant"]')
                .exists(),
        ).toBe(false);
    });
});

describe('Centro de Ajuda — pesquisa e vazio', () => {
    const ai = { available: false, reason: null };

    function mountWith(categories: unknown[]) {
        mocks.props = {};

        return mount(HelpIndex, { props: { categories, ai } as never });
    }

    it('a caixa de pesquisa tem um nome acessível', () => {
        expect(mountWith([]).get('input[type="search"]').attributes('aria-label')).toBe('Pesquisar na ajuda');
    });

    it('sem artigos, oferece o suporte como passo seguinte', () => {
        const empty = mountWith([]).get('[data-test="help-empty"]');

        expect(empty.text()).toContain('Ainda não há artigos de ajuda.');
        expect(empty.get('a[href="/support/novo"]').text()).toBe('Pedir ajuda ao suporte');
    });

    it('com artigos, lista-os sem o vazio', () => {
        const wrapper = mountWith([{ category: 'Primeiros passos', articles: [{ id: 'turmas', title: 'Criar turmas', summary: 'Resumo.' }] }]);

        expect(wrapper.find('[data-test="help-empty"]').exists()).toBe(false);
        expect(wrapper.get('a[href="/help/turmas"]').text()).toContain('Criar turmas');
    });
});
