<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { RotateCcw } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { compareSheets, demoHref } from '@/lib/demo';
import type { DemoPage, DemoSheet, DemoVariation, DemoVariationSummary } from '@/lib/demo';
import DemoComparison from './DemoComparison.vue';

/**
 * «Experimente concluir esta avaliação e descubra o que muda.»
 *
 * SÃO EXEMPLOS PREDEFINIDOS. Cada variação foi semeada e calculada no gerador
 * pelos serviços reais, como o resto da pauta; aqui só se escolhe qual se vê e
 * se põe lado a lado o que o motor deu antes e depois. Não há recálculo nesta
 * caixa: o recálculo livre é o «Experimente alterar» (DemoTryChanges).
 *
 * «Repor o exemplo» é uma ligação para a pauta sem variação: não há nada
 * guardado para repor.
 *
 * O «Experimente alterar» só existe na pauta e nos resultados por domínio; nas
 * outras páginas (a da avaliação) o texto diz onde está, em vez de «mais abaixo».
 */
const props = defineProps<{
    page: DemoPage;
    variations: DemoVariationSummary[];
    variation: DemoVariation | null;
    canonical: DemoSheet;
}>();

const tryChangesHere = computed(() => props.page === 'pauta' || props.page === 'dominios');

const comparison = computed(() => (props.variation === null ? [] : compareSheets(props.canonical, props.variation.sheet)));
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
                São exemplos predefinidos, calculados pela aplicação a partir dos dados fictícios. Para alterar os
                valores livremente, use «Experimente alterar», {{ tryChangesHere ? 'mais abaixo' : 'na pauta' }}.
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
            <Button v-if="page === 'pauta'" as-child variant="outline" class="min-h-11">
                <a href="#demo-sheet-title" data-testid="demo-jump-sheet-example">Ver o resultado na pauta</a>
            </Button>
            <div v-if="variation.changes.length" class="text-sm">
                <p class="font-medium">O que este exemplo altera nos dados fictícios:</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    <li v-for="(change, index) in variation.changes" :key="index">{{ change.text }}</li>
                </ul>
            </div>

            <DemoComparison :comparison="comparison" caption="Resultado global de cada aluno antes e depois do exemplo" />

            <Button as-child variant="outline" class="min-h-11">
                <Link
                    :href="demoHref(page, null)"
                    preserve-scroll
                    data-testid="demo-reset"
                >
                    <RotateCcw class="size-4" aria-hidden="true" />
                    Repor o exemplo
                </Link>
            </Button>
        </div>
    </section>
</template>
