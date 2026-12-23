import { describe, expect, it } from 'vitest';
import {
    CONTINUATION,
    fitInstructions,
    instructionLayout,
    instructionsHtml,
    pageCount,
    pageItems,
    SEGMENT_MAX,
    splitLongText,
} from './instructions';

const sentence = (index: number) =>
    `Frase número ${index} da instrução longa, com algumas palavras para encher.`;
const LONG = Array.from({ length: 40 }, (_, index) => sentence(index + 1))
    .join(' ')
    .slice(0, 1200)
    .trim();

const words = (text: string) => text.split(/\s+/).filter(Boolean);
const strip = (text: string) =>
    text.startsWith(CONTINUATION) ? text.slice(CONTINUATION.length) : text;

describe('classroom instructions', () => {
    it('splits a 1200-character line into bounded segments without losing text', () => {
        expect(LONG.length).toBeGreaterThanOrEqual(1190);

        const segments = splitLongText(LONG);

        expect(segments.length).toBeGreaterThan(4);
        expect(segments.every((segment) => segment.length <= SEGMENT_MAX)).toBe(
            true,
        );
        expect(words(segments.join(' '))).toEqual(words(LONG));
        // Prefers sentence boundaries.
        expect(
            segments.slice(0, -1).every((segment) => segment.endsWith('.')),
        ).toBe(true);
    });

    it('hard-cuts only a «word» longer than the maximum, keeping every character', () => {
        const giant = 'x'.repeat(500);
        const segments = splitLongText(giant);

        expect(segments.join('')).toBe(giant);
        expect(segments.every((segment) => segment.length <= SEGMENT_MAX)).toBe(
            true,
        );
    });

    it('no text is lost across pages for a 1200-character line', () => {
        const layout = instructionLayout(LONG);
        // Pretend only one segment fits per page at full size.
        const fit = fitInstructions(
            layout.items.length,
            (perPage) => perPage === 1,
        );

        expect(fit).toEqual({ perPage: 1, scale: 1 });

        const pages = pageCount(layout.items.length, fit.perPage);
        const collected: string[] = [];

        for (let page = 0; page < pages; page++) {
            const html = instructionsHtml(layout, fit.perPage, page);

            expect(html).toContain(`Instruções ${page + 1} de ${pages}`);
            collected.push(
                ...pageItems(layout.items, fit.perPage, page).map((item) =>
                    strip(item.text),
                ),
            );
        }

        expect(words(collected.join(' '))).toEqual(words(LONG));
        expect(
            layout.items.slice(1).every((item) => item.text.startsWith('… ')),
        ).toBe(true);
    });

    it('keeps the number only on the first segment of a numbered line', () => {
        const layout = instructionLayout(`1. Curta.\n2. ${LONG}\n3. Fim.`);
        const numbered = layout.items.filter((item) => item.number !== null);

        expect(layout.kind).toBe('numbered');
        expect(numbered.map((item) => item.number)).toEqual([1, 2, 3]);
        expect(layout.items[2].continuation).toBe(true);
        expect(layout.items[2].number).toBeNull();

        const html = instructionsHtml(layout, 99, 0);

        expect(html).toContain('<li value="2">');
        expect(html).toContain('<li class="st-instr-cont">… ');
    });

    it('reduces the font only when one segment per page does not fit, never below 80 %', () => {
        expect(
            fitInstructions(
                3,
                (perPage, _page, scale) => perPage === 1 && scale <= 0.9,
            ),
        ).toEqual({ perPage: 1, scale: 0.9 });
        expect(fitInstructions(3, () => false)).toEqual({
            perPage: 1,
            scale: 0.8,
        });
        expect(fitInstructions(9, (perPage) => perPage <= 5)).toEqual({
            perPage: 5,
            scale: 1,
        });
    });
});
