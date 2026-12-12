<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, HandHeart, Plus } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import ScheduleChangeNotice from '@/components/timetable/ScheduleChangeNotice.vue';
import TimetableActivityDialog from '@/components/timetable/TimetableActivityDialog.vue';
import TimetableBlock from '@/components/timetable/TimetableBlock.vue';
import type {
    SupportCandidates,
    TimetableActivity,
    TimetableClassOption,
} from '@/components/timetable/types';
import { WEEKDAYS } from '@/components/timetable/types';
import { Button } from '@/components/ui/button';
import { capitalizeFirst } from '@/lib/text';

/**
 * «Acompanhamento → Horários e apoios» (E13, incremento D; EE08): os apoios do
 * professor — as suas «outras atividades» do tipo apoio a alunos —, com
 * modalidade, local e os alunos que neles participam (com datas de entrada e de
 * saída). Não é um horário paralelo: são as mesmas atividades do Horário, com as
 * mesmas regras, vistas daqui para quem tem o Acompanhamento sem as aulas.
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
    area: { organization: boolean };
};

const props = defineProps<Props>();

const KINDS = [{ value: 'student_support', label: 'Apoio a alunos' }];

const dialogOpen = ref(false);
const editing = ref<TimetableActivity | null>(null);
const prefill = ref<{ student: { ulid: string; identification: string }; modality: string | null; starts_on: string } | null>(null);

function add(): void {
    editing.value = null;
    prefill.value = null;
    dialogOpen.value = true;
}

function edit(activity: TimetableActivity): void {
    editing.value = activity;
    prefill.value = null;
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
    dialogOpen.value = true;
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
    dialogOpen.value = true;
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

    <div class="mx-auto w-full max-w-4xl space-y-2 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="Os apoios do teu horário.">
            <template #actions>
                <Button class="min-h-11" data-add-support @click="add"><Plus class="size-4" aria-hidden="true" /> Novo apoio</Button>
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
            <h2 id="supports-to-schedule" class="text-sm font-semibold">Apoios por agendar</h2>
            <p class="text-xs text-muted-foreground">
                Alunos que passaram a acompanhar numa reatribuição, com o apoio que tinham. Escolha o dia, a hora e o local no seu horário.
            </p>
            <ul class="divide-y">
                <li v-for="row in toSchedule" :key="row.ulid" class="flex flex-wrap items-center justify-between gap-2 py-2" data-testid="support-to-schedule">
                    <span class="min-w-0 text-sm">
                        <span class="font-medium">{{ row.student.identification }}</span>
                        <span class="text-muted-foreground"> · {{ row.modality_label ?? 'Apoio' }} · desde {{ dateLabel(row.since) }}</span>
                    </span>
                    <Button type="button" variant="outline" class="min-h-11" data-testid="support-schedule" @click="schedule(row)">Agendar</Button>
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
            title="Ainda não tens apoios nesta semana"
            description="Um apoio é uma atividade do teu horário com os alunos que nele participam. Cria um e as sessões aparecem no Diário."
            :icon="HandHeart"
        />

        <section v-for="entry in days" :key="entry.day" class="space-y-1" :aria-label="entry.label" data-testid="support-day">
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
            variant="support"
        />
    </div>
</template>
