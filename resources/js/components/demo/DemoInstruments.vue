<script setup lang="ts">
import type { DemoInstrument } from '@/lib/demo';

/**
 * Os elementos de avaliação do exemplo e o estado de cada um, como o gerador
 * os deixou: o que conta, o diagnóstico que não conta e o que ficou em
 * correção (com a mensagem do próprio serviço que recusou concluí-lo).
 */
defineProps<{
    instruments: DemoInstrument[];
}>();

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC' });

function formatDate(value: string): string {
    return dateFormatter.format(new Date(`${value}T00:00:00Z`));
}
</script>

<template>
    <section aria-labelledby="demo-instruments-title" class="space-y-3" data-testid="demo-instruments">
        <h2 id="demo-instruments-title" class="text-[17px] leading-6 font-semibold">Elementos de avaliação ({{ instruments.length }})</h2>
        <ul class="divide-y divide-border overflow-hidden rounded-[10px] border border-border bg-card">
            <li v-for="instrument in instruments" :key="instrument.key" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 py-2 text-sm">
                <span class="min-w-0">
                    <span class="font-medium">{{ instrument.title }}</span>
                    <span class="ml-2 text-xs text-muted-foreground">{{ instrument.type }} · {{ formatDate(instrument.applied_on) }}</span>
                </span>
                <span class="text-xs">
                    <template v-if="instrument.is_diagnostic">Diagnóstico · não conta para a classificação</template>
                    <template v-else-if="instrument.completion_refused">{{ instrument.status_label }} · {{ instrument.completion_refused }}</template>
                    <template v-else>{{ instrument.status_label }}</template>
                </span>
            </li>
        </ul>
    </section>
</template>
