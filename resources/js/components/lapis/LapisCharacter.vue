<script setup lang="ts">
import { computed } from 'vue';
import { useLapisHelp } from '@/composables/useLapisHelp';
import { assetName, widthFor } from '@/lib/lapis/assets';
import type { Attitude } from '@/lib/lapis/assets';

/**
 * A figura, sempre DECORATIVA (`alt=""`): o significado está no texto e no nome do botão.
 *
 * Quem a usa só a desenha quando o servidor confirmou os ficheiros (`available`). Se mesmo
 * assim um deles falhar a carregar, todas as figuras saem: nunca há imagem partida.
 */
const props = defineProps<{
    attitude: Attitude;
    /** Altura efetiva em píxeis CSS. */
    height: number;
    context: string;
}>();

const { lapis, markBroken } = useLapisHelp();
const source = computed(() => `${lapis.value?.base ?? ''}/${assetName(props.attitude)}`);
// Espaço reservado antes de haver imagem: nada salta quando ela chega.
const width = computed(() => widthFor(props.attitude, props.height));
</script>

<template>
    <span
        class="pointer-events-none inline-block shrink-0 select-none print:hidden"
        :style="{ width: `${width}px`, height: `${height}px` }"
        :data-lapis-character="attitude"
        :data-lapis-context="context"
        aria-hidden="true"
    >
        <img
            :src="source"
            alt=""
            :width="width"
            :height="height"
            class="size-full object-contain"
            decoding="async"
            draggable="false"
            @error="markBroken"
        />
    </span>
</template>
