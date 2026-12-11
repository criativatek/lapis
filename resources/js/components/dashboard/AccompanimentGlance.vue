<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { HandHeart } from '@lucide/vue';
import { computed } from 'vue';
import type { AccompanimentGlance } from '@/lib/dashboard';

/**
 * A ligação DISCRETA do Painel à «Visão geral» do Acompanhamento (E13, incremento
 * E): uma só linha, «Acompanhamento: N apoios hoje · M por registar». Não repete
 * nenhuma lista — as listas vivem na Visão geral — e só conta o que está por
 * fazer, nunca o que já se fez. Sem acompanhamentos nem apoios, não aparece.
 */
const props = defineProps<{ glance: AccompanimentGlance | null | undefined }>();

const visible = computed(() => props.glance?.has_work === true);
const text = computed(() => {
    const glance = props.glance;

    if (!glance) {
        return '';
    }

    return `Educação Especial e Inclusão: ${glance.today} ${glance.today === 1 ? 'apoio' : 'apoios'} hoje · ${glance.pending} por registar`;
});
</script>

<template>
    <p v-if="visible && glance" class="text-sm" data-testid="accompaniment-glance">
        <Link :href="glance.href" class="inline-flex min-h-11 items-center gap-2 rounded-md px-1 font-medium text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-9">
            <HandHeart class="size-4" aria-hidden="true" />{{ text }}
        </Link>
    </p>
</template>
