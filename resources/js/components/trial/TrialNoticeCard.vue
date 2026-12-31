<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CalendarClock, X } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import { Button } from '@/components/ui/button';
import type { TrialNotice, TrialNoticeAction } from '@/types/trialNotice';

/**
 * O aviso de fim do período experimental Pro, inteiro: o título e o texto
 * aprovados, a referência comercial (Membro Fundador enquanto disponível, ou a
 * oferta regular) e os botões da etapa.
 *
 * NUNCA UM MODAL, NUNCA BLOQUEIA: um cartão no topo do Painel, que se dispensa
 * (o «×», ou «Continuar no Base» no fim) e não volta nesta etapa. Em
 * Configurações › Plano (`variant="plan"`) mostra-se sempre, sem «×» e sem os
 * botões de adesão nem a oferta — a página já tem o bloco de subscrição logo
 * abaixo, com o preço.
 *
 * Os textos vêm do servidor (App\Support\Trial\TrialReminderMessages), os
 * mesmos dos emails; aqui só se desenha.
 */
const props = withDefaults(
    defineProps<{ notice: TrialNotice; variant?: 'dashboard' | 'plan' }>(),
    {
        variant: 'dashboard',
    },
);

const onPlan = computed(() => props.variant === 'plan');
const titleId = computed(() => `trial-notice-title-${props.variant}`);

// No Plano, só o que não repete a página: «Conhecer as vantagens do Pro».
const actions = computed<TrialNoticeAction[]>(() =>
    onPlan.value
        ? props.notice.actions.filter(
              (action) => !action.primary && !action.dismiss,
          )
        : props.notice.actions,
);

const leaving = ref(false);

/** O cartão sai; o foco passa para a saudação do Painel, para não se perder no fim da página. */
function dismiss(): void {
    router.post(
        props.notice.dismissUrl,
        { channel: 'panel' },
        {
            preserveScroll: true,
            onStart: () => {
                leaving.value = true;
            },
            onFinish: () => {
                leaving.value = false;
            },
            onSuccess: () => {
                void nextTick(() => {
                    const greeting = document.getElementById('dash-greeting');

                    if (greeting) {
                        greeting.setAttribute('tabindex', '-1');
                        greeting.focus();
                    }
                });
            },
        },
    );
}
</script>

<template>
    <section
        :aria-labelledby="titleId"
        class="relative mx-auto w-full max-w-3xl rounded-2xl border border-sky-300 bg-sky-50 p-4 text-sky-950 sm:p-5 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100"
        :data-test="`trial-notice-${variant}`"
        :data-stage="notice.stage"
    >
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
            <span
                class="hidden size-11 shrink-0 sm:flex items-center justify-center rounded-full bg-background text-sky-800 ring-1 ring-sky-300 dark:text-sky-200 dark:ring-sky-800"
                aria-hidden="true"
            >
                <CalendarClock class="size-5" />
            </span>

            <div class="min-w-0 flex-1" :class="onPlan ? '' : 'pr-10'">
                <h2
                    :id="titleId"
                    class="text-base font-semibold text-foreground"
                >
                    {{ notice.title }}
                </h2>
                <!-- No telemóvel, no Painel, a versão compacta: o título, uma frase e os botões.
                     O texto inteiro e a oferta ficam no computador e em Configurações › Plano. -->
                <!-- Na etapa dos 3 dias o texto completo não diz a data: a frase curta fica
                     também no computador. -->
                <p
                    v-if="!onPlan"
                    class="mt-1.5 text-sm text-sky-950/85 dark:text-sky-100/90"
                    :class="notice.stage === 'three_days' ? '' : 'sm:hidden'"
                    data-test="trial-notice-compact"
                >
                    {{ notice.compact ?? notice.strip }}
                </p>
                <p
                    v-for="(paragraph, index) in notice.paragraphs"
                    :key="index"
                    class="mt-1.5 text-sm text-sky-950/85 dark:text-sky-100/90"
                    :class="onPlan ? '' : 'hidden sm:block'"
                    data-test="trial-notice-paragraph"
                >
                    {{ paragraph }}
                </p>

                <!-- No Plano o pedido em validação é dito uma só vez, no bloco da subscrição. -->
                <p
                    v-if="notice.pending && !onPlan"
                    class="mt-3 text-sm font-medium text-foreground"
                    data-test="trial-notice-pending"
                >
                    {{ notice.pending.message }}
                </p>

                <div
                    v-if="notice.offer && !onPlan"
                    class="mt-3 hidden rounded-xl sm:block border border-sky-200 bg-background/70 px-3 py-2.5 dark:border-sky-800 dark:bg-background/10"
                    :data-test="`trial-notice-offer-${notice.offer.kind}`"
                >
                    <p class="text-sm font-semibold text-foreground">
                        {{ notice.offer.title }}
                    </p>
                    <p
                        class="mt-0.5 text-sm text-sky-950/85 dark:text-sky-100/90"
                    >
                        {{ notice.offer.text }}
                    </p>
                </div>

                <!-- No Plano: as datas e a oferta de subscrição (um só bloco). -->
                <slot />

                <div
                    v-if="actions.length > 0 || (notice.pending && !onPlan)"
                    class="mt-4 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center"
                >
                    <Button
                        v-if="notice.pending && !onPlan"
                        class="min-h-11"
                        as-child
                    >
                        <Link
                            :href="notice.pending.href"
                            data-test="trial-notice-action-pending"
                        >
                            {{ notice.pending.label }}
                        </Link>
                    </Button>
                    <template v-for="action in actions" :key="action.id">
                        <Button
                            v-if="action.dismiss"
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            :disabled="leaving"
                            :data-test="`trial-notice-action-${action.id}`"
                            @click="dismiss"
                        >
                            {{ action.label }}
                        </Button>
                        <Button
                            v-else-if="action.href"
                            :variant="action.primary ? 'default' : 'outline'"
                            class="min-h-11"
                            as-child
                        >
                            <!-- A comparação Base/Pro só existe na página pública: abre num
                                 separador novo, para não se sair da aplicação. -->
                            <a
                                v-if="action.href.startsWith('/planos')"
                                :href="action.href"
                                target="_blank"
                                rel="noopener"
                                :data-test="`trial-notice-action-${action.id}`"
                            >
                                {{ action.label }}
                                <span class="sr-only">(abre num novo separador)</span>
                            </a>
                            <Link
                                v-else
                                :href="action.href"
                                :data-test="`trial-notice-action-${action.id}`"
                            >
                                {{ action.label }}
                            </Link>
                        </Button>
                    </template>
                </div>
            </div>
        </div>

        <button
            v-if="!onPlan"
            type="button"
            class="absolute top-2 right-2 inline-flex size-11 items-center justify-center rounded-md text-sky-900 transition-colors hover:bg-sky-100 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50 dark:text-sky-200 dark:hover:bg-sky-900"
            aria-label="Dispensar este aviso"
            title="Dispensar este aviso"
            :disabled="leaving"
            data-test="trial-notice-dismiss"
            @click="dismiss"
        >
            <X class="size-4" aria-hidden="true" />
        </button>

        <p
            v-if="!onPlan"
            class="mt-3 text-xs text-sky-950/75 dark:text-sky-100/80"
        >
            Se o dispensar, pode consultá-lo em
            <Link href="/settings/plan" class="underline underline-offset-2"
                >Configurações › Plano</Link
            >.
        </p>
    </section>
</template>
