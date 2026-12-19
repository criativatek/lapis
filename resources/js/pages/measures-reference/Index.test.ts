import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';
import type { Props } from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        legalFramework: {
            code: 'pt-dl-54-2018',
            title: 'Decreto-Lei n.º 54/2018',
            legal_reference: 'DL 54/2018',
            wording: 'DL 54/2018, na redação do DL 62/2023',
            status: 'active',
            valid_from: '2018-07-11',
            valid_until: '2026-12-31',
            sources: [
                {
                    label: 'Texto consolidado',
                    url: 'https://fonte.example/consolidado',
                },
            ],
        },
        upcomingFramework: {
            title: 'Decreto-Lei n.º 208/2026',
            wording: 'DL 54/2018, na redação do DL 208/2026',
            valid_from: '2027-01-01',
            sources: [
                {
                    label: 'Texto consolidado',
                    url: 'https://fonte.example/consolidado',
                },
                {
                    label: 'Diploma de alteração',
                    url: 'https://fonte.example/alteracao',
                },
            ],
        },
        levels: [
            {
                value: 'universal',
                label: 'Universais',
                group: 'universal',
                group_label: 'Medidas universais — artigo 8.º',
                measures: [
                    {
                        value: 'a',
                        label: 'Diferenciação pedagógica',
                        article: '8.º',
                        citation: 'artigo 8.º, n.º 2, alínea a)',
                        short_citation: 'art. 8.º, n.º 2, al. a)',
                        designation: 'A diferenciação pedagógica',
                        description: 'Adequar estratégias e ritmos.',
                    },
                ],
            },
            {
                value: 'selective',
                label: 'Seletivas',
                group: 'selective',
                group_label: 'Medidas seletivas — artigo 9.º',
                measures: [
                    {
                        value: 'b',
                        label: 'Apoio tutorial',
                        article: '9.º',
                        citation: 'artigo 9.º, n.º 2, alínea e)',
                        short_citation: 'art. 9.º, n.º 2, al. e)',
                        designation: 'O apoio tutorial',
                        description: 'Acompanhamento por um professor tutor.',
                    },
                ],
            },
            {
                value: 'additional',
                label: 'Adicionais',
                group: 'additional',
                group_label: 'Medidas adicionais — artigo 10.º',
                measures: [
                    {
                        value: 'c',
                        label: 'Adaptações curriculares significativas',
                        article: '10.º',
                        citation: 'artigo 10.º, n.º 4, alínea b)',
                        short_citation: 'art. 10.º, n.º 4, al. b)',
                        designation:
                            'As adaptações curriculares significativas',
                        description: null,
                    },
                ],
            },
        ],
        adaptations: [
            {
                value: 'extra_time',
                label: 'Tempo suplementar',
                group: 'assessment',
                group_label:
                    'Adaptações ao processo de avaliação — artigo 28.º',
                citation: 'artigo 28.º, n.º 2, alínea e)',
                short_citation: 'art. 28.º, n.º 2, al. e)',
                designation: 'Tempo suplementar',
                description: 'Mais tempo para realizar a prova.',
                list_label: 'Avaliação interna e externa (n.º 2)',
            },
            {
                value: 'test_reading',
                label: 'Leitura da prova',
                group: 'other',
                group_label: 'Outras acomodações e estratégias pedagógicas',
                citation: null,
                short_citation: null,
                designation: null,
                description: null,
                list_label: null,
            },
        ],
        practiceGuide: {
            title: 'Guia de Apoio à Prática',
            publisher: 'DGE',
            document_url: 'https://guia.example/documento',
            page_url: 'https://guia.example/pagina',
        },
        ...overrides,
    };
}

