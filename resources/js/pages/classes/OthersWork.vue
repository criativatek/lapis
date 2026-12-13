<script setup lang="ts">
/**
 * «Enquanto esteve ausente» (E15-5): o que OUTROS professores registaram nesta turma entre
 * duas datas, com a autoria. Vista derivada — o servidor (`ClassOthersWork`) só lê o que a
 * turma já guarda, e só o que quem lê já pode consultar nela. Nada aqui se altera: cada
 * linha leva ao sítio onde o trabalho se continua.
 */
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { shortDate, UNNAMED_TEACHER } from '@/lib/classSubstitutions';

type Act = { label: string; author_id: number };

type Work = {
    interval: { from: string; to: string };
    /** Nome de cada autor, pelo id; `null` quando a conta foi encerrada. */
    authors: Record<string, string | null>;
    lessons: { ulid: string; date: string; number: string | null; context: string | null; state: string; acts: Act[] }[] | null;
    instruments:
        | { ulid: string; title: string; type: string | null; date: string; state: string; cancelled: boolean; acts: Act[] }[]
        | null;
    classifications: { period: string; scope: string; label: string; count: number; author_id: number }[] | null;
    moments: { label: string; kind: string; date: string; acts: Act[] }[] | null;
    records: { kind: string; count: number; author_id: number }[] | null;
    measures: { title: string; state: string | null; target: string | null; date: string; acts: Act[] }[] | null;
    reports: { ulid: string; title: string; type: string; date: string; author_id: number }[] | null;
    characterisation: { class: { date: string; author_id: number }[]; students: { count: number; author_id: number }[] };
};

type Substitution = { ulid: string; name: string | null; from: string; to: string; current: boolean };

const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string | null; academic_year: string | null };
    isTitular: boolean;
    today: string;
    substitutions: Substitution[];
    selected: { substitution: string | null; from: string; to: string };
    work: Work;
}>();

const base = computed(() => `/classes/${props.schoolClass.ulid}/trabalho-de-outros`);

const FREE = 'livre';
const choice = ref<string>(props.selected.substitution ?? FREE);
const from = ref(props.selected.from);
const to = ref(props.selected.to);

function substitutionLabel(item: Substitution): string {
    const who = item.name ?? UNNAMED_TEACHER;

    return item.current
        ? `Substituição de ${who}, desde ${shortDate(item.from)} (a decorrer)`
        : `Substituição de ${who}, de ${shortDate(item.from)} a ${shortDate(item.to)}`;
}

function chooseSubstitution(): void {
    if (choice.value === FREE) {
        return;
    }

    router.get(base.value, { substituicao: choice.value }, { preserveScroll: true });
}

function showFreeInterval(): void {
    router.get(base.value, { de: from.value, ate: to.value }, { preserveScroll: true });
}

function author(id: number): string {
    return props.work.authors[String(id)] ?? UNNAMED_TEACHER;
}

/** «Sumário: Rui Teste · Estado da aula: Rui Teste». */
function actsLine(acts: Act[]): string {
    return acts.map((act) => `${act.label}: ${author(act.author_id)}`).join(' · ');
}

function count(value: number, one: string, many: string): string {
    return value === 1 ? `1 ${one}` : `${value} ${many}`;
}

const isEmpty = computed(() => {
    const work = props.work;

    return (
        (work.lessons ?? []).length === 0 &&
        (work.instruments ?? []).length === 0 &&
        (work.classifications ?? []).length === 0 &&
        (work.moments ?? []).length === 0 &&
        (work.records ?? []).length === 0 &&
        (work.measures ?? []).length === 0 &&
        (work.reports ?? []).length === 0 &&
        work.characterisation.class.length === 0 &&
        work.characterisation.students.length === 0
    );
});

const title = computed(() => (props.isTitular ? 'Enquanto esteve ausente' : 'Trabalho de outros professores'));
const classUrl = computed(() => `/classes/${props.schoolClass.ulid}`);
const rowLink = 'inline-flex min-h-11 items-center font-medium underline underline-offset-4 sm:min-h-0';
</script>

