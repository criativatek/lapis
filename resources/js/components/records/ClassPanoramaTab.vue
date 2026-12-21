<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ArrowUpDown, Search } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import ClassPicker from '@/components/records/ClassPicker.vue';
import type { CaseStatus, ConsultationFilters, Panorama, PanoramaColumn, PanoramaRow, PanoramaView } from '@/lib/recordFollowup';
import { daysLabel, formatDay, indicatorFigures, indicatorHasRecords, indicatorRecordsHref, PANORAMA_COLUMNS, studentLabel, tabQuery } from '@/lib/recordFollowup';

/**
 * «Panorama da turma» — every student of the class, the five indicators side
 * by side, as soon as the class is known (no «Pesquisar»). One table, never
 * five lists. The indicator strip, «Só alunos com ocorrências» and the quick
 * search work on the rows already loaded: the server sends one class's
 * aggregated table, never the history.
 *
 * The order is the class's (n.º / nome) and nothing else: no sorting by count,
 * no ranking, no score, no total per student. An indicator only FILTERS.
 */
type ClassOption = { ulid: string; label: string; subject: string; subject_ulid: string; archived: boolean };
type PeriodOption = { ulid: string; label: string; starts_on: string; ends_on: string; is_current: boolean };
type SortKey = 'number' | 'name';

const props = defineProps<{
    panorama: Panorama | null;
    filters: ConsultationFilters;
    years: { ulid: string; label: string }[];
    options: { classes: ClassOption[]; periods: PeriodOption[] };
    context: {
        window_label: string | null;
        period_is_current: boolean;
        needs_window: boolean;
        window_problem: string | null;
        periods_notice: string | null;
        overlaps: string[];
    };
}>();

const emit = defineEmits<{
    'open-case': [classUlid: string, studentUlid: string, category: PanoramaView];
}>();

// --- O âmbito (ano, turma, período ou datas) ------------------------------------

const when = reactive({ mode: props.filters.mode, period: props.filters.period, from: props.filters.from, to: props.filters.to });

watch(
    () => props.filters,
    (filters) => {
        Object.assign(when, { mode: filters.mode, period: filters.period, from: filters.from, to: filters.to });
    },
);

const loading = ref(false);

function visit(query: Record<string, string>, full = false): void {
    loading.value = true;
    // A synchronous visit: a newer choice cancels the one still loading, so an
    // old answer never overwrites the latest class, period or dates.
    router.get('/records', query, {
        preserveScroll: true,
        preserveState: !full,
        ...(full ? {} : { only: ['panorama', 'context', 'filters', 'openCase'] }),
        onFinish: () => {
            loading.value = false;
        },
    });
}

function chooseClass(ulid: string): void {
    visit(tabQuery({ ...props.filters, class: ulid }, 'panorama'));
}

function chooseYear(event: Event): void {
    const year = (event.target as HTMLSelectElement).value;
    visit({ tab: 'panorama', year }, true);
}

function applyWindow(): void {
    visit(tabQuery({ ...props.filters, mode: when.mode, period: when.period, from: when.from, to: when.to }, 'panorama'));
}

function onPeriodChange(): void {
    if (when.mode === 'period') {
        applyWindow();
    }
}

function chooseMode(mode: 'period' | 'year' | 'range'): void {
    when.mode = mode;

    // The whole year needs nothing else: it applies at once.
    if (mode === 'year') {
        applyWindow();
    }
}

const MODES: { mode: 'period' | 'year' | 'range'; label: string }[] = [
    { mode: 'period', label: 'Período' },
    { mode: 'year', label: 'Ano letivo' },
    { mode: 'range', label: 'Intervalo' },
];

const currentClass = computed(() => props.options.classes.find((option) => option.ulid === props.filters.class) ?? null);

const periodDates = (period: PeriodOption): string => `${formatDay(period.starts_on)} a ${formatDay(period.ends_on)}`;

// --- A tabela ----------------------------------------------------------------

