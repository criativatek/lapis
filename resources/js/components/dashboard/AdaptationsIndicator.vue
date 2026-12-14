<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { SlidersHorizontal } from '@lucide/vue';
import { adaptationsIndicator } from '@/lib/assessmentAdaptations';

/** «3 alunos com adaptações», junto a um elemento de avaliação próximo: só o número; abre a folha de preparação. */
defineProps<{
    adaptations: { students: number; class_wide: boolean; href: string };
    title: string;
}>();
</script>

<template>
    <Link
        :href="adaptations.href"
        class="inline-flex min-h-11 items-center gap-1.5 text-[13px] text-muted-foreground underline-offset-4 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        :aria-label="`${adaptationsIndicator(adaptations)} — ${title}`"
        data-testid="adaptations-indicator"
    >
        <SlidersHorizontal class="size-3.5 shrink-0" aria-hidden="true" />
        {{ adaptationsIndicator(adaptations) }}
    </Link>
</template>