describe('measures-reference/Index', () => {
    it('says it is a consultation and offers nothing to record or apply', () => {
        const wrapper = mount(Index, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe(
            'Consultar medidas e adaptações',
        );
        expect(
            wrapper.find('[data-testid="reference-notice"]').text(),
        ).toContain('Nada fica registado');
        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Registar');
    });

    it('renders the three level boxes and the adaptations box, with references and expandable descriptions', async () => {
        const wrapper = mount(Index, { props: props() });

        for (const level of ['universal', 'selective', 'additional']) {
            expect(
                wrapper
                    .find(`[data-testid="reference-level-${level}"]`)
                    .exists(),
            ).toBe(true);
        }

        expect(
            wrapper.find('[data-testid="reference-level-selective"]').text(),
        ).toContain('art. 9.º, n.º 2, al. e)');
        expect(
            wrapper.find('[data-testid="reference-level-universal"]').text(),
        ).toContain('Diferenciação pedagógica');
        expect(
            wrapper.find('[data-testid="reference-level-universal"]').text(),
        ).toContain('(1)');
        expect(
            wrapper.find('[data-testid="reference-level-universal"]').text(),
        ).not.toContain('Adequar estratégias e ritmos.');
        expect(
            wrapper.find('.lg\\:grid-cols-3').findAll('section'),
        ).toHaveLength(3);
        expect(
            wrapper.find('[data-testid="reference-adaptations"]').text(),
        ).toContain('Avaliação interna e externa (n.º 2)');
        expect(
            wrapper.find('[data-testid="reference-adaptations"]').text(),
        ).toContain('art. 28.º, n.º 2, al. e)');
        expect(
            wrapper
                .find('[data-testid="reference-adaptations"]')
                .element.parentElement?.querySelector('.lg\\:grid-cols-3')
                ?.contains(
                    wrapper.find('[data-testid="reference-adaptations"]')
                        .element,
                ),
        ).toBe(false);
        expect(wrapper.findAll('[data-testid="reference-item"]')).toHaveLength(
            4,
        );
    });

    it('collapses each box by default below lg, opens it from its header and keeps it visible on lg', async () => {
        const wrapper = mount(Index, { props: props() });
        const toggles = wrapper.findAll('[data-testid="reference-box-toggle"]');
        const contents = wrapper.findAll(
            '[data-testid="reference-box-content"]',
        );

        expect(toggles).toHaveLength(4);
        expect(contents).toHaveLength(4);

        for (const toggle of toggles) {
            expect(toggle.attributes('aria-expanded')).toBe('false');
            expect(toggle.classes()).toContain('min-h-11');
        }

        for (const content of contents) {
            expect(content.classes()).toContain('hidden');
            expect(
                content.classes().some((name) => name.startsWith('lg:')),
            ).toBe(true);
        }

        await toggles[0].trigger('click');
        expect(toggles[0].attributes('aria-expanded')).toBe('true');
        expect(
            wrapper
                .findAll('[data-testid="reference-box-content"]')[0]
                .classes(),
        ).not.toContain('hidden');
        expect(toggles[1].attributes('aria-expanded')).toBe('false');
        expect(toggles[0].attributes('aria-controls')).toBe(
            contents[0].attributes('id'),
        );

        await toggles[0].trigger('click');
        expect(toggles[0].attributes('aria-expanded')).toBe('false');
    });

    it('opens the boxes with results while searching, and with Expandir tudo', async () => {
        const wrapper = mount(Index, { props: props() });

        await wrapper.find('#reference-search').setValue('tutor');
        const toggles = wrapper.findAll('[data-testid="reference-box-toggle"]');
        expect(toggles).toHaveLength(1);
        expect(toggles[0].attributes('aria-expanded')).toBe('true');
        expect(
            wrapper.find('[data-testid="reference-box-content"]').classes(),
        ).not.toContain('hidden');

        await wrapper.find('#reference-search').setValue('');
        await wrapper
            .find('[data-testid="reference-toggle-all"]')
            .trigger('click');

        for (const toggle of wrapper.findAll(
            '[data-testid="reference-box-toggle"]',
        )) {
            expect(toggle.attributes('aria-expanded')).toBe('true');
        }

        await wrapper
            .find('[data-testid="reference-toggle-all"]')
            .trigger('click');

        for (const toggle of wrapper.findAll(
            '[data-testid="reference-box-toggle"]',
        )) {
            expect(toggle.attributes('aria-expanded')).toBe('false');
        }
    });

    it('keeps descriptions collapsed by default and expands them one by one', async () => {
        const wrapper = mount(Index, { props: props() });

        expect(wrapper.text()).not.toContain(
            'Mais tempo para realizar a prova.',
        );

        const toggle = wrapper.find(
            '[data-testid="reference-adaptations"] button[aria-controls^="desc-"]',
        );
        expect(toggle.attributes('aria-expanded')).toBe('false');
        await toggle.trigger('click');
        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(
            wrapper.find('[data-testid="reference-adaptations"]').text(),
        ).toContain('Mais tempo para realizar a prova.');

        await toggle.trigger('click');
        expect(wrapper.text()).not.toContain(
            'Mais tempo para realizar a prova.',
        );
    });

    it('expands and collapses everything at once', async () => {
        const wrapper = mount(Index, { props: props() });
        const all = wrapper.find('[data-testid="reference-toggle-all"]');

        expect(all.text()).toBe('Expandir tudo');
        await all.trigger('click');
        expect(wrapper.text()).toContain('Adequar estratégias e ritmos.');
        expect(wrapper.text()).toContain(
            'Acompanhamento por um professor tutor.',
        );
        expect(wrapper.text()).toContain('Mais tempo para realizar a prova.');
        expect(all.text()).toBe('Recolher tudo');

        await all.trigger('click');
        expect(wrapper.text()).not.toContain('Adequar estratégias e ritmos.');
    });

    it('shows matching items expanded while a search is active', async () => {
        const wrapper = mount(Index, { props: props() });

        await wrapper.find('#reference-search').setValue('tutor');
        expect(wrapper.text()).toContain(
            'Acompanhamento por um professor tutor.',
        );
        expect(
            wrapper.find('[data-testid="reference-toggle-all"]').exists(),
        ).toBe(false);

        await wrapper.find('#reference-search').setValue('');
        expect(wrapper.text()).not.toContain(
            'Acompanhamento por um professor tutor.',
        );
    });

    it('keeps the practical options out of the list, the search and the count, with a note', async () => {
        const wrapper = mount(Index, { props: props() });

        expect(
            wrapper.find('[data-testid="reference-practical"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain('Leitura da prova');
        expect(wrapper.find('[data-testid="reference-count"]').text()).toBe(
            '4 resultados',
        );
        expect(
            wrapper.find('[data-testid="reference-practical-note"]').text(),
        ).toContain('continuam disponíveis ao registar adaptações');

        await wrapper.find('#reference-search').setValue('leitura da prova');
        expect(wrapper.find('[data-testid="reference-none"]').exists()).toBe(
            true,
        );
    });

    it('links the practice guide and its page in a new tab, only when provided', () => {
        const wrapper = mount(Index, { props: props() });
        const links = wrapper.findAll(
            '[data-testid="reference-practice-guide"] a',
        );

        expect(links.map((link) => link.attributes('href'))).toEqual([
            'https://guia.example/documento',
            'https://guia.example/pagina',
        ]);
        expect(links[0].text()).toContain('Guia de Apoio à Prática — DGE');
        expect(links[1].text()).toContain(
            'página do guia (versões mais recentes)',
        );

        for (const link of links) {
            expect(link.attributes('target')).toBe('_blank');
            expect(link.attributes('rel')).toContain('noopener');
        }

        expect(
            mount(Index, { props: props({ practiceGuide: null }) })
                .find('[data-testid="reference-practice-guide"]')
                .exists(),
        ).toBe(false);
    });

    it('names the regime in force and the one that comes next', () => {
        const wrapper = mount(Index, { props: props() });

        expect(
            wrapper.find('[data-testid="reference-framework"]').text(),
        ).toContain('desde 11/07/2018 até 31/12/2026');
        expect(
            wrapper.find('[data-testid="reference-upcoming"]').text(),
        ).toContain('A partir de 01/01/2027');
    });

    it('filters on the client by name, description and reference, ignoring accents and case', async () => {
        const wrapper = mount(Index, { props: props() });
        const input = wrapper.find('#reference-search');

        await input.setValue('TUTORIAL');
        expect(wrapper.findAll('[data-testid="reference-item"]')).toHaveLength(
            1,
        );
        expect(
            wrapper.find('[data-testid="reference-level-universal"]').exists(),
        ).toBe(false);

        await input.setValue('art. 28');
        expect(wrapper.findAll('[data-testid="reference-item"]')).toHaveLength(
            1,
        );
        expect(
            wrapper.find('[data-testid="reference-adaptations"]').exists(),
        ).toBe(true);

        await input.setValue('curriculares');
        expect(
            wrapper.find('[data-testid="reference-level-additional"]').exists(),
        ).toBe(true);
        expect(wrapper.find('[data-testid="reference-count"]').text()).toBe(
            '1 resultado',
        );

        await input.setValue('nada disto existe');
        expect(wrapper.find('[data-testid="reference-none"]').exists()).toBe(
            true,
        );
    });

    it('says so when the organization has no legal framework', () => {
        const wrapper = mount(Index, {
            props: props({
                legalFramework: null,
                upcomingFramework: null,
                levels: [],
                adaptations: [],
                practiceGuide: null,
            }),
        });

        expect(wrapper.text()).toContain('Ainda não há um referencial legal');
        expect(wrapper.find('#reference-search').exists()).toBe(false);
    });
    it('links the official legislation once each, opening in a new tab', () => {
        const wrapper = mount(Index, { props: props() });
        const links = wrapper.findAll('[data-testid="reference-sources"] a');

        expect(links.map((link) => link.attributes('href'))).toEqual([
            'https://fonte.example/consolidado',
            'https://fonte.example/alteracao',
        ]);
        expect(links[0].attributes('target')).toBe('_blank');
        expect(links[0].attributes('rel')).toContain('noopener');
    });
});
