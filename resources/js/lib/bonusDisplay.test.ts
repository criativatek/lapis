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

describe('percentFor com o ajuste do servidor', () => {
    const items = [
        { id: 1, points_possible: 100, is_bonus: false },
        { id: 2, points_possible: 5, is_bonus: true },
    ];
    const cells: Record<number, { state: string; points: number | null }> = { 1: { state: 'assessed', points: 98 }, 2: { state: 'assessed', points: 5 } };

    it('sem ajuste, a soma simples (como antes)', () => {
        expect(percentFor(items, (id) => cells[id])).toBe(103);
    });

    it('com o ajuste do motor, nunca passa do que o motor diz', () => {
        expect(percentFor(items, (id) => cells[id], -3)).toBe(100);
    });
});