const sort = reactive<{ key: SortKey; direction: 'asc' | 'desc' }>({ key: 'number', direction: 'asc' });
const onlyWithOccurrences = ref(false);
const query = ref('');

function normalise(text: string): string {
    return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().trim();
}

function setSort(key: SortKey): void {
    if (sort.key === key) {
        sort.direction = sort.direction === 'asc' ? 'desc' : 'asc';

        return;
    }

    sort.key = key;
    sort.direction = 'asc';
}

// --- Os indicadores filtram, nunca ordenam ----------------------------------

const activeIndicator = ref<PanoramaColumn | null>(null);

function toggleIndicator(key: PanoramaColumn): void {
    activeIndicator.value = activeIndicator.value === key ? null : key;
}

function indicatorClickable(key: PanoramaColumn): boolean {
    const indicator = props.panorama?.indicators[key];

    return indicator !== undefined && indicator.state === 'ok' && indicator.occurrences > 0;
}

// Another class or window brings other numbers: the filter starts clean.
watch(
    () => [props.filters.class, props.filters.mode, props.filters.period, props.filters.from, props.filters.to, props.filters.year],
    () => {
        activeIndicator.value = null;
    },
);

function compareBase(left: PanoramaRow, right: PanoramaRow): number {
    return (left.number ?? Number.MAX_SAFE_INTEGER) - (right.number ?? Number.MAX_SAFE_INTEGER) || left.name.localeCompare(right.name, 'pt') || left.ulid.localeCompare(right.ulid);
}

const visibleRows = computed<PanoramaRow[]>(() => {
    const rows = props.panorama?.rows ?? [];
    const needle = normalise(query.value);
    const indicator = activeIndicator.value;
    const filtered = rows.filter(
        (row) =>
            (!onlyWithOccurrences.value || row.has_occurrences) &&
            (indicator === null || (row.counts[indicator] ?? 0) > 0) &&
            (needle === '' || normalise(row.name).includes(needle) || String(row.number ?? '') === needle),
    );
    const direction = sort.direction === 'asc' ? 1 : -1;

    return [...filtered].sort((left, right) => {
        if (sort.key === 'name') {
            return direction * (left.name.localeCompare(right.name, 'pt') || compareBase(left, right));
        }

        return direction * compareBase(left, right);
    });
});

function ariaSort(key: SortKey): 'ascending' | 'descending' | 'none' {
    return sort.key === key ? (sort.direction === 'asc' ? 'ascending' : 'descending') : 'none';
}

const indicatorLabels = Object.fromEntries(PANORAMA_COLUMNS.map((column) => [column.key, column.label])) as Record<PanoramaColumn, string>;

function cellText(row: PanoramaRow, column: PanoramaColumn): string {
    const value = row.counts[column];

    if (value !== null) {
        return String(value);
    }

    return row.missing[column] === 'not_applicable' ? 'n.a.' : '—';
}

function cellTitle(row: PanoramaRow, column: PanoramaColumn): string {
    const value = row.counts[column];

    if (value === null) {
        if (row.missing[column] === 'not_applicable') {
            return 'Não aplicável: a assiduidade das aulas não está disponível nesta conta.';
        }

        if (row.missing[column] === 'outside') {
            return 'Sem informação: o aluno não estava na turma neste período.';
        }

        return column === 'homework_not_done' ? 'Sem verificações de TPC neste período.' : 'Sem assiduidade lançada para este aluno neste período.';
    }

    if (column === 'absences') {
        return value === 0 ? 'Nenhuma falta registada nas aulas lançadas.' : `${value} ${value === 1 ? 'falta' : 'faltas'} em ${daysLabel(row.absence_days)}.`;
    }

    if (column === 'homework_not_done') {
        return `${row.homework.verified} ${row.homework.verified === 1 ? 'verificação' : 'verificações'}: ${row.homework.done} realizou, ${row.homework.partially_done} parcialmente, ${row.homework.not_done} não realizou.`;
    }

    return value === 0 ? 'Nenhuma registada.' : '';
}

