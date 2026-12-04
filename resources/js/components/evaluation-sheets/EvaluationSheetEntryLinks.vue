<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Download, Printer } from '@lucide/vue';
import InovarFileUnavailableNote from '@/components/evaluation-sheets/InovarFileUnavailableNote.vue';
import type { EvaluationSheetHistoryEntry } from '@/types';

/**
 * As saídas de UMA pauta guardada: o ficheiro do Inovar, se o houve, e a
 * exportação do que ficou guardado. Partilhado pelas pautas anteriores à
 * consolidação e pelas leituras de cada momento — a mesma lista de saídas,
 * lida só do registo congelado.
 */
defineProps<{
    classUlid: string;
    entry: EvaluationSheetHistoryEntry;
}>();
</script>

<template>
    <div class="flex flex-col items-end gap-1">
        <!-- UMA NAVEGAÇÃO NORMAL, não uma visita Inertia: um ficheiro não volta
             por uma visita Inertia — o cliente exige uma resposta Inertia e
             deita fora tudo o resto, e o botão pareceria não fazer nada. O
             ficheiro vive em disco privado e esta rota é a única porta:
             autoriza a turma e confirma que o registo é dela. -->
        <InovarFileUnavailableNote v-if="entry.inovar_file_unavailable" />

        <a
            v-if="entry.has_file"
            :href="`/classes/${classUlid}/pauta-avaliacao/historico/${entry.ulid}/ficheiro`"
            class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs font-medium hover:bg-muted/40"
        >
            <Download class="size-3.5" />
            Grelha do Inovar
        </a>

        <!-- ESTE MOMENTO, EM FICHEIRO. Gerado a partir do que ficou guardado e
             de mais nada: alterar a pauta atual depois disto não muda uma
             célula do que sai daqui. -->
        <div class="flex flex-wrap items-center justify-end gap-1">
            <span class="text-[11px] text-muted-foreground">Exportar:</span>
            <a
                :href="`/classes/${classUlid}/pauta-avaliacao/historico/${entry.ulid}/csv`"
                class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs font-medium hover:bg-muted/40"
                :aria-label="`Exportar ${entry.moment_label} (${entry.scope_label}) em CSV`"
            >
                <Download class="size-3.5" />
                CSV
            </a>
            <a
                :href="`/classes/${classUlid}/pauta-avaliacao/historico/${entry.ulid}/xlsx`"
                class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs font-medium hover:bg-muted/40"
                :aria-label="`Exportar ${entry.moment_label} (${entry.scope_label}) em Excel`"
            >
                <Download class="size-3.5" />
                Excel
            </a>
            <Link
                :href="`/classes/${classUlid}/pauta-avaliacao/historico/${entry.ulid}/impressao`"
                class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs font-medium hover:bg-muted/40"
                :aria-label="`Grelha para imprimir de ${entry.moment_label} (${entry.scope_label})`"
            >
                <Printer class="size-3.5" />
                Grelha para imprimir
            </Link>
        </div>
    </div>
</template>
