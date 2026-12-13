import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { CatalogueType } from '@/lib/interventionPresentation';
import MeasurePicker from './MeasurePicker.vue';

/**
 * Contributo 3 (2026-12-13): o seletor nos cinco grupos, com a referência de cada
 * opção, a pesquisa por descrição ou referência e os atalhos das três adaptações
 * mais usadas. Tudo o que é jurídico vem no payload — aqui é fixture do servidor.
 */
function row(overrides: Partial<CatalogueType> & Pick<CatalogueType, 'value' | 'label'>): CatalogueType {
    return {
        kind: 'type',
        context: 'learning',
        context_label: 'Aprendizagem',
        requires_description: false,
        legal_mapping: null,
        family: 'pedagogical_strategy',
        family_label: 'Estratégia pedagógica',
        group: 'other',
        group_label: 'Outras acomodações e estratégias pedagógicas',
        group_order: 4,
        legal_label: null,
        short_citation: null,
        references: [],
        description: null,
        shortcut: null,
        ...overrides,
    };
}

const ref = (article: string, number: string, subparagraph: string) => ({
    article,
    number,
    subparagraph,
    short_citation: `art. ${article}.º, n.º ${number}, al. ${subparagraph})`,
});

const CATALOGUE: CatalogueType[] = [
    row({ value: 'writing_organization_support', label: 'Apoio à organização da escrita' }),
    row({
        value: 'extra_time',
        label: 'Tempo suplementar em situação de avaliação',
        family: 'evaluation_adaptation',
        group: 'assessment',
        group_label: 'Adaptações ao processo de avaliação — artigo 28.º',
        group_order: 3,
        legal_label: 'Tempo suplementar para realização da prova',
        short_citation: 'art. 28.º, n.º 2, al. e)',
        references: [ref('28', '2', 'e'), ref('28', '6', 'd')],
        description: 'Mais tempo para realizar a prova.',
        shortcut: 1,
    }),
    row({
        value: 'separate_room_assessment',
        label: 'Realização de prova em sala à parte',
        family: 'evaluation_adaptation',
        group: 'assessment',
        group_label: 'Adaptações ao processo de avaliação — artigo 28.º',
        group_order: 3,
        legal_label: 'Utilização de sala separada',
        short_citation: 'art. 28.º, n.º 2, al. h)',
        references: [ref('28', '2', 'h')],
        shortcut: 3,
    }),
    row({
        value: 'statement_reading',
        label: 'Leitura de enunciados em situação de avaliação',
        family: 'evaluation_adaptation',
        group: 'assessment',
        group_label: 'Adaptações ao processo de avaliação — artigo 28.º',
        group_order: 3,
        legal_label: 'Leitura de enunciados',
        short_citation: 'art. 28.º, n.º 2, al. g)',
        references: [ref('28', '2', 'g')],
        description: 'Os enunciados são lidos em voz alta ao aluno.',
        shortcut: 2,
    }),
    row({
        value: 'measure:subject_by_subject_year_attendance',
        kind: 'measure',
        label: 'Frequência do ano de escolaridade por disciplinas',
        family: 'support_measure',
        group: 'additional',
        group_label: 'Medidas adicionais — artigo 10.º',
        group_order: 2,
        legal_label: 'Frequência do ano de escolaridade por disciplinas',
        short_citation: 'art. 10.º, n.º 4, al. a)',
        references: [ref('10', '4', 'a')],
    }),
    row({
        value: 'tutorial_support',
        label: 'Apoio tutorial',
        family: 'support_measure',
        group: 'selective',
        group_label: 'Medidas seletivas — artigo 9.º',
        group_order: 1,
        legal_label: 'Apoio tutorial',
        short_citation: 'art. 9.º, n.º 2, al. e)',
        references: [ref('9', '2', 'e')],
    }),
    row({
        value: 'measure:curricular_enrichment',
        kind: 'measure',
        label: 'Enriquecimento curricular',
        family: 'support_measure',
        group: 'universal',
        group_label: 'Medidas universais — artigo 8.º',
        group_order: 0,
        legal_label: 'Enriquecimento curricular',
        short_citation: 'art. 8.º, n.º 2, al. c)',
        references: [ref('8', '2', 'c')],
    }),
];

function picker(modelValue: string[] = []) {
    return mount(MeasurePicker, { props: { types: CATALOGUE, modelValue, multiple: true, max: 10 } });
}

function visibleValues(wrapper: ReturnType<typeof picker>): string[] {
    return wrapper.findAll('input[name="measure-picker"]').map((input) => input.attributes('value') ?? '');
}

describe('MeasurePicker — os cinco grupos', () => {
    it('shows the groups in the order the server gives, each under its article', () => {
        const headings = picker()
            .findAll('section[data-group] h3')
            .map((heading) => heading.text());

        expect(headings).toEqual([
            'Medidas universais — artigo 8.º',
            'Medidas seletivas — artigo 9.º',
            'Medidas adicionais — artigo 10.º',
            'Adaptações ao processo de avaliação — artigo 28.º',
            'Outras acomodações e estratégias pedagógicas',
        ]);
    });

    it('orders the assessment adaptations by alínea, as the law prints them', () => {
        const assessment = picker().find('section[data-group="assessment"]');

        expect(assessment.findAll('input').map((input) => input.attributes('value'))).toEqual(['extra_time', 'statement_reading', 'separate_room_assessment']);
    });

    it('shows the reference, the legal designation and the explanation on each card', () => {
        const text = picker().text();

        expect(text).toContain('art. 28.º, n.º 2, al. h)');
        expect(text).toContain('Utilização de sala separada');
        expect(text).toContain('Mais tempo para realizar a prova.');
    });

    it.each([
        ['art. 28', ['extra_time', 'statement_reading', 'separate_room_assessment']],
        ['leitura', ['statement_reading']],
        ['10', ['measure:subject_by_subject_year_attendance']],
        ['al. c', ['measure:curricular_enrichment']],
        ['art. 10.º, n.º 4, al. a)', ['measure:subject_by_subject_year_attendance']],
        ['alínea e)', ['extra_time', 'tutorial_support']],
        ['escrita', ['writing_organization_support']],
    ])('finds «%s» by description or reference', async (query, expected) => {
        const wrapper = picker();

        await wrapper.find('input[type="search"]').setValue(query);

        expect(visibleValues(wrapper).sort()).toEqual([...expected].sort());
    });

    it('offers the three most used adaptations first, in the shortcut order', () => {
        const shortcuts = picker()
            .findAll('[data-testid="measure-shortcuts"] button')
            .map((button) => button.attributes('data-shortcut'));

        expect(shortcuts).toEqual(['extra_time', 'statement_reading', 'separate_room_assessment']);
    });

    it('a shortcut marks the same catalogue option, never a copy', async () => {
        const wrapper = picker(['tutorial_support']);

        await wrapper.find('[data-shortcut="statement_reading"]').trigger('click');

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([['tutorial_support', 'statement_reading']]);
    });

    it('shows a chosen shortcut as pressed, and the catalogue card as checked', () => {
        const wrapper = picker(['extra_time']);

        expect(wrapper.find('[data-shortcut="extra_time"]').attributes('aria-pressed')).toBe('true');
        expect((wrapper.find('input[value="extra_time"]').element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.findAll('input[value="extra_time"]')).toHaveLength(1);
    });

    it('a shortcut clicked again unmarks the option', async () => {
        const wrapper = picker(['extra_time']);

        await wrapper.find('[data-shortcut="extra_time"]').trigger('click');

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([[]]);
    });
});
