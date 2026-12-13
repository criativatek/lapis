<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/**
 * Os dois separadores da entrada «Colaboração» quando a colaboração direta entre contas
 * pessoais está ligada (só numa conta pessoal; decide o servidor): os PEDIDOS e os COLEGAS
 * (convites, relações, bloqueios). Desligada, não aparece.
 */
defineProps<{ current: 'requests' | 'colleagues' }>();

const sections = [
    { key: 'requests', label: 'Pedidos', href: '/colaboracao/pedidos' },
    { key: 'colleagues', label: 'Colegas', href: '/colaboracao/colegas' },
] as const;
</script>

<template>
    <nav
        aria-label="Colaboração"
        class="flex gap-1 rounded-lg bg-muted p-1"
        data-testid="collaboration-sections"
    >
        <Link
            v-for="section in sections"
            :key="section.key"
            :href="section.href"
            :aria-current="section.key === current ? 'page' : undefined"
            class="inline-flex min-h-11 flex-1 items-center justify-center rounded-md px-3 text-sm font-medium"
            :class="
                section.key === current
                    ? 'bg-background text-foreground shadow-sm'
                    : 'text-muted-foreground hover:text-foreground'
            "
        >
            {{ section.label }}
        </Link>
    </nav>
</template>
