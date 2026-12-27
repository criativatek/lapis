<script setup lang="ts">
import { useId } from 'vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/** «Presença do Lápis»: rádios nativos (setas e Espaço vêm do browser), sempre reversível. */
const { lapis, presence, setPresence } = useLapisHelp();
const name = useId();

const options = [
    { value: 'completo', label: 'Completa', hint: 'No canto (em ecrãs largos), no painel de ajuda e no acolhimento.' },
    { value: 'discreto', label: 'Discreta', hint: 'Só dentro do painel de ajuda.' },
    { value: 'desligado', label: 'Desligada', hint: 'Sem figura: a aplicação fica como é sem o Lápis.' },
] as const;
</script>

<template>
    <fieldset v-if="lapis?.available" data-lapis-presence>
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
                :aria-labelledby="`${name}-${option.value}`"
                :aria-describedby="`${name}-${option.value}-hint`"
                @change="setPresence(option.value)"
            />
            <span class="min-w-0 py-1">
                <span :id="`${name}-${option.value}`" class="block text-sm">{{ option.label }}</span>
                <span :id="`${name}-${option.value}-hint`" class="block text-xs text-muted-foreground">{{ option.hint }}</span>
            </span>
        </label>
        <p class="px-2 text-xs text-muted-foreground">Nunca aparece em grelhas, pautas, classificações, relatórios ou projeção. A escolha acompanha a sua conta.</p>
    </fieldset>
</template>
