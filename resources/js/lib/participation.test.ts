import { describe, expect, it } from 'vitest';
import { withFullAbsence } from './participation';

describe('withFullAbsence', () => {
    it('diz «Faltou · 0%» quando há resultado e «Faltou» quando não há', () => {
        expect(withFullAbsence('absent', '0,0%')).toBe('Faltou · 0,0%');
        expect(withFullAbsence('absent_justified', '—')).toBe('Faltou');
    });

    it('sem falta integral não toca no resultado', () => {
        expect(withFullAbsence(undefined, '0,0%')).toBe('0,0%');
        expect(withFullAbsence(null, '—')).toBe('—');
    });
});
