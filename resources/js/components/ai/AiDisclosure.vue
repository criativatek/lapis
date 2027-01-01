<script setup lang="ts">
import { Info } from '@lucide/vue';

/**
 * The one sentence that goes under an AI answer in this application.
 *
 * ONE COMPONENT SO THE SENTENCES STAY TOGETHER. The wording is load-bearing:
 * it says the assistant can be wrong, and that the teacher checks before
 * using (§8). `context` only adapts it to what was asked for; the variants
 * live side by side here so that screens do not drift apart.
 *
 * IT IS NOT A WARNING BANNER. Muted, small, and below the answer rather than
 * above it: a notice a teacher has to read past before every reading is a
 * notice they stop seeing after the second one.
 */
const SENTENCES = {
    analysis: 'A IA apoia a análise e pode cometer erros. As decisões pedagógicas continuam a ser do professor.',
    strategies: 'A IA apoia a escolha de estratégias e pode cometer erros. Avalie cada sugestão antes de a usar.',
    rewrite: 'A IA apoia a redação e pode cometer erros. Reveja o texto proposto antes de o usar.',
};

withDefaults(
    defineProps<{ context?: keyof typeof SENTENCES; pseudonymised?: boolean; aggregated?: boolean }>(),
    { context: 'analysis', pseudonymised: false, aggregated: false },
);
</script>

<template>
    <p class="mt-3 flex items-start gap-1.5 text-xs text-muted-foreground">
        <Info aria-hidden="true" class="mt-0.5 size-3.5 shrink-0" />
        <span>
            {{ SENTENCES[context] }}
            <!-- «Pseudonimizados», never «anónimos». The rows carry no name,
                 but the teacher holding the class list can still tell who is
                 who — claiming anonymity would be claiming something this
                 feature does not do. -->
            <template v-if="pseudonymised">
                Os dados enviados são pseudonimizados: não incluem nomes, números nem outros identificadores de alunos.
            </template>
            <!-- Only the class as a whole travels: no line about any student. -->
            <template v-else-if="aggregated">São enviados apenas valores agregados da turma.</template>
        </span>
    </p>
</template>
