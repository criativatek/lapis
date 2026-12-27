/**
 * A grelha de correção por questões do Ensino Superior, no browser. Só apresentação: quem conta
 * para a pauta é o servidor. Para não haver erros de vírgula flutuante, soma-se em centésimos.
 */

export type CellState = 'pending' | 'scored' | 'blank' | 'not_applicable';

export type CellValue = { state: string; points: string | null };

export type GridItem = {
    ulid: string;
    group: string | null;
    label: string;
    max_points: string;
};

/** A designação com o grupo: «Grupo I · 1» e «Grupo II · 1» são questões diferentes. */
export function itemName(item: GridItem): string {
    return item.group ? `${item.group} · ${item.label}` : item.label;
}

export const PENDING: CellValue = { state: 'pending', points: null };

/** «14.50» → 1450. */
export function cents(value: string): number {
    return Math.round(Number(value.replace(',', '.')) * 100);
}

/** 1450 → «14,5»; 800 → «8»; 0 → «0». */
export function formatCents(value: number): string {
    return String(value / 100).replace('.', ',');
}

export function formatPoints(value: string): string {
    return formatCents(cents(value));
}

/** Duas cotações ou pontuações escritas de formas diferentes são a mesma («8», «8.00»). */
export function sameValue(left: CellValue, right: CellValue): boolean {
    if (left.state !== right.state) {
        return false;
    }

    if (left.points === null || right.points === null) {
        return left.points === right.points;
    }

    return cents(left.points) === cents(right.points);
}

/** O que a caixa mostra: vazio é «por corrigir», nunca zero. */
export function cellText(value: CellValue): string {
    if (value.state === 'blank') {
        return 'B';
    }

    if (value.state === 'not_applicable') {
        return 'N/A';
    }

    return value.state === 'scored' && value.points !== null
        ? formatPoints(value.points)
        : '';
}

export type ParsedCell =
    | { kind: 'value'; value: CellValue }
    | { kind: 'incomplete' }
    | { kind: 'invalid'; message: string };

/** «b» = respondida em branco; «n» ou «N/A» = não aplicável; vazio = por corrigir. */
export function parseCell(text: string, max: string): ParsedCell {
    const trimmed = text.trim();
    const lower = trimmed.toLowerCase();

    if (trimmed === '') {
        return { kind: 'value', value: PENDING };
    }

    if (lower === 'b') {
        return { kind: 'value', value: { state: 'blank', points: null } };
    }

    if (lower === 'n' || lower === 'na' || lower === 'n/a') {
        return {
            kind: 'value',
            value: { state: 'not_applicable', points: null },
        };
    }

    if (/^\d+[.,]$/.test(trimmed)) {
        return { kind: 'incomplete' };
    }

    if (trimmed.startsWith('-')) {
        return {
            kind: 'invalid',
            message: 'A pontuação não pode ser negativa.',
        };
    }

    if (!/^(?:\d+(?:[.,]\d{1,2})?|[.,]\d{1,2})$/.test(trimmed)) {
        return {
            kind: 'invalid',
            message: 'Escreva um número com até duas casas decimais, B ou N/A.',
        };
    }

    if (cents(trimmed) > cents(max)) {
        return {
            kind: 'invalid',
            message: `Máximo desta questão: ${formatPoints(max)}.`,
        };
    }

    return {
        kind: 'value',
        value: {
            state: 'scored',
            points: (cents(trimmed) / 100).toFixed(2),
        },
    };
}

export type Tally = {
    obtained: number;
    applicable: number;
    corrected: number;
    pending: number;
    complete: boolean;
    started: boolean;
};

/** Em centésimos. «Não aplicável» sai da cotação; «em branco» conta como corrigido e vale zero. */
export function tally(items: GridItem[], values: CellValue[]): Tally {
    let obtained = 0;
    let applicable = 0;
    let corrected = 0;

    items.forEach((item, index) => {
        const value = values[index] ?? PENDING;

        if (value.state === 'not_applicable') {
            return;
        }

        const max = cents(item.max_points);
        applicable += max;

        if (value.state === 'scored' || value.state === 'blank') {
            corrected += max;
            obtained +=
                value.state === 'scored' && value.points !== null
                    ? cents(value.points)
                    : 0;
        }
    });

    return {
        obtained,
        applicable,
        corrected,
        pending: applicable - corrected,
        complete: applicable > 0 && applicable === corrected,
        started: corrected > 0,
    };
}

/** O valor na escala da prova, truncado a duas casas (como no servidor). */
export function onScale(result: Tally, scale: string): string {
    return formatCents(
        Math.floor((result.obtained * cents(scale)) / result.applicable),
    );
}

/** «32 em 40 pontos corrigidos · 80 % provisórios · 60 por corrigir». */
export function partialText(result: Tally): string {
    const percent =
        Math.floor((result.obtained * 1000) / result.corrected) / 10;

    return `${formatCents(result.obtained)} em ${formatCents(result.corrected)} pontos corrigidos · ${String(percent).replace('.', ',')} % provisórios · ${formatCents(result.pending)} por corrigir`;
}

/** Para pesquisar sem acentos nem maiúsculas. */
export function searchKey(text: string): string {
    return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
}
