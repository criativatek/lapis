<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { School, University } from '@lucide/vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        title: 'Por onde quer começar?',
        description:
            'Passa de um nível para o outro no topo do menu, quando quiser.',
    },
});

function school(): void {
    router.post('/academic-years/contexto/escola');
}

function higher(): void {
    router.visit('/superior');
}
</script>

<template>
    <Head title="Por onde começar" />

    <div class="space-y-3">
        <Button
            variant="outline"
            class="min-h-16 w-full justify-start gap-3"
            data-test="start-school"
            @click="school"
        >
            <School class="size-5" aria-hidden="true" />
            Ensino básico e secundário
        </Button>
        <Button
            variant="outline"
            class="min-h-16 w-full justify-start gap-3"
            data-test="start-higher"
            @click="higher"
        >
            <University class="size-5" aria-hidden="true" />
            Ensino superior
        </Button>
    </div>
</template>
