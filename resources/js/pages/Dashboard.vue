<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Circle, LayoutList, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import AccompanimentGlance from '@/components/dashboard/AccompanimentGlance.vue';
import ClassCards from '@/components/dashboard/ClassCards.vue';
import DashboardHero from '@/components/dashboard/DashboardHero.vue';
import DashboardLayoutEditor from '@/components/dashboard/DashboardLayoutEditor.vue';
import DayRuler from '@/components/dashboard/DayRuler.vue';
import DemoLink from '@/components/dashboard/DemoLink.vue';
import DoneToday from '@/components/dashboard/DoneToday.vue';
import EntryPaths from '@/components/dashboard/EntryPaths.vue';
import NextUp from '@/components/dashboard/NextUp.vue';
import PedagogicalAttention from '@/components/dashboard/PedagogicalAttention.vue';
import PeriodRuler from '@/components/dashboard/PeriodRuler.vue';
import type { ReadinessItem } from '@/components/dashboard/ReadinessChecklist.vue';
import ReadinessChecklist from '@/components/dashboard/ReadinessChecklist.vue';
import WeekAgenda from '@/components/dashboard/WeekAgenda.vue';
import LapisMoment from '@/components/lapis/LapisMoment.vue';
import ReservedContentNote from '@/components/support/ReservedContentNote.vue';
import HigherActivationCard from '@/components/teaching-levels/HigherActivationCard.vue';
import type { HigherEducationEntry } from '@/components/teaching-levels/HigherEducationEntryCard.vue';
import HigherEducationEntryCard from '@/components/teaching-levels/HigherEducationEntryCard.vue';
import TrialNoticeCard from '@/components/trial/TrialNoticeCard.vue';
import { Button } from '@/components/ui/button';
import { useDashboardLayout } from '@/composables/useDashboardLayout';
import { useDemoEntry } from '@/composables/useDemoEntry';
import { useFreshDashboard } from '@/composables/useFreshDashboard';
import type { LapisProps } from '@/composables/useLapisHelp';
import { useReadinessDismissal } from '@/composables/useReadinessDismissal';
import type { DashboardData } from '@/lib/dashboard';
import { allDone, buildQueue } from '@/lib/dashboard';
import type { BlockId, BlockWidth } from '@/lib/dashboardLayout';
import { BLOCK_WIDTH, DEFAULT_ORDER, layoutStorageKey } from '@/lib/dashboardLayout';
import { demoAvailable, demoEntryKey, isNewAccount, startCta } from '@/lib/demoEntry';
import { buildNextUp } from '@/lib/nextUp';
import type { NextUpStep } from '@/lib/nextUp';
import { readinessDismissalKey } from '@/lib/readinessDismissal';

// Same shape as ReadinessItem minus `is_next` — "Primeiros passos" is a
// checklist of independent facts, not a sequence, so every unfinished item
// keeps its own call to action rather than just the "next" one.
type FirstStepsItem = {
    id: string;
    name: string;
    description: string;
    completed: boolean;
    cta: { label: string; href: string } | null;
};

const props = defineProps<{
    teacherName: string;
    /** `is_ready`: a lista toda cumprida (só decide se o cartão se mostra) · `can_work`: há um ano letivo, logo os blocos trabalham. */
    readiness: {
        is_ready: boolean;
        can_work: boolean;
        /** O professor tem turma neste ano. Ausente (Painéis antigos) conta como «tem». */
        has_class?: boolean;
        items: ReadinessItem[];
        accompaniment_only?: boolean;
        prepare_year?: { label: string; href: string };
        new_accompaniment?: { label: string; href: string };
    };
    firstSteps: { dismissed: boolean; all_done: boolean; items: FirstStepsItem[] };
    /** O que o DashboardComposer sabe do dia: só factos, já gated por módulo. */
    dashboard: DashboardData;
    /** A porta do Ensino Superior: só para quem o tem e ainda não tem turmas da escola. */
    higherEducationEntry?: HigherEducationEntry;
}>();

const page = usePage();
// O aviso de fim do período experimental Pro: o servidor decide se existe; dispensado, sai do Painel.
const trialNotice = computed(() => (page.props.trialNotice && !page.props.trialNotice.dismissed ? page.props.trialNotice : null));
const lapisProps = computed(() => page.props.lapisCharacter as LapisProps | undefined);

