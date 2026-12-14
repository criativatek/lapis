import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { MeasureRow } from './MeasureList.vue';
import MeasureList from './MeasureList.vue';

const base: MeasureRow = {
    ulid: '01M',
    anchor: 'accompaniment',
    measures: [{ level: 'Medida adicional', label: 'Adaptações curriculares significativas' }],
    adaptation: 'Utilização de sala separada',
    status: 'new',
    status_label: 'Planeada',
    started_on: '2027-01-10',
    expected_end_on: null,
    class_label: null,
    subject: null,
    academic_year: null,
    strategy: 'Fichas com menos itens por página.',
    class_guidance: 'Sentar perto do quadro.',
    context: null,
    subjects: [],
    responsibles: [],
};

describe('MeasureList (ficha do aluno e separador «Medidas e adaptações»)', () => {
    it('reads each measure by group, designation and reference', () => {
        const wrapper = mount(MeasureList, {
            props: {
                measures: [
                    {
                        ...base,
                        references: [
                            { kind: 'measure', group: 'additional', group_label: 'Medidas adicionais — artigo 10.º', label: 'Adaptações curriculares significativas', level_label: 'Medida adicional', reference: 'art. 10.º, n.º 4, al. b)', wording: null },
                            { kind: 'adaptation', group: 'assessment', group_label: 'Adaptações ao processo de avaliação — artigo 28.º', label: 'Utilização de sala separada', level_label: null, reference: 'art. 28.º, n.º 2, al. h)', wording: null },
                        ],
                    },
                ],
            },
        });

        const lines = wrapper.findAll('[data-testid="measure-reference"]').map((line) => line.text());

        expect(lines[0]).toContain('Medidas adicionais — artigo 10.º');
        expect(lines[0]).toContain('art. 10.º, n.º 4, al. b)');
        expect(lines[1]).toContain('art. 28.º, n.º 2, al. h)');
    });

    it('keeps what was written for the student apart, as its concretisation', () => {
        const wrapper = mount(MeasureList, { props: { measures: [base] } });
        const concretisation = wrapper.find('[data-testid="measure-concretisation"]');

        expect(concretisation.text()).toContain('Concretização para o aluno');
        expect(concretisation.text()).toContain('Sentar perto do quadro.');
        expect(concretisation.text()).toContain('Fichas com menos itens por página.');
        // A designação legal não está dentro da concretização.
        expect(concretisation.text()).not.toContain('Adaptações curriculares significativas');
    });

    it('reads the curricular adaptation and the goals inside the concretisation, without repeating the strategy', () => {
        const wrapper = mount(MeasureList, {
            props: {
                measures: [
                    {
                        ...base,
                        curricular_adaptation: { changes: 'Textos mais curtos', expectations: null, strategies: base.strategy ?? null, assessment: 'Resposta curta' },
                        goals: [{ ulid: 'g', description: 'Ler com fluência', area_label: 'Leitura', status_label: 'Em curso', href: null }],
                    },
                ],
            },
        });
        const text = wrapper.find('[data-testid="measure-concretisation"]').text();

        expect(text).toContain('O que se adapta');
        expect(text).toContain('Como se avalia');
        expect(text).not.toContain('O que se espera do aluno');
        expect(text).toContain('Serve o objetivo');
        expect(text.split('Fichas com menos itens por página.')).toHaveLength(2);
    });

    it('falls back to the designations when an older payload has no references', () => {
        const text = mount(MeasureList, { props: { measures: [base] } }).text();

        expect(text).toContain('Adaptações curriculares significativas');
        expect(text).toContain('Utilização de sala separada');
    });
});
