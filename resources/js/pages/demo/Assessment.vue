<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import DemoAnalysisCard from '@/components/demo/DemoAnalysisCard.vue';
import DemoBanner from '@/components/demo/DemoBanner.vue';
import DemoExperience from '@/components/demo/DemoExperience.vue';
import DemoPlanTag from '@/components/demo/DemoPlanTag.vue';
import type { DemoAnalysis, DemoPageProps, DemoPlans } from '@/lib/demo';

/**
 * Experiência A — «Corrigir uma avaliação e descobrir dificuldades». SÓ LEITURA.
 *
 * A análise de cada elemento é a do BuildResultsAnalysis real, calculada no
 * gerador sobre os dados fictícios: global e por domínio. Com o exemplo
 * «Concluir a correção…», a mesma análise depois de a correção ter sido
 * concluída pelo serviço real — é aí que a estatística oficial aparece.
 */
const props = defineProps<
    DemoPageProps & {
        analyses: DemoAnalysis[];
        variationAnalyses: DemoAnalysis[] | null;
        plans: DemoPlans;
    }
>();

const shown = computed(() => props.variationAnalyses ?? props.analyses);
</script>

<template>
    <Head title="Turma de demonstração — Corrigir e descobrir dificuldades" />

    <div class="space-y-6 p-4">
        <DemoBanner :notice="notice" current="avaliacao" :variation-key="variation?.key ?? null" />

        <header class="space-y-1">
            <h1 class="text-[22px] leading-7 font-semibold">
                Corrigir uma avaliação e descobrir dificuldades
                <DemoPlanTag :plans="plans" feature="results_analysis" />
            </h1>
            <p class="text-sm text-muted-foreground">
                {{ demoClass.label }} · {{ demoClass.subject }} · {{ demoClass.period }}. A análise de cada elemento, global e
                por domínio, tal como a aplicação a apresenta depois de concluída a correção.
            </p>
        </header>

        <DemoExperience page="avaliacao" :variations="variations" :variation="variation" :canonical="sheet" />

        <DemoAnalysisCard v-for="analysis in shown" :key="analysis.key" :analysis="analysis" />
    </div>
</template>
