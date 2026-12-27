<script setup lang="ts">
import { CircleHelp } from '@lucide/vue';
import { onMounted } from 'vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * «Ajuda», em TEXTO, na barra de topo: sempre visível, em todas as larguras, em todas as
 * presenças e em todas as páginas (incluindo pautas e grelhas). Em fluxo, não tapa nada.
 */
const { lapis, open, syncPreference, openPanel } = useLapisHelp();
onMounted(syncPreference);
</script>

<template>
    <button
        v-if="lapis"
        type="button"
        data-lapis-header-help
        aria-haspopup="dialog"
        :aria-expanded="open"
        class="ml-auto inline-flex min-h-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 rounded-md px-2 text-sm font-medium text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring md:min-h-9 print:hidden"
        @click="openPanel"
    >
        <CircleHelp aria-hidden="true" class="size-4" />
        Ajuda
    </button>
</template>
