import { describe, expect, it } from 'vitest';
import { sectionKeyFor } from './navSection';

describe('sectionKeyFor', () => {
    it.each([
        ['/classes', 'classes'],
        ['/classes/01abc', 'classes'],
        ['/classes/01abc/pauta-avaliacao/01p', 'evaluation-sheets'],
        ['/classes/01abc/classifications', 'assessments'],
        ['/classes/01abc/results/estatistica', 'class-analysis'],
        ['/classes/01abc/instruments/create', 'instruments'],
        ['/instruments/01abc', 'assessments'],
        ['/instruments/01abc/resultados', 'assessments'],
        ['/instruments/01abc/edit', 'instruments'],
        ['/reports/01abc', 'reports'],
        ['/records', 'records'],
        ['/classes/01abc/evolucao/01e', 'student-progress'],
        ['/classes/01abc/self-assessments', 'self-assessments'],
        ['/classes/01abc/interventions', 'interventions'],
    ])('%s → %s', (path, key) => {
        expect(sectionKeyFor(path)).toBe(key);
    });

    it('não inventa secção para as outras páginas', () => {
        expect(sectionKeyFor('/dashboard')).toBeNull();
        expect(sectionKeyFor('/superior/unidades/01abc')).toBeNull();
    });
});