// «Como começar»: o artigo do Centro de Ajuda que explica a mesma sequência.
const gettingStartedHref = '/help/getting-started';

/**
 * A module the organization may at least CONSULT — `modules` alone would hide
 * these links from a suspended organization, whose whole point is that the data
 * stays readable. Presentation only; each destination re-checks on the server.
 */
function canRead(module: string): boolean {
    return page.props.modules.includes(module) || page.props.readOnlyModules.includes(module);
}

const canOpenAssessments = computed(() => canRead('assessments'));
const canOpenRecords = computed(() => canRead('records'));
const canOpenOrganizationAudit = computed(() => canRead('audit_log'));
// Never a modal, never blocking: an old, fully-adopted account already shows
// nothing (all_done), the same way readiness() shows nothing once configured.
// Sem turma, os três passos (aluno, elemento, resultado) são todos impossíveis: o
// cartão só aparece quando a primeira turma existe, e antes dela a lista da
// preparação do ano é a única orientação.
const noClass = computed(() => props.readiness.has_class === false);
const showFirstSteps = computed(() => !noClass.value && !props.firstSteps.dismissed && !props.firstSteps.all_done);
// Dispensar nunca é para sempre: com passos ainda por fazer, o cartão volta a
// pedido (a rota já existia; faltava a porta).
const canRestoreFirstSteps = computed(() => !noClass.value && props.firstSteps.dismissed && !props.firstSteps.all_done);

// Enquanto a preparação do ano está à vista, «Turma criada» já aparece lá:
// repeti-la nos primeiros passos seria o mesmo facto duas vezes.
const firstStepItems = computed(() => (props.readiness.is_ready ? props.firstSteps.items : props.firstSteps.items.filter((item) => item.id !== 'class')));

function dismissFirstSteps(): void {
    router.post('/dashboard/onboarding-dismissal', {}, { preserveScroll: true });
}

function restoreFirstSteps(): void {
    router.delete('/dashboard/onboarding-dismissal', { preserveScroll: true });
}

/*
 * A HOME DE FECHO (DESIGN.md, variante C2 — e agora a Proposta C refinada): a
 * página não mostra a ferramenta, mostra o dia — Hoje → Pendências →
 * Arrumado → «podes fechar». Prosa antes de números; âmbar só no FEITO; nada
 * inventado: cada número vem do DashboardComposer.
 */
const data = computed(() => props.dashboard);
// Com o cartão do Ensino Superior à vista, o único botão principal é «Abrir o Ensino Superior»: os
// passos da escola continuam por baixo, mas discretos (sem frase no topo nem «A seguir»).
const higherEntryShown = computed(() => props.higherEducationEntry !== undefined);
const today = computed(() => data.value.context.date);
// D-7: o Painel pode estar projetado na aula — os nomes das pendências ficam
// ocultos até o professor carregar em «Mostrar nomes». Só em memória: voltar ao
// Painel ou recarregá-lo repõe-nos ocultos.
const namesRevealed = ref(false);
const queue = computed(() => buildQueue(data.value.pending, today.value, { revealNames: namesRevealed.value }));
const done = computed(() => allDone(data.value, queue.value));
const hasLessons = computed(() => data.value.context.modules.lessons);

// Ao voltar de uma tarefa o painel não pode mostrar números de há horas.
useFreshDashboard(() => props.dashboard.context.now);

/** Os acontecimentos de hoje na agenda da semana — a Base mostra-os no lugar do horário. */
const todayEvents = computed(() => data.value.week.days.find((day) => day.is_today)?.events ?? []);

const periodSummary = computed<string | null>(() => {
    const counts = data.value.pending.counts;
    const parts: string[] = [];

    if (counts.corrections > 0) {
        parts.push(`${counts.corrections} ${counts.corrections === 1 ? 'elemento' : 'elementos'} por corrigir`);
    }

    if (counts.classifications_proposed > 0) {
        parts.push(`${counts.classifications_proposed} ${counts.classifications_proposed === 1 ? 'proposta' : 'propostas'} por confirmar`);
    }

    return parts.length > 0 ? parts.join(' · ') : null;
});

