<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, HandHeart, Plus } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import SessionRegistrationDialog from '@/components/activity-sessions/SessionRegistrationDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import ActivityActions from '@/components/timetable/ActivityActions.vue';
import ActivityPlaceDialog from '@/components/timetable/ActivityPlaceDialog.vue';
import PasteBar from '@/components/timetable/PasteBar.vue';
import ScheduleChangeNotice from '@/components/timetable/ScheduleChangeNotice.vue';
import TimetableActivityDialog from '@/components/timetable/TimetableActivityDialog.vue';
import TimetableBlock from '@/components/timetable/TimetableBlock.vue';
import type {
    BusyTime,
    Commitment,
    DefaultValidity,
    SupportCandidates,
    TimePrefill,
    TimetableActivity,
    TimetableClassOption,
} from '@/components/timetable/types';
import { WEEKDAYS } from '@/components/timetable/types';
import WeekEntry from '@/components/timetable/WeekEntry.vue';
import WeekEntryDialog from '@/components/timetable/WeekEntryDialog.vue';
import WeekGrid from '@/components/timetable/WeekGrid.vue';
import { Button } from '@/components/ui/button';
import { useActivityPlacement } from '@/composables/useActivityPlacement';
import type { ActivitySessionItem, SupportOption } from '@/lib/activitySessions';
import type { DiaryTagLibrary } from '@/lib/diaryTags';
import { capitalizeFirst } from '@/lib/text';
import { dateInWeek, overlaps, usualDuration } from '@/lib/weekGrid';
import type { FreeCell, GridDay } from '@/lib/weekGrid';

/**
 * «Acompanhamento → Horários e apoios» (E13, incremento D; EE08): os apoios do
 * professor — as suas «outras atividades» do tipo apoio a alunos —, com
 * modalidade, local e os alunos que neles participam (com datas de entrada e de
 * saída). Não é um horário paralelo: são as mesmas atividades do Horário, com as
 * mesmas regras, vistas daqui para quem tem o Acompanhamento sem as aulas.
 *
 * NA GRELHA (0.267.0) estão os apoios e, só para consulta, as aulas e as outras atividades do
 * próprio: assim uma hora livre está mesmo livre, e clicar nela abre o apoio com o dia e as horas.
 *
 * O diálogo é o mesmo das «outras atividades», com o mesmo pedido ao servidor; aqui muda onde
 * guarda e a APRESENTAÇÃO (`variant="support"`, contributo 2): fala de apoios e põe primeiro os
 * alunos que acompanha, tenham ou não turma com quem marca.
 *
 * `?aluno=<ulid>` (a ficha do aluno e a Visão geral, «Marcar apoio») abre o apoio novo já com
 * esse aluno escolhido — só se for um dos que acompanha hoje; a escolha continua a poder mudar,
 * e quem decide se o aluno pode participar é o servidor, ao guardar.
 */
export type SupportToSchedule = {
    ulid: string;
    student: { ulid: string; identification: string };
    modality: string | null;
    modality_label: string | null;
    since: string;
    starts_on: string;
};

export type Props = {
    activities: TimetableActivity[];
    /** O resto do horário do próprio nessa semana (aulas e outras atividades). Só se consulta. */
    commitments?: Commitment[];
    modalities: { value: string; label: string }[];
    classes: TimetableClassOption[];
    candidates: SupportCandidates;
    /**
     * APOIOS POR AGENDAR (continuidade, §10.19): alunos que passaram para si numa reatribuição.
     * Agendar abre o apoio novo com o aluno e a modalidade; o dia, a hora e o local escolhe-os quem agenda.
     */
    toSchedule?: SupportToSchedule[];
    week: { start: string; end: string; is_current: boolean };
    today: string;
    /** A vigência que um apoio NOVO propõe (0.276.0): o ano letivo do contexto. */
    defaultValidity?: DefaultValidity | null;
    area: { organization: boolean };
    /** Só vêm quando a semana tem um apoio com participantes: alimentam o registo da sessão. */
    supportReasons?: SupportOption[];
    supportDiaryTags?: DiaryTagLibrary | null;
};

