<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { CalendarDays, ClipboardCheck, ListChecks, NotebookPen, PenLine } from '@lucide/vue';
import type { Component } from 'vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import HeroStat from '@/components/dashboard/HeroStat.vue';
import PendingList from '@/components/dashboard/PendingList.vue';
import NamesVisibilityToggle from '@/components/NamesVisibilityToggle.vue';
import { Button } from '@/components/ui/button';
import type { DashboardData, HeroCard, QueueItem } from '@/lib/dashboard';
import { eyebrowFor, greetingFor, heroCards, heroExtraLines, heroGridClass, heroMinHeightClass } from '@/lib/dashboard';

const props = defineProps<{
    teacherName: string;
    data: DashboardData;
    queue: QueueItem[];
    canOpenAssessments: boolean;
    canOpenRecords: boolean;
    /** O próximo passo REAL da lista «Prepare o ano letivo» (o que ela mostra como «Próximo passo»), não uma página fixa. */
    nextStep?: { label: string; href: string } | null;
    /** Sem próximo passo para esta pessoa (é do responsável da organização): o que falta, dito pela própria lista. */
    waitingFor?: string | null;
    /** Área EE/Inclusão ativa, sem turmas nem acompanhamentos: a segunda porta da frase. */
    newAccompaniment?: { label: string; href: string } | null;
}>();

/**
 * D-7: «Mostrar nomes» das pendências. O estado é do Painel (é ele que monta a
 * fila) e não é guardado — ao contrário do aberto/fechado da lista, que fica no
 * `sessionStorage`, os nomes voltam sempre ocultos.
 */
const namesRevealed = defineModel<boolean>('namesRevealed', { default: false });

/** Só a medida de UM aluno traz um nome; sem nenhuma, não há o que mostrar (nem botão). */
const queueHasNames = computed(() => props.queue.some((item) => item.names_student === true));

const STORAGE_KEY = 'lapis.dashboard.pendencias';
const PANEL_ID = 'dashboard-pendencias';

// Só o primeiro nome: a saudação é humana, não um registo.
const firstName = computed(() => props.teacherName.split(' ')[0]);
const greeting = computed(() => greetingFor(props.data.context.now));
// «Segunda-feira, 16 de novembro» fica por cima da saudação (quando); período e semana
// vão para a linha do ano letivo, por baixo (onde no ano).
const eyebrow = computed(() => eyebrowFor(props.data.context).split(' · '));
const todayText = computed(() => eyebrow.value[0]);
const periodText = computed(() => eyebrow.value.slice(1).join(' · '));
const cards = computed(() => heroCards(props.data, props.queue));
// Em colunas todos os cartões partilham a mesma altura mínima (a do que tem mais linhas); empilhados, cada um tem a do seu conteúdo.
const minHeight = computed(() => (cards.value ? heroMinHeightClass(heroExtraLines(cards.value), cards.value.length) : ''));

const ICONS: Record<HeroCard['key'], Component> = { today: CalendarDays, summaries: ClipboardCheck, pending: ListChecks };

// O estado aberto sobrevive à ida a uma tarefa e ao «Atrás». Nunca é essencial:
// sem sessionStorage (janela privada, bloqueado) a página funciona igual.
function readOpen(): boolean {
    try {
        return window.sessionStorage.getItem(STORAGE_KEY) === '1';
    } catch {
        return false;
    }
}

function backToCurrentYear(): void {
    const current = props.data.context.current_academic_year;

    if (current) {
        router.post(`/academic-years/${current.ulid}/select`, {}, { preserveScroll: true });
    }
}

const open = ref(readOpen());

watch(open, (value) => {
    try {
        window.sessionStorage.setItem(STORAGE_KEY, value ? '1' : '0');
    } catch {
        // sem armazenamento: o painel só não se lembra
    }
});

// Sem pendências não há painel (nem beco): nada de aberto, nada de botão.
const showPanel = computed(() => open.value && props.queue.length > 0);

// D-7: fechar a lista, ou deixar o separador (projeção trocada, outra janela), volta a
// ocultar os nomes — revelá-los é sempre um gesto de agora, nunca uma herança.
watch(showPanel, (visible) => {
    if (!visible) {
        namesRevealed.value = false;
    }
});

function hideNamesWhenTabHidden(): void {
    if (document.visibilityState === 'hidden') {
        namesRevealed.value = false;
    }
}

onMounted(() => document.addEventListener('visibilitychange', hideNamesWhenTabHidden));
onUnmounted(() => document.removeEventListener('visibilitychange', hideNamesWhenTabHidden));

// Só para leitores de ecrã: o contador muda depois de uma revalidação.
const announcement = computed(() => `${props.queue.length} ${props.queue.length === 1 ? 'pendência' : 'pendências'}`);

// «Ver restantes» do «A seguir»: abre a mesma lista que o cartão «Pendentes» e leva lá o foco.
async function showPending(): Promise<void> {
    open.value = true;
    await nextTick();
    document.getElementById(PANEL_ID)?.focus();
}

defineExpose({ showPending });
</script>

