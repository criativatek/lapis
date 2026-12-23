import { describe, expect, it } from 'vitest';
import {
    hasAtMostTwoDecimals,
    newOperationId,
    sameDecimal,
} from './higherEducation';

describe('higherEducation', () => {
    it('aceita no máximo duas casas decimais, com vírgula ou ponto', () => {
        expect(hasAtMostTwoDecimals('14')).toBe(true);
        expect(hasAtMostTwoDecimals('14,5')).toBe(true);
        expect(hasAtMostTwoDecimals('14.75')).toBe(true);
        expect(hasAtMostTwoDecimals('9,495')).toBe(false);
        expect(hasAtMostTwoDecimals('47.495')).toBe(false);
    });

    it('compara o valor e não a forma de o escrever; vazio só é igual a vazio', () => {
        expect(sameDecimal('12,0', '12.00')).toBe(true);
        expect(sameDecimal('014,50', '14.5')).toBe(true);
        expect(sameDecimal('0', '0.00')).toBe(true);
        expect(sameDecimal('', null)).toBe(true);
        expect(sameDecimal('0', '')).toBe(false);
        expect(sameDecimal('9,49', '9.5')).toBe(false);
    });

    it('gera identificadores de operação no formato ULID, diferentes entre si', () => {
        const first = newOperationId();
        const second = newOperationId();

        expect(first).toMatch(/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/);
        expect(first).not.toBe(second);
    });
});