<template>
    <Head title="Trabalho de outros professores" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Button as-child variant="ghost" size="sm" class="min-h-11 sm:min-h-9">
            <Link :href="classUrl"><ArrowLeft class="size-4" /> {{ schoolClass.label }}</Link>
        </Button>

        <Heading
            :title="title"
            :description="[schoolClass.label, schoolClass.subject, schoolClass.academic_year].filter(Boolean).join(' · ')"
        />

        <p class="text-sm text-muted-foreground">
            O que outros professores registaram nesta turma de {{ shortDate(work.interval.from) }} a
            {{ shortDate(work.interval.to) }}, com a autoria. Só aparece o que já pode consultar na turma; lembretes,
            cadernos e outros registos pessoais nunca aparecem.
        </p>

        <section class="space-y-3 rounded-lg border p-4" aria-labelledby="others-work-interval" data-test="others-work-interval">
            <h2 id="others-work-interval" class="text-sm font-semibold">Intervalo</h2>
            <div v-if="substitutions.length > 0" class="space-y-1">
                <Label for="others-work-substitution">Substituição</Label>
                <select
                    id="others-work-substitution"
                    v-model="choice"
                    class="min-h-11 w-full rounded-md border border-input bg-background px-2 text-sm"
                    data-test="others-work-substitution"
                    @change="chooseSubstitution"
                >
                    <option v-for="item in substitutions" :key="item.ulid" :value="item.ulid">{{ substitutionLabel(item) }}</option>
                    <option :value="FREE">Outro intervalo</option>
                </select>
            </div>
            <form
                v-if="choice === FREE || substitutions.length === 0"
                class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end"
                data-test="others-work-free"
                @submit.prevent="showFreeInterval"
            >
                <div class="space-y-1">
                    <Label for="others-work-from">De</Label>
                    <Input id="others-work-from" v-model="from" type="date" :max="today" required class="min-h-11" />
                </div>
                <div class="space-y-1">
                    <Label for="others-work-to">A</Label>
                    <Input id="others-work-to" v-model="to" type="date" :max="today" required class="min-h-11" />
                </div>
                <Button type="submit" variant="outline" class="min-h-11">Ver</Button>
            </form>
        </section>

        <EmptyState
            v-if="isEmpty"
            title="Nada registado por outros professores neste intervalo"
            description="Quando outro professor registar aulas, avaliações, registos ou medidas nesta turma, aparecem aqui, com a autoria."
            data-test="others-work-empty"
        />

        <template v-else>
            <section v-if="work.lessons && work.lessons.length" class="space-y-2" data-test="others-work-lessons">
                <h2 class="text-base font-semibold">Aulas e sumários</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="lesson in work.lessons" :key="lesson.ulid" class="space-y-0.5 p-3 text-sm">
                        <Link :href="`/lessons/${lesson.ulid}`" :class="rowLink">
                            {{ shortDate(lesson.date) }}<template v-if="lesson.number"> · Lição n.º {{ lesson.number }}</template
                            ><template v-if="lesson.context"> · {{ lesson.context }}</template>
                        </Link>
                        <span class="text-muted-foreground"> — {{ lesson.state }}</span>
                        <p class="text-muted-foreground">{{ actsLine(lesson.acts) }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="work.instruments && work.instruments.length" class="space-y-2" data-test="others-work-instruments">
                <h2 class="text-base font-semibold">Elementos de avaliação</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="instrument in work.instruments" :key="instrument.ulid" class="space-y-0.5 p-3 text-sm">
                        <Link :href="`/instruments/${instrument.ulid}`" :class="rowLink">{{ instrument.title }}</Link>
                        <span class="text-muted-foreground">
                            — {{ [instrument.type, shortDate(instrument.date), instrument.state].filter(Boolean).join(' · ') }}</span
                        >
                        <p class="text-muted-foreground">{{ actsLine(instrument.acts) }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="work.classifications && work.classifications.length" class="space-y-2" data-test="others-work-classifications">
                <h2 class="text-base font-semibold">Classificações</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="(item, index) in work.classifications" :key="index" class="p-3 text-sm">
                        {{ item.period }} ({{ item.scope }}): {{ item.label.toLowerCase() }} {{ count(item.count, 'classificação', 'classificações') }}
                        <span class="text-muted-foreground"> — {{ author(item.author_id) }}</span>
                    </li>
                </ul>
                <Link :href="`/classes/${schoolClass.ulid}/classifications`" :class="rowLink" class="text-sm">Abrir as classificações</Link>
            </section>

            <section v-if="work.moments && work.moments.length" class="space-y-2" data-test="others-work-moments">
                <h2 class="text-base font-semibold">Momentos de avaliação</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="(moment, index) in work.moments" :key="index" class="space-y-0.5 p-3 text-sm">
                        <span class="font-medium">{{ moment.label }}</span>
                        <span class="text-muted-foreground"> — {{ moment.kind }} · {{ shortDate(moment.date) }}</span>
                        <p class="text-muted-foreground">{{ actsLine(moment.acts) }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="work.records && work.records.length" class="space-y-2" data-test="others-work-records">
                <h2 class="text-base font-semibold">Registos</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="(item, index) in work.records" :key="index" class="p-3 text-sm">
                        {{ item.kind }}: {{ count(item.count, 'registo', 'registos') }}
                        <span class="text-muted-foreground"> — {{ author(item.author_id) }}</span>
                    </li>
                </ul>
                <Link :href="`/classes/${schoolClass.ulid}/records`" :class="rowLink" class="text-sm">Abrir os registos</Link>
            </section>

            <section v-if="work.measures && work.measures.length" class="space-y-2" data-test="others-work-measures">
                <h2 class="text-base font-semibold">Estratégias e medidas</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="(measure, index) in work.measures" :key="index" class="space-y-0.5 p-3 text-sm">
                        <span class="font-medium">{{ measure.title }}</span>
                        <span class="text-muted-foreground"> — {{ [measure.target, measure.state].filter(Boolean).join(' · ') }}</span>
                        <p class="text-muted-foreground">{{ actsLine(measure.acts) }}</p>
                    </li>
                </ul>
                <Link :href="`/classes/${schoolClass.ulid}/interventions`" :class="rowLink" class="text-sm">Abrir as estratégias e medidas</Link>
            </section>

            <section v-if="work.reports && work.reports.length" class="space-y-2" data-test="others-work-reports">
                <h2 class="text-base font-semibold">Relatórios finalizados</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="report in work.reports" :key="report.ulid" class="space-y-0.5 p-3 text-sm">
                        <Link :href="`/reports/${report.ulid}`" :class="rowLink">{{ report.title }}</Link>
                        <span class="text-muted-foreground"> — {{ report.type }} · finalizado a {{ shortDate(report.date) }}</span>
                        <p class="text-muted-foreground">Autor: {{ author(report.author_id) }}</p>
                    </li>
                </ul>
            </section>

            <section
                v-if="work.characterisation.class.length || work.characterisation.students.length"
                class="space-y-2"
                data-test="others-work-characterisation"
            >
                <h2 class="text-base font-semibold">Caracterização</h2>
                <ul class="divide-y rounded-lg border">
                    <li v-for="item in work.characterisation.class" :key="`class-${item.author_id}`" class="p-3 text-sm">
                        Caracterização da turma alterada a {{ shortDate(item.date) }}
                        <span class="text-muted-foreground"> — {{ author(item.author_id) }}</span>
                    </li>
                    <li v-for="item in work.characterisation.students" :key="`students-${item.author_id}`" class="p-3 text-sm">
                        Caracterização de {{ count(item.count, 'aluno', 'alunos') }} alterada
                        <span class="text-muted-foreground"> — {{ author(item.author_id) }}</span>
                    </li>
                </ul>
                <Link :href="`/classes/${schoolClass.ulid}/characterisation`" :class="rowLink" class="text-sm">Abrir a caracterização</Link>
            </section>
        </template>
    </div>
</template>
