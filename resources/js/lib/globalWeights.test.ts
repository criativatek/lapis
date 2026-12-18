import { describe, expect, it } from 'vitest';

import { describeGlobalWeights, globalWeights } from './globalWeights';

describe('globalWeights', () => {
    it('lê os pesos dos dados e mostra o efetivo quando os domínios do elemento não somam 100', () => {
        const weights = globalWeights([
            { name: 'Leitura', weight_percent: '30' },
            { name: 'Escrita', weight_percent: '20' },
        ]);

        expect(weights.map((entry) => Math.round(entry.effective))).toEqual([60, 40]);
        expect(describeGlobalWeights(weights)).toBe('Leitura 30 % (efetivo 60 %) · Escrita 20 % (efetivo 40 %)');
    });

    it('não repete o efetivo quando coincide com o peso', () => {
        expect(describeGlobalWeights(globalWeights([
            { name: 'Leitura', weight_percent: '40' },
            { name: 'Educação Literária', weight_percent: '60' },
        ]))).toBe('Leitura 40 % · Educação Literária 60 %');
    });

    it('sem pesos nos dados não inventa nenhum', () => {
        expect(globalWeights([{ name: 'Leitura', weight_percent: null }, { name: 'Escrita' }])).toEqual([]);
        expect(globalWeights([{ name: 'Leitura', weight_percent: '0' }])).toEqual([]);
    });
});
