<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import TeachingLevelChoice from '@/components/teaching-levels/TeachingLevelChoice.vue';
import { Button } from '@/components/ui/button';
import type { TeachingLevels } from '@/types/navigation';

// Primeiro acesso (DEC-RESP-20261226-P, ponto 3): nada vem escolhido, e há sempre saída.
defineOptions({
    layout: {
        title: 'Em que nível de ensino leciona?',
        description: 'Serve para abrir a aplicação no sítio certo.',
    },
});

const form = useForm<{ teaching_levels: TeachingLevels | null }>({
    teaching_levels: null,
});
const skipping = ref(false);

function submit(): void {
    form.post('/primeiro-acesso/niveis');
}

function skip(): void {
    skipping.value = true;
    router.post(
        '/primeiro-acesso/niveis/depois',
        {},
        { onFinish: () => (skipping.value = false) },
    );
}
</script>

<template>
    <Head title="Níveis de ensino" />

    <form class="space-y-4" @submit.prevent="submit">
        <TeachingLevelChoice
            v-model="form.teaching_levels"
            legend="Em que nível de ensino leciona?"
            hide-legend
            :error="form.errors.teaching_levels"
        />
        <p class="text-sm text-muted-foreground">
            Poderá alterar esta escolha a qualquer momento nas configurações.
        </p>
        <Button
            type="submit"
            class="min-h-11 w-full"
            :disabled="
                form.processing || skipping || form.teaching_levels === null
            "
            data-test="first-access-continue"
            >Continuar</Button
        >
        <Button
            type="button"
            variant="ghost"
            class="min-h-11 w-full"
            :disabled="form.processing || skipping"
            data-test="first-access-skip"
            @click="skip"
            >Decidir depois</Button
        >
    </form>
</template>
