<script setup lang="ts">
import { onMounted } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';
import type { Attitude } from '@/lib/lapis/assets';

/**
 * A figura DENTRO do conteúdo de uma página. Só existe com a prop do servidor (chave ligada,
 * página permitida) e com a presença «completa»; caso contrário mostra o `fallback`.
 */
defineOptions({ inheritAttrs: false });
defineProps<{ attitude: Attitude; height: number; context: string }>();
const { lapis, inContent, syncPreference } = useLapisHelp();
onMounted(syncPreference);
</script>

<template>
    <LapisCharacter
        v-if="lapis && inContent"
        v-bind="$attrs"
        :attitude="attitude"
        :height="height"
        :context="context"
        :assets="lapis.assets"
        :base="lapis.base"
    />
    <slot v-else name="fallback" />
</template>
