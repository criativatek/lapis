<script setup lang="ts">
import { Check, Eye } from '@lucide/vue';

/**
 * «Mostrar nomes» — o interruptor das listas que podem estar projetadas na aula
 * (decisão D-7: os nomes ficam ocultos por omissão em «Registos mais recentes»
 * e no Painel).
 *
 * O estado é de quem o usa (`v-model`), só em memória: recarregar ou voltar à
 * página repõe os nomes ocultos. Não se guarda em `localStorage` nem em
 * `sessionStorage` de propósito — uma preferência lembrada deixaria os nomes à
 * vista na próxima vez que o ecrã fosse projetado.
 *
 * O rótulo não muda com o estado: o estado diz-se por `aria-pressed` e, à vista,
 * pelo ícone, pelo peso da letra e pelo contorno (não só pela cor), como os
 * outros botões de alternar da aplicação.
 */
const namesRevealed = defineModel<boolean>({ required: true });
</script>

<template>
    <button
        type="button"
        class="inline-flex min-h-11 items-center gap-1.5 rounded-full border px-3 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none sm:min-h-9"
        :class="
            namesRevealed
                ? 'border-primary bg-primary/10 font-semibold text-foreground'
                : 'border-border text-muted-foreground hover:bg-muted/40'
        "
        :aria-pressed="namesRevealed"
        data-test="names-toggle"
        @click="namesRevealed = !namesRevealed"
    >
        <Check v-if="namesRevealed" class="size-4" aria-hidden="true" />
        <Eye v-else class="size-4" aria-hidden="true" />
        Mostrar nomes
    </button>
</template>
