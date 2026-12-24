import { describe, expect, it } from 'vitest';
import { awardedAppliedText, formatBonus } from './bonusDisplay';
import { percentFor } from './instrumentQualitativeRating';

describe('bonusDisplay', () => {
    it('até duas casas, vírgula, sem zeros à direita', () => {
        expect(formatBonus('1.0000')).toBe('1');
        expect(formatBonus('1.5000')).toBe('1,5');
        expect(formatBonus('1.3333')).toBe('1,33');
        expect(formatBonus('-2.0000')).toBe('−2');
    });

    it('só fala do atribuído quando há bónus atribuído', () => {
        expect(awardedAppliedText('4.0000', '2.0000')).toBe('Bónus atribuído: 4 · Aplicado: 2');
        expect(awardedAppliedText('0.0000', '0.0000')).toBeNull();
    });
});

describe('percentFor over the server figures', () => {
    it('divides the counted points by the effective denominator, as the server sent them', () => {
        expect(percentFor({ counted: 13, possible: 20 })).toBe(65);
        expect(percentFor({ counted: 8, possible: 20 })).toBe(40);
        expect(percentFor({ counted: 1, possible: 3 })).toBe(33.3);
    });

    it('invents nothing when there is no figure or no denominator', () => {
        expect(percentFor(null)).toBeNull();
        expect(percentFor(undefined)).toBeNull();
        expect(percentFor({ counted: null, possible: 0 })).toBeNull();
        expect(percentFor({ counted: 5, possible: 0 })).toBeNull();
    });
});
