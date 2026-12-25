import { describe, expect, it } from 'vitest';
import { qualitativeToneFor } from './qualitativeTone';

const scale = [
    { sequence: 1, is_negative: true },
    { sequence: 2, is_negative: true },
    { sequence: 3, is_negative: false },
    { sequence: 4, is_negative: false },
    { sequence: 5, is_negative: false },
];

describe('cor qualitativa (D6, DT-14)', () => {
    it('um nível negativo fica neutro: o vermelho não classifica um aluno', () => {
        expect(scale.map((band) => qualitativeToneFor(band, scale))).toEqual([
            'neutral',
            'neutral',
            'amber',
            'blue',
            'green',
        ]);
    });
});
