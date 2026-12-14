import type { ChartConfiguration } from 'chart.js';
import { CHART_FONT, DOMAIN_PALETTE, chromeColours } from '@/lib/chartTheme';
import { isNumericIndicator, shortDate } from '@/lib/studentGoals';
import type { GoalIndicator, GoalObservation } from '@/lib/studentGoals';

/**
 * «Ao longo do tempo» (EE11): as observações de um objetivo — e do anterior, se este o
 * continua —, por ordem de data.
 *
 * SÓ O QUE FOI REGISTADO: nenhuma média, tendência, interpolação ou «progresso». Os pontos do
 * gráfico nunca se unem, e um intervalo sem observações fica vazio.
 */
export type TimedReading = Pick<GoalObservation, 'ulid' | 'observed_on' | 'value' | 'value_label' | 'scale_label' | 'autonomy_label' | 'performance_label'>;

export type PreviousInTime = { indicator: GoalIndicator; observations: TimedReading[] };

/** Um objetivo na linha do tempo: `previous` é o anterior, de que o outro é a continuação. */
export type Segment = { key: 'previous' | 'current'; indicator: GoalIndicator; observations: TimedReading[] };

/** A partir de quantas observações (as que a vista mostra) há alguma coisa a ver ao longo do tempo. */
export const MINIMUM_OBSERVATIONS = 3;

const DAY = 86_400_000;

/** Da mais antiga para a mais recente; no mesmo dia, pela ordem em que se registaram (os ULID crescem). */
export function chronological(observations: TimedReading[]): TimedReading[] {
    return [...observations].sort((a, b) => (a.observed_on + a.ulid < b.observed_on + b.ulid ? -1 : 1));
}

/** A leitura do indicador. Num objetivo cujo indicador É a autonomia, é esse nível; na narrativa, não há. */
export function indicatorReading(observation: TimedReading, indicator: GoalIndicator): string | null {
    return observation.value_label ?? observation.scale_label ?? (indicator.type === 'autonomy_level' ? observation.autonomy_label : null);
}

/** O dia como número, sem fusos: a distância entre pontos é a distância real entre as datas. */
export function dayNumber(date: string): number {
    return Date.parse(`${date}T00:00:00Z`) / DAY;
}

export function dayFromNumber(day: number): string {
    return new Date(day * DAY).toISOString().slice(0, 10);
}

/** «12,5» (como o servidor o escreve) → 12.5. */
function parse(value: string): number {
    return Number(value.replace(',', '.'));
}

function measured(segment: Segment): TimedReading[] {
    return isNumericIndicator(segment.indicator.type) ? segment.observations.filter((observation) => observation.value !== null) : [];
}

/**
 * Os gráficos a desenhar, cada um com os objetivos que partilham o eixo. Só indicadores
 * numéricos com valores. Dois objetivos só partilham o eixo se medirem a mesma coisa: o mesmo
 * tipo e a mesma unidade; senão, um gráfico para cada um.
 */
export function chartGroups(segments: Segment[]): Segment[][] {
    const drawable = segments.filter((segment) => measured(segment).length > 0);
    const [first, second] = drawable;

    if (second === undefined) {
        return drawable.map((segment) => [segment]);
    }

    const sameAxis = first.indicator.type === second.indicator.type && (first.indicator.unit ?? '') === (second.indicator.unit ?? '');

    return sameAxis ? [drawable] : [[first], [second]];
}

export type GoalChart = { config: ChartConfiguration; points: (TimedReading | null)[][] };

/**
 * Pontos nas datas reais, o alvo a tracejado e, com dois objetivos, a marca do dia em que o
 * novo começou. `points` diz que observação está em cada ponto (nula no alvo e na marca).
 */