const props = withDefaults(defineProps<Props>(), { supportReasons: () => [], supportDiaryTags: null });

const KINDS = [{ value: 'student_support', label: 'Apoio a alunos' }];

const dialogOpen = ref(false);
const time = ref<TimePrefill | null>(null);
const editing = ref<TimetableActivity | null>(null);
/** «Duplicar…» (0.276.0): o apoio cuja configuração preenche o formulário novo. */
const duplicating = ref<TimetableActivity | null>(null);
const placeDialogOpen = ref(false);
const placeMode = ref<'move' | 'copy'>('move');
const placing = ref<TimetableActivity | null>(null);
const prefill = ref<{ student: { ulid: string; identification: string }; modality: string | null; starts_on: string } | null>(null);

function add(cell?: FreeCell): void {
    if (cell && placement.clipboard.value !== null) {
        placement.pasteAt(cell);

        return;
    }

    duplicating.value = null;
    editing.value = null;
    prefill.value = null;
    time.value = cell ? { day_of_week: cell.weekday, starts_at: cell.startsAt, ends_at: cell.endsAt } : null;
    dialogOpen.value = true;
}

const sessionDialogOpen = ref(false);
const openedSession = ref<ActivitySessionItem | null>(null);

function openSession(session: ActivitySessionItem): void {
    openedSession.value = session;
    sessionDialogOpen.value = true;
}

/** O bloco da sessão aberta, se ainda estiver neste horário (só os apoios se editam daqui). */
const openedSessionActivity = computed(() => props.activities.find((activity) => activity.ulid === openedSession.value?.activity_ulid) ?? null);

function editScheduleOfOpenedSession(): void {
    const activity = openedSessionActivity.value;

    if (activity === null) {
        return;
    }

    sessionDialogOpen.value = false;
    edit(activity);
}

/** Clicar num apoio abre o registo da sessão dessa data; sem ocorrência (fora da vigência), o bloco. */
function selectSupport(activity: TimetableActivity): void {
    if (activity.occurrence) {
        openSession(activity.occurrence);

        return;
    }

    edit(activity);
}

/** Clicar numa atividade abre o registo da sessão dessa data; sem ocorrência, só se consulta. */
function selectCommitment(entry: Commitment, day: GridDay<Entry>): void {
    if (entry.kind === 'activity' && entry.occurrence) {
        openSession(entry.occurrence);

        return;
    }

    consulted.value = { entry, day };
}

function edit(activity: TimetableActivity): void {
    duplicating.value = null;
    editing.value = activity;
    prefill.value = null;
    time.value = null;
    dialogOpen.value = true;
}

/** «Marcar apoio» a partir da ficha do aluno ou da Visão geral: o apoio novo, com o aluno já escolhido. */
function addFor(studentUlid: string): void {
    const student = props.candidates.accompanied.find((candidate) => candidate.ulid === studentUlid);

    if (student === undefined) {
        return;
    }

    editing.value = null;
    prefill.value = { student, modality: null, starts_on: props.today };
    time.value = null;
    dialogOpen.value = true;
}

function duplicate(activity: TimetableActivity): void {
    duplicating.value = activity;
    editing.value = null;
    prefill.value = null;
    time.value = null;
    dialogOpen.value = true;
}

function openPlace(activity: TimetableActivity, mode: 'move' | 'copy'): void {
    placing.value = activity;
    placeMode.value = mode;
    placeDialogOpen.value = true;
}

const placement = useActivityPlacement({
    endpoint: '/acompanhamento/horarios/atividades',
    today: () => props.today,
    weekStart: () => props.week.start,
    find: (key) => props.activities.find((activity) => `activity-${activity.ulid}` === key),
});

const gridAction = computed(() => (placement.clipboard.value === null ? 'marcar apoio' : 'colar aqui'));

