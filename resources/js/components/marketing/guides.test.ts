import { describe, expect, it } from 'vitest';
import { GUIDES, guideFor } from './guides';

const SERVER_SLUGS = [
    'calcular-classificacao-com-ponderacoes',
    'avaliacao-em-falta-nao-e-zero',
    'grelha-de-avaliacao-por-dominios',
];

describe('marketing guides', () => {
    it('declares the same three slugs as the server', () => {
        expect(GUIDES.map((guide) => guide.slug)).toEqual(SERVER_SLUGS);

        for (const guide of GUIDES) {
            expect(guideFor(guide.slug)).toBe(guide);
        }
    });

    it('ends every guide with the Lapispro section', () => {
        for (const guide of GUIDES) {
            expect(guide.sections.at(-1)).toMatchObject({
                heading: 'Como o Lapispro faz isto',
                lapispro: true,
            });
        }
    });

    it('rejects unknown slugs', () => {
        expect(() => guideFor('desconhecido')).toThrow('Guia desconhecido');
    });
});
