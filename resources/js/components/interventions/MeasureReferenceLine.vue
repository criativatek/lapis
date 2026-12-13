<script setup lang="ts">
/**
 * UMA MEDIDA JÁ REGISTADA, LIDA PELA LEI: grupo · designação · referência
 * (contributo 3). O mesmo componente em todas as áreas que mostram medidas — a
 * lista das Estratégias e Medidas, a ficha do aluno, o separador «Medidas e
 * adaptações», as medidas do acompanhamento do lado da turma.
 *
 * Só o catálogo, na redação da data de início do registo. A CONCRETIZAÇÃO para o
 * aluno (estratégia, adaptações em aula, contexto) não passa por aqui: quem
 * mostra esta linha mostra-a à parte, com o seu próprio título.
 */
import type { MeasureReference } from '@/lib/measureReferences';

withDefaults(
    defineProps<{
        reference: MeasureReference;
        /** Mostrar o grupo («Medidas seletivas — artigo 9.º») por cima da designação. */
        showGroup?: boolean;
        /** Mostrar a redação da lei («DL 54/2018, na redação do DL 62/2023»). */
        showWording?: boolean;
    }>(),
    { showGroup: true, showWording: false },
);
</script>

<template>
    <span class="block min-w-0 break-words" data-testid="measure-reference">
        <span v-if="showGroup" class="block text-xs text-muted-foreground" data-testid="measure-reference-group">{{ reference.group_label }}</span>
        <span class="font-medium">{{ reference.label }}</span>
        <span v-if="reference.reference" class="text-muted-foreground" data-testid="measure-reference-citation"> · {{ reference.reference }}</span>
        <span v-if="showWording && reference.wording" class="block text-xs text-muted-foreground">{{ reference.wording }}</span>
    </span>
</template>
