<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { useProjectionNotice, useProjectionScope } from '@/lib/projection';
import { dashboard } from '@/routes';

/**
 * O layout da Sala de Aula: o ecrã pode estar a ser projetado à turma, por isso
 * não monta nada do que é só do professor — nem o menu lateral (com o nome e o
 * email), nem as faixas da conta, do encerramento, do acesso técnico ou do
 * suporte, nem os toasts, nem o «Reportar problema». Esses avisos continuam a
 * existir: aparecem quando o professor sai da Sala de Aula (`lib/projection.ts`).
 *
 * Fica só uma saída para o painel e, se a ligação falhar, uma linha neutra.
 */
useProjectionScope();

const { notice, dismiss } = useProjectionNotice();
</script>

<template>
    <div
        class="flex min-h-svh flex-col bg-background text-foreground"
        data-test="classroom-layout"
    >
        <div class="flex items-center justify-between gap-3 px-4 pt-3 md:px-6">
            <span
                class="flex items-center gap-2 text-sm font-medium text-muted-foreground"
            >
                <AppLogoIcon class="size-5" aria-hidden="true" />
                Lapispro
            </span>
            <Link
                :href="dashboard()"
                class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-muted-foreground hover:bg-accent hover:text-foreground"
                data-test="classroom-layout-exit"
            >
                Sair da Sala de Aula
            </Link>
        </div>
        <p
            v-if="notice"
            class="mx-4 mt-2 flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm md:mx-6"
            role="status"
            data-test="classroom-layout-notice"
        >
            <span>{{ notice }}</span>
            <button
                type="button"
                class="min-h-9 rounded px-2 text-xs underline"
                @click="dismiss"
            >
                Fechar
            </button>
        </p>
        <main class="flex flex-1 flex-col">
            <slot />
        </main>
    </div>
</template>
