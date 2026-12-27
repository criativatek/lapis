<script setup lang="ts">
/**
 * Recolhe um grupo de ações secundárias (`menu`) ou uma explicação longa (`note`). O
 * conteúdo fica sempre no DOM; na impressão o botão sai e o conteúdo aparece como é.
 */
import { ChevronDown } from '@lucide/vue';
import { onClickOutside } from '@vueuse/core';
import { ref, useId } from 'vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{ label: string; variant?: 'menu' | 'note' }>();
const open = ref(false);
const panel = useId();
const root = ref<HTMLElement | null>(null);

// Um menu fecha-se ao tocar fora (e com Esc); uma explicação fica aberta até se fechar.
onClickOutside(root, () => {
    if ((props.variant ?? 'menu') === 'menu') {
        open.value = false;
    }
});
</script>

<template>
    <div
        ref="root"
        class="relative print:contents"
        :data-variant="variant ?? 'menu'"
        @keydown.esc="open = false"
    >
        <Button
            type="button"
            :variant="(variant ?? 'menu') === 'menu' ? 'outline' : 'ghost'"
            size="sm"
            class="min-h-11 md:min-h-9 print:hidden"
            :class="(variant ?? 'menu') === 'menu' ? '' : 'px-0 text-muted-foreground has-[>svg]:pl-0'"
            :aria-expanded="open"
            :aria-controls="panel"
            @click="open = !open"
        >
            {{ label }}
            <ChevronDown
                class="size-4 transition-transform motion-reduce:transition-none"
                :class="open ? 'rotate-180' : ''"
                aria-hidden="true"
            />
        </Button>
        <div
            :id="panel"
            :data-open="open"
            class="print:contents"
            :class="[
                open ? '' : 'hidden',
                (variant ?? 'menu') === 'menu'
                    ? 'absolute top-[calc(100%+4px)] left-0 z-40 w-max max-w-[min(20rem,90vw)] flex-col items-stretch gap-1 rounded-lg border border-border bg-popover p-2 shadow-lg [&>a]:flex [&>a]:min-h-11 [&>a]:items-center [&>a]:justify-start [&>a]:gap-2 [&>a]:border-transparent [&>a]:text-left [&>a]:text-sm md:[&>a]:min-h-9 [&>button]:flex [&>button]:min-h-11 [&>button]:items-center [&>button]:justify-start [&>button]:gap-2 [&>button]:border-transparent [&>button]:text-left [&>button]:text-sm md:[&>button]:min-h-9'
                    : 'max-w-[75ch]',
                open && (variant ?? 'menu') === 'menu' ? 'flex' : '',
            ]"
        >
            <slot />
        </div>
    </div>
</template>
