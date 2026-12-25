/// <reference types="node" />
import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * DT-16/D7: o professor é tratado na 3.ª pessoa, sem «tu» nem «você».
 *
 * A página `lessons/Show.vue`
 * (em alteração noutra frente) fica fora desta lista.
 */
const root = resolve(process.cwd(), 'resources/js');

const sources = (directory: string): string[] =>
    readdirSync(resolve(root, directory), {
        recursive: true,
        encoding: 'utf-8',
    })
        .filter((file) => /\.(vue|ts)$/.test(file) && !file.endsWith('.test.ts'))
        .map((file) => `${directory}/${file.replaceAll('\\', '/')}`);

const files = [
    ...sources('components/lessons'),
    ...sources('components/calendar-conflicts'),
    ...sources('pages/lessons/sequences'),
    'pages/lessons/Index.vue',
    'pages/lessons/ServiceReport.vue',
    'components/UnsavedChangesDialog.vue',
    'composables/useSummarySearch.ts',
    'composables/useActivityPlacement.ts',
    'lib/lessonNumber.ts',
    'lib/calendarReconciliation.ts',
];

const forms =
    /(?<![\p{L}-])(tu|teu|tua|teus|tuas|contigo|você|tens|podes|queres|precisares|escolhes?|escreve|tenta outra|revê|recarrega|seleciona|experimenta|confirmares|escolheres|lecionares|registares|abrires|começares|indicares|reveres|registaste|abre cada|abre-a|vê de novo|assinala só|evita incluir|decide(?=\.)|vês|confirmas|corrige-a|(?<=[.!?]\s+)vê|(?<=,\s+)volta a(?=\s+«))(?![\p{L}-])/giu;

describe('Aulas — tratamento do professor (DT-16/D7)', () => {
    it.each(files)('%s não usa formas de «tu» nem «você»', (file) => {
        // Só o texto do ecrã: os comentários ao código ficam de fora.
        const text = readFileSync(resolve(root, file), 'utf-8').replace(
            /\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->|^\s*\/\/.*$/gm,
            '',
        );

        expect(text.match(forms) ?? []).toEqual([]);
    });
});
