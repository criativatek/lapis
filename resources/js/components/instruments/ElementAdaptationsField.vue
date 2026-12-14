<script setup lang="ts">
import { watch } from 'vue';
import AssessmentAdaptationsNotice from '@/components/interventions/AssessmentAdaptationsNotice.vue';
import { useElementAdaptations } from '@/composables/useElementAdaptations';
import type { AssessmentAdaptations } from '@/lib/assessmentAdaptations';

/**
 * As adaptações à avaliação dentro do formulário do elemento: reage à data e à turma escolhidas,
 * antes de gravar. Sem adaptações nessa data não mostra nada.
 */
const props = defineProps<{
    classUlid: string;
    date: string;
    elementUlid?: string;
    /** A leitura que veio com a página (ausente quando não há nenhuma), para a data gravada. */
    initial?: AssessmentAdaptations;
    initialDate?: string;
}>();

const { adaptations, loading, failed, retry } = useElementAdaptations({
    classUlid: () => props.classUlid,
    date: () => props.date,
    element: () => props.elementUlid,
    initial: props.initial,
    initialDate: props.initialDate,
});

// Depois de gravar, a página recebe a leitura nova da data gravada: é essa que vale.
watch(() => props.initial, (value) => {
    if (props.initialDate === props.date) {
        adaptations.value = value ?? null;
    }
});
</script>

<template>
    <div aria-live="polite" data-testid="element-adaptations">
        <AssessmentAdaptationsNotice v-if="adaptations" :adaptations="adaptations" />
        <p v-else-if="loading" class="text-xs text-muted-foreground">A ler as adaptações em vigor nesta data…</p>
        <p v-else-if="failed" class="text-xs text-muted-foreground">
            Não foi possível ler as adaptações em vigor nesta data. Pode continuar a preparar o elemento.
            <button type="button" class="min-h-11 text-primary underline underline-offset-4" @click="retry">Tentar novamente</button>
        </p>
    </div>
</template>
