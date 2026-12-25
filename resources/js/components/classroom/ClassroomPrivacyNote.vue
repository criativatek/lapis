<script setup lang="ts">
import { computed } from 'vue';
import { privacyHintMessage, privacyHints } from '@/classroom/privacy';

/**
 * O aviso discreto debaixo de um campo cujo texto vai ser projetado. Só aparece
 * quando o texto parece conter um dado pessoal; nunca impede nada.
 */
const props = defineProps<{ text: string | null | undefined; id?: string }>();

const message = computed(() => privacyHintMessage(privacyHints(props.text)));
</script>

<template>
    <p
        v-if="message"
        :id="id"
        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-50"
        role="status"
        data-test="classroom-privacy-note"
    >
        {{ message }}
    </p>
</template>
