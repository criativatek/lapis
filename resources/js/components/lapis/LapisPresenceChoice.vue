<script setup lang="ts">
import { onMounted, useId } from 'vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/** «Presença do Lápis»: rádios nativos (setas e Espaço vêm do browser), sempre reversível. */
const { presence, syncPreference, setPresence } = useLapisHelp();
const name = useId();
onMounted(syncPreference);

const options = [
    { value: 'completo', label: 'Completa', hint: 'No acesso à ajuda e em algumas páginas.' },
    { value: 'discreto', label: 'Discreta', hint: 'Só no acesso à ajuda e no painel.' },
    { value: 'desligado', label: 'Desligada', hint: 'Sem figura. A ajuda continua em «Ajuda».' },
] as const;
</script>

<template>
    <fieldset data-lapis-presence>
        <legend class="px-2 text-sm font-medium">Presença do Lápis</legend>
        <label
            v-for="option in options"
            :key="option.value"
            class="flex min-h-11 cursor-pointer items-center gap-2 rounded-md px-2 hover:bg-accent has-focus-visible:ring-3 has-focus-visible:ring-ring"
        >
            <input
                type="radio"
                class="size-4 shrink-0 accent-primary"
                :name="name"
                :value="option.value"
                :checked="presence === option.value"
                @change="setPresence(option.value)"
            />
            <span class="min-w-0 py-1">
                <span class="block text-sm">{{ option.label }}</span>
                <span class="block text-xs text-muted-foreground">{{ option.hint }}</span>
            </span>
        </label>
        <p class="px-2 text-xs text-muted-foreground">Guardada neste browser (protótipo).</p>
    </fieldset>
</template>
