<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { assetName, widthFor } from '@/lib/lapis/assets';
import type { Attitude } from '@/lib/lapis/assets';

/**
 * A figura, sempre DECORATIVA (`alt=""`): o significado está no texto e no nome do botão.
 *
 * Os recursos definitivos são privados e não estão no repositório. Sem o ficheiro (ou se
 * falhar) desenha-se uma cápsula PROVISÓRIA, que não é a personagem nem a imita.
 */
const props = withDefaults(
    defineProps<{
        attitude: Attitude;
        /** Altura efetiva em píxeis CSS: decide a variante C/C+. */
        height: number;
        context: string;
        /** Os ficheiros que o servidor encontrou. Só se pede o que existe. */
        assets?: string[];
        base?: string;
    }>(),
    { assets: () => [], base: '/lapis-local' },
);

const file = computed(() => assetName(props.attitude, props.height));
const failed = ref(false);
watch(file, () => (failed.value = false));

const source = computed(() => (props.assets.includes(file.value) && !failed.value ? `${props.base}/${file.value}` : null));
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
            v-if="source"
            :src="source"
            alt=""
            :width="width"
            :height="height"
            class="size-full object-contain"
            decoding="async"
            draggable="false"
            @error="failed = true"
        />
        <!-- FIGURA PROVISÓRIA (ver o comentário no topo). -->
        <svg v-else viewBox="0 0 48 72" class="size-full" focusable="false" data-lapis-figure="provisório">
            <rect x="4" y="2" width="40" height="68" rx="20" fill="#f6f0e1" stroke="#1e2a4a" stroke-width="2" />
            <rect x="4" y="46" width="40" height="9" fill="#1e2a4a" />
        </svg>
    </span>
</template>
