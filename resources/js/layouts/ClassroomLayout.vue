<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    installSafeExit,
    proceedExit,
    stayInClassroom,
    useExitPending,
} from '@/classroom/safeExit';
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
 *
 * Saída segura (D-7): «Sair da Sala de Aula», «Voltar à aula», qualquer outra
 * ligação e o Retroceder do navegador passam primeiro por um ecrã neutro — só a
 * marca e a pergunta — antes das páginas do professor (`classroom/safeExit.ts`).
 */
useProjectionScope();

const { notice, dismiss } = useProjectionNotice();
const exitPending = useExitPending();
const exitHeading = ref<HTMLElement | null>(null);
let uninstall: (() => void) | null = null;

onMounted(() => {
    uninstall = installSafeExit(router);
});
onBeforeUnmount(() => uninstall?.());

// O foco vai para a pergunta (e não para «Continuar»): um Enter ou um Espaço
// premidos sem querer não saem.
watch(exitPending, (target) => {
    if (target) {
        void nextTick(() => exitHeading.value?.focus());
    }
});

function continueExit(): void {
    proceedExit(router);
}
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

    <Teleport to="body">
        <div
            v-if="exitPending"
            class="fixed inset-0 z-[2147483647] flex flex-col bg-background text-foreground"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="classroom-exit-title"
            data-test="classroom-safe-exit"
        >
            <span
                class="flex items-center gap-2 px-4 pt-3 text-sm font-medium text-muted-foreground md:px-6"
            >
                <AppLogoIcon class="size-5" aria-hidden="true" />
                Lapispro
            </span>
            <div
                class="mx-auto flex w-full max-w-md flex-1 flex-col justify-center gap-6 p-6 text-center"
            >
                <h2
                    id="classroom-exit-title"
                    ref="exitHeading"
                    tabindex="-1"
                    class="text-2xl font-semibold tracking-tight outline-none"
                >
                    Confirme que o projetor já não mostra este ecrã.
                </h2>
                <p class="text-sm text-muted-foreground">
                    A seguir aparecem as páginas do professor.
                </p>
                <div class="flex flex-col gap-2 sm:flex-row sm:justify-center">
                    <button
                        type="button"
                        class="inline-flex min-h-11 items-center justify-center rounded-md border px-4 text-sm font-medium hover:bg-accent"
                        data-test="classroom-exit-stay"
                        @click="stayInClassroom"
                    >
                        Ficar na Sala de Aula
                    </button>
                    <button
                        type="button"
                        class="inline-flex min-h-11 items-center justify-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground hover:bg-primary/90"
                        data-test="classroom-exit-continue"
                        @click="continueExit"
                    >
                        Continuar
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
