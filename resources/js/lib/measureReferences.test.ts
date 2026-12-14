import { describe, expect, it } from 'vitest';
import { compareReferences, formatMeasureReference, parseReferenceQuery, wordsMatch, referencesMatch } from './measureReferences';

describe('formatMeasureReference', () => {
    const row = { group_label: 'Medidas seletivas — artigo 9.º', label: 'Apoio tutorial', reference: 'art. 9.º, n.º 2, al. e)' };

    it('reads «grupo · designação · referência»', () => {
        expect(formatMeasureReference(row)).toBe('Medidas seletivas — artigo 9.º · Apoio tutorial · art. 9.º, n.º 2, al. e)');
    });

    it('leaves out the group when the caller already shows it, and a missing reference', () => {
        expect(formatMeasureReference(row, false)).toBe('Apoio tutorial · art. 9.º, n.º 2, al. e)');
        expect(formatMeasureReference({ ...row, reference: null }, false)).toBe('Apoio tutorial');
    });
});

describe('parseReferenceQuery', () => {
    it.each([
        ['art. 28', { article: '28', number: null, subparagraph: null, words: [] }],
        ['artigo 28.º', { article: '28', number: null, subparagraph: null, words: [] }],
        ['10', { article: '10', number: null, subparagraph: null, words: [] }],
        ['al. c', { article: null, number: null, subparagraph: 'c', words: [] }],
        ['alínea c)', { article: null, number: null, subparagraph: 'c', words: [] }],
        ['art. 10.º, n.º 4, al. b)', { article: '10', number: '4', subparagraph: 'b', words: [] }],
        ['leitura', { article: null, number: null, subparagraph: null, words: ['leitura'] }],
        ['tempo art. 28', { article: '28', number: null, subparagraph: null, words: ['tempo'] }],
    ])('reads «%s»', (query, expected) => {
        expect(parseReferenceQuery(query)).toEqual(expected);
    });
});

describe('referencesMatch', () => {
    const references = [
        { article: '28', number: '2', subparagraph: 'e' },
        { article: '28', number: '6', subparagraph: 'd' },
    ];

    it('matches when one reference satisfies every part asked', () => {
        expect(referencesMatch(references, parseReferenceQuery('art. 28, n.º 6, al. d'))).toBe(true);
        expect(referencesMatch(references, parseReferenceQuery('art. 28, n.º 6, al. e'))).toBe(false);
        expect(referencesMatch([], parseReferenceQuery('art. 28'))).toBe(false);
        expect(referencesMatch([], parseReferenceQuery('leitura'))).toBe(true);
    });

    it('orders by article, number and alínea', () => {
        expect(compareReferences(references[1], references[0])).toBeGreaterThan(0);
        expect(compareReferences(undefined, references[0])).toBeGreaterThan(0);
    });
});

describe('singular e plural na pesquisa', () => {
    it.each([
        ['adaptação curricular', 'Adaptações curriculares não significativas'],
        ['adaptações curriculares', 'Adaptação curricular'],
        ['apoio individual', 'Apoios individuais'],
    ])('«%s» encontra «%s»', (query, text) => {
        expect(wordsMatch(text, parseReferenceQuery(query))).toBe(true);
    });

    it('não passa a encontrar o que não tem a ver', () => {
        expect(wordsMatch('Tempo suplementar', parseReferenceQuery('adaptação'))).toBe(false);
        expect(wordsMatch('Leitura de enunciados', parseReferenceQuery('sala separada'))).toBe(false);
    });
});
