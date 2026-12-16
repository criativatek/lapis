import { describe, expect, it } from 'vitest';
import { FEATURES, featureFor } from './features';

describe('marketing features', () => {
    it('declares and resolves all eight pages', () => {
        expect(FEATURES).toHaveLength(8);

        for (const feature of FEATURES) {
            expect(featureFor(feature.slug)).toBe(feature);
        }
    });

    it('rejects unknown slugs', () => {
        expect(() => featureFor('qualquer-coisa')).toThrow(
            'Funcionalidade desconhecida',
        );
    });
});
