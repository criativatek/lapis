import { describe, expect, it } from 'vitest';
import { plainDate } from './plainDate';

describe('plainDate', () => {
    it('escreve dia/mês/ano, sem fuso', () => {
        expect(plainDate('2026-11-16')).toBe('16/11/2026');
        expect(plainDate('2027-01-05T00:00:00Z')).toBe('05/01/2027');
    });

    it('não inventa nada com o que não é uma data ISO', () => {
        expect(plainDate('início do ano')).toBe('início do ano');
    });
});
