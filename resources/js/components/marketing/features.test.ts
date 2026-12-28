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

    it('states the calculation rules of the evaluation page precisely', () => {
        const text = featureFor('avaliacao')
            .benefits.map((b) => `${b.title} ${b.body}`)
            .join(' ');

        // The eight states of a recorded result (App\Models\ResultState).
        for (const state of [
            'por avaliar',
            'avaliado',
            'ausente',
            'ausência justificada',
            'dispensado',
            'não aplicável',
            'anulado',
            'em revisão',
        ]) {
            expect(text).toContain(state);
        }

        // Absences follow the profile's rule; they are not always excluded.
        expect(text).toContain('regra definida no perfil de avaliação');
        expect(text).toContain('denominador');
    });

    it('says that Educação Especial is not yet part of any plan', () => {
        expect(featureFor('educacao-especial-e-inclusao').access).toContain(
            'não vem incluída automaticamente em nenhum plano',
        );
    });

    it('names the plan next to what the Base does not carry', () => {
        const paid = [
            ...featureFor('importar-e-exportar').benefits.slice(0, 2),
            featureFor('colaboracao').benefits.find(
                (b) => b.title === 'Partilhar a configuração',
            )!,
            featureFor('aulas-e-sumarios').benefits[0],
            featureFor('colaboracao').benefits[1],
        ];

        for (const benefit of paid) {
            expect(benefit.pro, benefit.title).toBe(true);
            expect(benefit.body).not.toContain('No plano Pro');
        }
    });

    it('does not promise an AI reading of the results', () => {
        const ai = featureFor('acompanhamento').benefits.filter((b) => b.ai);

        expect(ai.length).toBeGreaterThan(0);

        for (const benefit of ai) {
            expect(benefit.body).not.toMatch(/interpreta|analisa/i);
        }
    });
});