/*
 * A DISPOSIÇÃO: o cabeçalho e a régua «Hoje» são fixos; os quatro blocos de
 * baixo seguem a ordem do professor (guardada só no browser, por utilizador e
 * organização). Os que não existem para esta conta (período sem horário, turmas
 * sem turmas) não aparecem nem se ordenam. Ver `lib/dashboardLayout.ts`.
 */
const availableBlocks = computed<BlockId[]>(() =>
    DEFAULT_ORDER.filter((id) => (id === 'period' ? data.value.day.available && data.value.period !== null : id === 'classes' ? data.value.classes.length > 0 : id === 'attention' ? data.value.attention != null : true)),
);
// Um «Arrumado hoje» vazio é uma linha curta: ocupa a sua própria linha em vez de ficar ao lado de um bloco alto.
const blockWidths = computed<Record<BlockId, BlockWidth>>(() => ({ ...BLOCK_WIDTH, done: data.value.done.length === 0 ? 'wide' : 'half' }));
const storageKey = computed(() => layoutStorageKey(page.props.auth.user?.id, page.props.auth.organization?.ulid));
const layout = useDashboardLayout({ storageKey, available: availableBlocks, widths: blockWidths });
const organiseButton = ref<HTMLButtonElement | null>(null);

/*
 * «PREPARE O ANO LETIVO» DISPENSÁVEL: com um ano letivo no contexto
 * (`readiness.can_work`) a lista é guia e pode ser dispensada, ficando a uma
 * ligação discreta de a repor; sem ano letivo é o único conteúdo e não se
 * dispensa. Preferência só do browser, por pessoa, organização e ano letivo
 * (um ano novo volta a mostrar a lista). Ver `lib/readinessDismissal.ts`.
 */
const readinessKey = computed(() =>
    readinessDismissalKey(page.props.auth.user?.id, page.props.auth.organization?.ulid, props.dashboard.context.academic_year?.ulid),
);
const readinessDismissal = useReadinessDismissal(readinessKey);
// Quem só tem acompanhamentos (sem turmas): a lista começa recolhida e abre-se a pedido.
const readinessCollapsedByDefault = computed(() => props.readiness.accompaniment_only === true);
const readinessOpened = ref(false);
const readinessHidden = computed(() => (readinessCollapsedByDefault.value ? !readinessOpened.value : readinessDismissal.dismissed.value));
const showReadiness = computed(() => !props.readiness.is_ready && !readinessHidden.value);
// Ainda sem turma (e a viver de turmas): a lista sobe para o topo, antes dos blocos —
// a ação que funciona não pode ficar abaixo da dobra, por baixo de blocos vazios.
const readinessOnTop = computed(() => showReadiness.value && props.readiness.can_work && noClass.value && props.readiness.accompaniment_only !== true);

// A frase do topo aponta para o próximo passo REAL da lista, não para uma página fixa.
const heroNextStep = computed(() => props.readiness.items.find((item) => item.is_next && item.cta)?.cta ?? null);
const heroWaitingFor = computed(() => (heroNextStep.value ? null : (props.readiness.items.find((item) => !item.completed && !item.can_act)?.description ?? null)));
const canRestoreReadiness = computed(() => props.readiness.can_work && !props.readiness.is_ready && readinessHidden.value);

// UMA SÓ CHAMADA numa conta nova: quando o cartão «Como quer começar?» está à
// vista E leva ao mesmo passo, este não se repete no «A seguir», na frase do topo
// nem no botão da lista de preparação. Se o cartão leva a outro lado (ano em
// rascunho: a lista pede «Ativar», o cartão segue para a turma), fica tudo.
const demoPreference = useDemoEntry(computed(() => demoEntryKey(page.props.auth.user?.id, page.props.auth.organization?.ulid)));
const entryPathsShown = computed(
    () =>
        demoAvailable(page.props.demoClassEnabled, page.props.modules, page.props.higherEducation) &&
        isNewAccount(props.readiness) &&
        !demoPreference.explored.value &&
        !demoPreference.hidden.value,
);
const cardCoversStep = computed(() => {
    const step = props.readiness.items.find((item) => item.is_next && item.cta)?.cta;

    return entryPathsShown.value && step !== undefined && step !== null && startCta(props.readiness, props.firstSteps).cta?.href === step.href;
});

