<script setup lang="ts">
/**
 * EXPERIMENTAL (exp/modernizacao-visual, não integrar).
 *
 * Recolhe um grupo de ações secundárias ou uma explicação longa quando `?visual=moderno`.
 * Sem o seletor, o botão não existe no ecrã e o invólucro é `display: contents`: o conteúdo
 * fica exatamente onde estava (design-experimental.css).
 */
import { ChevronDown } from '@lucide/vue';
import { ref, useId } from 'vue';

withDefaults(defineProps<{ label: string; variant?: 'menu' | 'note' }>(), {
    variant: 'menu',
});

const open = ref(false);
const panel = useId();
</script>

<template>
    <div
        class="exp-disclosure"
        :data-variant="variant"
        @keydown.esc="open = false"
    >
        <button
            type="button"
            class="exp-disclosure-toggle print-hide"
            :aria-expanded="open"
            :aria-controls="panel"
            @click="open = !open"
        >
            {{ label }}
            <ChevronDown class="size-4" aria-hidden="true" />
        </button>
        <div :id="panel" class="exp-disclosure-panel" :data-open="open">
            <slot />
        </div>
    </div>
</template>
