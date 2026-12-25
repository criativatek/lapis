<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { LogOut } from '@lucide/vue';
import { demoHref } from '@/lib/demo';

/**
 * A faixa permanente da turma de demonstração.
 *
 * Está em TODAS as páginas da demonstração, no topo, antes de qualquer número:
 * quem a vê não pode confundir estes alunos com uma turma verdadeira. Traz a
 * navegação entre as páginas da demonstração e a saída imediata, sempre à mão.
 */
defineProps<{
    notice: string | null;
    current: 'pauta' | 'dominios';
    variationKey: string | null;
}>();
</script>

<template>
    <section
        aria-labelledby="demo-banner-title"
        class="rounded-lg border border-sky-300 bg-sky-50 px-4 py-3 text-sky-950 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-100"
        data-testid="demo-banner"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <h2 id="demo-banner-title" class="text-sm font-semibold">Turma de demonstração · dados fictícios</h2>
                <p v-if="notice" class="text-sm">{{ notice }}</p>
                <p class="text-sm">Nada do que se faz aqui é guardado nem conta para as turmas reais.</p>
            </div>
            <Link
                href="/dashboard"
                class="inline-flex min-h-11 items-center gap-2 rounded-md border border-sky-400 bg-white px-3 text-sm font-medium text-sky-950 hover:bg-sky-100 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none dark:bg-transparent dark:text-sky-100"
                data-testid="demo-exit"
            >
                <LogOut class="size-4" aria-hidden="true" />
                Sair da demonstração
            </Link>
        </div>
        <nav aria-label="Páginas da demonstração" class="mt-3 flex flex-wrap gap-2">
            <Link
                :href="demoHref('pauta', variationKey)"
                :aria-current="current === 'pauta' ? 'page' : undefined"
                class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                :class="current === 'pauta' ? 'bg-primary text-primary-foreground' : 'text-sky-950 underline-offset-4 hover:underline dark:text-sky-100'"
            >
                Pauta
            </Link>
            <Link
                :href="demoHref('dominios', variationKey)"
                :aria-current="current === 'dominios' ? 'page' : undefined"
                class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                :class="current === 'dominios' ? 'bg-primary text-primary-foreground' : 'text-sky-950 underline-offset-4 hover:underline dark:text-sky-100'"
            >
                Resultados por domínio
            </Link>
        </nav>
    </section>
</template>
