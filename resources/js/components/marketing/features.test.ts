import { existsSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { CAPTURES } from './captures';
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

    it('shows a real capture on every page, and every file exists', () => {
        for (const feature of FEATURES) {
            expect(feature.screenshot, feature.slug).toBeDefined();
        }

        for (const { src, alt } of Object.values(CAPTURES)) {
            expect(existsSync(`public${src}`), src).toBe(true);
            expect(alt.length).toBeGreaterThan(20);
        }
    });
});
