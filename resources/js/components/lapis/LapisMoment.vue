<script setup lang="ts">
import { X } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import LapisFigure from '@/components/lapis/LapisFigure.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';
import type { Attitude } from '@/lib/lapis/assets';

/**
 * Acolhimento ou orientação OCASIONAL: um cartão neutro em fluxo (nunca um diálogo, nunca
 * rouba o foco), mostrado UMA vez neste browser e dispensável. O texto vale sem a figura.
 */
const props = defineProps<{ id: string; attitude: Attitude; title: string; firstPhase?: boolean }>();

const { lapis, syncPreference } = useLapisHelp();
const key = `lapis.moment.${props.id}`;
const visible = ref(false);

onMounted(() => {
    syncPreference();

    try {
        visible.value = window.localStorage.getItem(key) === null;
        window.localStorage.setItem(key, '1');
    } catch {
        visible.value = true;
    }
});
</script>

<template>
    <aside v-if="lapis && visible" :aria-label="title" :data-lapis-moment="id" class="flex items-center gap-4 rounded-xl border border-border bg-card p-4 print:hidden">
        <LapisFigure :attitude="attitude" :height="72" context="moment" :first-phase="firstPhase" />
        <div class="min-w-0 flex-1">
            <p class="text-base font-semibold">{{ title }}</p>
            <div class="mt-1 text-sm text-muted-foreground"><slot /></div>
        </div>
        <button
            type="button"
            aria-label="Dispensar esta mensagem"
            class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center self-start rounded-md outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring"
            @click="visible = false"
        >
            <X aria-hidden="true" class="size-4" />
        </button>
    </aside>
</template>
