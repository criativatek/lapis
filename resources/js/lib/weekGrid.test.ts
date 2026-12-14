import { describe, expect, it } from 'vitest';
import { dateInWeek, freeCells, gridRange, placeBlocks, usualDuration } from './weekGrid';
import type { GridDay } from './weekGrid';

const block = (key: string, startsAt: string, endsAt: string) => ({ key, startsAt, endsAt });
const day = (items: ReturnType<typeof block>[], closed: string | null = null): GridDay => ({ weekday: 2, date: '2026-10-13', label: 'Terça-feira, 13/10', name: 'Terça-feira', items, closed });
const RANGE = { start: 8 * 60, end: 18 * 60 };

describe('weekGrid', () => {
    it('shows 8h to 18h and grows by whole hours to fit what is booked', () => {
        expect(gridRange([day([])])).toEqual(RANGE);
        expect(gridRange([day([block('a', '07:30', '08:15'), block('b', '18:30', '19:20')])])).toEqual({ start: 7 * 60, end: 20 * 60 });
    });

    it('puts overlapping blocks side by side and leaves the others at full width', () => {
        const placed = placeBlocks([block('c', '14:00', '14:50'), block('a', '10:00', '10:50'), block('b', '10:30', '11:15')]);

        expect(placed.map(({ item, lane, lanes }) => [item.key, lane, lanes])).toEqual([['a', 0, 2], ['b', 1, 2], ['c', 0, 1]]);
        // Encostados não se sobrepõem.
        expect(placeBlocks([block('a', '10:00', '10:45'), block('b', '10:45', '11:30')]).map((placedBlock) => placedBlock.lanes)).toEqual([1, 1]);
    });

    it('offers the hours between blocks, without running into the next one', () => {
        const cells = freeCells(day([block('a', '08:30', '09:20'), block('b', '09:30', '10:20'), block('c', '11:30', '12:20')]), RANGE, 50);

        // O intervalo de dez minutos não é um tempo; depois da aula começa-se logo a seguir.
        expect(cells.slice(0, 3).map((cell) => `${cell.startsAt}–${cell.endsAt}`)).toEqual(['08:00–08:30', '10:20–11:10', '11:00–11:30']);
        expect(cells.some((cell) => cell.startsAt === '09:20')).toBe(false);
        // O último tempo do dia pode passar da última linha.
        expect(freeCells(day([]), RANGE, 90).at(-1)).toMatchObject({ startsAt: '17:00', endsAt: '18:30' });
    });

    it('offers nothing on a closed day', () => {
        expect(freeCells(day([], 'Dia não letivo.'), RANGE, 50)).toEqual([]);
    });

    it('proposes the length most used, the shorter one on a tie, and 50 minutes with nothing to go by', () => {
        const times = (...lengths: string[]) => lengths.map((endsAt) => ({ startsAt: '10:00', endsAt }));

        expect(usualDuration(times('10:45', '10:45', '11:30'))).toBe(45);
        expect(usualDuration(times('11:30', '10:45'))).toBe(45);
        expect(usualDuration([])).toBe(50);
    });

    it('names the date of each weekday, across the end of a month', () => {
        expect(dateInWeek('2026-11-30', 3)).toBe('2026-12-02');
    });
});
