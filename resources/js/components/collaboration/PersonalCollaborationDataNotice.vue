<script setup lang="ts">
/**
 * A FRASE DE MINIMIZAÇÃO da colaboração entre contas (0.258.0). O texto vem do servidor
 * (`PersonalCollaboration::DATA_NOTICE`), num só sítio. Informa, não bloqueia: sem caixa de
 * confirmação.
 */
defineProps<{ text: string }>();
</script>

<template>
    <p
        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
        role="note"
        data-testid="personal-collaboration-data-notice"
    >
        {{ text }}
    </p>
</template>
