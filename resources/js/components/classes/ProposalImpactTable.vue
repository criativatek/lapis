<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';
import { pct } from '@/lib/results';

/**
 * A tabela do impacto nas propostas abertas, por aluno e por período (antes e
 * depois). Partilhada pela migração de perfil e pela reassociação dos domínios:
 * as duas leem as mesmas células, com os mesmos textos.
 */
export type ImpactCell = {
    period_label: string;
    state: 'none' | 'kept' | 'refreshed';
    /** The normalized percentage, as the engine holds it. */
    before: string | null;
    after: string | null;
    /** Ready to show: the proposal read on the scale of the origin / of the target version. */
    before_text: string | null;
    after_text: string | null;
    changed: boolean;
};
export type ImpactRow = { name: string; class_number: number | null; cells: ImpactCell[]; changed: boolean; attending?: boolean };

const props = withDefaults(
    defineProps<{
        periods: string[];
        rows: ImpactRow[];
        /** Só quando a escala muda é que o resultado em percentagem por baixo ajuda a ler a mudança. */
        showResult?: boolean;
    }>(),
    { showResult: false },
);

// As colunas acumuladas não são períodos de avaliação.
const unitCount = computed(() => props.periods.filter((label) => !label.endsWith(' (acumulado)')).length);

// What the engine holds underneath, as a percentage of the maximum. "—" for a
// null (no computable result), never 0.
function normalized(cell: string | null): string {
    return pct(cell);
}
</script>

<template>
    <div class="space-y-2">
        <p v-if="unitCount > 1" class="text-sm text-muted-foreground">
            A partir do segundo período de avaliação, a proposta é a avaliação contínua até esse período.
        </p>
        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="px-3 py-2 font-medium" rowspan="2">Aluno</th>
                        <th v-for="label in periods" :key="label" class="border-l border-border px-3 py-2 text-center font-medium" colspan="2">
                            {{ label }}
                        </th>
                    </tr>
                    <tr class="text-xs text-muted-foreground">
                        <template v-for="label in periods" :key="`h-${label}`">
                            <th class="border-l border-border px-3 py-1 text-right font-normal">Antes</th>
                            <th class="px-3 py-1 text-right font-normal">Depois</th>
                        </template>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    <tr v-for="(row, rowIndex) in rows" :key="rowIndex" class="hover:bg-muted/20" :class="{ 'bg-amber-50/40 dark:bg-amber-950/20': row.changed }">
                        <td class="px-3 py-2 whitespace-nowrap">
                            <span class="text-muted-foreground">{{ row.class_number ?? '—' }}</span>
                            <span class="ml-2 font-medium">{{ row.name }}</span>
                            <span v-if="row.attending === false" class="block text-xs text-muted-foreground">não frequenta a disciplina</span>
                        </td>
                        <template v-for="(cell, index) in row.cells" :key="index">
                            <td class="border-l border-border px-3 py-2 text-right tabular-nums text-muted-foreground">
                                {{ cell.state === 'none' ? '—' : (cell.before_text ?? '—') }}
                                <span v-if="cell.state === 'refreshed' && showResult" class="block text-[11px]">
                                    resultado {{ normalized(cell.before) }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                <span v-if="cell.state === 'none'" class="text-muted-foreground">—</span>
                                <span v-else-if="cell.state === 'kept'" class="text-xs text-muted-foreground" title="Decisão confirmada ou publicada — mantida como foi tomada">
                                    mantida
                                </span>
                                <span v-else-if="cell.changed" class="inline-flex flex-col items-end">
                                    <span class="inline-flex items-center gap-1 font-semibold text-amber-700 dark:text-amber-400">
                                        {{ cell.after_text ?? '—' }}
                                        <TriangleAlert class="size-3" aria-hidden="true" />
                                        <span class="text-xs font-normal">alterado</span>
                                    </span>
                                    <span v-if="showResult" class="text-[11px] font-normal text-muted-foreground">
                                        resultado {{ normalized(cell.after) }}
                                    </span>
                                </span>
                                <span v-else class="text-muted-foreground">
                                    {{ cell.after_text ?? '—' }}
                                </span>
                            </td>
                        </template>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
