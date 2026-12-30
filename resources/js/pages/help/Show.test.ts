import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Show from './Show.vue';

const pageProps: { modules: string[]; demoClassEnabled?: true; higherEducation?: { active: boolean } } = { modules: [] };

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots }) =>
                () =>
                    h('a', { href: props.href }, slots.default?.()),
        }),
        usePage: () => ({ props: pageProps, url: '/help/demo.class' }),
    };
});

function show(demoEntry: boolean) {
    const article = { id: 'demo.class', title: 'T', summary: 'S', category: 'Começar', content: ['p'], keywords: [], related: [], contexts: [], order: 1, plan_note: null, demo_entry: demoEntry };

    return mount(Show, { props: { article, related: [] } });
}

describe('help/Show — abrir a turma de demonstração', () => {
    beforeEach(() => {
        pageProps.modules = ['classes'];
        pageProps.demoClassEnabled = true;
        delete pageProps.higherEducation;
    });

    it('mostra a ligação no artigo que a pede, com a chave ligada e o módulo de turmas', () => {
        const link = show(true).get('[data-testid="help-open-demo"]');

        expect(link.text()).toBe('Abrir a turma de demonstração');
        expect(link.attributes('href')).toBe('/demonstracao/pauta');
    });

    it('não a mostra noutros artigos, com a chave desligada, sem o módulo ou no ensino superior', () => {
        expect(show(false).find('[data-testid="help-open-demo"]').exists()).toBe(false);

        delete pageProps.demoClassEnabled;
        expect(show(true).find('[data-testid="help-open-demo"]').exists()).toBe(false);

        pageProps.demoClassEnabled = true;
        pageProps.modules = [];
        expect(show(true).find('[data-testid="help-open-demo"]').exists()).toBe(false);

        pageProps.modules = ['classes'];
        pageProps.higherEducation = { active: true };
        expect(show(true).find('[data-testid="help-open-demo"]').exists()).toBe(false);
    });
});

describe('help/Show — ação direta do artigo', () => {
    const base = { id: 'accompaniment.experimentation', title: 'T', summary: 'S', category: 'Acompanhamento', content: ['p'], keywords: [], related: [], contexts: [], order: 5, plan_note: null, demo_entry: false };

    it('mostra o botão só quando o artigo traz a ação', () => {
        const article = { ...base, action: { label: 'Pedir acesso experimental', href: '/areas-experimentais/educacao-especial' } };
        const button = mount(Show, { props: { article, related: [] } }).get('[data-testid="help-article-action"]');

        expect(button.text()).toBe('Pedir acesso experimental');
        expect(button.attributes('href')).toBe('/areas-experimentais/educacao-especial');
        expect(button.classes()).toContain('min-h-11');

        expect(mount(Show, { props: { article: base, related: [] } }).find('[data-testid="help-article-action"]').exists()).toBe(false);
    });
});
