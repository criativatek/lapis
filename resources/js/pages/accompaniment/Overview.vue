<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { BookOpenText, CalendarDays, HandHeart, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import SynthesisPrepareForm from '@/components/accompaniment/SynthesisPrepareForm.vue';
import SupportSessionCard from '@/components/activity-sessions/SupportSessionCard.vue';
import SupportSessionDialog from '@/components/activity-sessions/SupportSessionDialog.vue';
import PendingList from '@/components/dashboard/PendingList.vue';
import SectionHeading from '@/components/dashboard/SectionHeading.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { activitySessionDateLabel, quickDoneSupport } from '@/lib/activitySessions';
import type { SupportOption, SupportSessionItem } from '@/lib/activitySessions';
import type { PendingRow, UpcomingItem } from '@/lib/dashboard';
import type { DiaryTagLibrary } from '@/lib/diaryTags';
import type { SynthesisPreset, SynthesisStudentOption } from '@/lib/syntheses';
import { capitalizeFirst } from '@/lib/text';

/**
 * «Acompanhamento → Visão geral» (E13, incremento E; EE02, EE18): a porta da
 * área. O dia dos apoios, o que ficou por registar, as próximas sessões, as
 * medidas a rever e os prazos — tudo lido pelo servidor no pedido, e só do que é
 * do próprio utilizador.
 *
 * SEM RANKINGS NEM PONTUAÇÕES: nenhuma secção ordena por volume nem compara
 * alunos, e nada aqui conta registos como mérito. As secções vazias que não
 * pedem nada (por registar, medidas, prazos) nem aparecem.
 *
 * Mobile primeiro: uma coluna, alvos de 44 px, e «Realizada — todos presentes»
 * ao alcance do polegar, sem rolagem horizontal. O título da página é genérico:
 * nenhum nome de aluno vai para o título.
 */
export type AccompaniedRow = {
    ulid: string;
    student_ulid: string;
    identification: string;
    responsibility_label: string;
    ends_on: string | null;
    href: string;
};

export type OverviewSession = SupportSessionItem & { state: 'upcoming' | 'current' | 'pending' | 'done' };

export type MeasureToReview = {
    ulid: string;
    student_ulid: string;
    identification: string;
    designation: string;
    class_label: string;
    due_on: string | null;
    reason: 'review_due' | 'validity_ended';
    actionable: boolean;
    href: string | null;
};

export type Props = {
    hasWork: boolean;
    todayDate: string;
    management: { current: number; ending_soon: number; href: string } | null;
    accompanied: AccompaniedRow[];
    todaySupports: OverviewSession[];
    pendingSupports: OverviewSession[];
    upcomingSupports: OverviewSession[];
    measuresToReview: MeasureToReview[];
    /** Objetivos «Por rever» de acompanhamentos terminados (§10.19): só o número, por aluno. */
    goalsToReview?: { student_ulid: string; identification: string; count: number; href: string }[];
    deadlines: {
        ending: { ulid: string; student_ulid: string; identification: string; ends_on: string; days_left: number; href: string }[];
        withoutSupport: { ulid: string; student_ulid: string; identification: string; href: string }[];
        /** Apoios por agendar (reatribuição, §10.19): o aluno passou com um apoio que ainda não tem horário. */
        toSchedule?: { ulid: string; student_ulid: string; identification: string; modality_label: string | null; since: string; href: string }[];
        events: UpcomingItem[];
        /** Objetivos «em curso» com o prazo nos próximos 30 dias ou já passado (EE10). */
        goals?: { ulid: string; student_ulid: string; identification: string; description: string | null; due_on: string; days_left: number; href: string }[];
    };
    reasons: SupportOption[];
    /** As etiquetas do diário de quem regista (decisão 4). */
    diaryTags?: DiaryTagLibrary | null;
    canCreate: boolean;
    /** «Consultar medidas e adaptações»: a consulta do referencial, sem aluno nem registo. */
    measuresReferenceHref?: string;
    area: { organization: boolean };
    /** «Preparar síntese» (E13, decisão 1): os alunos que acompanha hoje e os atalhos de intervalo. */
    synthesisStudents?: SynthesisStudentOption[];
    synthesisPresets?: SynthesisPreset[];
    /** «Alunos acompanhados → Terminados», quando o próprio tem acompanhamentos terminados. */
    endedHref?: string | null;
    /**
     * Prazos dos pedidos de colaboração (§10.23): SÓ CONTAGENS, calculadas no servidor — os
     * compromissos de quem lê com o prazo a chegar (7 dias) ou ultrapassado, e os pedidos seus,
     * ainda abertos, com o prazo ultrapassado. Nunca alunos nem texto; não há lembretes.
     */
    requestDeadlines?: { commitments: number; overdue_sent: number; commitments_href: string; sent_href: string } | null;
};

const props = defineProps<Props>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));

