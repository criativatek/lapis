<script setup lang="ts">
import { computed } from 'vue';
import { dayLabel } from '@/lib/assessmentAdaptations';
import { percent } from '@/lib/assessmentComparison';
import type { ReadingAnchorView } from '@/lib/studentReading';

/**
 * «O que se viu quando decidiu» (E17): a leitura guardada com a medida. Só mostra — não compara com
 * os resultados de hoje nem conclui. Os valores só chegam a quem lê os resultados.
 */

const props = defineProps<{ anchor: ReadingAnchorView; names: { id: number; name: string }[] }>();

/** A partir daqui a lista de valores nasce recolhida. */
const LONG_LIST = 6;

const values = computed(() => (props.anchor.reads_values ? (props.anchor.values ?? []) : []));

function nameOf(enrollmentId: number): string {
    return props.names.find((entry) => entry.id === enrollmentId)?.name ?? '(sem identidade)';
}
</script>

<template>
    <div class="space-y-1 rounded-md border border-border px-3 py-2 text-xs" data-testid="reading-anchor">
        <p class="font-medium tracking-wide text-muted-foreground uppercase">O que se viu quando decidiu</p>
        <p class="text-muted-foreground">{{ anchor.warning }}</p>
        <p>
            {{ anchor.source_label }}<template v-if="anchor.source_kind === 'live' && anchor.point_label">: {{ anchor.point_label }}</template>
            <template v-if="anchor.moment_reference_date"> ({{ dayLabel(anchor.moment_reference_date) }})</template>
            · lido em {{ dayLabel(anchor.read_on) }}
        </p>
        <p>{{ anchor.domain ?? 'Resultado global' }} · {{ anchor.criterion_label }}</p>

        <template v-if="anchor.reads_values">
            <p v-if="anchor.values === null" class="text-muted-foreground">Não foi possível ler os valores guardados.</p>
            <p v-else-if="values.length === 0" class="text-muted-foreground">Sem valores guardados para os alunos desta medida.</p>
            <details v-else :open="values.length <= LONG_LIST" data-testid="reading-anchor-values">
                <summary class="min-h-11 cursor-pointer py-3 font-medium">Valores de {{ values.length }} {{ values.length === 1 ? 'aluno' : 'alunos' }}</summary>
                <ul class="divide-y divide-border">
                    <li v-for="entry in values" :key="entry.enrollment_id" class="flex justify-between gap-3 py-1">
                        <span>{{ nameOf(entry.enrollment_id) }}</span>
                        <span class="shrink-0 tabular-nums">
                            <template v-if="entry.has_value">{{ percent(entry.value) }}<template v-if="entry.band_label"> · {{ entry.band_label }}</template></template>
                            <span v-else class="text-muted-foreground">sem dados</span>
                        </span>
                    </li>
                </ul>
            </details>
        </template>
    </div>
</template>
