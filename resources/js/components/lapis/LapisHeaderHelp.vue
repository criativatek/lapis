<script setup lang="ts">
import { CircleHelp } from '@lucide/vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * «Ajuda» na barra de topo, para quem tem o Lápis ativo: em todas as páginas (incluindo pautas e
 * grelhas). Em fluxo, não tapa nada. Desligado, não existe.
 *
 * Com «Discreta» por defeito (0.335.10) o botão passa a existir para quase todos: abaixo de `lg`
 * (telemóvel e tablet) mostra só o ícone, para o cabeçalho do telemóvel continuar numa linha (com o texto passava a duas
 * e empurrava a grelha e a pauta 49 px para baixo). O texto fica para leitores de ecrã; a área de
 * toque é a dos outros atalhos (44×44, ou 40×44 abaixo de 480 px — identidade.css).
 */
const { active, open, openPanel } = useLapisHelp();
</script>

<template>
    <button
        v-if="active"
        type="button"
        data-lapis-header-help
        title="Ajuda"
        aria-haspopup="dialog"
        :aria-expanded="open"
        class="inline-flex min-h-11 min-w-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 rounded-md px-2 text-sm font-medium text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring md:min-h-9 print:hidden"
        @click="openPanel"
    >
        <CircleHelp aria-hidden="true" class="size-4" />
        <span class="max-lg:sr-only">Ajuda</span>
    </button>
</template>
