<script setup lang="ts">
import { computed } from 'vue';
import StatChart from '@/components/charts/StatChart.vue';
import type { TooltipContent } from '@/lib/chartTheme';
import { MINIMUM_OBSERVATIONS, chartGroups, chronological, goalChart, indicatorReading } from '@/lib/goalTimeline';
import type { GoalChart, PreviousInTime, Segment } from '@/lib/goalTimeline';
import { shortDate } from '@/lib/studentGoals';
import type { StudentGoal } from '@/lib/studentGoals';

/**
 * «Ao longo do tempo» (EE11), na página de um objetivo: uma linha por observação, com as três
 * leituras SEPARADAS — o indicador, a autonomia, o desempenho. Nos indicadores numéricos, também
 * um gráfico de pontos nas datas reais, com o alvo. Nada se calcula: nem média, nem tendência,
 * nem progresso; e nada se cruza com medidas, classificações ou outros alunos.
 *
 * Num objetivo que continua outro, mostra também o anterior, separado pela data em que este
 * começou — só quando o servidor o envia (quem lê já o lia por inteiro).
 */
const props = defineProps<{
    goal: Pick<StudentGoal, 'starts_on' | 'indicator' | 'observations'>;
    previous: PreviousInTime | null;
}>();

const SEGMENT_LABELS = { previous: 'Objetivo anterior', current: 'Este objetivo' };

const segments = computed<Segment[]>(() => [
    ...(props.previous !== null && props.previous.observations.length > 0
        ? [{ key: 'previous' as const, indicator: props.previous.indicator, observations: chronological(props.previous.observations) }]
        : []),
    { key: 'current' as const, indicator: props.goal.indicator, observations: chronological(props.goal.observations) },
]);

const total = computed(() => segments.value.reduce((sum, segment) => sum + segment.observations.length, 0));
const continued = computed(() => segments.value.length > 1);

const charts = computed(() =>
    chartGroups(segments.value).map((group) => ({
        group,
        chart: goalChart(group, props.goal.starts_on),
        title: group.length === 1 && continued.value ? `${SEGMENT_LABELS[group[0].key]}: ${group[0].indicator.label}` : group[0].indicator.label,
        rows: group.flatMap((segment) =>
            segment.observations
                .filter((observation) => observation.value_label !== null)
                .map((observation) => [shortDate(observation.observed_on), String(observation.value_label), ...(group.length > 1 ? [SEGMENT_LABELS[segment.key]] : [])]),
        ),
    })),
);

function summary(entry: (typeof charts.value)[number]): string {
    const targets = entry.group
        .filter((segment) => segment.indicator.target_label)
        .map((segment) => `alvo ${segment.indicator.target_label}${entry.group.length > 1 ? ` (${SEGMENT_LABELS[segment.key].toLowerCase()})` : ''}`);

    return [`${entry.title}: ${entry.rows.length === 1 ? '1 valor' : `${entry.rows.length} valores`} nas datas das observações`, ...targets].join('; ');
}

function tooltip(chart: GoalChart, dataIndex: number, datasetIndex: number): TooltipContent | null {
    const observation = chart.points[datasetIndex]?.[dataIndex] ?? null;

    return observation === null ? null : { title: shortDate(observation.observed_on), rows: [{ label: 'Valor', value: String(observation.value_label), strong: true }] };
}
</script>

<template>
    <section v-if="total >= MINIMUM_OBSERVATIONS" class="space-y-3 pt-2" aria-labelledby="goal-timeline-title" data-testid="goal-timeline">
        <h2 id="goal-timeline-title" class="text-sm font-semibold">Ao longo do tempo</h2>

        <figure v-for="entry in charts" :key="entry.group[0].key" class="space-y-2 rounded-lg border border-border p-3" data-testid="goal-timeline-chart">
            <figcaption class="space-y-1 text-xs text-muted-foreground">
                <p class="font-medium text-foreground">{{ entry.title }}</p>
                <p v-for="segment in entry.group" :key="segment.key">
                    <span aria-hidden="true">{{ segment.key === 'previous' ? '◆' : '●' }}</span>
                    {{ entry.group.length > 1 ? SEGMENT_LABELS[segment.key] : 'Observações' }}<template v-if="segment.indicator.target_label">
                        · alvo {{ segment.indicator.target_label }} (a tracejado)</template
                    >
                </p>
                <p v-if="entry.group.length > 1"><span aria-hidden="true">|</span> Início deste objetivo, a {{ shortDate(goal.starts_on) }}</p>
            </figcaption>
            <StatChart
                :config="entry.chart.config"
                :tooltip="(dataIndex, datasetIndex) => tooltip(entry.chart, dataIndex, datasetIndex)"
                :summary="summary(entry)"
                :headers="['Data', 'Valor', ...(entry.group.length > 1 ? ['Objetivo'] : [])]"
                :rows="entry.rows"
                height-class="h-52"
            />
        </figure>

        <table class="w-full table-fixed border-collapse text-left text-xs sm:text-sm" data-testid="goal-timeline-table">
            <caption class="sr-only">Observações por ordem de data, com as três leituras</caption>
            <thead>
                <tr class="border-b border-border text-xs text-muted-foreground">
                    <th scope="col" class="w-[5.25rem] py-2 pr-2 font-medium sm:w-28">Data</th>
                    <th scope="col" class="py-2 pr-2 font-medium">Indicador</th>
                    <th scope="col" class="py-2 pr-2 font-medium">Autonomia</th>
                    <th scope="col" class="py-2 font-medium">Desempenho</th>
                </tr>
            </thead>
            <tbody v-for="segment in segments" :key="segment.key" :data-testid="`goal-timeline-${segment.key}`">
                <tr v-if="continued" class="bg-muted/50">
                    <th colspan="4" scope="rowgroup" class="px-2 py-2 text-xs font-medium">
                        {{ SEGMENT_LABELS[segment.key] }}<template v-if="segment.key === 'current'">, desde {{ shortDate(goal.starts_on) }}</template>
                        <span class="font-normal text-muted-foreground"> · {{ segment.indicator.label }}</span>
                    </th>
                </tr>
                <tr v-for="observation in segment.observations" :key="observation.ulid" class="border-b border-border align-top">
                    <th scope="row" class="py-2 pr-2 font-medium whitespace-nowrap tabular-nums">{{ shortDate(observation.observed_on) }}</th>
                    <td
                        v-for="(reading, index) in [indicatorReading(observation, segment.indicator), observation.autonomy_label, observation.performance_label]"
                        :key="index"
                        class="py-2 pr-2 wrap-anywhere"
                    >
                        <template v-if="reading">{{ reading }}</template>
                        <span v-else class="text-muted-foreground"><span aria-hidden="true">—</span><span class="sr-only">sem registo</span></span>
                    </td>
                </tr>
            </tbody>
        </table>
        <p class="text-xs text-muted-foreground">«—» quer dizer que essa leitura não foi registada nesse dia. Entre duas datas seguidas não há observações registadas.</p>
    </section>
</template>
