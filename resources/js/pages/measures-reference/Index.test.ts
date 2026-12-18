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
            sources: [{ label: 'Texto consolidado', url: 'https://fonte.example/consolidado' }],
        },
        upcomingFramework: {
            title: 'Decreto-Lei n.º 208/2026',
            wording: 'DL 54/2018, na redação do DL 208/2026',
            valid_from: '2027-01-01',
            sources: [
                { label: 'Texto consolidado', url: 'https://fonte.example/consolidado' },
                { label: 'Diploma de alteração', url: 'https://fonte.example/alteracao' },
            ],
        },
        levels: [
            {
                value: 'universal',
                label: 'Universais',
                group: 'universal',
                group_label: 'Medidas universais — artigo 8.º',
                measures: [
                    { value: 'a', label: 'Diferenciação pedagógica', article: '8.º', citation: 'artigo 8.º, n.º 2, alínea a)', short_citation: 'art. 8.º, n.º 2, al. a)', designation: 'A diferenciação pedagógica', description: 'Adequar estratégias e ritmos.' },
                ],
            },
            {
                value: 'selective',
                label: 'Seletivas',
                group: 'selective',
                group_label: 'Medidas seletivas — artigo 9.º',
                measures: [
                    { value: 'b', label: 'Apoio tutorial', article: '9.º', citation: 'artigo 9.º, n.º 2, alínea e)', short_citation: 'art. 9.º, n.º 2, al. e)', designation: 'O apoio tutorial', description: 'Acompanhamento por um professor tutor.' },
                ],
            },
            {
                value: 'additional',
                label: 'Adicionais',
                group: 'additional',
                group_label: 'Medidas adicionais — artigo 10.º',
                measures: [
                    { value: 'c', label: 'Adaptações curriculares significativas', article: '10.º', citation: 'artigo 10.º, n.º 4, alínea b)', short_citation: 'art. 10.º, n.º 4, al. b)', designation: 'As adaptações curriculares significativas', description: null },
                ],
            },
        ],
        adaptations: [
            { value: 'extra_time', label: 'Tempo suplementar', group: 'assessment', group_label: 'Adaptações ao processo de avaliação — artigo 28.º', citation: 'artigo 28.º, n.º 2, alínea e)', short_citation: 'art. 28.º, n.º 2, al. e)', designation: 'Tempo suplementar', description: 'Mais tempo para realizar a prova.', list_label: 'Avaliação interna e externa (n.º 2)' },
            { value: 'test_reading', label: 'Leitura da prova', group: 'other', group_label: 'Outras acomodações e estratégias pedagógicas', citation: null, short_citation: null, designation: null, description: null, list_label: null },
        ],
        ...overrides,
    };
}

describe('measures-reference/Index', () => {
    it('says it is a consultation and offers nothing to record or apply', () => {
        const wrapper = mount(Index, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe('Consultar medidas e adaptações');
        expect(wrapper.find('[data-testid="reference-notice"]').text()).toContain('Nada fica registado');
        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Registar');
    });

    it('renders the three levels, the assessment adaptations and the practical options, with references and descriptions', () => {
        const wrapper = mount(Index, { props: props() });

        for (const level of ['universal', 'selective', 'additional']) {
            expect(wrapper.find(`[data-testid="reference-level-${level}"]`).exists()).toBe(true);
        }

        expect(wrapper.find('[data-testid="reference-level-selective"]').text()).toContain('art. 9.º, n.º 2, al. e)');
        expect(wrapper.find('[data-testid="reference-level-universal"]').text()).toContain('Adequar estratégias e ritmos.');
        expect(wrapper.find('[data-testid="reference-adaptations"]').text()).toContain('Avaliação interna e externa (n.º 2)');
        expect(wrapper.find('[data-testid="reference-adaptations"]').text()).toContain('art. 28.º, n.º 2, al. e)');
        expect(wrapper.find('[data-testid="reference-practical"]').text()).toContain('Leitura da prova');
        expect(wrapper.findAll('[data-testid="reference-item"]')).toHaveLength(5);
    });

    it('names the regime in force and the one that comes next', () => {
        const wrapper = mount(Index, { props: props() });

        expect(wrapper.find('[data-testid="reference-framework"]').text()).toContain('desde 11/07/2018 até 31/12/2026');
        expect(wrapper.find('[data-testid="reference-upcoming"]').text()).toContain('A partir de 01/01/2027');
    });

    it('filters on the client by name, description and reference, ignoring accents and case', async () => {
        const wrapper = mount(Index, { props: props() });
        const input = wrapper.find('#reference-search');

        await input.setValue('TUTORIAL');
        expect(wrapper.findAll('[data-testid="reference-item"]')).toHaveLength(1);
        expect(wrapper.find('[data-testid="reference-level-universal"]').exists()).toBe(false);

        await input.setValue('art. 28');
        expect(wrapper.findAll('[data-testid="reference-item"]')).toHaveLength(1);
        expect(wrapper.find('[data-testid="reference-adaptations"]').exists()).toBe(true);

        await input.setValue('curriculares');
        expect(wrapper.find('[data-testid="reference-level-additional"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="reference-count"]').text()).toBe('1 resultado');

        await input.setValue('nada disto existe');
        expect(wrapper.find('[data-testid="reference-none"]').exists()).toBe(true);
    });

    it('says so when the organization has no legal framework', () => {
        const wrapper = mount(Index, { props: props({ legalFramework: null, upcomingFramework: null, levels: [], adaptations: [] }) });

        expect(wrapper.text()).toContain('Ainda não há um referencial legal');
        expect(wrapper.find('#reference-search').exists()).toBe(false);
    });
    it('links the official legislation once each, opening in a new tab', () => {
        const wrapper = mount(Index, { props: props() });
        const links = wrapper.findAll('[data-testid="reference-sources"] a');

        expect(links.map((link) => link.attributes('href'))).toEqual(['https://fonte.example/consolidado', 'https://fonte.example/alteracao']);
        expect(links[0].attributes('target')).toBe('_blank');
        expect(links[0].attributes('rel')).toContain('noopener');
    });
});