<template>
    <section aria-labelledby="dash-greeting">
        <div class="flex flex-col gap-4 sm:gap-6">
            <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3 sm:gap-y-4">
                <div class="min-w-0">
                    <p class="text-sm font-medium text-muted-foreground" data-testid="hero-date">{{ todayText }}</p>
                    <h1 id="dash-greeting" class="font-greeting mt-1 text-2xl leading-8 font-semibold tracking-tight sm:text-[1.75rem] sm:leading-9">{{ greeting }}, {{ firstName }}.</h1>
                    <p v-if="data.context.academic_year || periodText" class="mt-1 flex flex-wrap gap-x-2 text-sm text-muted-foreground">
                        <span v-if="data.context.academic_year" data-testid="hero-year">Ano letivo {{ data.context.academic_year.label }}</span>
                        <span v-if="periodText" data-testid="hero-period"><span v-if="data.context.academic_year" aria-hidden="true">· </span>{{ periodText }}</span>
                    </p>
                </div>

                <!-- Atalhos fixos, não recomendações: ficam discretos ao lado da saudação. -->
                <div v-if="canOpenAssessments || canOpenRecords" class="flex w-full flex-wrap gap-2 sm:w-auto" aria-label="Ações rápidas">
                    <Button v-if="canOpenAssessments" as-child variant="outline" class="min-h-11 flex-1 sm:min-h-9 sm:flex-none">
                        <Link href="/assessments"><PenLine class="size-4" aria-hidden="true" />Nova grelha</Link>
                    </Button>
                    <Button v-if="canOpenRecords" as-child variant="outline" class="min-h-11 flex-1 sm:min-h-9 sm:flex-none">
                        <Link href="/records"><NotebookPen class="size-4" aria-hidden="true" />Novo registo</Link>
                    </Button>
                </div>
            </div>

            <!-- Outro ano que não o em curso: diz-se, discretamente, e dá-se o regresso
                 numa ação (a mesma rota do chip da barra superior). -->
            <div
                v-if="data.context.viewing_other_year && data.context.academic_year"
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                role="note"
                aria-label="Ano letivo em consulta"
                data-testid="other-year-notice"
            >
                <p class="min-w-0 text-muted-foreground">
                    Está a ver o ano letivo {{ data.context.academic_year.label }}, que não é o ano em curso.
                    <template v-if="!data.context.applies_to_today"> Hoje não pertence a este ano, por isso não há aulas do dia para mostrar.</template>
                </p>
                <Button v-if="data.context.current_academic_year" type="button" variant="outline" size="sm" class="min-h-11 sm:min-h-8" data-testid="back-to-current-year" @click="backToCurrentYear">
                    Voltar ao ano em curso ({{ data.context.current_academic_year.label }})
                </Button>
            </div>

            <!-- «A seguir» (bc-8) entra aqui, logo abaixo da saudação e antes dos cartões. -->
            <slot name="next" />

            <!-- Sem turmas não há cartões (nada para contar), mas a orientação que o
                 painel já dava não se perde: uma linha, sem cartão. -->
            <!-- Quem vive dos acompanhamentos e não tem turmas não é empurrado para criar uma. -->
            <p v-if="!data.context.has_classes && !data.accompaniment?.has_work" class="text-sm text-muted-foreground" data-testid="no-classes">
                Ainda sem turmas neste ano letivo.
                <template v-if="nextStep">
                    Próximo passo: <Link :href="nextStep.href" class="font-medium text-primary hover:underline" data-testid="hero-next-step">{{ nextStep.label }}</Link><template v-if="newAccompaniment">, ou <Link :href="newAccompaniment.href" class="font-medium text-primary hover:underline" data-testid="hero-new-accompaniment">{{ newAccompaniment.label }}</Link></template>.
                </template>
                <template v-else>
                    <template v-if="waitingFor">{{ waitingFor }}</template>
                    <template v-if="newAccompaniment">
                        Pode já <Link :href="newAccompaniment.href" class="font-medium text-primary hover:underline" data-testid="hero-new-accompaniment">{{ newAccompaniment.label }}</Link>.
                    </template>
                </template>
            </p>

            <!-- Container queries: o número de colunas depende da largura do INVÓLUCRO
                 (com a barra lateral aberta o conteúdo é bem mais estreito que o ecrã). -->
            <div v-if="cards" class="@container">
                <div :class="heroGridClass(cards.length)" data-testid="hero-cards">
                    <HeroStat
                        v-for="item in cards"
                        :key="item.key"
                        :title="item.title"
                        :value="item.value"
                        :label="item.label"
                        :hint="item.hint"
                        :warning="item.warning"
                        :attention="item.attention"
                        :tone="item.tone"
                        :icon="ICONS[item.key]"
                        :clickable="item.key === 'pending' && queue.length > 0"
                        :expanded="open"
                        :controls="PANEL_ID"
                        :min-height="minHeight"
                        :data-testid="`hero-${item.key}`"
                        @click="open = !open"
                    />
                </div>
            </div>

            <p v-if="cards" class="sr-only" aria-live="polite" data-testid="pending-live">{{ announcement }}</p>

            <section v-if="cards && showPanel" :id="PANEL_ID" role="region" aria-label="Pendências" tabindex="-1" class="rounded-2xl border border-border bg-card px-3 py-1 sm:px-4" data-testid="pending-panel">
                <div v-if="queueHasNames" class="flex justify-end pt-2 pb-1">
                    <NamesVisibilityToggle v-model="namesRevealed" />
                </div>
                <PendingList :items="queue" />
            </section>
        </div>
    </section>
</template>
