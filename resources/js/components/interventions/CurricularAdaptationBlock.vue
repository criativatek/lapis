<script setup lang="ts">
import { computed } from 'vue';
import type { CurricularAdaptation } from '@/lib/curricularAdaptation';

/**
 * O bloco «Adaptação curricular» de uma medida, para ler: só os elementos escritos, pela ordem em
 * que servem a quem a implementa. Faz parte da «Concretização para o aluno», sempre à parte da
 * designação legal. Nunca no Mapa de Medidas nem em documentos da turma.
 */
const props = defineProps<{ adaptation: CurricularAdaptation }>();

const elements = computed(() =>
    [
        { label: 'O que se adapta', text: props.adaptation.changes },
        { label: 'O que se espera do aluno', text: props.adaptation.expectations },
        { label: 'Estratégias e recursos', text: props.adaptation.strategies },
        { label: 'Como se avalia', text: props.adaptation.assessment },
    ].filter((element): element is { label: string; text: string } => element.text !== null && element.text.trim() !== ''),
);
</script>

<template>
    <dl v-if="elements.length > 0" class="space-y-1.5 text-sm" data-testid="curricular-adaptation">
        <div v-for="element in elements" :key="element.label">
            <dt class="text-xs font-medium text-muted-foreground">{{ element.label }}</dt>
            <dd class="break-words whitespace-pre-line">{{ element.text }}</dd>
        </div>
    </dl>
</template>
