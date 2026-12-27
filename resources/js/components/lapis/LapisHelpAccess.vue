<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';

/**
 * O acesso na margem direita (atitude 11), só na presença «completa»: parcialmente recolhido;
 * ao passar o rato ou receber foco revela-se e mostra o rótulo «Ajuda»; SÓ abre por gesto
 * voluntário (clique, toque, Enter, Espaço). Sem balões automáticos, sons ou aberturas.
 *
 * Área ativa de 44×72 px. Para não cobrir ligações nem botões junto à margem, o conteúdo ganha
 * a folga correspondente enquanto o canto existe (AppSidebarLayout). Abaixo de `md` não há canto,
 * para não tapar conteúdo: o acesso é o «Ajuda» (44 px) da barra de topo.
 * Cede sempre: `z-5`, abaixo de qualquer barra ou cabeçalho fixo da página (z-10 ou mais).
 * O foco por teclado não fica por baixo (`scroll-padding-bottom`).
 */
defineProps<{ expanded: boolean }>();
defineEmits<{ activate: [event: MouseEvent] }>();

onMounted(() => (document.documentElement.style.scrollPaddingBottom = '6rem'));
onBeforeUnmount(() => (document.documentElement.style.scrollPaddingBottom = ''));
</script>

<template>
    <button
        type="button"
        data-lapis-overlay
        data-lapis-access
        aria-label="Abrir ajuda do Lápis"
        aria-haspopup="dialog"
        :aria-expanded="expanded"
        class="group fixed right-0 bottom-4 z-5 hidden h-18 w-11 cursor-pointer rounded-l-xl outline-none focus-visible:ring-3 focus-visible:ring-ring focus-visible:ring-inset md:block print:hidden"
        @click="$emit('activate', $event)"
    >
        <span
            aria-hidden="true"
            data-lapis-access-label
            class="pointer-events-none absolute top-1/2 right-full mr-1 -translate-y-1/2 rounded-md border border-border bg-popover px-2 py-1 text-sm font-medium text-popover-foreground opacity-0 shadow-sm group-hover:opacity-100 group-focus-visible:opacity-100"
        >
            Ajuda
        </span>
        <!-- Com o painel aberto a figura está lá dentro: aqui fica só o lugar. -->
        <span
            data-lapis-access-figure
            class="absolute top-0 right-0 translate-x-[30%] transition-transform duration-200 ease-out group-hover:translate-x-0 group-focus-visible:translate-x-0 motion-reduce:transition-none"
            :class="{ invisible: expanded }"
        >
            <LapisCharacter :attitude="11" :height="72" context="corner" />
        </span>
    </button>
</template>