const opened = ref<SupportSessionItem | null>(null);
const dialogOpen = ref(false);

function open(session: SupportSessionItem): void {
    opened.value = session;
    dialogOpen.value = true;
}

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

const STATE_CAPTIONS: Partial<Record<OverviewSession['state'], string>> = {
    current: 'A decorrer agora',
    upcoming: 'Mais tarde',
};

const upcomingRows = computed<PendingRow[]>(() =>
    props.upcomingSupports.map((session) => ({
        key: `upcoming-${session.key}`,
        kind: 'support',
        title: session.title,
        detail: [
            `${capitalizeFirst(activitySessionDateLabel(session.occurs_on))} · ${session.start_time}–${session.end_time}`,
            session.modality_label,
            session.participants.map((participant) => participant.identification).join(', '),
        ]
            .filter((part) => part !== null && part !== '')
            .join(' · '),
        action: 'Ver',
        href: `/acompanhamento/diario?week=${session.occurs_on}`,
        class: null,
    })),
);

const measureRows = computed<PendingRow[]>(() =>
    props.measuresToReview.map((measure) => ({
        key: `measure-${measure.ulid}`,
        kind: 'measure',
        title: `${measure.identification} — ${measure.designation}`,
        detail: [
            measure.due_on === null ? null : measure.reason === 'review_due' ? `Revisão marcada para ${date(measure.due_on)}` : `Vigência terminada a ${date(measure.due_on)}`,
            measure.class_label,
        ]
            .filter((part) => part !== null)
            .join(' · '),
        // Só se oferece rever a quem leciona a turma da medida; os outros leem
        // a informação e mais nada — rever é da turma.
        action: measure.actionable ? 'Rever' : 'a rever pela turma',
        href: measure.actionable ? measure.href : null,
        class: null,
    })),
);

const goalReviewRows = computed<PendingRow[]>(() =>
    (props.goalsToReview ?? []).map((row) => ({
        key: `goals-to-review-${row.student_ulid}`,
        kind: 'deadline',
        title: row.identification,
        detail:
            row.count === 1
                ? '1 objetivo em curso de um acompanhamento anterior, por rever'
                : `${row.count} objetivos em curso de acompanhamentos anteriores, por rever`,
        action: 'Rever',
        href: row.href,
        class: null,
    })),
);

const requestDeadlineRows = computed<PendingRow[]>(() => {
    const counts = props.requestDeadlines;

    if (!counts) {
        return [];
    }

    return [
        ...(counts.commitments > 0
            ? [
                  {
                      key: 'request-commitments',
                      kind: 'deadline',
                      title: 'Pedidos de colaboração',
                      detail:
                          counts.commitments === 1
                              ? '1 compromisso seu com o prazo a chegar ou ultrapassado'
                              : `${counts.commitments} compromissos seus com o prazo a chegar ou ultrapassado`,
                      action: 'Ver pedidos',
                      href: counts.commitments_href,
                      class: null,
                  } satisfies PendingRow,
              ]
            : []),
        ...(counts.overdue_sent > 0
            ? [
                  {
                      key: 'request-overdue-sent',
                      kind: 'deadline',
                      title: 'Pedidos de colaboração',
                      detail: counts.overdue_sent === 1 ? '1 pedido seu, ainda aberto, com o prazo ultrapassado' : `${counts.overdue_sent} pedidos seus, ainda abertos, com o prazo ultrapassado`,
                      action: 'Ver pedidos',
                      href: counts.sent_href,
                      class: null,
                  } satisfies PendingRow,
              ]
            : []),
    ];
});

const deadlineRows = computed<PendingRow[]>(() => [
    ...requestDeadlineRows.value,
    ...props.deadlines.ending.map((row): PendingRow => ({
        key: `ending-${row.ulid}`,
        kind: 'deadline',
        title: row.identification,
        detail: `Termina a ${date(row.ends_on)}${row.days_left === 0 ? ' (hoje)' : row.days_left === 1 ? ' (amanhã)' : ` (em ${row.days_left} dias)`}`,
        action: 'Abrir',
        href: row.href,
        class: null,
    })),
    ...props.deadlines.withoutSupport.map((row): PendingRow => ({
        key: `without-support-${row.ulid}`,
        kind: 'deadline',
        title: row.identification,
        detail: 'Ainda sem apoio marcado no horário',
        action: 'Marcar apoio',
        href: row.href,
        class: null,
    })),
    ...(props.deadlines.toSchedule ?? []).map((row): PendingRow => ({
        key: `to-schedule-${row.ulid}`,
        kind: 'deadline',
        title: row.identification,
        detail: `${row.modality_label ?? 'Apoio'} por agendar, desde ${date(row.since)}`,
        action: 'Agendar',
        href: row.href,
        class: null,
    })),
    ...(props.deadlines.goals ?? []).map((row): PendingRow => ({
        key: `goal-${row.ulid}`,
        kind: 'deadline',
        title: `${row.identification} — ${row.description ?? 'Objetivo'}`,
        detail: row.days_left < 0
            ? `Prazo do objetivo passou a ${date(row.due_on)}`
            : `Prazo do objetivo a ${date(row.due_on)}${row.days_left === 0 ? ' (hoje)' : row.days_left === 1 ? ' (amanhã)' : ` (em ${row.days_left} dias)`}`,
        action: 'Abrir objetivo',
        href: row.href,
        class: null,
    })),
    ...props.deadlines.events.map((event, index): PendingRow => ({
        key: `event-${index}-${event.date}-${event.title}`,
        kind: 'event',
        title: event.title,
        detail: `${capitalizeFirst(activitySessionDateLabel(event.date))} · ${event.subtitle}`,
        action: 'Calendário',
        href: event.href,
        class: null,
    })),
]);

