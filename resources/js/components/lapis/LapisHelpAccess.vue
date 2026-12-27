<script setup lang="ts">
import { computed } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import type { CornerSetup, LapisPresence, LapisProps } from '@/composables/useLapisHelp';
import { widthFor } from '@/lib/lapis/assets';

/**
 * O acesso na margem direita (atitude 11), com três comportamentos: parcialmente recolhido;
 * revelação subtil ao passar o rato ou receber foco; e SÓ abre por gesto voluntário (clique,
 * toque, Enter, Espaço — é um `button`). Sem balões, sons nem aberturas automáticas.
 *
 * A área do botão é fixa e está sempre dentro do ecrã; só a figura desliza por dentro dele,
 * com `transform`: nada na página se mexe. Abaixo de `md` não flutua — a entrada passa para
 * a barra de topo, onde não tapa ações.
 */
const props = defineProps<{ expanded: boolean; lapis: LapisProps; setup: CornerSetup; presence: LapisPresence }>();
defineEmits<{ activate: [event: MouseEvent] }>();

// «Discreta»: mais pequena e mais recolhida.
const height = computed(() => (props.presence === 'discreto' ? 48 : props.setup.height));
const width = computed(() => Math.max(44, widthFor(11, height.value)));
</script>

<template>
    <button
        type="button"
        data-lapis-overlay
        data-lapis-access
        aria-label="Abrir ajuda do Lápis"
        aria-haspopup="dialog"
        :aria-expanded="expanded"
        class="group fixed right-0 z-40 hidden cursor-pointer overflow-hidden rounded-l-xl outline-none focus-visible:ring-3 focus-visible:ring-ring focus-visible:ring-inset md:block print:hidden"
        :class="setup.position === 'meio' ? 'top-1/2 -translate-y-1/2' : 'bottom-4'"
        :style="{ width: `${width}px`, height: `${height}px` }"
        @click="$emit('activate', $event)"
    >
        <!-- Com o painel aberto a figura está lá dentro: aqui fica só o lugar. -->
        <span
            class="absolute top-0 right-0 transition-transform duration-200 ease-out group-hover:translate-x-0 group-focus-visible:translate-x-0 motion-reduce:transition-none"
            :class="[expanded ? 'invisible' : '', presence === 'discreto' ? 'translate-x-2/5' : 'translate-x-1/5']"
        >
            <LapisCharacter :attitude="11" :height="height" context="corner" :assets="lapis.assets" :base="lapis.base" />
        </span>
    </button>
</template>
