<script setup lang="ts">
import { CircleHelp } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * O acesso TEXTUAL «Ajuda», na barra de topo: em fluxo, não tapa nada.
 *
 * Aparece sempre que o Lápis está desligado e, em ecrãs estreitos, também quando não está.
 */
const { lapis, open, hidden, corner, syncPreference, openPanel } = useLapisHelp();
const ready = ref(false);
/** Posição alternativa a comparar: a figura inteira na barra de topo. */
const atTop = computed(() => !hidden.value && corner.value.position === 'topo');

onMounted(() => {
    syncPreference();
    ready.value = true;
});
</script>

<template>
    <button
        v-if="lapis?.corner && ready"
        type="button"
        data-lapis-header-help
        data-lapis-overlay
        aria-haspopup="dialog"
        :aria-expanded="open"
        class="inline-flex min-h-11 min-w-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 rounded-md px-2 text-sm font-medium text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring print:hidden"
        :class="hidden || atTop ? '' : 'md:hidden'"
        @click="openPanel"
    >
        <LapisCharacter v-if="atTop" :attitude="1" :height="48" context="header" :assets="lapis.assets" :base="lapis.base" />
        <CircleHelp v-else aria-hidden="true" class="size-4" />
        <!-- Em telemóvel só o ícone: o texto apertava o seletor de ano e de turma. -->
        <span class="max-sm:sr-only">Ajuda</span>
    </button>
</template>