function statusOf(row: PanoramaRow, column: PanoramaColumn): CaseStatus | null {
    return column === 'absences' || column === 'incidents' ? null : (row.statuses[column] ?? null);
}

function enrolmentNote(row: PanoramaRow): string | null {
    if (!row.partial) {
        return null;
    }

    if (row.left_on) {
        return `saiu a ${formatDay(row.left_on)}`;
    }

    return `entrou a ${formatDay(row.enrolled_on)}`;
}

function open(row: PanoramaRow, column: PanoramaColumn): void {
    if (props.filters.class === null) {
        return;
    }

    emit('open-case', props.filters.class, row.ulid, column);
}

const totals = computed(() => props.panorama?.totals ?? null);
const meta = computed(() => props.panorama?.meta ?? null);
const indicators = computed(() => (props.panorama ? PANORAMA_COLUMNS.map((column) => ({ column, indicator: props.panorama!.indicators[column.key] })) : []));
const withOccurrences = computed(() => (props.panorama?.rows ?? []).filter((row) => row.has_occurrences).length);
</script>

<template>
    <div class="space-y-4" data-test="panorama-tab">
        <!-- O âmbito -->
        <div class="card-soft space-y-3 rounded-2xl border border-border/70 bg-card p-4">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <label class="text-sm">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Ano letivo</span>
                    <select :value="filters.year" class="min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm" data-test="panorama-year" @change="chooseYear">
                        <option v-for="year in years" :key="year.ulid" :value="year.ulid">{{ year.label }}</option>
                    </select>
                </label>
                <label v-if="filters.class !== null" class="text-sm">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Turma e disciplina</span>
                    <select :value="filters.class" class="min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm" data-test="panorama-class" @change="chooseClass(($event.target as HTMLSelectElement).value)">
                        <option v-for="option in options.classes" :key="option.ulid" :value="option.ulid">
                            {{ option.label }} · {{ option.subject }}{{ option.archived ? ' (arquivada)' : '' }}
                        </option>
                    </select>
                </label>
                <!-- min-w-0: a fieldset never shrinks below its content by default,
                and a long period label would widen the whole grid on a phone. -->
                <fieldset class="min-w-0 text-sm sm:col-span-2" :disabled="filters.class === null">
                    <legend class="mb-1 block text-xs font-medium text-muted-foreground">Quando</legend>
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="inline-flex rounded-lg border border-border p-0.5" role="radiogroup" aria-label="Período, ano letivo ou intervalo de datas">
                            <button
                                v-for="option in MODES"
                                :key="option.mode"
                                type="button"
                                role="radio"
                                :aria-checked="when.mode === option.mode"
                                class="min-h-11 rounded-md px-3 text-sm"
                                :class="when.mode === option.mode ? 'bg-accent font-medium text-accent-foreground' : 'text-muted-foreground hover:bg-muted/40'"
                                :data-test="`panorama-mode-${option.mode}`"
                                @click="chooseMode(option.mode)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                        <select
                            v-if="when.mode === 'period'"
                            v-model="when.period"
                            class="min-h-11 w-full min-w-0 flex-1 rounded-md border border-input bg-background px-3 text-sm disabled:opacity-60 sm:w-auto"
                            :disabled="options.periods.length === 0"
                            aria-label="Período de avaliação"
                            data-test="panorama-period"
                            @change="onPeriodChange"
                        >
                            <option :value="null">{{ options.periods.length === 0 ? 'Sem períodos configurados' : 'Escolha um período' }}</option>
                            <option v-for="period in options.periods" :key="period.ulid" :value="period.ulid">
                                {{ period.label }} ({{ periodDates(period) }}){{ period.is_current ? ' — em curso' : '' }}
                            </option>
                        </select>
                        <template v-else-if="when.mode === 'range'">
                            <input v-model="when.from" type="date" aria-label="De" class="min-h-11 rounded-md border border-input bg-background px-3 text-sm" data-test="panorama-from" />
                            <input v-model="when.to" type="date" aria-label="Até" class="min-h-11 rounded-md border border-input bg-background px-3 text-sm" data-test="panorama-to" />
                            <button type="button" class="min-h-11 rounded-md bg-primary px-3 text-sm font-medium text-primary-foreground" data-test="panorama-apply" @click="applyWindow">Aplicar</button>
                        </template>
                    </div>
                </fieldset>
            </div>
        </div>

        <ClassPicker v-if="filters.class === null" :classes="options.classes" :include-archived="true" title="Escolha a turma para ver o panorama" @select="chooseClass" />

        <template v-else>
            <div class="space-y-2">
                <p class="text-sm" data-test="panorama-context">
                    <span class="font-medium">{{ currentClass?.label }} · {{ currentClass?.subject }}</span>
                    <template v-if="context.window_label"> · {{ context.window_label }}</template>
                    <span v-if="context.period_is_current" class="text-muted-foreground"> — período em curso</span>
                </p>
                <p v-if="context.periods_notice" class="rounded-lg border border-border bg-muted/30 px-3 py-2 text-sm" role="note" data-test="panorama-periods-notice">{{ context.periods_notice }}</p>
                <p v-for="overlap in context.overlaps" :key="overlap" class="rounded-lg border border-border bg-muted/30 px-3 py-2 text-sm" role="note">
                    Os períodos {{ overlap }} sobrepõem-se: uma ocorrência nesses dias conta só no primeiro.
                </p>
                <p v-if="context.window_problem" class="text-sm text-destructive" role="alert">{{ context.window_problem }}</p>
                <p v-else-if="context.needs_window" class="rounded-lg border border-dashed border-border px-3 py-2 text-sm" data-test="panorama-needs-window">
                    <strong class="font-semibold">Escolha um período</strong>
                    <span class="block text-muted-foreground">
                        Hoje não cai em nenhum período de avaliação configurado. Escolha um período, o ano letivo ou um intervalo de datas e «Aplicar». Nada é assumido por si.
                    </span>
                </p>
            </div>

            <template v-if="panorama">
                <!-- Os indicadores: factos, não classificações. Cada um só filtra a tabela. -->
                <section aria-labelledby="panorama-indicators-heading" class="space-y-2" data-test="panorama-indicators">
                    <h2 id="panorama-indicators-heading" class="sr-only">Indicadores da turma neste período</h2>
                    <ul class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                        <li v-for="item in indicators" :key="item.column.key" class="flex flex-col gap-1">
                            <button
                                type="button"
                                class="min-h-11 w-full rounded-xl border px-3 py-2 text-left text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-default"
                                :class="activeIndicator === item.column.key ? 'border-primary bg-primary/5' : 'border-border bg-card enabled:hover:bg-muted/30'"
                                :aria-pressed="activeIndicator === item.column.key"
                                :disabled="!indicatorClickable(item.column.key)"
                                :data-test="`indicator-${item.column.key}`"
                                @click="toggleIndicator(item.column.key)"
                            >
                                <span class="block font-medium">{{ item.column.label }}</span>
                                <span class="block text-xs tabular-nums text-muted-foreground" :data-test="`indicator-figures-${item.column.key}`">{{ indicatorFigures(item.column.key, item.indicator) }}</span>
                            </button>
                            <Link
                                v-if="indicatorHasRecords(item.column.key) && item.indicator.state === 'ok' && indicatorRecordsHref(filters, item.column.key)"
                                :href="indicatorRecordsHref(filters, item.column.key) ?? ''"
                                class="inline-flex min-h-11 items-center px-1 text-xs font-medium text-primary hover:underline"
                                :aria-label="`Ver registos de ${item.column.label.toLowerCase()}`"
                                :data-test="`indicator-records-${item.column.key}`"
                            >
                                Ver registos
                            </Link>
                        </li>
                    </ul>
                    <p v-if="activeIndicator" class="text-xs text-muted-foreground" role="status" data-test="panorama-indicator-filter">
                        A mostrar só os alunos com {{ indicatorLabels[activeIndicator].toLowerCase() }}. Toque outra vez no indicador para ver todos.
                    </p>
                </section>

                <div class="flex flex-wrap items-center gap-3">
                    <label class="relative w-full min-w-0 sm:w-auto sm:max-w-xs sm:flex-1">
                        <span class="sr-only">Procurar aluno no panorama</span>
                        <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                        <input
                            v-model="query"
                            type="search"
                            class="min-h-11 w-full rounded-md border border-input bg-background pr-3 pl-9 text-sm"
                            placeholder="Procurar aluno (nome ou n.º)"
                            data-test="panorama-search"
                        />
                    </label>
                    <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                        <input v-model="onlyWithOccurrences" type="checkbox" class="size-4" data-test="panorama-only-occurrences" />
                        Só alunos com ocorrências ({{ withOccurrences }})
                    </label>
                    <span v-if="loading" class="text-xs text-muted-foreground" aria-live="polite">A atualizar…</span>
                </div>

                <p class="text-xs text-muted-foreground md:hidden" data-test="panorama-scroll-hint">Deslize a tabela para o lado para ver os cinco indicadores →</p>

                <div class="relative overflow-x-auto rounded-xl border border-border bg-card" data-test="panorama-table-wrapper">
                    <table class="w-full min-w-[40rem] border-collapse text-sm" data-test="panorama-table">
                        <caption class="sr-only">Panorama da turma: TPC não realizados, faltas de material, atrasos, ocorrências disciplinares e faltas de presença por aluno</caption>
                        <thead class="bg-muted text-xs text-muted-foreground">
                            <tr>
                                <th scope="col" class="w-12 px-2 py-2 text-left font-medium" :aria-sort="ariaSort('number')">
                                    <button type="button" class="inline-flex min-h-11 items-center gap-1" data-test="sort-number" @click="setSort('number')">
                                        N.º <component :is="sort.key === 'number' ? (sort.direction === 'asc' ? ArrowUp : ArrowDown) : ArrowUpDown" class="size-3" aria-hidden="true" />
                                    </button>
                                </th>
                                <th scope="col" class="sticky left-0 z-10 bg-muted px-2 py-2 text-left font-medium" :aria-sort="ariaSort('name')">
                                    <button type="button" class="inline-flex min-h-11 items-center gap-1" data-test="sort-name" @click="setSort('name')">
                                        Nome <component :is="sort.key === 'name' ? (sort.direction === 'asc' ? ArrowUp : ArrowDown) : ArrowUpDown" class="size-3" aria-hidden="true" />
                                    </button>
                                </th>
                                <th v-for="column in PANORAMA_COLUMNS" :key="column.key" scope="col" class="px-2 py-2 text-right font-medium">
                                    <span class="inline-flex min-h-11 items-center">{{ column.label }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="visibleRows.length === 0">
                                <td colspan="7" class="px-3 py-6 text-center text-sm text-muted-foreground" data-test="panorama-empty">
                                    {{ panorama.rows.length === 0 ? 'Nenhum aluno integrou esta turma neste período.' : 'Nenhum aluno corresponde a esta pesquisa.' }}
                                </td>
                            </tr>
                            <tr v-for="row in visibleRows" :key="row.ulid" class="border-t border-border" :data-test="`panorama-row-${row.ulid}`">
                                <td class="px-2 py-1.5 tabular-nums text-muted-foreground">{{ row.number ?? '—' }}</td>
                                <th scope="row" class="sticky left-0 z-10 max-w-[11rem] bg-card px-2 py-1.5 text-left font-medium">
                                    <span class="block truncate" :title="row.name">{{ row.name }}</span>
                                    <span v-if="enrolmentNote(row)" class="block text-xs font-normal text-muted-foreground">{{ enrolmentNote(row) }}</span>
                                </th>
                                <td v-for="column in PANORAMA_COLUMNS" :key="column.key" class="px-2 py-1 text-right tabular-nums" :data-test="`cell-${column.key}`">
                                    <button
                                        v-if="(row.counts[column.key] ?? 0) > 0"
                                        type="button"
                                        class="inline-flex min-h-11 min-w-11 items-center justify-end gap-1.5 rounded-md px-2 font-semibold text-primary hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        :title="cellTitle(row, column.key)"
                                        :aria-label="`${column.label} de ${studentLabel(row.number, row.name)}: ${row.counts[column.key]}. Ver as datas`"
                                        @click="open(row, column.key)"
                                    >
                                        <span
                                            v-if="statusOf(row, column.key) === 'pending'"
                                            class="size-2 rounded-full bg-amber-500"
                                            aria-hidden="true"
                                            data-test="status-pending"
                                        ></span>
                                        <span v-else-if="statusOf(row, column.key) === 'registered'" class="text-xs text-emerald-700 dark:text-emerald-300" aria-hidden="true" data-test="status-registered">✓</span>
                                        <span class="sr-only" v-if="statusOf(row, column.key) === 'pending'">alerta por tratar,</span>
                                        <span class="sr-only" v-else-if="statusOf(row, column.key) === 'registered'">registado no Inovar,</span>
                                        {{ row.counts[column.key] }}
                                        <span v-if="column.key === 'absences'" class="hidden text-xs font-normal text-muted-foreground sm:inline">· {{ daysLabel(row.absence_days) }}</span>
                                    </button>
                                    <span v-else class="inline-flex min-h-11 items-center px-2 text-muted-foreground" :title="cellTitle(row, column.key)">{{ cellText(row, column.key) }}</span>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot v-if="totals && visibleRows.length > 0" class="border-t-2 border-border bg-muted text-sm font-medium">
                            <tr>
                                <td class="px-2 py-2"></td>
                                <th scope="row" class="sticky left-0 z-10 bg-muted px-2 py-2 text-left">Total da turma</th>
                                <td v-for="column in PANORAMA_COLUMNS" :key="column.key" class="px-2 py-2 text-right tabular-nums" :data-test="`total-${column.key}`">
                                    {{ column.key === 'absences' && meta && !meta.attendance_applicable ? 'n.a.' : totals[column.key] }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div class="space-y-1 text-xs text-muted-foreground" data-test="panorama-notes">
                    <p>
                        <strong class="font-medium text-foreground">0</strong> = nenhuma ocorrência registada (não prova cumprimento) ·
                        <strong class="font-medium text-foreground">—</strong> = sem informação (nada lançado, ou o aluno não estava na turma) ·
                        <strong class="font-medium text-foreground">n.a.</strong> = não aplicável ·
                        <span class="inline-block size-2 rounded-full bg-amber-500 align-middle" aria-hidden="true"></span> alerta por tratar ·
                        <span class="text-emerald-700 dark:text-emerald-300" aria-hidden="true">✓</span> registado no Inovar. Toque num número para ver as datas.
                    </p>
                    <p v-if="meta" data-test="panorama-homework-note">
                        TPC: {{ meta.homework_days === 0 ? 'nenhum dia com TPC marcado neste período — «—» é «sem verificações».' : `TPC marcado em ${daysLabel(meta.homework_days)} neste período; só «Não realizou» entra na contagem.` }}
                    </p>
                    <p v-if="meta && meta.attendance_applicable" data-test="panorama-attendance-note">
                        Faltas de presença: assiduidade lançada em {{ meta.lessons_counted === 1 ? '1 aula' : `${meta.lessons_counted} aulas` }}<template v-if="meta.lessons_not_recorded > 0">; {{ meta.lessons_not_recorded === 1 ? '1 aula dada ainda sem assiduidade lançada' : `${meta.lessons_not_recorded} aulas dadas ainda sem assiduidade lançada` }} (não conta como falta)</template>.
                        Uma falta é uma aula; a aplicação não distingue faltas justificadas de injustificadas.
                    </p>
                    <p v-else-if="meta" data-test="panorama-attendance-note">Faltas de presença: a assiduidade das aulas não está disponível nesta conta.</p>
                </div>
            </template>
        </template>
    </div>
</template>
