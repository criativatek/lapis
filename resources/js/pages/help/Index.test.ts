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
