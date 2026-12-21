import { describe, expect, it } from 'vitest';
import { pct, truncatePercent } from '@/lib/results';

describe('percentages are cut, never rounded', () => {
    it('does not let 49.46 read as the 49.5 threshold of the next band', () => {
        expect(truncatePercent('49.46')).toBe('49.4');
        expect(pct('49.46')).toBe('49,4%');
        expect(pct('49.5')).toBe('49,5%');
        expect(pct('69.49')).toBe('69,4%');
        expect(pct('50.0')).toBe('50,0%');
        expect(pct('99.99')).toBe('99,9%');
    });

    it('keeps one hundred, zero and absence', () => {
        expect(pct('100')).toBe('100,0%');
        expect(pct('0')).toBe('0,0%');
        expect(pct(null)).toBe('—');
        expect(truncatePercent(69.5)).toBe('69.5');
        expect(truncatePercent('49.499999')).toBe('49.4');
        expect(truncatePercent('49.99', 0)).toBe('49');
    });
});
