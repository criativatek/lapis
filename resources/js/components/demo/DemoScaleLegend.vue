<script setup lang="ts">
import { computed } from 'vue';
import { bandLabel, levelDistribution } from '@/lib/demo';
import type { DemoDomain, DemoScale, DemoSheet } from '@/lib/demo';
import { pct } from '@/lib/results';

/**
 * A escala e as ponderações do exemplo, como o snapshot as traz.
 *
 * As bandas são as da «Escala 1 a 5» do sistema; as ponderações são
 * FICTÍCIAS e ditas como exemplo, sem caráter normativo.
 */
const props = defineProps<{
    scale: DemoScale;
    domains: DemoDomain[];
    sheet: DemoSheet;
}>();

const distribution = computed(() => levelDistribution(props.sheet, props.scale));
</script>

<template>
    <section aria-labelledby="demo-scale-title" class="space-y-3 rounded-[10px] border border-border bg-card p-4" data-testid="demo-scale">
        <h2 id="demo-scale-title" class="text-[17px] leading-6 font-semibold">{{ scale.name }} e ponderações do exemplo</h2>
        <div class="grid gap-4 sm:grid-cols-2">
            <table class="text-sm tabular-nums">
                <caption class="mb-1 text-left text-xs font-semibold text-muted-foreground">Níveis e percentagens</caption>
                <thead class="sr-only">
                    <tr>
                        <th scope="col">Nível</th>
                        <th scope="col">Percentagem</th>
                        <th scope="col">Alunos com esta proposta</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="level in scale.levels" :key="level.code">
                        <th scope="row" class="py-0.5 pr-3 text-left font-medium">{{ level.code }} — {{ level.label }}</th>
                        <td class="py-0.5 pr-3">{{ bandLabel(level) }}</td>
                        <td class="py-0.5 text-muted-foreground" :data-testid="`demo-level-count-${level.code}`">
                            {{ distribution.find((entry) => entry.code === level.code)?.count ?? 0 }}
                            {{ (distribution.find((entry) => entry.code === level.code)?.count ?? 0) === 1 ? 'aluno' : 'alunos' }}
                        </td>
                    </tr>
                </tbody>
            </table>
            <table class="text-sm tabular-nums">
                <caption class="mb-1 text-left text-xs font-semibold text-muted-foreground">Ponderações (exemplo fictício)</caption>
                <thead class="sr-only">
                    <tr>
                        <th scope="col">Domínio</th>
                        <th scope="col">Ponderação</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="domain in domains" :key="domain.key">
                        <th scope="row" class="py-0.5 pr-3 text-left font-medium">{{ domain.name }}</th>
                        <td class="py-0.5">{{ pct(domain.weight_percent) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="text-xs text-muted-foreground">As ponderações são inventadas para o exemplo e não são critérios oficiais.</p>
    </section>
</template>
