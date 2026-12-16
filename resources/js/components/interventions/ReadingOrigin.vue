<script setup lang="ts">
import { dayLabel } from '@/lib/assessmentAdaptations';
import type { ReadingSummary } from '@/lib/studentReading';

/**
 * «Nasce desta leitura»: o aviso do formulário pré-preenchido a partir da Análise (E17). A ligação é
 * facultativa: retira-se antes de gravar e o pedido fica como o habitual.
 */

defineProps<{ summary: ReadingSummary | null }>();

defineEmits<{ remove: [] }>();
</script>

<template>
    <div class="space-y-1 rounded-md border border-border bg-muted/30 p-3 text-sm" role="note" data-testid="reading-origin">
        <p class="font-medium">Nasce desta leitura:</p>
        <dl v-if="summary" class="grid gap-x-3 gap-y-0.5 text-xs sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted-foreground">Origem</dt>
            <dd>{{ summary.source ?? 'Momento que já não está disponível' }}</dd>
            <dt class="text-muted-foreground">Domínio</dt>
            <dd>{{ summary.domain ?? 'Domínio que já não está disponível' }}</dd>
            <dt class="text-muted-foreground">Critério</dt>
            <dd>{{ summary.criterion_label }}</dd>
            <dt class="text-muted-foreground">Data</dt>
            <dd>{{ dayLabel(summary.date) }}</dd>
        </dl>
        <p class="text-xs text-muted-foreground">Ao gravar, a estratégia guarda o que se viu. Os alunos, a estratégia e o enquadramento são decisão sua.</p>
        <button type="button" class="inline-flex min-h-11 items-center text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" data-testid="remove-reading" @click="$emit('remove')">
            Retirar a ligação à leitura
        </button>
    </div>
</template>