// «A SEGUIR» (bc-8): acrescenta-se ao Painel, sem substituir os três cartões.
// Respeita o que o professor dispensou: um cartão fechado não volta por aqui.
const stepBlocks = computed(() => !props.readiness.can_work || (noClass.value && props.readiness.accompaniment_only !== true));
const nextStepOfYear = computed<NextUpStep | null>(() => {
    const item = props.readiness.items.find((candidate) => candidate.is_next && candidate.cta);

    return item?.cta ? { id: item.id, name: item.name, description: item.description, cta: item.cta } : null;
});
const pendingStep = computed<NextUpStep | null>(() => {
    if (cardCoversStep.value || higherEntryShown.value) {
        return null;
    }

    if (!props.readiness.can_work) {
        return nextStepOfYear.value;
    }

    const first = showFirstSteps.value ? firstStepItems.value.find((item) => !item.completed && item.cta) : undefined;

    if (first?.cta) {
        return { id: first.id, name: first.name, description: first.description, cta: first.cta };
    }

    return props.readiness.is_ready || readinessHidden.value ? null : nextStepOfYear.value;
});
const nextUp = computed(() => buildNextUp({ data: data.value, queue: queue.value, step: pendingStep.value, stepBlocks: stepBlocks.value }));
// O mesmo passo não pode ter dois botões principais nem duas frases no topo.
const stepInNextUp = computed(() => nextUp.value !== null && nextStepOfYear.value !== null && nextUp.value.main.href === nextStepOfYear.value.cta.href);
const hero = ref<InstanceType<typeof DashboardHero> | null>(null);

function dismissReadiness(): void {
    if (readinessCollapsedByDefault.value) {
        readinessOpened.value = false;

        return;
    }

    readinessDismissal.dismiss();
}

function restoreReadiness(): void {
    if (readinessCollapsedByDefault.value) {
        readinessOpened.value = true;

        return;
    }

    readinessDismissal.restore();
}
</script>

