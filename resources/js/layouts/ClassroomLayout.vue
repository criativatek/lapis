<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    installSafeExit,
    proceedExit,
    stayInClassroom,
    useExitNote,
    useExitPending,
} from '@/classroom/safeExit';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Toaster } from '@/components/ui/sonner';
import { useProjectionMode, useProjectionNotice } from '@/lib/projection';
import { dashboard } from '@/routes';

/**
 * O layout da Sala de Aula: o ecrã pode estar a ser projetado à turma, por isso
 * não monta nada do que é só do professor — nem o menu lateral (com o nome e o
 * email), nem as faixas da conta, do encerramento, do acesso técnico ou do
 * suporte, nem o «Reportar problema». Os toasts só existem fora do palco: com o
 * palco à vista esperam pela saída (`lib/projection.ts`).
 *
 * Fica só uma saída para o painel e, se a ligação falhar, uma linha neutra.
 *
 * Saída segura (D-7): «Sair da Sala de Aula», «Voltar à aula», qualquer outra
 * ligação e o Retroceder do navegador passam primeiro por um ecrã neutro — só a
 * marca e a pergunta — antes das páginas do professor (`classroom/safeExit.ts`).
 */
const { notice, dismiss } = useProjectionNotice();
// O modo de projeção é do palco (ClassroomStage). Fora dele — o ecrã de escolha,
// as preferências — os avisos (gravar falhou, etc.) aparecem como no resto da app.
const { active: projecting } = useProjectionMode();
const exitPending = useExitPending();
const exitNote = useExitNote();
const exitHeading = ref<HTMLElement | null>(null);
let uninstall: (() => void) | null = null;

onMounted(() => {
    uninstall = installSafeExit(router);
});
onBeforeUnmount(() => uninstall?.());

// Com o ecrã neutro à vista, tudo o resto fica `inert` (o hub, o palco, um
// diálogo que estivesse aberto): o rato e o teclado só chegam à pergunta e aos
// dois botões. O foco vai para a pergunta (e não para «Continuar»): um Enter ou
// um Espaço premidos sem querer não saem.
const exitOverlay = ref<HTMLElement | null>(null);
let inerted: HTMLElement[] = [];

function releaseInert(): void {
    inerted.forEach((element) => {
        element.inert = false;
    });
    inerted = [];
}

// Onde estava o foco antes do ecrã neutro: «Ficar» devolve-o lá.
let returnFocus: HTMLElement | null = null;

watch(exitPending, (target) => {
    releaseInert();

    if (!target) {
        const previous = returnFocus;

        returnFocus = null;
        void nextTick(() => {
            if (previous?.isConnected) {
                previous.focus({ preventScroll: true });
            }
        });

        return;
    }

    returnFocus =
        document.activeElement instanceof HTMLElement &&
        document.activeElement !== document.body
            ? document.activeElement
            : null;

    void nextTick(() => {
        for (const element of Array.from(document.body.children)) {
            if (
                element instanceof HTMLElement &&
                element !== exitOverlay.value &&
                !element.inert
            ) {
                element.inert = true;
                inerted.push(element);
            }
        }

        exitHeading.value?.focus();
    });
});

onBeforeUnmount(releaseInert);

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
        <Toaster v-if="!projecting" />
    </div>

    <Teleport to="body">
        <div
            v-if="exitPending"
            ref="exitOverlay"
            class="pointer-events-auto fixed inset-0 z-[2147483647] flex flex-col bg-background text-foreground"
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
                <p
                    v-if="exitNote"
                    class="rounded-md border px-3 py-2 text-sm"
                    data-test="classroom-exit-note"
                >
                    {{ exitNote }}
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
