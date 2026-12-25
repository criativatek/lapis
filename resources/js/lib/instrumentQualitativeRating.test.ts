import { describe, expect, it } from 'vitest';
import { exactPercentFor, qualitativeLabelFor, scaleBandFor } from './instrumentQualitativeRating';

// As bandas da «Escala 1 a 5» do sistema (SystemScalesSeeder), como o servidor as envia.
const BANDS = [
    { label: 'Fraco', band_min: '0.000000', band_max: '19.499999' },
    { label: 'Insuficiente', band_min: '19.500000', band_max: '49.499999' },
    { label: 'Suficiente', band_min: '49.500000', band_max: '69.499999' },
    { label: 'Bom', band_min: '69.500000', band_max: '89.499999' },
    { label: 'Muito Bom', band_min: '89.500000', band_max: '100.000000' },
];

/**
 * Revisão da #498: no limiar exato, a vírgula flutuante caía ENTRE duas bandas (17,9/20 = 89,49999999999999) e
 * a menção desaparecia — na grelha e em «Avaliações». O motor (bcmath, seis casas) diz 89,5: «Muito Bom».
 */
describe('scaleBandFor — no limiar, como o motor', () => {
    it.each([
        [17.9, 20, 'Muito Bom'],
        [8.95, 10, 'Muito Bom'],
        [3.51, 18, 'Insuficiente'],
        [1.17, 6, 'Insuficiente'],
    ])('%s/%s lê a menção do motor (%s)', (counted, possible, label) => {
        const exact = exactPercentFor({ counted, possible });

        expect(scaleBandFor(exact, BANDS)?.label).toBe(label);
        expect(qualitativeLabelFor(exact, BANDS)).toBe(label);
    });

    it('fora dos limiares nada muda', () => {
        expect(qualitativeLabelFor(49.46, BANDS)).toBe('Insuficiente');
        expect(qualitativeLabelFor(89.4, BANDS)).toBe('Bom');
        expect(qualitativeLabelFor(null, BANDS)).toBeNull();
    });
});
