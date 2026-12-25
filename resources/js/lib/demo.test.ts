import { describe, expect, it } from 'vitest';
import { bandLabel, compareSheets, demoHref, levelDistribution } from './demo';
import type { DemoScale, DemoSheet } from './demo';

function student(id: number, normalized: string | null, level: string | null, warning = false) {
    return {
        enrollment_id: id,
        class_number: id,
        name: `Aluno ${id} (fictício)`,
        overall: {
            normalized_value: normalized,
            scale_value: null,
            scale_level_id: null,
            scale_level_code: level,
            scale_level_label: level === null ? null : `Nível ${level}`,
            result_state: 'assessed',
            has_coverage_warning: warning,
        },
        domains: [],
        classification: null,
        coverage: { kind: 'none', occurrences: [] },
    };
}

function sheet(students: ReturnType<typeof student>[]): DemoSheet {
    return { domains: [], students, scale: null } as unknown as DemoSheet;
}

describe('lib/demo — comparar o que o motor deu, sem recalcular', () => {
    it('lista só os alunos cujo resultado, nível ou cobertura mudou', () => {
        const before = sheet([student(1, '48.900000', '2'), student(2, '75.000000', '4'), student(3, '60.000000', '3')]);
        const after = sheet([student(1, '51.200000', '3'), student(2, '75.000000', '4'), student(3, '60.000000', '3', true)]);

        const changes = compareSheets(before, after);

        expect(changes.map((change) => change.enrollmentId)).toEqual([1, 3]);
        expect(changes[0]).toMatchObject({ levelChanged: true, coverageChanged: false });
        expect(changes[0].before.normalized).toBe('48.900000');
        expect(changes[0].after.normalized).toBe('51.200000');
        expect(changes[1]).toMatchObject({ levelChanged: false, coverageChanged: true });
    });

    it('não inventa um valor quando o motor não deu nenhum', () => {
        const changes = compareSheets(sheet([student(1, null, null)]), sheet([student(1, '40.000000', '2')]));

        expect(changes[0].before.normalized).toBeNull();
        expect(changes[0].before.level).toBeNull();
    });

    it('diz a banda de um nível tal como o snapshot a traz, sem arredondar para cima', () => {
        expect(bandLabel({ code: '3', label: 'Suficiente', sequence: 3, is_negative: false, band_min_normalized: '49.500000', band_max_normalized: '69.499999' })).toBe(
            '49,5 % a 69,4 %',
        );
        expect(bandLabel({ code: 'x', label: 'x', sequence: 1, is_negative: false, band_min_normalized: null, band_max_normalized: null })).toBe('—');
    });

    it('conta os alunos por nível pela ordem da escala', () => {
        const scale: DemoScale = {
            name: 'Escala 1 a 5',
            levels: [
                { code: '2', label: 'Insuficiente', sequence: 2, is_negative: true, band_min_normalized: null, band_max_normalized: null },
                { code: '1', label: 'Fraco', sequence: 1, is_negative: true, band_min_normalized: null, band_max_normalized: null },
            ],
        };

        expect(levelDistribution(sheet([student(1, '10', '1'), student(2, '30', '2'), student(3, '35', '2')]), scale)).toEqual([
            { code: '1', label: 'Fraco', count: 1 },
            { code: '2', label: 'Insuficiente', count: 2 },
        ]);
    });

    it('monta as ligações das páginas com e sem variação', () => {
        expect(demoHref('pauta', null)).toBe('/demonstracao/pauta');
        expect(demoHref('dominios', 'concluir-correcao')).toBe('/demonstracao/dominios?variacao=concluir-correcao');
    });
});
