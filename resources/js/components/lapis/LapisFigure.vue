<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';
import type { Attitude } from '@/lib/lapis/assets';

/**
 * A figura DENTRO do conteúdo de uma página. Só existe com a prop do servidor, numa página
 * permitida e com a presença «completa»; caso contrário mostra o `fallback`. UMA de cada vez:
 * só a primeira da página se desenha, o canto cede-lhe e, com o painel aberto, esconde-se.
 */
defineOptions({ inheritAttrs: false });
const props = defineProps<{
    attitude: Attitude;
    height: number;
    context: string;
    /** Faz parte da primeira fase (acolhimento). As restantes só com `extended`, para o ensaio. */
    firstPhase?: boolean;
}>();
const { lapis, open, complete, contentFigures, syncPreference, claimFigure, releaseFigure } = useLapisHelp();
const owner = Symbol('lapis-figure');
const eligible = computed(() => complete.value && (props.firstPhase === true || lapis.value?.extended === true));
const mine = computed(() => contentFigures.value[0] === owner);

onMounted(() => {
    syncPreference();
    watch(eligible, (value) => (value ? claimFigure(owner) : releaseFigure(owner)), { immediate: true });
});
onBeforeUnmount(() => releaseFigure(owner));
</script>

<template>
    <LapisCharacter
        v-if="lapis && eligible && mine"
        v-bind="$attrs"
        :class="{ invisible: open }"
        :attitude="attitude"
        :height="height"
        :context="context"
        :assets="lapis.assets"
        :base="lapis.base"
    />
    <slot v-else name="fallback" />
</template>