function canDragItem(item: Entry): boolean {
    return item.activity !== undefined;
}

onMounted(() => {
    const requested = new URLSearchParams(window.location.search).get('aluno');

    if (requested !== null && requested !== '') {
        addFor(requested);
        // O pedido serviu: sai do endereço, para que recarregar a página não reabra o diálogo.
        window.history.replaceState(window.history.state, '', window.location.pathname);
    }
});

/** Agendar um apoio por agendar: o diálogo de sempre, com o aluno e a modalidade já postos. */
function schedule(row: SupportToSchedule): void {
    editing.value = null;
    prefill.value = { student: row.student, modality: row.modality, starts_on: row.starts_on };
    time.value = null;
    dialogOpen.value = true;
}

// ------------------------------------------------------------------ a grelha

type Entry = { key: string; startsAt: string; endsAt: string; activity?: TimetableActivity; commitment?: Commitment };

/** O que não é apoio: os apoios já vêm em `activities`, com tudo o que se edita. */
const others = computed(() => (props.commitments ?? []).filter((entry) => entry.kind !== 'support'));

const gridDays = computed<GridDay<Entry>[]>(() =>
    WEEKDAYS.map((weekday, index) => {
        const date = dateInWeek(props.week.start, index + 1);
        const name = capitalizeFirst(weekday);

        return {
            weekday: index + 1,
            date,
            name,
            label: `${name}, ${dateLabel(date).slice(0, 5)}`,
            isToday: date === props.today,
            items: [
                ...props.activities
                    .filter((activity) => activity.day_of_week === index + 1)
                    .map((activity) => ({ key: `activity-${activity.ulid}`, startsAt: activity.starts_at, endsAt: activity.ends_at, activity })),
                ...others.value
                    .filter((entry) => entry.day_of_week === index + 1)
                    .map((entry) => ({ key: entry.key, startsAt: entry.starts_at, endsAt: entry.ends_at, commitment: entry })),
            ],
        };
    }),
);

const duration = computed(() =>
    usualDuration([...props.activities, ...others.value].map((entry) => ({ startsAt: entry.starts_at, endsAt: entry.ends_at }))),
);

const busy = computed<BusyTime[]>(() =>
    (props.commitments ?? []).map((entry) => ({
        key: entry.key,
        day_of_week: entry.day_of_week,
        starts_at: entry.starts_at,
        ends_at: entry.ends_at,
        label: entry.kind === 'lesson' ? `a sua aula ${entry.label} · ${entry.detail}` : `a sua atividade «${entry.label}»`,
        refused: entry.kind !== 'lesson',
    })),
);

const consulted = ref<{ entry: Commitment; day: GridDay<Entry> } | null>(null);
const consultedEntry = computed(() =>
    consulted.value === null
        ? null
        : {
              title: consulted.value.entry.kind === 'lesson' ? `Aula ${consulted.value.entry.label}` : consulted.value.entry.label,
              when: `${consulted.value.day.label}, ${consulted.value.entry.starts_at}–${consulted.value.entry.ends_at}`,
              detail: consulted.value.entry.detail,
              note: 'Altera-se no «Horário do Professor».',
          },
);

/** Um apoio durante uma aula sua: começa na hora dela. */
function addDuringLesson(): void {
    const current = consulted.value;

    if (current === null) {
        return;
    }

    consulted.value = null;
    add();
    time.value = { day_of_week: current.entry.day_of_week, starts_at: current.entry.starts_at, ends_at: current.entry.ends_at };
}

/** O apoio cruza-se com uma aula sua. */
function overLesson(item: Entry): boolean {
    return others.value.some(
        (entry) =>
            entry.kind === 'lesson' &&
            entry.day_of_week === item.activity?.day_of_week &&
            overlaps(item, { startsAt: entry.starts_at, endsAt: entry.ends_at }),
    );
}

