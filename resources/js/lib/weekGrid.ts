/**
 * A ARITMÉTICA DA GRELHA SEMANAL (0.267.0): onde fica cada bloco, como se põem lado a lado os que
 * se cruzam e que horas livres se podem escolher. Sem regras de negócio: a grelha só apresenta, e
 * quem decide o que se pode marcar é o servidor.
 */

export type GridBlock = { key: string; startsAt: string; endsAt: string };

export type GridDay<T extends GridBlock = GridBlock> = {
    /** 1 = segunda-feira … 7 = domingo. */
    weekday: number;
    /** `Y-m-d` na semana mostrada; `null` quando a página não a conhece. */
    date: string | null;
    /** «Terça-feira, 13/10». */
    label: string;
    /** «Terça-feira», para os nomes das células. */
    name: string;
    isToday?: boolean;
    /** Porque é que neste dia não se marca nada («Dia não letivo.»). */
    closed?: string | null;
    items: T[];
};

export type FreeCell = {
    key: string;
    weekday: number;
    date: string | null;
    /** O que a célula ocupa na grelha. */
    top: number;
    bottom: number;
    /** O que se propõe ao formulário: início e fim, sempre editáveis. */
    startsAt: string;
    endsAt: string;
};

export type PlacedBlock<T extends GridBlock = GridBlock> = { item: T; start: number; end: number; lane: number; lanes: number };

/** O dia que se mostra quando não há nada fora dele. */
const DEFAULT_START = 8 * 60;
const DEFAULT_END = 18 * 60;
/** Um intervalo mais curto do que isto não se oferece: o botão «Marcar» continua a servir. */
const MIN_GAP = 30;
/** Uma célula mais baixa do que isto junta-se à vizinha (44 px na escala do telemóvel). */
const MIN_CELL = 30;
/** Altura mínima de um bloco, em minutos, para caber o texto. */
const MIN_BLOCK = 30;
/** Sem nenhum bloco do professor para imitar. */
export const FALLBACK_DURATION = 50;

export function toMinutes(time: string): number {
    const [hours, minutes] = time.split(':').map(Number);

    return hours * 60 + minutes;
}

export function toTime(minutes: number): string {
    const safe = Math.min(Math.max(minutes, 0), 23 * 60 + 59);

    return `${String(Math.floor(safe / 60)).padStart(2, '0')}:${String(safe % 60).padStart(2, '0')}`;
}

export function overlaps(a: { startsAt: string; endsAt: string }, b: { startsAt: string; endsAt: string }): boolean {
    return a.startsAt < b.endsAt && b.startsAt < a.endsAt;
}

/** Das 8 às 18, alargado em horas certas até caber tudo o que está marcado. */
export function gridRange(days: GridDay[]): { start: number; end: number } {
    let start = DEFAULT_START;
    let end = DEFAULT_END;

    for (const item of days.flatMap((day) => day.items)) {
        start = Math.min(start, Math.floor(toMinutes(item.startsAt) / 60) * 60);
        end = Math.max(end, Math.ceil(toMinutes(item.endsAt) / 60) * 60);
    }

    return { start, end };
}

/** Os blocos de um dia, com os que se cruzam em faixas lado a lado. */
export function placeBlocks<T extends GridBlock>(items: T[]): PlacedBlock<T>[] {
    const sorted = items
        .map((item) => {
            const start = toMinutes(item.startsAt);

            return { item, start, end: Math.max(toMinutes(item.endsAt), start + MIN_BLOCK), lane: 0, lanes: 1 };
        })
        .sort((a, b) => a.start - b.start || b.end - a.end || a.item.key.localeCompare(b.item.key));

    let cluster: PlacedBlock<T>[] = [];
    let clusterEnd = -1;
    let laneEnds: number[] = [];
    const close = (): void => cluster.forEach((block) => (block.lanes = laneEnds.length));

    for (const block of sorted) {
        if (block.start >= clusterEnd) {
            close();
            cluster = [];
            laneEnds = [];
            clusterEnd = -1;
        }

        const free = laneEnds.findIndex((end) => end <= block.start);
        block.lane = free === -1 ? laneEnds.length : free;
        laneEnds[block.lane] = block.end;
        clusterEnd = Math.max(clusterEnd, block.end);
        cluster.push(block);
    }

    close();

    return sorted;
}

/**
 * As horas livres de um dia: o que sobra entre os blocos, partido nas horas certas. Cada célula
 * propõe um tempo da duração habitual, sem entrar pelo bloco seguinte.
 */
export function freeCells(day: GridDay, range: { start: number; end: number }, duration: number): FreeCell[] {
    if (day.closed) {
        return [];
    }

    const busy = placeBlocks(day.items).map(({ start, end }) => [start, end]);
    const gaps: [number, number][] = [];
    let cursor = range.start;

    for (const [start, end] of busy) {
        if (start > cursor) {
            gaps.push([cursor, start]);
        }

        cursor = Math.max(cursor, end);
    }

    if (cursor < range.end) {
        gaps.push([cursor, range.end]);
    }

    return gaps
        .filter(([start, end]) => end - start >= MIN_GAP)
        .flatMap(([start, end]) => {
            const starts = [start];

            for (let hour = (Math.floor(start / 60) + 1) * 60; hour < end; hour += 60) {
                // Nem um resto curto no princípio do intervalo, nem um no fim.
                if (hour - starts[starts.length - 1] >= MIN_CELL && end - hour >= MIN_CELL) {
                    starts.push(hour);
                }
            }

            // O último tempo do dia pode passar da última linha da grelha; antes de um bloco, nunca.
            const limit = end === range.end ? 24 * 60 - 1 : end;

            return starts.map((top, index) => ({
                key: `${day.weekday}-${toTime(top)}`,
                weekday: day.weekday,
                date: day.date,
                top,
                bottom: starts[index + 1] ?? end,
                startsAt: toTime(top),
                endsAt: toTime(Math.min(top + duration, limit)),
            }));
        });
}

/** A duração que o professor mais usa nos seus tempos; sem nenhum, 50 minutos. */
export function usualDuration(blocks: { startsAt: string; endsAt: string }[]): number {
    const counts = new Map<number, number>();

    for (const block of blocks) {
        const length = toMinutes(block.endsAt) - toMinutes(block.startsAt);

        if (length > 0) {
            counts.set(length, (counts.get(length) ?? 0) + 1);
        }
    }

    // Em empate, a mais curta: propor a menos é mais fácil de corrigir do que tapar o tempo seguinte.
    return [...counts.entries()].sort((a, b) => b[1] - a[1] || a[0] - b[0])[0]?.[0] ?? FALLBACK_DURATION;
}

/** A data de um dia da semana, a partir da segunda-feira. */
export function dateInWeek(monday: string, weekday: number): string {
    const date = new Date(`${monday}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() + weekday - 1);

    return date.toISOString().slice(0, 10);
}
