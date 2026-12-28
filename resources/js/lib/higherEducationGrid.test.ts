import { describe, expect, it } from 'vitest';
import {
    cellText,
    onScale,
    parseCell,
    partialText,
    tally,
    groupTotals,
    splitIntoParts,
} from '@/lib/higherEducationGrid';

const items = [
    { ulid: 'a', group: null, label: 'Q1', max_points: '10.00' },
    { ulid: 'b', group: null, label: 'Q2', max_points: '8.00' },
    { ulid: 'c', group: null, label: 'Q3', max_points: '12.00' },
];
const scored = (points: string) => ({ state: 'scored', points });

describe('grelha do Ensino Superior', () => {
    it('lê a vírgula decimal, o zero, o branco, o não aplicável e o vazio', () => {
        expect(parseCell('7,5', '8.00')).toEqual({
            kind: 'value',
            value: scored('7.50'),
        });
        expect(parseCell('0', '8.00')).toEqual({
            kind: 'value',
            value: scored('0.00'),
        });
        expect(parseCell('', '8.00')).toEqual({
            kind: 'value',
            value: { state: 'pending', points: null },
        });
        expect(parseCell('b', '8.00')).toMatchObject({
            value: { state: 'blank' },
        });
        expect(parseCell('N/A', '8.00')).toMatchObject({
            value: { state: 'not_applicable' },
        });
        expect(parseCell('7,', '8.00')).toEqual({ kind: 'incomplete' });
    });

    it('recusa acima da cotação, negativos e três casas', () => {
        for (const text of ['11', '-1', '1,234', 'x']) {
            expect(parseCell(text, '10.00').kind).toBe('invalid');
        }
    });

    it('converte 24 em 30 para 16 em 20 e 21 em 30 para 14', () => {
        const first = tally(items, [scored('8'), scored('6'), scored('10')]);
        const second = tally(items, [scored('8'), scored('6'), scored('7')]);

        expect([onScale(first, '20.00'), onScale(second, '20.00')]).toEqual([
            '16',
            '14',
        ]);
    });

    it('nunca arredonda para cima e não soma em vírgula flutuante', () => {
        const result = tally(items, [
            scored('0.10'),
            scored('0.20'),
            scored('12'),
        ]);

        expect(result.obtained).toBe(1230);
        expect(onScale(tally([items[0]], [scored('9.999')]), '20.00')).not.toBe(
            '21',
        );
        expect(
            onScale(
                tally([{ ...items[0], max_points: '30.00' }], [scored('14')]),
                '20.00',
            ),
        ).toBe('9,33');
    });

    it('parcial diz o que está corrigido, sem contar o vazio como zero', () => {
        const big = [
            { ulid: 'a', group: null, label: 'Q1', max_points: '40.00' },
            { ulid: 'b', group: null, label: 'Q2', max_points: '60.00' },
        ];
        const result = tally(big, [scored('32')]);

        expect(result.complete).toBe(false);
        expect(partialText(result)).toBe(
            '32 em 40 pontos corrigidos · 80 % provisórios · 60 por corrigir',
        );
    });

    it('não aplicável sai da cotação; o vazio mostra-se vazio', () => {
        const result = tally(items, [
            scored('10'),
            { state: 'not_applicable', points: null },
            { state: 'blank', points: null },
        ]);

        expect([result.applicable, result.obtained, result.complete]).toEqual([
            2200,
            1000,
            true,
        ]);
        expect(cellText({ state: 'pending', points: null })).toBe('');
        expect(cellText(scored('0.00'))).toBe('0');
    });
});

describe('estrutura: alíneas e subtotais', () => {
    const make = (
        label: string,
        max_points: string,
        group: string,
        criterion = '',
    ) => ({ group, label, max_points, criterion });

    it('divide uma questão em alíneas sem perder um cêntimo, e o critério fica na a)', () => {
        const parts = splitIntoParts(
            [make('3', '2,01', 'I', 'Define o conceito.')],
            0,
            make,
        );

        expect(parts).toEqual([
            make('3 a)', '1', 'I', 'Define o conceito.'),
            make('3 b)', '1,01', 'I'),
        ]);
    });

    it('numa alínea junta a seguinte, sem cotação, depois da última', () => {
        const items = [make('3 a)', '1', ''), make('3 b)', '1', '')];

        expect(splitIntoParts(items, 0, make)).toEqual([
            ...items,
            make('3 c)', '', ''),
        ]);
    });

    it('soma por grupo e não mostra nada sem grupos', () => {
        expect(
            groupTotals([
                make('1', '2,5', 'I'),
                make('2', '2,5', 'I'),
                make('3', '', 'II'),
            ]),
        ).toEqual([
            { group: 'I', total: '5' },
            { group: 'II', total: '0' },
        ]);
        expect(groupTotals([make('1', '2', '')])).toEqual([]);
    });
});
