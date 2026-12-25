<script setup lang="ts">
import { computed } from 'vue';
import DataTable from '@/components/analysis/DataTable.vue';
import LabelledBarChart from '@/components/analysis/LabelledBarChart.vue';
import type { DemoAnalysis } from '@/lib/demo';
import { pct } from '@/lib/results';

/**
 * A análise de UM elemento de avaliação, como o BuildResultsAnalysis a deu no
 * gerador — SÓ LEITURA.
 *
 * Global e por domínio: N, média, mediana e alunos abaixo do limiar de cada
 * domínio, mais as «principais diferenças estatísticas» que o relatório
 * descritivo do motor escreveu. NADA É CALCULADO AQUI: as dificuldades que se
 * veem são as que os números mostram, nunca um diagnóstico.
 *
 * Enquanto a correção não estiver concluída, a aplicação não produz estatística
 * oficial — e a demonstração mostra exatamente a mensagem do serviço.
 */
const props = defineProps<{
    analysis: DemoAnalysis;
    headingLevel?: 'h2' | 'h3';
}>();

const global = computed(() => props.analysis.dimensions.find((dimension) => dimension.key === 'global') ?? null);
const domains = computed(() => props.analysis.dimensions.filter((dimension) => dimension.key !== 'global'));
const thresholdAvailable = computed(() => props.analysis.context.threshold.value !== null);

const differences = computed(() => props.analysis.report?.sections.find((section) => section.key === 'differences')?.paragraphs ?? []);

const qualitative = computed(() => {
    const analysis = global.value?.analysis;

    if (!analysis || !analysis.qualitative.available) {
        return [];
    }

    // Tom neutro de propósito: a cor não classifica alunos (DESIGN.md). O que
    // está abaixo do limiar distingue-se pelo padrão e pela palavra.
    return analysis.qualitative.categories.map((category) => ({
        key: category.key,
        label: `${category.code} — ${category.label}`,
        count: category.count,
        percent: category.percent,
        tone: 'neutral' as const,
        emphasis: category.is_negative ? ('below' as const) : null,
    }));
});

const missingTotal = computed(() => global.value?.analysis.missing.total ?? 0);

const titleId = computed(() => `demo-analysis-${props.analysis.key}`);
</script>

<template>
    <section :aria-labelledby="titleId" class="space-y-4 rounded-[14px] border border-border bg-card p-4 sm:p-6" :data-testid="`demo-analysis-${analysis.key}`">
        <div class="space-y-1">
            <component :is="headingLevel ?? 'h2'" :id="titleId" class="text-[17px] leading-6 font-semibold">
                {{ analysis.context.instrument.title }}
            </component>
            <p class="text-sm text-muted-foreground">
                {{ analysis.context.instrument.type ?? 'Elemento de avaliação' }} · {{ analysis.context.instrument.purpose_label }} ·
                {{ analysis.availability.status_label }}
            </p>
        </div>

        <div
            v-if="!analysis.availability.official"
            class="rounded-[10px] border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
            data-testid="demo-analysis-unavailable"
        >
            <p class="font-medium">Ainda sem estatística oficial.</p>
            <p v-if="analysis.availability.message" class="mt-1">{{ analysis.availability.message }}</p>
            <p class="mt-1">No exemplo «Concluir a correção…», a correção fica concluída e a análise aparece.</p>
        </div>

        <template v-else-if="global">
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4" data-testid="demo-analysis-global">
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">Alunos com resultado</dt>
                    <dd class="text-base font-semibold tabular-nums">{{ global.analysis.classified }} de {{ global.analysis.universe }}</dd>
                </div>
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">Média</dt>
                    <dd class="text-base font-semibold tabular-nums">{{ pct(global.analysis.mean) }}</dd>
                </div>
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">Mediana</dt>
                    <dd class="text-base font-semibold tabular-nums">{{ pct(global.analysis.median) }}</dd>
                </div>
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">Abaixo do limiar</dt>
                    <dd class="text-base font-semibold tabular-nums">
                        {{ thresholdAvailable && global.analysis.threshold.below ? `${global.analysis.threshold.below.count} (${pct(global.analysis.threshold.below.percent)})` : '—' }}
                    </dd>
                </div>
            </dl>
            <p v-if="missingTotal > 0" class="text-sm text-muted-foreground">
                {{ missingTotal === 1 ? '1 aluno sem classificação neste elemento fica fora dos indicadores.' : `${missingTotal} alunos sem classificação neste elemento ficam fora dos indicadores.` }}
                Faltar não é ter zero.
            </p>

            <div class="space-y-2">
                <h3 class="text-sm font-semibold">Por domínio</h3>
                <div class="overflow-x-auto rounded-[10px] border border-border" tabindex="0" role="region" :aria-label="`Resultados por domínio — ${analysis.context.instrument.title}`">
                    <table class="w-full min-w-[30rem] text-sm tabular-nums" data-testid="demo-analysis-domains">
                        <caption class="sr-only">Estatística por domínio em {{ analysis.context.instrument.title }}</caption>
                        <thead>
                            <tr class="border-b border-border text-left text-xs text-muted-foreground">
                                <th scope="col" class="px-3 py-2 font-semibold">Domínio</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">N</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Média</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Mediana</th>
                                <th v-if="thresholdAvailable" scope="col" class="px-3 py-2 text-right font-semibold">Abaixo do limiar</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="domain in domains" :key="domain.key" class="border-b border-border last:border-0">
                                <th scope="row" class="px-3 py-1.5 text-left font-medium">{{ domain.label }}</th>
                                <td class="px-3 py-1.5 text-right">{{ domain.analysis.classified }}</td>
                                <td class="px-3 py-1.5 text-right">{{ pct(domain.analysis.mean) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ pct(domain.analysis.median) }}</td>
                                <td v-if="thresholdAvailable" class="px-3 py-1.5 text-right">
                                    {{ domain.analysis.threshold.below ? `${domain.analysis.threshold.below.count} (${pct(domain.analysis.threshold.below.percent)})` : '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-if="thresholdAvailable && analysis.context.threshold.label" class="text-xs text-muted-foreground">
                    Limiar: {{ analysis.context.threshold.label }}.
                </p>
            </div>

            <div v-if="differences.length" class="space-y-1" data-testid="demo-analysis-differences">
                <h3 class="text-sm font-semibold">Onde estão as dificuldades, segundo os números</h3>
                <ul class="list-disc space-y-1 pl-5 text-sm">
                    <li v-for="(paragraph, index) in differences" :key="index">{{ paragraph }}</li>
                </ul>
                <p class="text-xs text-muted-foreground">
                    São factos estatísticos do relatório da aplicação, sem causas. A leitura pedagógica é do professor.
                </p>
            </div>

            <div v-if="qualitative.length" class="grid gap-4 lg:grid-cols-2">
                <LabelledBarChart title="Distribuição pelos níveis — resultado global" :total="global.analysis.qualitative.total" :categories="qualitative" />
                <DataTable caption="Nível" :rows="qualitative" :total="global.analysis.qualitative.total" />
            </div>
        </template>
    </section>
</template>
