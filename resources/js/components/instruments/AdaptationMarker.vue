<script setup lang="ts">
import { SlidersHorizontal } from '@lucide/vue';
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import type { MarkerAdaptation } from '@/lib/assessmentAdaptations';

/**
 * O marcador discreto junto ao nome, na grelha: este aluno tem adaptações à avaliação em vigor à
 * data do elemento. Abre-se com o rato, com o toque ou com o teclado (Enter/Espaço; Esc fecha e
 * devolve o foco). Informação de trabalho, nunca um rótulo: não entra em nenhum cálculo, não sai
 * no papel e pode esconder-se.
 *
 * Num PORTAL, porque a coluna «Aluno» é fixa e o painel da grelha corta o que transborda.
 */
defineProps<{
    studentName: string;
    adaptations: MarkerAdaptation[];
}>();
</script>

<template>
    <PopoverRoot>
        <PopoverTrigger as-child>
            <button
                type="button"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded-sm text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring pointer-coarse:min-h-11 pointer-coarse:min-w-11 print:hidden"
                :aria-label="`Adaptações à avaliação de ${studentName}`"
                title="Adaptações à avaliação"
                data-testid="adaptation-marker"
            >
                <SlidersHorizontal class="size-3.5" aria-hidden="true" />
            </button>
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                side="bottom"
                align="start"
                :side-offset="4"
                :collision-padding="8"
                class="z-50 max-h-[60vh] w-80 max-w-[calc(100vw-1rem)] space-y-2 overflow-y-auto rounded-md border border-border bg-popover p-3 text-sm text-popover-foreground shadow-md outline-none print:hidden"
                :aria-label="`Adaptações à avaliação de ${studentName}`"
                data-testid="adaptation-marker-content"
            >
                <p class="text-xs font-medium text-muted-foreground">Adaptações à avaliação em vigor</p>
                <ul class="space-y-2">
                    <li v-for="adaptation in adaptations" :key="`${adaptation.label}-${adaptation.reference}`" class="break-words">
                        <span class="font-medium">{{ adaptation.label }}</span>
                        <span v-if="adaptation.reference" class="text-xs text-muted-foreground"> ({{ adaptation.reference }})</span>
                        <p v-for="(text, index) in adaptation.how" :key="index" class="mt-1 whitespace-pre-line text-muted-foreground">
                            <span class="font-medium text-foreground">Como se avalia:</span> {{ text }}
                        </p>
                    </li>
                </ul>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