<template>
    <Head title="Painel do Professor" />

    <div class="flex flex-col gap-7 p-4 sm:p-6 lg:px-8">
        <ReservedContentNote />

        <!-- Quem tem o Ensino Superior e ainda não tem turmas da escola: as unidades curriculares ficam lá. -->
        <HigherEducationEntryCard v-if="higherEducationEntry" :entry="higherEducationEntry" />

        <!-- Quem leciona no superior e ainda não o ativou (só com a disponibilização ligada). -->
        <HigherActivationCard />

        <DashboardHero
            ref="hero"
            :teacher-name="teacherName"
            :data="data"
            v-model:names-revealed="namesRevealed"
            :queue="queue"
            :can-open-assessments="canOpenAssessments && !higherEntryShown"
            :can-open-records="canOpenRecords && !higherEntryShown"
            :next-step="stepInNextUp || cardCoversStep || higherEntryShown ? null : heroNextStep"
            :waiting-for="higherEntryShown ? null : heroWaitingFor"
            :new-accompaniment="readiness.new_accompaniment ?? null"
        >
            <template v-if="nextUp" #next>
                <NextUp :next="nextUp" @show-pending="hero?.showPending()" />
            </template>
        </DashboardHero>

        <!-- O fim do período experimental Pro (7, 3 e 1 dia antes, e o fim): depois da saudação e do
             dia, para o trabalho vir primeiro; dispensável, nunca um modal. -->
        <TrialNoticeCard v-if="trialNotice" :notice="trialNotice" />

        <!-- A ligação à «Visão geral» do Acompanhamento: uma linha, só com o módulo e só para quem acompanha. -->
        <AccompanimentGlance :glance="data.accompaniment" />

        <!-- Os três percursos de entrada: só numa conta nova, nunca um modal. -->
        <!-- «Lápis»: acolhimento de uma conta nova. Sem o interruptor, não desenha nada. -->
        <LapisMoment v-if="noClass && lapisProps?.newAccount" title="Boas-vindas ao Lapispro" class="mx-auto w-full max-w-3xl">
            A preparação do ano faz-se por passos, ao seu ritmo.
        </LapisMoment>
        <EntryPaths :readiness="readiness" :first-steps="firstSteps" />

        <!-- "Primeiros passos" (A1a) — a separate, dismissible adoption
             checklist. Never a modal, never blocks navigation, and shown
             independently of the readiness checklist below. -->
        <div v-if="showFirstSteps" class="mx-auto w-full max-w-3xl rounded-xl border border-border p-4 sm:p-5">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">Primeiros passos</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Continue quando quiser — nada aqui bloqueia o resto da aplicação.</p>
                    <!-- Quem vive dos acompanhamentos: estes passos são de turmas e só servem a quem as for lecionar. -->
                    <p v-if="readiness.accompaniment_only" class="mt-1 text-sm text-muted-foreground" data-testid="first-steps-optional">
                        Só se for lecionar turmas: para acompanhar alunos não precisa de nenhum destes passos.
                    </p>
                    <Link :href="gettingStartedHref" class="mt-1 inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline sm:min-h-9" data-test="getting-started-link">
                        Como começar
                    </Link>
                </div>
                <Button variant="ghost" size="icon" class="size-11 shrink-0 sm:size-9" aria-label="Dispensar primeiros passos" @click="dismissFirstSteps">
                    <X class="size-4" aria-hidden="true" />
                </Button>
            </div>

            <ul class="mt-4 space-y-2" aria-label="Primeiros passos">
                <li v-for="item in firstStepItems" :key="item.id" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <CheckCircle2 v-if="item.completed" class="size-5 shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                        <Circle v-else class="size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                        <div class="min-w-0">
                            <p class="text-sm font-medium">{{ item.name }}</p>
                            <p class="text-xs text-muted-foreground">{{ item.description }}</p>
                        </div>
                        <span class="sr-only">{{ item.completed ? 'Concluído' : 'Por fazer' }}</span>
                    </div>

                    <Link v-if="item.cta" :href="item.cta.href" class="inline-flex min-h-11 shrink-0 items-center text-sm font-medium text-primary hover:underline sm:min-h-0">
                        {{ item.cta.label }}
                    </Link>
                </li>
            </ul>
        </div>

        <!-- A prontidão é GUIA, nunca porta (decisão 9.8): sem ano letivo é a
             única coisa que o painel tem para dizer; com ano letivo, os blocos
             trabalham e a lista fica por baixo. -->
        <ReadinessChecklist
            v-if="!readiness.is_ready && !readiness.can_work"
            :items="readiness.items"
            :quiet-next="stepInNextUp || higherEntryShown"
            :also-school="higherEntryShown"
            :hide-next-action="cardCoversStep"
            :can-work="false"
            :collapse-assess="noClass"
            :show-getting-started-link="!showFirstSteps"
            :getting-started-href="gettingStartedHref"
        />

        <!-- Com ano letivo mas sem turma: a mesma lista, no topo e dispensável, com os
             passos «Para avaliar» recolhidos. -->
        <ReadinessChecklist
            v-if="readinessOnTop"
            :items="readiness.items"
            :quiet-next="stepInNextUp || higherEntryShown"
            :also-school="higherEntryShown"
            :hide-next-action="cardCoversStep"
            :can-work="true"
            dismissible
            collapse-assess
            :prepare-year="readiness.prepare_year ?? null"
            :show-getting-started-link="!showFirstSteps"
            :getting-started-href="gettingStartedHref"
            @dismiss="dismissReadiness"
        />

        <template v-if="readiness.can_work">
            <!-- HOJE — a régua do dia (Pro, com horário) ou, na Base, o lugar é da
                 régua do período com os acontecimentos de hoje: nada fica vazio. -->
            <DayRuler v-if="data.day.available" :day="data.day" :now="data.context.now" :lessons-href="hasLessons ? data.week.href : (data.accompaniment?.href ?? data.week.href)" :link-label="hasLessons ? undefined : 'Abrir Educação Especial e Inclusão'" />
            <PeriodRuler
                v-else-if="data.period"
                :ruler="data.period"
                :today="today"
                prominent
                :today-events="todayEvents"
                :upcoming="data.upcoming"
                :summary="periodSummary"
            />

            <!-- OS BLOCOS, pela ordem do professor. Grelha por linhas (sem `dense`): a
                 ordem do DOM é a ordem visual e a do teclado. Os largos ocupam a
                 linha; os meios emparelham e, sem par, passam a largos — nunca
                 metade de linha vazia. Abaixo de 56 rem, uma coluna. -->
            <div class="@container" data-testid="dashboard-blocks">
                <div class="grid grid-cols-1 gap-7 @min-[56rem]:grid-cols-2 @min-[56rem]:items-start">
                    <div v-for="block in layout.blocks.value" :key="block.id" class="min-w-0" :class="block.span === 'wide' ? '@min-[56rem]:col-span-2' : ''" :data-block="block.id">
                        <WeekAgenda v-if="block.id === 'week'" :week="data.week" :upcoming="data.upcoming" :today="today" :has-lessons-module="hasLessons" />

                        <div v-else-if="block.id === 'done'" class="flex flex-col gap-7">
                            <DoneToday :items="data.done" />

                            <!-- O FECHO — a frase-assinatura, só quando é verdade. -->
                            <p v-if="done" class="border-t-2 border-emerald-700/60 pt-3 text-base font-medium text-foreground dark:border-emerald-400/50" data-testid="closing-line">Tudo guardado — já pode fechar.</p>
                        </div>

                        <PeriodRuler v-else-if="block.id === 'period' && data.period" :ruler="data.period" :today="today" :summary="periodSummary" :wide="block.span === 'wide'" />

                        <PedagogicalAttention v-else-if="block.id === 'attention' && data.attention" :attention="data.attention" />

                        <ClassCards v-else-if="block.id === 'classes'" :classes="data.classes" :today="today" :has-lessons-module="hasLessons" :modules="data.context.modules" />
                    </div>
                </div>
            </div>

            <ReadinessChecklist
                v-if="showReadiness && !readinessOnTop"
                :items="readiness.items"
                :quiet-next="stepInNextUp || higherEntryShown"
            :also-school="higherEntryShown"
                :can-work="true"
                dismissible
                :accompaniment-only="readiness.accompaniment_only === true"
                :prepare-year="readiness.prepare_year ?? null"
                @dismiss="dismissReadiness"
                :show-getting-started-link="!showFirstSteps"
                :getting-started-href="gettingStartedHref"
            />

            <!-- «Organizar painel»: diálogo; a pré-visualização é a própria página, por trás. -->
            <DashboardLayoutEditor
                :open="layout.editing.value"
                :order="layout.order.value"
                :announcement="layout.announcement.value"
                @move="layout.move"
                @save="layout.save"
                @reset="layout.reset"
                @cancel="layout.cancel"
                @closed="organiseButton?.focus()"
            />
        </template>

        <!-- «Minha atividade» é de todos os planos. A auditoria transversal
             (audit_log) é do Institucional: sem ela o link não aparece, como
             no menu, e o servidor volta a verificar. -->
        <p class="flex flex-wrap gap-x-4 text-sm text-muted-foreground">
            <Link href="/activity" class="inline-flex min-h-11 items-center hover:underline sm:min-h-9">Minha atividade</Link>
            <Link v-if="canOpenOrganizationAudit" href="/activity/organization" class="inline-flex min-h-11 items-center hover:underline sm:min-h-9">Auditoria da organização</Link>
            <Link href="/classes" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-9">Ver todas as turmas</Link>
            <DemoLink :readiness="readiness" />
            <button
                v-if="canRestoreFirstSteps"
                type="button"
                class="inline-flex min-h-11 items-center rounded-md px-1 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-9"
                data-test="restore-first-steps"
                @click="restoreFirstSteps"
            >
                Mostrar primeiros passos
            </button>
            <button
                v-if="canRestoreReadiness"
                type="button"
                class="inline-flex min-h-11 items-center rounded-md px-1 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-9"
                data-test="restore-readiness"
                @click="restoreReadiness"
            >
                Mostrar preparação do ano
            </button>
            <button
                v-if="readiness.can_work && layout.canOrganise.value"
                ref="organiseButton"
                type="button"
                class="inline-flex min-h-11 items-center gap-1.5 rounded-md px-1 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:ml-auto sm:min-h-9"
                aria-haspopup="dialog"
                data-testid="layout-open"
                @click="layout.start"
            >
                <LayoutList class="size-4" aria-hidden="true" />Organizar painel
            </button>
        </p>
    </div>
</template>
