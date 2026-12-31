<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Em acesso técnico (sessão de suporte), as páginas que juntam várias áreas não mostram o que é da
 * Educação Especial e Inclusão nem dos pedidos de colaboração. A nota aparece sempre nessas páginas,
 * em qualquer sessão de suporte, e não diz se havia alguma coisa a esconder.
 */
const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));
</script>

<template>
    <p
        v-if="impersonating"
        class="rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground"
        role="note"
        data-test="reserved-content-note"
    >
        Em acesso técnico, o conteúdo reservado não é mostrado.
    </p>
</template>