export function goalChart(group: Segment[], continuedOn: string | null): GoalChart {
    const chrome = chromeColours();
    const boundary = group.length > 1 && continuedOn !== null ? dayNumber(continuedOn) : null;
    const days = [...group.flatMap((segment) => measured(segment).map((observation) => dayNumber(observation.observed_on))), ...(boundary === null ? [] : [boundary])];
    const [first, last] = [Math.min(...days), Math.max(...days)];
    // Uma folga, para os pontos das pontas se verem inteiros.
    const margin = Math.max(1, (last - first) * 0.04);
    const [start, end] = [first - margin, last + margin];
    const numbers = group.flatMap((segment) => [...measured(segment).map((observation) => parse(String(observation.value))), ...(segment.indicator.target === null ? [] : [parse(segment.indicator.target)])]);
    // Começa sempre em zero, para não exagerar diferenças pequenas.
    const top = group[0].indicator.type === 'percentage' ? 100 : Math.max(1, Math.ceil(Math.max(...numbers) * 1.1));

    const datasets: Record<string, unknown>[] = [];
    const points: GoalChart['points'] = [];

    for (const segment of group) {
        const colour = segment.key === 'previous' ? chrome.muted : DOMAIN_PALETTE[0];
        const observations = measured(segment);

        datasets.push({
            data: observations.map((observation) => ({ x: dayNumber(observation.observed_on), y: parse(String(observation.value)) })),
            // NUNCA uma linha entre observações: entre duas datas não se sabe nada.
            showLine: false,
            // Um ponto no limite do eixo (0 % ou 100 %) desenha-se inteiro.
            clip: false,
            pointStyle: segment.key === 'previous' ? 'rectRot' : 'circle',
            pointRadius: 5,
            pointHoverRadius: 7,
            pointHitRadius: 12,
            pointBackgroundColor: colour,
            pointBorderColor: colour,
        });
        points.push(observations);

        if (segment.indicator.target !== null) {
            const target = parse(segment.indicator.target);
            const from = segment.key === 'current' && boundary !== null ? boundary : start;
            const to = segment.key === 'previous' && boundary !== null ? boundary : end;

            datasets.push(guide([{ x: from, y: target }, { x: to, y: target }], colour, [6, 4]));
            points.push([null, null]);
        }
    }

    if (boundary !== null) {
        datasets.push(guide([{ x: boundary, y: 0 }, { x: boundary, y: top }], chrome.muted, []));
        points.push([null, null]);
    }

    const ticks = { color: chrome.muted, font: { ...CHART_FONT, size: 11, weight: 400 }, padding: 6 };

    return {
        points,
        config: {
            type: 'line',
            data: { datasets },
            options: {
                scales: {
                    x: {
                        type: 'linear',
                        min: start,
                        max: end,
                        border: { display: false },
                        grid: { display: false },
                        // Só datas que existem: a primeira e a última. As outras leem-se no ponto e na tabela.
                        afterBuildTicks: (axis: { ticks: { value: number }[] }) => {
                            axis.ticks = [...new Set([first, last])].map((value) => ({ value }));
                        },
                        ticks: { ...ticks, maxRotation: 0, autoSkip: false, callback: (value: string | number) => shortDate(dayFromNumber(Number(value))) },
                    },
                    y: {
                        min: 0,
                        max: top,
                        border: { display: false },
                        grid: { color: chrome.grid, drawTicks: false },
                        ticks: { ...ticks, maxTicksLimit: 6, includeBounds: false, callback: (value: string | number) => String(value).replace('.', ',') + suffix(group[0].indicator.type) },
                    },
                },
            },
        } as unknown as ChartConfiguration,
    };
}

function guide(data: { x: number; y: number }[], colour: string, dash: number[]): Record<string, unknown> {
    return { data, showLine: true, borderColor: colour, borderWidth: 1.5, borderDash: dash, pointRadius: 0, pointHoverRadius: 0, pointHitRadius: 0 };
}

function suffix(type: string): string {
    return type === 'percentage' ? ' %' : type === 'duration' ? ' min' : '';
}
