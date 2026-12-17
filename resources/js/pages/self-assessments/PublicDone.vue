<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AuthSimpleLayout from '@/layouts/auth/AuthSimpleLayout.vue';

defineOptions({ layout: AuthSimpleLayout });
</script>

<template>
    <Head title="Autoavaliação entregue" />

    <div class="w-full space-y-4 text-center">
        <h1 class="text-xl font-medium">A tua autoavaliação já foi entregue</h1>
        <p class="text-sm text-muted-foreground">Já podes fechar esta janela. Se precisares de alterar alguma coisa, fala com o teu professor.</p>
        <Link href="/auto" class="inline-flex min-h-11 items-center rounded-md border border-border px-4 py-2 text-sm hover:bg-muted/40">
            Outro código
        </Link>
    </div>
</template>
