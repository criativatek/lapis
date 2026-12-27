<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import AuthSimpleLayout from '@/layouts/auth/AuthSimpleLayout.vue';

defineOptions({ layout: AuthSimpleLayout });
</script>

<template>
    <Head title="Autoavaliação entregue" />

    <div class="w-full space-y-4 text-center">
        <h1 class="text-xl font-medium">A tua autoavaliação já foi entregue</h1>
        <p class="text-sm text-muted-foreground">Já podes fechar esta janela. Se precisares de alterar alguma coisa, fala com o teu professor.</p>
        <Button as-child variant="outline" class="min-h-11">
            <Link href="/auto">
                Outro código
            </Link>
        </Button>
    </div>
</template>
