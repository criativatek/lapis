<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { NotebookPen } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import type { PanoramaColumn, StudentRecordIndicators } from '@/lib/recordFollowup';
import { formatDay, PANORAMA_COLUMNS, studentIndicatorText, withQuery } from '@/lib/recordFollowup';
import { card } from '@/lib/surfaces';

/**
 * «Registos neste período» — the five indicators of the class panorama, for
 * ONE student, counted by the same server-side counter. A compact, factual
 * card: no ranking, no ordering by count, no colour for «worse», no verdict.
 *
 * The window has its own query parameters (`reg_*`) so the page's own
 * `period` (the assessment's) is never touched; choosing reloads only this
 * card. A number above zero links to the dates in Registos, where the
 * existing dialogs (and their permissions) live.
 */
const props = defineProps<{
    /** `undefined` while the deferred prop is still loading. */
    data?: StudentRecordIndicators | null;
    /** The page's URL as it stands — kept whole, only the `reg_*` keys change. */
    currentUrl: string;
}>();

const when = reactive<{ mode: 'period' | 'range' | 'year'; period: string | null; from: string | null; to: string | null }>({
    mode: 'period',
    period: null,
    from: null,
    to: null,
});

watch(
    () => props.data?.window,
    (window) => {
        if (window) {
            Object.assign(when, { mode: window.mode, period: window.period, from: window.from, to: window.to });
        }
    },
    { immediate: true },
);

const MODES: { mode: 'period' | 'year' | 'range'; label: string }[] = [
    { mode: 'period', label: 'Período' },
    { mode: 'year', label: 'Ano letivo' },
    { mode: 'range', label: 'Intervalo' },
];

function apply(): void {
    const url = withQuery(props.currentUrl, {
        reg_mode: when.mode === 'period' ? null : when.mode,
        reg_period: when.mode === 'period' ? when.period : null,
        reg_from: when.mode === 'range' ? when.from : null,
        reg_to: when.mode === 'range' ? when.to : null,
    });

    // A partial reload of this card only; the page keeps its place and its history.
    router.get(url, {}, { only: ['recordIndicators'], preserveState: true, preserveScroll: true, replace: true });
}

function chooseMode(mode: 'period' | 'year' | 'range'): void {
    when.mode = mode;

    // The whole year needs nothing else.
    if (mode === 'year') {
        apply();
    }
}

const rows = computed(() =>
    PANORAMA_COLUMNS.map((column) => ({
        column,
        indicator: props.data?.indicators?.[column.key as PanoramaColumn] ?? null,
    })),
);

const periodDates = (period: { starts_on: string; ends_on: string }): string => `${formatDay(period.starts_on)} a ${formatDay(period.ends_on)}`;
</script>

