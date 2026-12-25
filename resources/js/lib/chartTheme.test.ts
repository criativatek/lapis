import { describe, expect, it } from 'vitest';
import { formatShare } from './chartTheme';

describe('formatShare', () => {
    it('escreve a parte de um grupo com a vírgula do pt-PT', () => {
        expect(formatShare('16.666667')).toBe('16,7%');
        expect(formatShare(50)).toBe('50,0%');
        expect(formatShare('100.000000')).toBe('100,0%');
    });

    it('sem valor, um traço — nunca 0', () => {
        expect(formatShare(null)).toBe('—');
        expect(formatShare('')).toBe('—');
    });
});
