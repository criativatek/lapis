<script setup lang="ts">
import { computed } from 'vue';
import type { DemoInstrument } from '@/lib/demo';

/**
 * Os elementos de avaliação do exemplo e o estado de cada um, como o gerador
 * os deixou: o que conta, o diagnóstico que não conta e o que ficou em
 * correção (com a mensagem do próprio serviço que recusou concluí-lo). Com o
 * recálculo livre, as classificações por registar contadas sobre as alterações.
 */
const props = defineProps<{
    instruments: DemoInstrument[];
}>();

// Com o recálculo livre: as classificações por registar contam as células alteradas; o estado é o do exemplo original.
const recalculated = computed(() => props.instruments.some((instrument) => instrument.recalculated === true));

function pendingText(pending: number): string {
    if (pending === 0) {
        return 'todas as classificações registadas';
    }

    return pending === 1 ? '1 aluno com classificações por registar' : `${pending} alunos com classificações por registar`;
}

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
                    <template v-else-if="instrument.recalculated">{{ instrument.status_label }} · {{ pendingText(instrument.pending) }}</template>
                    <template v-else-if="instrument.completion_refused">{{ instrument.status_label }} · {{ instrument.completion_refused }}</template>
                    <template v-else>{{ instrument.status_label }}</template>
                </span>
            </li>
        </ul>
        <p v-if="recalculated" class="text-xs text-muted-foreground" data-testid="demo-instruments-recalculated">
            Com as alterações experimentadas. O estado de cada elemento é o do exemplo original: concluir a correção é um
            passo do professor, que o recálculo não dá.
        </p>
    </section>
</template>
