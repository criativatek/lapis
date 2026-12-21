<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleHelp, Info } from '@lucide/vue';
import { CALCULATED_PROPOSAL, CONTINUITY_HELP_ARTICLE, continuousUpTo, FINAL_CLASSIFICATION } from '@/lib/finalClassification';
import { show } from '@/routes/help';

/**
 * A CAIXA DA ÚLTIMA UNIDADE: diz, antes de o professor decidir, de onde nasce a
 * proposta que está a ver.
 *
 * Na unidade que fecha o ano a proposta calculada não vem só deste período: vem
 * da avaliação contínua do ano. Sem esta frase, a coluna «Média Ponderada» e a
 * proposta ao lado dela parecem discordar. NÃO ALTERA NENHUM VALOR — só explica.
 *
 * Desenha-se quando o servidor diz que a proposta nasce da avaliação contínua
 * (`proposalFromContinuous`): na última unidade com a frase do fecho do ano, e
 * nas intermédias (com pelo menos uma unidade anterior) com a frase «até ao …».
 */
withDefaults(defineProps<{
    /** O nome do período em vista — «2.º Semestre», «3.º Período». */
    periodLabel?: string | null;
    /** A coluna da média do período, para a frase a nomear como o ecrã a nomeia. */
    averageLabel?: string;
    /** Esta é a unidade que fecha o ano? Falso numa unidade intermédia. */
    closesTheYear?: boolean;
}>(), { closesTheYear: true });
</script>

<template>
    <aside
        class="flex items-start gap-3 rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-100"
        data-test="final-unit-notice"
    >
        <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <div class="space-y-1">
            <p v-if="!closesTheYear" class="font-medium">
                Proposta calculada a partir da avaliação contínua {{ continuousUpTo(periodLabel) }}.
            </p>
            <p v-if="!closesTheYear" class="text-xs leading-relaxed">
                A <strong>{{ CALCULATED_PROPOSAL.toLowerCase() }}</strong> nasce da avaliação contínua — a média dos
                resultados desta unidade e das anteriores, com os pesos do perfil — e não só do resultado
                <template v-if="periodLabel">do {{ periodLabel }}</template><template v-else>deste período</template>.
                A coluna «{{ averageLabel ?? 'Média Ponderada' }}» continua a mostrar apenas este período, por isso os dois
                números podem não coincidir. Uma unidade sem resultados não conta como zero.
            </p>
            <p v-if="closesTheYear" class="font-medium">Esta é a última unidade do ano<template v-if="periodLabel"> ({{ periodLabel }})</template>.</p>
            <p v-if="closesTheYear" class="text-xs leading-relaxed">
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
