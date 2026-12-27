<script setup lang="ts">
/**
 * O ESTADO DE UM TRABALHO, junto ao botão que o grava — as mesmas palavras da grelha de
 * correção: «A guardar…», «Guardado às HH:MM», «Por guardar».
 */
import { computed } from 'vue';
import type { WorkStatus } from '@/composables/useTeacherWork';

const props = defineProps<{ status: WorkStatus; savedAt?: Date | null }>();

const label = computed(() => {
    if (props.status === 'saving') {
        return 'A guardar…';
    }

    if (props.status === 'unsaved') {
        return 'Por guardar';
    }

    if (props.status === 'saved' && props.savedAt) {
        return `Guardado às ${props.savedAt.toLocaleTimeString('pt-PT', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Lisbon' })}`;
    }

    return '';
});
</script>

<template>
    <span
        role="status"
        class="text-xs text-muted-foreground"
        data-testid="save-state"
        >{{ label }}</span
    >
</template>
