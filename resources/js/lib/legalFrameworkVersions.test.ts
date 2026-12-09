import { describe, expect, it } from 'vitest';
import { boundaryNotice, frameworkForDate, measureCodesOf, reconcileAcrossVersions } from './legalFrameworkVersions';
import type { FrameworkVersion } from './legalFrameworkVersions';

function version(overrides: Partial<FrameworkVersion>): FrameworkVersion {
    return {
        code: 'v',
        title: 'Regime jurídico da educação inclusiva',
        legal_reference: '',
        wording: 'DL 54/2018',
        status: 'active',
        valid_from: null,
        valid_until: null,
        supportMeasureLevels: [],
        evaluationAdaptations: [{ value: 'extra_time', label: 'Tempo suplementar' }],
        ...overrides,
    };
}

const V2018 = version({
    code: 'pt-inclusive-education-2018',
    wording: 'DL 54/2018, na redação do DL 62/2023',
    valid_from: '2018-07-07',
    valid_until: '2026-12-31',
    supportMeasureLevels: [
        { value: 'universal', label: 'Medida universal', measures: [{ value: 'pedagogical_differentiation', label: 'Diferenciação pedagógica' }] },
        { value: 'additional', label: 'Medida adicional', measures: [{ value: 'individual_transition_plan', label: 'Plano individual de transição' }] },
    ],
});

const V2027 = version({
    code: 'pt-inclusive-education-2027',
    wording: 'DL 54/2018, na redação do DL 208/2026',
    valid_from: '2027-01-01',
    supportMeasureLevels: [
        { value: 'universal', label: 'Medida universal', measures: [{ value: 'psychopedagogical_tutoring', label: 'Tutorias psicopedagógicas' }] },
        { value: 'selective', label: 'Medida seletiva', measures: [{ value: 'tutorial_support', label: 'Apoio tutorial' }] },
    ],
});

describe('frameworkForDate', () => {
    it('picks the 2018 wording up to its last day and the 2027 one from the first day of 2027', () => {
        expect(frameworkForDate([V2018, V2027], '2026-12-31')?.code).toBe('pt-inclusive-education-2018');
        expect(frameworkForDate([V2018, V2027], '2027-01-01')?.code).toBe('pt-inclusive-education-2027');
    });

    it('treats both limits as inclusive', () => {
        expect(frameworkForDate([V2018, V2027], '2018-07-07')?.code).toBe('pt-inclusive-education-2018');
        expect(frameworkForDate([V2018, V2027], '2018-07-06')).toBeNull();
    });

    it('answers null when there is no version at all, never a guess', () => {
        expect(frameworkForDate([], '2027-03-01')).toBeNull();
    });

    it('reads a full ISO timestamp by its calendar day', () => {
        expect(frameworkForDate([V2018, V2027], '2026-12-31T23:30:00')?.code).toBe('pt-inclusive-education-2018');
    });
});

describe('reconcileAcrossVersions', () => {
    it('drops what the new wording does not offer and keeps what it does', () => {
        const result = reconcileAcrossVersions(
            V2027,
            [
                { level: 'universal', code: 'pedagogical_differentiation' },
                { level: 'selective', code: 'tutorial_support' },
            ],
            'individual_transition_plan',
            null,
        );

        expect(result.kept).toEqual([{ level: 'selective', code: 'tutorial_support' }]);
        expect(result.removedCodes).toEqual(['pedagogical_differentiation']);
        expect(result.pendingCode).toBeNull();
    });

    it('clears an adaptation the new wording does not offer', () => {
        expect(reconcileAcrossVersions(V2027, [], null, 'removed_one').adaptation).toBeNull();
        expect(reconcileAcrossVersions(V2027, [], null, 'extra_time').adaptation).toBe('extra_time');
    });

    it('changes nothing when there is no version to move to', () => {
        const pairs = [{ level: 'universal', code: 'pedagogical_differentiation' }];

        expect(reconcileAcrossVersions(null, pairs, 'x', 'y')).toEqual({ kept: pairs, removedCodes: [], pendingCode: 'x', adaptation: 'y' });
    });

    it('lists every code a version offers', () => {
        expect([...measureCodesOf(V2018)]).toEqual(['pedagogical_differentiation', 'individual_transition_plan']);
    });
});

describe('boundaryNotice', () => {
    it('names the wording the date belongs to', () => {
        expect(boundaryNotice(V2027, [])).toBe('A data de início pertence ao regime «DL 54/2018, na redação do DL 208/2026»: as medidas oferecidas são as dessa redação.');
    });

    it('says which measure was removed, in the singular and the plural', () => {
        expect(boundaryNotice(V2027, ['Plano individual de transição'])).toContain('Foi retirada a medida «Plano individual de transição», que não existe nessa redação.');
        expect(boundaryNotice(V2027, ['A', 'B'])).toContain('Foram retiradas as medidas «A», «B», que não existem nessa redação.');
    });
});
