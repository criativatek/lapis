<script setup lang="ts">
import { CircleHelp } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * O acesso TEXTUAL «Ajuda», na barra de topo: em fluxo, não tapa nada.
 *
 * Aparece sempre que o Lápis está oculto e, em ecrãs estreitos, também quando não está.
 */
const { lapis, open, hidden, syncPreference, openPanel } = useLapisHelp();
const ready = ref(false);

onMounted(() => {
    syncPreference();
    ready.value = true;
});
</script>

<template>
    <button
        v-if="lapis && ready"
        type="button"
        data-lapis-header-help
        data-issue-launcher
        aria-haspopup="dialog"
        :aria-expanded="open"
        class="inline-flex min-h-11 min-w-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 rounded-md px-2 text-sm font-medium text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring print:hidden"
        :class="hidden ? '' : 'md:hidden'"
        @click="openPanel"
    >
        <CircleHelp aria-hidden="true" class="size-4" />
        Ajuda
    </button>
</template>