<template>
    <section :class="`${card('plain')} p-5`" aria-labelledby="registos-periodo" data-test="record-indicators">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 id="registos-periodo" class="flex items-center gap-2 text-sm font-semibold">
                    <NotebookPen class="size-4" />
                    Registos neste período
                </h2>
                <p v-if="data?.window.label" class="mt-0.5 text-xs text-muted-foreground" data-test="record-indicators-window">
                    {{ data.window.label }}<span v-if="data.window.is_current"> — período em curso</span>
                </p>
            </div>
            <Link v-if="data" :href="data.links.panorama" class="inline-flex min-h-11 items-center text-xs font-medium text-primary hover:underline" data-test="record-indicators-panorama">
                Ver no Panorama da turma
            </Link>
        </div>

        <div class="mt-3 flex flex-wrap items-center gap-2">
            <div class="inline-flex rounded-lg border border-border p-0.5" role="radiogroup" aria-label="Período, ano letivo ou intervalo de datas">
                <button
                    v-for="option in MODES"
                    :key="option.mode"
                    type="button"
                    role="radio"
                    :aria-checked="when.mode === option.mode"
                    class="min-h-11 rounded-md px-3 text-sm"
                    :class="when.mode === option.mode ? 'bg-accent font-medium text-accent-foreground' : 'text-muted-foreground hover:bg-muted/40'"
                    :data-test="`record-indicators-mode-${option.mode}`"
                    @click="chooseMode(option.mode)"
                >
                    {{ option.label }}
                </button>
            </div>
            <select
                v-if="when.mode === 'period'"
                v-model="when.period"
                class="min-h-11 w-full min-w-0 flex-1 rounded-md border border-input bg-background px-3 text-sm disabled:opacity-60 sm:w-auto"
                :disabled="!data || data.window.periods.length === 0"
                aria-label="Período de avaliação dos registos"
                data-test="record-indicators-period"
                @change="apply"
            >
                <option :value="null">{{ data && data.window.periods.length === 0 ? 'Sem períodos configurados' : 'Escolha um período' }}</option>
                <option v-for="period in data?.window.periods ?? []" :key="period.ulid" :value="period.ulid">{{ period.label }} ({{ periodDates(period) }})</option>
            </select>
            <template v-else-if="when.mode === 'range'">
                <input v-model="when.from" type="date" aria-label="De" class="min-h-11 rounded-md border border-input bg-background px-3 text-sm" data-test="record-indicators-from" />
                <input v-model="when.to" type="date" aria-label="Até" class="min-h-11 rounded-md border border-input bg-background px-3 text-sm" data-test="record-indicators-to" />
                <button type="button" class="min-h-11 rounded-md bg-primary px-3 text-sm font-medium text-primary-foreground" data-test="record-indicators-apply" @click="apply">Aplicar</button>
            </template>
        </div>

        <p v-if="!data" class="mt-4 text-sm text-muted-foreground" role="status" data-test="record-indicators-loading">A carregar…</p>

        <template v-else>
            <p v-if="data.window.problem" class="mt-3 text-sm text-destructive" role="alert">{{ data.window.problem }}</p>
            <p v-else-if="data.window.needs_window" class="mt-3 rounded-lg border border-dashed border-border px-3 py-2 text-sm" data-test="record-indicators-needs-window">
                <strong class="font-semibold">Escolha um período</strong>
                <span class="block text-muted-foreground">Hoje não cai em nenhum período de avaliação configurado. Escolha um período, o ano letivo ou um intervalo de datas. Nada é assumido por si.</span>
            </p>

            <template v-if="data.indicators">
                <!-- A ordem é a do Panorama, sempre a mesma: nunca por contagem. -->
                <dl class="mt-4 grid gap-x-6 gap-y-1 sm:grid-cols-2" data-test="record-indicators-list">
                    <div v-for="row in rows" :key="row.column.key" class="flex min-h-11 items-baseline justify-between gap-3 border-b border-border/60 py-2 text-sm" :data-test="`record-indicator-${row.column.key}`">
                        <dt class="text-muted-foreground">{{ row.column.label }}</dt>
                        <dd class="text-right tabular-nums">
                            <Link
                                v-if="row.indicator?.href"
                                :href="row.indicator.href"
                                class="font-semibold text-primary hover:underline"
                                :aria-label="`${row.column.label}: ${studentIndicatorText(row.column.key, row.indicator, data.absence_days)}. Ver as datas`"
                            >
                                {{ studentIndicatorText(row.column.key, row.indicator, data.absence_days) }}
                            </Link>
                            <span v-else-if="row.indicator" :class="row.indicator.state === 'ok' ? '' : 'text-muted-foreground'">
                                {{ row.indicator.state === 'ok' ? '' : '— ' }}{{ studentIndicatorText(row.column.key, row.indicator, data.absence_days) }}
                            </span>
                        </dd>
                    </div>
                </dl>
                <p v-if="data.partial" class="mt-2 text-xs text-muted-foreground" data-test="record-indicators-partial">
                    O aluno entrou ou saiu da turma durante este período: só conta a parte em que esteve na turma.
                </p>
                <p class="mt-2 text-xs text-muted-foreground">
                    «Nenhuma ocorrência registada» não prova cumprimento; «sem informação» é nada lançado. No TPC só «Não realizou» conta. Toque num número para ver as datas em Registos.
                </p>
            </template>
        </template>
    </section>
</template>