const hasDeadlines = computed(() => deadlineRows.value.length > 0);
const onlyManages = computed(() => !props.hasWork && props.management !== null);
</script>

<template>
    <!-- Título genérico: nenhum nome de aluno vai para o título da página. -->
    <Head title="Educação Especial e Inclusão" />

    <div class="mx-auto w-full max-w-4xl space-y-2 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="O seu dia, o que ficou por registar e o que se aproxima.">
            <template v-if="canCreate" #actions>
                <Button as-child class="min-h-11">
                    <Link href="/acompanhamento/novo"><Plus class="size-4" aria-hidden="true" /> Novo acompanhamento</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="overview" :area="area" />

        <!-- Os dois acessos do topo: a consulta do referencial (sem aluno, nada fica registado) e, logo a seguir, o horário,
             o ponto de partida do dia — os apoios, e para consulta as aulas e as outras atividades. -->
        <div class="mb-4 grid gap-2 sm:grid-cols-2" data-testid="overview-quick-access">
            <Link
                v-if="measuresReferenceHref"
                :href="measuresReferenceHref"
                class="flex min-h-11 items-center gap-3 rounded-xl border border-primary/30 bg-primary/5 p-3 hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                data-testid="overview-measures-reference"
            >
                <BookOpenText class="size-5 shrink-0 text-primary" aria-hidden="true" />
                <span class="min-w-0">
                    <span class="block text-sm font-semibold">Consultar medidas e adaptações</span>
                    <span class="block text-xs text-muted-foreground">Ler o que o referencial prevê, sem escolher aluno. Nada fica registado.</span>
                </span>
            </Link>
            <Link
                href="/acompanhamento/horarios"
                class="flex min-h-11 items-center gap-3 rounded-xl border border-primary/30 bg-primary/5 p-3 hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                data-testid="overview-schedule"
            >
                <CalendarDays class="size-5 shrink-0 text-primary" aria-hidden="true" />
                <span class="min-w-0">
                    <span class="block text-sm font-semibold">O meu horário</span>
                    <span class="block text-xs text-muted-foreground">Os apoios da semana e, para consulta, as aulas e as outras atividades.</span>
                </span>
            </Link>
        </div>

        <!-- Quem gere as atribuições vê só o que gere: números e a ligação, nunca o conteúdo. -->
        <section v-if="management" class="space-y-2 rounded-xl border border-border p-3" aria-labelledby="overview-management" data-testid="overview-management">
            <h2 id="overview-management" class="text-sm font-semibold">O que gere na organização</h2>
            <p class="text-sm text-muted-foreground">
                {{ management.current === 1 ? '1 acompanhamento em curso' : `${management.current} acompanhamentos em curso` }}
                <template v-if="management.ending_soon > 0">
                    · {{ management.ending_soon === 1 ? '1 termina' : `${management.ending_soon} terminam` }} nos próximos 30 dias
                </template>
            </p>
            <Button as-child variant="outline" class="min-h-11">
                <Link :href="management.href">Acompanhamentos da organização</Link>
            </Button>
            <p v-if="onlyManages" class="text-sm text-muted-foreground" data-testid="overview-only-manages">
                Não acompanha nenhum aluno: aqui vê apenas o que gere. O conteúdo dos acompanhamentos é de quem os faz.
            </p>
        </section>

        <EmptyState
            v-if="!hasWork && !management"
            title="Ainda não acompanha nenhum aluno."
            :description="canCreate ? 'Crie um acompanhamento para ver aqui o seu dia, os apoios e as pendências.' : 'Numa instituição, os acompanhamentos são atribuídos pelo responsável da organização.'"
            :icon="HandHeart"
        >
            <template v-if="canCreate || endedHref" #action>
                <div class="flex flex-wrap justify-center gap-2">
                    <Button v-if="canCreate" as-child class="min-h-11"><Link href="/acompanhamento/novo">Novo acompanhamento</Link></Button>
                    <Button v-if="endedHref" as-child variant="outline" class="min-h-11">
                        <Link :href="endedHref" data-testid="overview-ended-link">Acompanhamentos terminados</Link>
                    </Button>
                </div>
            </template>
        </EmptyState>

        <!-- Quem pede a partir de uma turma pode não acompanhar ninguém: os prazos dos seus pedidos aparecem na mesma. -->
        <section v-if="!hasWork && requestDeadlineRows.length > 0" class="space-y-2 pt-4" aria-labelledby="overview-request-deadlines" data-testid="overview-request-deadlines">
            <SectionHeading id="overview-request-deadlines" title="Prazos e pendências" />
            <PendingList :items="requestDeadlineRows" touch />
        </section>

        <template v-if="hasWork">
            <section class="space-y-2" aria-labelledby="overview-accompanied" data-testid="overview-accompanied">
                <SectionHeading id="overview-accompanied" title="Alunos acompanhados">
                    <template #aside>
                        <Link href="/acompanhamento/alunos" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline">Ver a lista</Link>
                    </template>
                </SectionHeading>
                <p v-if="accompanied.length === 0" class="text-sm text-muted-foreground">Não tem acompanhamentos em curso.</p>
                <ul v-else class="divide-y divide-border">
                    <li v-for="row in accompanied" :key="row.ulid">
                        <Link :href="row.href" class="flex min-h-11 flex-wrap items-center justify-between gap-x-3 py-2 hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" data-testid="overview-student">
                            <span class="text-sm font-semibold wrap-anywhere">{{ row.identification }}</span>
                            <span class="text-xs text-muted-foreground">{{ row.responsibility_label }}</span>
                        </Link>
                    </li>
                </ul>
                <SynthesisPrepareForm
                    v-if="synthesisPresets && synthesisStudents && synthesisStudents.length > 0"
                    :presets="synthesisPresets"
                    :students="synthesisStudents"
                />
            </section>

            <section class="space-y-2 pt-4" aria-labelledby="overview-today" data-testid="overview-today">
                <SectionHeading id="overview-today" title="Apoios de hoje" />
                <p v-if="todaySupports.length === 0" class="text-sm text-muted-foreground">Não há mais apoios previstos para hoje.</p>
                <div v-for="session in todaySupports" :key="session.key" class="space-y-1">
                    <p v-if="STATE_CAPTIONS[session.state]" class="text-xs font-medium text-muted-foreground" data-testid="overview-state">{{ STATE_CAPTIONS[session.state] }}</p>
                    <SupportSessionCard :session="session" :read-only="impersonating" @open="open(session)" @quick="quickDoneSupport(session)" />
                </div>
            </section>

            <section v-if="pendingSupports.length > 0" class="space-y-2 pt-4" aria-labelledby="overview-pending" data-testid="overview-pending">
                <SectionHeading id="overview-pending" title="Intervenções por registar" accent />
                <SupportSessionCard
                    v-for="session in pendingSupports"
                    :key="session.key"
                    :session="session"
                    show-date
                    :read-only="impersonating"
                    @open="open(session)"
                    @quick="quickDoneSupport(session)"
                />
            </section>

            <section class="space-y-2 pt-4" aria-labelledby="overview-upcoming" data-testid="overview-upcoming">
                <SectionHeading id="overview-upcoming" title="Próximas sessões" />
                <p v-if="upcomingRows.length === 0" class="text-sm text-muted-foreground">Sem sessões previstas nos próximos 7 dias.</p>
                <PendingList v-else :items="upcomingRows" touch />
            </section>

            <section v-if="measureRows.length > 0" class="space-y-2 pt-4" aria-labelledby="overview-measures" data-testid="overview-measures">
                <SectionHeading id="overview-measures" title="Medidas a rever" />
                <PendingList :items="measureRows" touch />
            </section>

            <section v-if="goalReviewRows.length > 0" class="space-y-2 pt-4" aria-labelledby="overview-goals-to-review" data-testid="overview-goals-to-review">
                <SectionHeading id="overview-goals-to-review" title="Objetivos por rever" />
                <PendingList :items="goalReviewRows" touch />
            </section>

            <section v-if="hasDeadlines" class="space-y-2 pt-4" aria-labelledby="overview-deadlines" data-testid="overview-deadlines">
                <SectionHeading id="overview-deadlines" title="Prazos e pendências" />
                <PendingList :items="deadlineRows" touch />
            </section>

            <SupportSessionDialog v-model:open="dialogOpen" :session="opened" :reasons="reasons" :library="diaryTags ?? null" />
        </template>
    </div>
</template>
