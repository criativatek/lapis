<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { assetName, ASSET_BASE } from '@/lib/lapis/assets';
import type { Attitude } from '@/lib/lapis/assets';

/**
 * A figura, sempre DECORATIVA (`alt=""`): o significado está no texto e no nome do botão.
 *
 * ==================================================================================
 *  FIGURA PROVISÓRIA. Os recursos C/C+ aprovados ainda não existem neste repositório.
 *  A cápsula marfim com faixa azul-marinho NÃO é a personagem nem a imita: ocupa o
 *  lugar até os ficheiros chegarem a `public/images/lapis/` (ver docs/lapis-personagem.md).
 * ==================================================================================
 */
const props = withDefaults(
    defineProps<{
        attitude: Attitude;
        /** Altura efetiva em píxeis CSS: decide a variante C/C+. */
        height: number;
        context: 'corner' | 'panel';
        /** Os ficheiros que o servidor encontrou. Só se pede o que existe. */
        assets?: string[];
    }>(),
    { assets: () => [] },
);

const file = computed(() => assetName(props.attitude, props.height));
const failed = ref(false);
watch(file, () => (failed.value = false));

const source = computed(() => (props.assets.includes(file.value) && !failed.value ? `${ASSET_BASE}/${file.value}` : null));
// Espaço reservado antes de haver imagem: nada salta quando ela chega.
const width = computed(() => Math.round((props.height * 2) / 3));
</script>

<template>
    <span
        class="pointer-events-none inline-block shrink-0 print:hidden"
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
            @error="failed = true"
        />
        <!-- FIGURA PROVISÓRIA (ver o comentário no topo). -->
        <svg v-else viewBox="0 0 48 72" class="size-full" focusable="false" data-lapis-figure="provisório">
            <rect x="4" y="2" width="40" height="68" rx="20" fill="#f6f0e1" stroke="#1e2a4a" stroke-width="2" />
            <rect x="4" y="46" width="40" height="9" fill="#1e2a4a" />
        </svg>
    </span>
</template>
