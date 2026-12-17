<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleHelp, Info } from '@lucide/vue';
import { CALCULATED_PROPOSAL, CONTINUITY_HELP_ARTICLE, FINAL_CLASSIFICATION } from '@/lib/finalClassification';
import { show } from '@/routes/help';

/**
 * A CAIXA DA ÚLTIMA UNIDADE: diz, antes de o professor decidir, de onde nasce a
 * proposta que está a ver.
 *
 * Na unidade que fecha o ano a proposta calculada não vem só deste período: vem
 * da avaliação contínua do ano. Sem esta frase, a coluna «Média Ponderada» e a
 * proposta ao lado dela parecem discordar. NÃO ALTERA NENHUM VALOR — só explica.
 *
 * Só se desenha quando o servidor diz que esta é a última unidade (`isFinalUnit`).
 */
defineProps<{
    /** O nome do período em vista — «2.º Semestre», «3.º Período». */
    periodLabel?: string | null;
    /** A coluna da média do período, para a frase a nomear como o ecrã a nomeia. */
    averageLabel?: string;
}>();
</script>

<template>
    <aside
        class="flex items-start gap-3 rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
        data-test="final-unit-notice"
    >
        <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <div class="space-y-1">
            <p class="font-medium">Esta é a última unidade do ano<template v-if="periodLabel"> ({{ periodLabel }})</template>.</p>
            <p class="text-xs leading-relaxed">
                A <strong>{{ CALCULATED_PROPOSAL.toLowerCase() }}</strong> nasce da avaliação contínua do ano — a média dos
                resultados de cada período, com os pesos do perfil — e não só do resultado
                <template v-if="periodLabel">do {{ periodLabel }}</template><template v-else>deste período</template>.
                A coluna «{{ averageLabel ?? 'Média Ponderada' }}» continua a mostrar apenas este período, por isso os dois
                números podem não coincidir. A <strong>{{ FINAL_CLASSIFICATION }}</strong> é sempre a sua decisão.
            </p>
            <Link
                :href="show(CONTINUITY_HELP_ARTICLE).url"
                class="inline-flex min-h-11 items-center gap-1 text-xs font-medium underline-offset-2 hover:underline sm:min-h-0"
                data-test="final-unit-help"
            >
                <CircleHelp class="size-3.5" aria-hidden="true" />
                Continuidade da avaliação e classificação final
            </Link>
        </div>
    </aside>
</template>