/** «Apoio em grupo · Sala 12 · 2 alunos». */
function supportDetail(activity: TimetableActivity): string {
    const students = activity.participants?.length ?? 0;

    return [activity.modality_label, activity.location, students > 0 ? `${students} ${students === 1 ? 'aluno' : 'alunos'}` : null].filter(Boolean).join(' · ');
}

const days = computed(() =>
    [1, 2, 3, 4, 5, 6, 7]
        .map((day) => ({
            day,
            label: capitalizeFirst(WEEKDAYS[day - 1]),
            items: props.activities.filter((activity) => activity.day_of_week === day),
        }))
        .filter((entry) => entry.items.length > 0),
);

function weekHref(offset: number): string {
    const date = new Date(`${props.week.start}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() + offset * 7);

    return `/acompanhamento/horarios?week=${date.toISOString().slice(0, 10)}`;
}

function dateLabel(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <Head title="Horários e apoios" />

    <div class="mx-auto w-full max-w-6xl space-y-2 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="Os apoios do horário.">
            <template #actions>
                <Button class="min-h-11" data-add-support @click="add()"><Plus class="size-4" aria-hidden="true" /> Novo apoio</Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="supports" :area="area" />

        <ScheduleChangeNotice />

        <section
            v-if="(toSchedule?.length ?? 0) > 0"
            class="space-y-2 rounded-xl border border-amber-300 p-3 dark:border-amber-700"
            aria-labelledby="supports-to-schedule"
            data-testid="supports-to-schedule"
        >
            <h2 id="supports-to-schedule" class="text-sm font-semibold">Apoios por agendar ({{ toSchedule?.length }})</h2>
            <p class="text-xs text-muted-foreground">
                Alunos que passaram a acompanhar numa reatribuição, com o apoio que tinham. Escolha o dia, a hora e o local no seu horário.
            </p>
            <ul class="divide-y">
                <li v-for="row in toSchedule" :key="row.ulid" class="flex flex-wrap items-center justify-between gap-2 py-2" data-testid="support-to-schedule">
                    <span class="min-w-0 text-sm">
                        <span class="font-medium">{{ row.student.identification }}</span>
                        <span class="text-muted-foreground"> · {{ row.modality_label ?? 'Apoio' }} · desde {{ dateLabel(row.since) }}</span>
                    </span>
                    <Button type="button" variant="outline" class="min-h-11" data-testid="support-schedule" :aria-label="'Agendar apoio de ' + row.student.identification + ' · ' + (row.modality_label ?? 'Apoio')" @click="schedule(row)">Agendar</Button>
                </li>
            </ul>
        </section>

        <nav class="flex flex-wrap items-center gap-2" aria-label="Semana">
            <Button as-child variant="outline" size="sm" class="min-h-11">
                <Link :href="weekHref(-1)" preserve-scroll><ChevronLeft class="size-4" aria-hidden="true" /> Anterior</Link>
            </Button>
            <Button as-child variant="outline" size="sm" class="min-h-11">
                <Link :href="weekHref(1)" preserve-scroll>Seguinte <ChevronRight class="size-4" aria-hidden="true" /></Link>
            </Button>
            <p class="text-sm text-muted-foreground" aria-live="polite">
                Semana de {{ dateLabel(week.start) }}<span v-if="week.is_current"> · semana atual</span>
            </p>
        </nav>

        <EmptyState
            v-if="activities.length === 0"
            title="Ainda não há apoios nesta semana"
            description="Um apoio é uma atividade do horário com os alunos que nele participam. Depois de criado um apoio, as sessões aparecem no Diário."
            :icon="HandHeart"
        />

        <PasteBar v-if="placement.clipboard.value !== null" :title="placement.clipboard.value.title" @cancel="placement.cancel()" />

        <WeekGrid
            :days="gridDays"
            label="Horário semanal"
            :action="gridAction"
            can-create
            :duration="duration"
            :can-drag="canDragItem"
            @free="add"
            @drop="(cell, key) => placement.dropAt(cell, key)"
        >
            <template #item="{ item, day }">
                <WeekEntry
                    v-if="item.activity"
                    kind="support"
                    :starts-at="item.startsAt"
                    :ends-at="item.endsAt"
                    :title="item.activity.title"
                    :detail="supportDetail(item.activity)"
                    :conflict="overLesson(item) && item.activity.modality !== 'in_class_intervention'"
                    :expected="overLesson(item) && item.activity.modality === 'in_class_intervention'"
                    @select="selectSupport(item.activity)"
                />
                <WeekEntry
                    v-else-if="item.commitment"
                    :kind="item.commitment.kind"
                    :starts-at="item.startsAt"
                    :ends-at="item.endsAt"
                    :title="item.commitment.label"
                    :detail="item.commitment.detail"
                    @select="selectCommitment(item.commitment, day)"
                />
                <ActivityActions
                    v-if="item.activity"
                    class="absolute top-0.5 right-0.5 z-10"
                    :activity="item.activity"
                    @move="openPlace(item.activity, 'move')"
                    @copy-to="openPlace(item.activity, 'copy')"
                    @copy="placement.copy(item.activity)"
                    @duplicate="duplicate(item.activity)"
                />
            </template>
        </WeekGrid>

        <!-- Só na impressão: os apoios em lista, dia a dia. -->
        <section v-for="entry in days" :key="entry.day" class="hidden space-y-1 print:block" :aria-label="entry.label" data-testid="support-day">
            <h2 class="text-sm font-semibold">{{ entry.label }}</h2>
            <ul class="divide-y rounded-xl border border-border">
                <li v-for="activity in entry.items" :key="activity.ulid" data-testid="support-block">
                    <TimetableBlock :activity="activity" @select="edit(activity)" />
                    <p v-if="activity.modality_label || activity.location || (activity.participants?.length ?? 0) > 0" class="px-3 pb-3 text-xs text-muted-foreground">
                        <template v-if="activity.modality_label">{{ activity.modality_label }}</template>
                        <template v-if="activity.location"> · {{ activity.location }}</template>
                        <template v-if="(activity.participants?.length ?? 0) > 0">
                            · {{ activity.participants?.length }} {{ activity.participants?.length === 1 ? 'aluno' : 'alunos' }}
                        </template>
                    </p>
                </li>
            </ul>
        </section>

        <WeekEntryDialog :entry="consultedEntry" @close="consulted = null">
            <template #actions>
                <Button v-if="consulted?.entry.kind === 'lesson'" type="button" class="min-h-11" data-testid="support-during-lesson" @click="addDuringLesson">
                    Marcar apoio durante a aula
                </Button>
                <Button v-if="consulted?.entry.kind === 'lesson' && consulted.entry.href" as-child variant="outline" class="min-h-11">
                    <Link :href="consulted.entry.href" data-testid="open-lesson">Abrir a aula e o sumário</Link>
                </Button>
            </template>
        </WeekEntryDialog>

        <!-- Um apoio com participantes abre o registo do Diário; as outras atividades, o de sempre. -->
        <SessionRegistrationDialog
            v-model:open="sessionDialogOpen"
            :session="openedSession"
            :reasons="supportReasons"
            :library="supportDiaryTags"
            :can-edit-schedule="openedSessionActivity !== null"
            diary-link
            @edit-schedule="editScheduleOfOpenedSession"
        />

        <TimetableActivityDialog
            v-model:open="dialogOpen"
            :activity="editing"
            :kinds="KINDS"
            :classes="classes"
            :today="today"
            endpoint="/acompanhamento/horarios/atividades"
            :modalities="modalities"
            :candidates="candidates"
            :prefill="prefill"
            :time="time"
            :busy="busy"
            :default-validity="defaultValidity"
            :template="duplicating"
            variant="support"
        />
        <ActivityPlaceDialog
            v-model:open="placeDialogOpen"
            :mode="placeMode"
            :activity="placing"
            endpoint="/acompanhamento/horarios/atividades"
            :today="today"
            :from="placement.effectiveFrom()"
            :busy="busy"
        />
    </div>
</template>
