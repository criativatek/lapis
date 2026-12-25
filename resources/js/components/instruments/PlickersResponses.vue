<script setup lang="ts">
import type { PlickersDistribution } from '@/types/resultsAnalysis';

/**
 * «Respostas no Plickers» — quantos alunos escolheram cada alternativa, tal como o
 * ficheiro importado o diz. SÓ NÚMEROS e agregados: sem nomes, sem causas
 * («distrator», «confusão») e sem cores de alerta (DR-7). A alternativa correta
 * leva o texto «correta», não só um destaque. «Sem resposta» é uma linha à parte:
 * não é resposta errada nem zero.
 */
defineProps<{ distribution: PlickersDistribution }>();

function percent(value: string | null): string {
    return value === null ? '—' : `${value.replace('.', ',')} %`;
}

/** Comprimento da barra: escala absoluta 0–100. */
function barWidth(value: string | null): string {
    return value === null ? '0%' : `${Math.min(100, Math.max(0, Number(value)))}%`;
}
</script>

<template>
    <div class="space-y-3 border-t pt-4" data-testid="plickers-responses">
        <h3 class="text-sm font-semibold">Respostas no Plickers</h3>

        <p class="text-xs text-muted-foreground" data-testid="plickers-scope">
            Respostas do ficheiro importado, de {{ distribution.in_file }}
            {{ distribution.in_file === 1 ? 'aluno' : 'alunos' }} desta análise.
            <template v-if="distribution.not_in_file > 0">
                <span data-testid="plickers-not-in-file">
                    {{ distribution.not_in_file }}
                    {{ distribution.not_in_file === 1 ? 'não constava' : 'não constavam' }} do ficheiro e não entra{{ distribution.not_in_file === 1 ? '' : 'm' }} nas contagens.
                </span>
            </template>
        </p>

        <p v-for="note in distribution.notes" :key="note" class="text-xs text-muted-foreground" data-testid="plickers-note">{{ note }}</p>

        <p v-if="distribution.questions.length === 0" class="text-sm text-muted-foreground" data-testid="plickers-empty">
            Nenhuma questão deste elemento de avaliação pôde ser associada às respostas do ficheiro.
        </p>

        <div v-else class="grid gap-4 md:grid-cols-2">
            <div
                v-for="(question, index) in distribution.questions"
                :key="`${question.code}-${index}`"
                class="overflow-x-auto rounded-md border"
                data-testid="plickers-question"
            >
                <table class="w-full text-sm">
                    <caption class="px-3 pt-2 text-left font-medium">
                        {{ question.code }}
                        <span v-if="!question.has_answer_key" class="block text-xs font-normal text-muted-foreground" data-testid="plickers-no-key">
                            Sem resposta correta definida no ficheiro: só se mostra a distribuição.
                        </span>
                    </caption>
                    <thead>
                        <tr class="text-xs text-muted-foreground">
                            <th scope="col" class="px-3 py-1.5 text-left font-medium">Alternativa</th>
                            <th scope="col" class="px-3 py-1.5 text-right font-medium">Alunos</th>
                            <th scope="col" class="px-3 py-1.5 text-right font-medium">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="option in question.options" :key="option.letter" data-testid="plickers-option">
                            <th scope="row" class="px-3 py-1.5 text-left font-medium whitespace-nowrap">
                                {{ option.letter }}
                                <span v-if="option.is_correct" class="ml-1 text-xs font-normal">(correta)</span>
                            </th>
                            <td class="px-3 py-1.5 text-right tabular-nums" data-testid="plickers-count">{{ option.count }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums">
                                <span data-testid="plickers-percent">{{ percent(option.percent) }}</span>
                                <div class="mt-1 ml-auto h-1.5 w-20 rounded bg-muted" aria-hidden="true">
                                    <div class="h-full rounded bg-primary/70" :style="{ width: barWidth(option.percent) }" />
                                </div>
                            </td>
                        </tr>
                        <tr class="border-t" data-testid="plickers-unanswered">
                            <th scope="row" class="px-3 py-1.5 text-left font-medium whitespace-nowrap">Sem resposta</th>
                            <td class="px-3 py-1.5 text-right tabular-nums" data-testid="plickers-count">{{ question.unanswered }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums" data-testid="plickers-percent">{{ percent(question.unanswered_percent) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
