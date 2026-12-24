<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import { computed } from 'vue';
import { compareSheets, demoHref } from '@/lib/demo';
import type { DemoReading, DemoSheet, DemoVariation, DemoVariationSummary } from '@/lib/demo';
import { pct } from '@/lib/results';

/**
 * «Experimente concluir esta avaliação e descubra o que muda.»
 *
 * SÃO EXEMPLOS PREDEFINIDOS. Cada variação foi semeada e calculada no gerador
 * pelos serviços reais, como o resto da pauta; aqui só se escolhe qual se vê e
 * se põe lado a lado o que o motor deu antes e depois. Não há recálculo nesta
 * página, e é isso que o texto diz a quem a usa.
 *
 * «Repor o exemplo» é uma ligação para a pauta sem variação: não há nada
 * guardado para repor.
 */
const props = defineProps<{
    page: 'pauta' | 'dominios';
    variations: DemoVariationSummary[];
    variation: DemoVariation | null;
    canonical: DemoSheet;
}>();

const comparison = computed(() => (props.variation === null ? [] : compareSheets(props.canonical, props.variation.sheet)));

function readingText(value: DemoReading): string {
    const level = value.level === null ? 'sem nível' : `nível ${value.level}${value.levelLabel ? ` (${value.levelLabel})` : ''}`;

    return `${pct(value.normalized)} · ${level}`;
}
</script>

<template>
    <section
        aria-labelledby="demo-experience-title"
        class="space-y-4 rounded-[14px] border border-border bg-card p-4 sm:p-6"
        data-testid="demo-experience"
    >
        <div class="space-y-1">
            <h2 id="demo-experience-title" class="text-[17px] leading-6 font-semibold">
                Experimente concluir esta avaliação e descubra o que muda.
            </h2>
            <p class="text-sm text-muted-foreground">
                São exemplos predefinidos, calculados pela aplicação a partir dos dados fictícios. Ainda não é possível
                alterar os valores livremente.
            </p>
        </div>

        <div role="group" aria-label="Exemplos predefinidos" class="flex flex-wrap gap-2">
            <Link
                :href="demoHref(page, null)"
                :aria-current="variation === null ? 'true' : undefined"
                preserve-scroll
                class="inline-flex min-h-11 items-center rounded-md border px-3 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                :class="variation === null ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-background hover:bg-muted/40'"
                data-testid="demo-variation-original"
            >
                Exemplo original
            </Link>
            <Link
                v-for="option in variations"
                :key="option.key"
                :href="demoHref(page, option.key)"
                :aria-current="variation?.key === option.key ? 'true' : undefined"
                preserve-scroll
                class="inline-flex min-h-11 items-center rounded-md border px-3 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                :class="variation?.key === option.key ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-background hover:bg-muted/40'"
                :data-testid="`demo-variation-${option.key}`"
            >
                {{ option.title }}
            </Link>
        </div>

        <div v-if="variation" class="space-y-3" data-testid="demo-variation-detail" aria-live="polite">
            <p v-if="variation.summary" class="text-sm">{{ variation.summary }}</p>
            <div v-if="variation.changes.length" class="text-sm">
                <p class="font-medium">O que este exemplo altera nos dados fictícios:</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    <li v-for="(change, index) in variation.changes" :key="index">{{ change.text }}</li>
                </ul>
            </div>

            <div>
                <h3 class="text-sm font-semibold">O que muda na pauta ({{ comparison.length }} {{ comparison.length === 1 ? 'aluno' : 'alunos' }})</h3>
                <p v-if="comparison.length === 0" class="mt-1 text-sm text-muted-foreground">Nenhum resultado muda com este exemplo.</p>
                <!-- No telemóvel, uma lista: cinco colunas não cabem em 390 px sem esconder o «depois». -->
                <ul v-if="comparison.length" class="mt-2 divide-y divide-border text-sm sm:hidden" data-testid="demo-comparison-list">
                    <li v-for="row in comparison" :key="row.enrollmentId" class="space-y-0.5 py-2">
                        <p class="font-medium">{{ row.number ?? '—' }}. {{ row.name }}</p>
                        <p><span class="text-muted-foreground">Antes:</span> {{ readingText(row.before) }}</p>
                        <p><span class="text-muted-foreground">Depois:</span> <span class="font-medium">{{ readingText(row.after) }}</span></p>
                        <p class="text-muted-foreground">
                            {{ row.levelChanged ? 'Muda o nível proposto.' : 'Muda a percentagem; o nível mantém-se.' }}
                            <template v-if="row.coverageChanged">
                                {{ row.after.coverageWarning ? ' Passa a ter aviso de cobertura.' : ' Deixa de ter aviso de cobertura.' }}
                            </template>
                        </p>
                    </li>
                </ul>
                <div v-if="comparison.length" class="mt-2 hidden overflow-x-auto sm:block" tabindex="0" role="region" aria-label="Valores antes e depois">
                    <table class="w-full min-w-[34rem] text-sm tabular-nums" data-testid="demo-comparison">
                        <caption class="sr-only">Resultado global de cada aluno antes e depois do exemplo</caption>
                        <thead>
                            <tr class="border-b border-border text-left text-xs text-muted-foreground">
                                <th scope="col" class="py-2 pr-3 font-semibold">N.º</th>
                                <th scope="col" class="py-2 pr-3 font-semibold">Aluno</th>
                                <th scope="col" class="py-2 pr-3 font-semibold">Antes</th>
                                <th scope="col" class="py-2 pr-3 font-semibold">Depois</th>
                                <th scope="col" class="py-2 font-semibold">O que mudou</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in comparison" :key="row.enrollmentId" class="border-b border-border last:border-0">
                                <td class="py-2 pr-3">{{ row.number ?? '—' }}</td>
                                <th scope="row" class="py-2 pr-3 text-left font-medium">{{ row.name }}</th>
                                <td class="py-2 pr-3">{{ readingText(row.before) }}</td>
                                <td class="py-2 pr-3 font-medium">{{ readingText(row.after) }}</td>
                                <td class="py-2">
                                    <span v-if="row.levelChanged">Muda o nível proposto.</span>
                                    <span v-else>Muda a percentagem; o nível mantém-se.</span>
                                    <span v-if="row.coverageChanged">
                                        {{ row.after.coverageWarning ? ' Passa a ter aviso de cobertura.' : ' Deixa de ter aviso de cobertura.' }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <Link
                :href="demoHref(page, null)"
                preserve-scroll
                class="inline-flex min-h-11 items-center gap-2 rounded-md border border-border bg-background px-3 text-sm font-medium hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                data-testid="demo-reset"
            >
                <RotateCcw class="size-4" aria-hidden="true" />
                Repor o exemplo
            </Link>
        </div>
    </section>
</template>
