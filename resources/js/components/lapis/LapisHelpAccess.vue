<script setup lang="ts">
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';

/**
 * O acesso no canto inferior direito: recolhido, revela-se ao passar o rato ou receber
 * foco, e SÓ abre por gesto voluntário (clique, toque, Enter, Espaço — é um `button`).
 *
 * A área do botão é fixa (44 × 72 px, sempre dentro do ecrã); só a figura desliza por
 * dentro dele, com `transform`: nada na página se mexe. Abaixo de `md` não flutua — a
 * entrada passa para a barra de topo (LapisHeaderHelp), onde não tapa ações.
 */
defineProps<{ expanded: boolean; assets: string[] }>();
defineEmits<{ activate: [event: MouseEvent] }>();
</script>

<template>
    <button
        type="button"
        data-issue-launcher
        data-lapis-access
        aria-label="Abrir ajuda do Lápis"
        aria-haspopup="dialog"
        :aria-expanded="expanded"
        class="group fixed right-0 bottom-4 z-40 hidden h-18 w-11 cursor-pointer overflow-hidden rounded-l-xl outline-none focus-visible:ring-3 focus-visible:ring-ring focus-visible:ring-inset md:block print:hidden"
        @click="$emit('activate', $event)"
    >
        <!-- Com o painel aberto a figura está lá dentro: aqui fica só o lugar. -->
        <span
            class="absolute top-0 left-0 translate-x-1/2 transition-transform duration-200 ease-out group-hover:translate-x-0 group-focus-visible:translate-x-0 motion-reduce:transition-none"
            :class="{ invisible: expanded }"
        >
            <LapisCharacter :attitude="11" :height="72" context="corner" :assets="assets" />
        </span>
    </button>
</template>
