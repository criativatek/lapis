<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import type { TrialNotice } from '@/types/trialNotice';

/**
 * A notificação do período experimental Pro, em todas as páginas: uma linha
 * azul-céu (informativa, DESIGN.md), com a data e o caminho para o Plano.
 *
 * DISCRETA E UMA VEZ POR ETAPA: dispensa-se no «×» e não volta até à etapa
 * seguinte. Fechar a faixa esconde SÓ a faixa — o cartão do Painel, com o
 * texto e os botões, continua. Não aparece no Painel (o cartão já lá está),
 * nem no Plano e no checkout (onde a informação já é a página).
 */
const page = usePage();
const notice = computed(
    () => (page.props.trialNotice ?? null) as TrialNotice | null,
);

const hiddenOn = [
    'Dashboard',
    'settings/Plan',
    'settings/Checkout',
    'settings/CheckoutPending',
];
const shown = computed(
    () =>
        notice.value !== null &&
        !notice.value.stripDismissed &&
        !hiddenOn.includes(page.component),
);

const leaving = ref(false);

function dismiss(): void {
    if (notice.value === null) {
        return;
    }

    router.post(
        notice.value.dismissUrl,
        { channel: 'strip' },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                leaving.value = true;
            },
            onFinish: () => {
                leaving.value = false;
            },
            onSuccess: () => {
                // A faixa sai: o foco vai para o conteúdo, para não ficar perdido no topo.
                void nextTick(() => {
                    const main = document.querySelector<HTMLElement>(
                        'main, [data-slot="sidebar-inset"]',
                    );

                    if (main) {
                        main.setAttribute('tabindex', '-1');
                        main.focus({ preventScroll: true });
                    }
                });
            },
        },
    );
}
</script>

<template>
    <div
        v-if="shown && notice"
        class="flex items-center justify-center gap-x-3 gap-y-1 border-b border-sky-300 bg-sky-50 py-1 pr-1 pl-4 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100"
        data-trial-notice-strip
        :data-stage="notice.stage"
    >
        <p
            class="flex min-w-0 flex-wrap items-center justify-center gap-x-3 gap-y-0.5 py-1 text-center"
        >
            <span>{{ notice.strip }}</span>
            <Link
                href="/settings/plan"
                class="font-medium underline underline-offset-2"
                data-test="trial-notice-strip-plan"
            >
                Ver o plano
            </Link>
        </p>
        <button
            type="button"
            class="inline-flex size-11 shrink-0 items-center justify-center rounded-md transition-colors hover:bg-sky-100 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50 md:size-8 dark:hover:bg-sky-900"
            aria-label="Dispensar este aviso"
            title="Dispensar este aviso"
            :disabled="leaving"
            data-test="trial-notice-strip-dismiss"
            @click="dismiss"
        >
            <X class="size-4" aria-hidden="true" />
        </button>
    </div>
</template>
