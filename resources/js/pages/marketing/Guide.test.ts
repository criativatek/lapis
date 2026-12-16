import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Guide from './Guide.vue';
import guideSource from './Guide.vue?raw';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        props: { href: { type: [String, Object], default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h(
                    'a',
                    {
                        href:
                            typeof props.href === 'string'
                                ? props.href
                                : ((props.href as { url?: string }).url ?? ''),
                    },
                    slots.default?.(),
                ),
    }),
}));

function renderGuide(slug = 'calcular-classificacao-com-ponderacoes') {
    return mount(Guide, {
        props: { slug, seoTitle: 'Guia', contactEmail: null },
        global: {
            stubs: {
                MarketingShell: {
                    template: '<main><slot /></main>',
                },
            },
        },
    });
}

describe('Guide page', () => {
    it('renders one H1, tables and internal links', () => {
        const wrapper = renderGuide();

        expect(wrapper.findAll('h1')).toHaveLength(1);
        expect(wrapper.find('h1').text()).toBe(
            'Como calcular uma classificação com critérios e ponderações',
        );
        expect(wrapper.findAll('table').length).toBeGreaterThan(0);
        expect(
            wrapper
                .find('a[href="/recursos/avaliacao-em-falta-nao-e-zero"]')
                .exists(),
        ).toBe(true);
        expect(
            wrapper.find('a[href="/funcionalidades/avaliacao"]').exists(),
        ).toBe(true);
    });

    it('does not use injected HTML', () => {
        expect(guideSource).not.toContain('v-html');
    });
});
