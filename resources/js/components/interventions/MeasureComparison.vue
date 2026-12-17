<script setup lang="ts">
import { ref, useId } from 'vue';
import MeasureComparisonBody from '@/components/interventions/MeasureComparisonBody.vue';
import { useLazyJson } from '@/composables/useLazyJson';
import type { MeasureComparisonView } from '@/lib/measureComparison';

/** «Antes e depois», numa medida com leitura guardada. Lê-se quando se abre. */
const props = defineProps<{ url: string }>();

const open = ref(false);
const panelId = useId();
const { data, failed, load } = useLazyJson<MeasureComparisonView>(() => props.url);

function toggle(): void {
    open.value = !open.value;

    // Sempre de novo: entre duas aberturas pode ter-se corrigido uma prova.
    if (open.value) {
        void load();
    }
}
</script>

<template>
    <div class="border-t border-border pt-2 text-sm" data-testid="comparison-disclosure">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-3 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            :aria-controls="panelId"
            @click="toggle"
        >
            <span>Antes e depois do início</span>
            <span class="text-xs text-muted-foreground" aria-hidden="true">{{ open ? 'Ocultar' : 'Ver' }}</span>
        </button>

        <div v-if="open" :id="panelId" class="pb-2" aria-live="polite">
            <p v-if="failed" class="text-muted-foreground">
                Não foi possível ler.
                <button type="button" class="min-h-11 text-primary underline underline-offset-4" @click="load">Tentar novamente</button>
            </p>
            <p v-else-if="data === null" class="text-muted-foreground">A ler…</p>
            <MeasureComparisonBody v-else :comparison="data" />
        </div>
    </div>
</template>
