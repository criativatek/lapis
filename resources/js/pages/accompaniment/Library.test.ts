import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { PedagogicalResourceRow } from '@/lib/pedagogicalResources';
import Library from './Library.vue';
import type { Props } from './Library.vue';

const visits = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: {
        get: (url: string, data: Record<string, unknown>) => visits.push({ method: 'get', url, data }),
        post: (url: string, data: Record<string, unknown>) => visits.push({ method: 'post', url, data }),
        put: (url: string, data: Record<string, unknown>) => visits.push({ method: 'put', url, data }),
    },
    usePage: () => ({ props: { errors: {}, impersonating: false } }),
}));

function row(ulid: string, title: string, extra: Partial<PedagogicalResourceRow> = {}): PedagogicalResourceRow {
    return {
        ulid,
        kind: 'strategy',
        kind_label: 'Estratégia',
        title,
        description: null,
        url: null,
        source: null,
        licence_note: null,
        areas: [],
        tags: [],
        favourite: false,
        shared: false,
        archived: false,
        own: true,
        author: 'Docente Fictício',
        ...extra,
    };
}

function mountPage(overrides: Partial<Props> = {}) {
    return mount(Library, {
        props: {
            view: 'mine',
            library: {
                rows: [
                    row('fav', 'Pictogramas da rotina', {
                        favourite: true,
                        kind: 'material',
                        kind_label: 'Material',
                        url: 'https://www.exemplo.test/pictogramas',
                        source: 'Exemplo Editora',
                        licence_note: 'CC BY-SA 4.0',
                        areas: [{ value: 'autonomy', label: 'Autonomia' }],
                        tags: [{ facet: 'free', facet_label: 'Etiqueta', value: 'DUA' }],
                        shared: true,
                    }),
                    row('b', 'Bingo das sílabas', { url: 'javascript:alert(1)' }),
                ],
                archived: [row('old', 'Jogo antigo', { archived: true })],
                truncated: false,
                tag_options: [{ value: 'free:DUA', label: 'Etiqueta: DUA' }],
                total: 2,
            },
            filters: { q: '', kind: null, area: null, tag: null, favourites: false },
            options: { kinds: [{ value: 'material', label: 'Material' }], areas: [{ value: 'autonomy', label: 'Autonomia' }] },
            canShare: true,
            area: { organization: false },
            ...overrides,
        },
    });
}

describe('accompaniment/Library', () => {
    beforeEach(() => {
        visits.length = 0;
    });

    it('lives in the Biblioteca, beside the diary tags, and shows the school section only in an institution', () => {
        const wrapper = mountPage();

        expect(wrapper.find('[data-testid="accompaniment-tabs"] [aria-current="page"]').text()).toBe('Biblioteca');
        expect(wrapper.findAll('[data-testid="library-tabs"] a').map((link) => link.text())).toEqual([
            'Recursos e estratégias',
            'Partilhados na escola',
            'Etiquetas do diário',
        ]);
        expect(mountPage({ canShare: false }).findAll('[data-testid="library-tabs"] a').map((link) => link.text())).toEqual([
            'Recursos e estratégias',
            'Etiquetas do diário',
        ]);
    });

    it('opens external links safely, and never makes a link of something that is not http(s)', () => {
        const wrapper = mountPage();
        const links = wrapper.findAll('[data-testid="resource-link"]');

        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('https://www.exemplo.test/pictogramas');
        expect(links[0].attributes('rel')).toBe('noopener noreferrer');
        expect(links[0].attributes('target')).toBe('_blank');
        expect(links[0].text()).toContain('exemplo.test');
        expect(wrapper.text()).toContain('Fonte: Exemplo Editora');
        expect(wrapper.text()).toContain('Licença: CC BY-SA 4.0');
        expect(wrapper.find('[data-testid="resource-shared-badge"]').text()).toContain('Partilhado com a escola');
    });

    it('filters by kind and favourites, and searches on submit', async () => {
        const wrapper = mountPage();

        await wrapper.find('[data-testid="resource-kind-filter"]').setValue('material');
        await wrapper.find('[data-testid="resource-kind-filter"]').trigger('change');
        expect(visits.at(-1)).toEqual({ method: 'get', url: '/acompanhamento/biblioteca', data: { tipo: 'material' } });

        await wrapper.find('[data-testid="resource-favourites-only"]').trigger('click');
        expect(visits.at(-1)?.data).toEqual({ tipo: 'material', favoritos: 1 });

        await wrapper.find('[data-testid="resource-q"]').setValue('  sílabas ');
        await wrapper.find('[data-testid="resource-filters"]').trigger('submit');
        expect(visits.at(-1)?.data).toEqual({ q: 'sílabas', tipo: 'material', favoritos: 1 });
    });

    it('marks a favourite, shares with the school and archives an own resource', async () => {
        const wrapper = mountPage();

        await wrapper.findAll('[data-testid="resource-favourite"]')[1].trigger('click');
        await wrapper.findAll('[data-testid="resource-share"]')[0].trigger('click');
        await wrapper.findAll('[data-testid="resource-archive"]')[1].trigger('click');

        expect(visits).toEqual([
            { method: 'put', url: '/acompanhamento/biblioteca/b/favorito', data: { favourite: true } },
            { method: 'put', url: '/acompanhamento/biblioteca/fav/partilha', data: { shared: false } },
            { method: 'post', url: '/acompanhamento/biblioteca/b/arquivar', data: {} },
        ]);
        expect(wrapper.find('[data-testid="resource-archived"]').text()).toContain('Arquivados (1)');
    });

    it('shows a colleague’s shared resource read-only, with the author’s name', () => {
        const wrapper = mountPage({
            view: 'shared',
            library: {
                rows: [row('c', 'Guião da colega', { own: false, author: 'Colega Fictícia', shared: true })],
                archived: [],
                truncated: false,
                tag_options: [],
                total: 1,
            },
        });

        expect(wrapper.text()).toContain('Partilhado por Colega Fictícia');
        expect(wrapper.find('[data-testid="resource-share"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="resource-archive"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Editar');
        expect(wrapper.find('[data-testid="resource-favourite"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="resource-new"]').exists()).toBe(false);
    });

    it('keeps every action at least 44 px tall', () => {
        const wrapper = mountPage();

        for (const button of wrapper.findAll('button')) {
            expect(button.classes().join(' ')).toMatch(/min-h-11/);
        }
    });
});
