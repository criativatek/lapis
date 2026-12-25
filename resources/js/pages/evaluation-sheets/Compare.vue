<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { pct } from '@/lib/results';

/**
 * Comparar a evolução entre momentos consolidados — só leitura.
 *
 * TUDO O QUE SE VÊ VEM DO QUE FICOU GUARDADO em cada momento em vigor: nomes,
 * números, domínios, níveis e classificações são as cópias literais de cada um.
 * Nada é recalculado nem lido da turma, do perfil ou da escala de hoje.
 *
 * UMA VARIAÇÃO SÓ EXISTE ENTRE MOMENTOS COMPARÁVEIS. Quando os critérios mudaram
 * (ou não ficaram registados), os valores aparecem lado a lado e a variação não
 * é calculada: o servidor não a envia, e esta página não a deduz.
 */

type Level = { code: string | null; label: string | null; sequence: number | null; is_negative: boolean | null };

type Factor = { code: string; label: string };

type Comparability = {
    status: 'comparable' | 'not_comparable' | 'unknown';
    previous_ulid: string;
    factors: Factor[];
};

type MomentHeader = {
    ulid: string;
    title: string;
    kind: string;
    kind_label: string;
    is_interim: boolean;
    period_label: string | null;
    reference_date: string;
    version: number;
    reading_label: string;
    has_individual_data: boolean;
    has_levels: boolean;
    comparability: Comparability | null;
};

type ClassFigures = {
    students_total: number;
    evaluated: number;
    mean: string | null;
    distribution: { code: string; label: string; is_negative: boolean; count: number; percentage: string | null }[] | null;
    classifications: { positive: number; negative: number; decided: number } | null;
};

type Cell = {
    value: string | null;
    level: Level | null;
    partial: boolean;
    classification?: { label: string; is_negative: boolean | null } | null;
};

type StudentRow = {
    enrollment_ulid: string | null;
    name: string | null;
    number: number | string | null;
    cells: (Cell | null)[];
    variations: (string | null)[];
    domain_cells?: (Cell | null)[][];
    domain_variations?: (string | null)[][];
};

type DomainRow = {
    domain_id: number;
    name: string;
    cells: ({ evaluated: number; mean: string | null; weight: string | null } | null)[];
    variations: (string | null)[];
};

type Comparison = {
    reading: 'accumulated' | 'period';
    limit: number;
    truncated: boolean;
    enough: boolean;
    available: { ulid: string; title: string; kind_label: string; reference_date: string }[];
    excluded: { ulid: string; title: string; reference_date: string; reason: string; reason_label: string }[];
    moments: MomentHeader[];
    class: ClassFigures[];
    class_variations: (string | null)[];
    domains: DomainRow[];
    students: StudentRow[];
    focus: StudentRow | null;
};

const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    filters: { momentos: string[] | null; leitura: 'accumulated' | 'period'; aluno: string | null };
    comparison: Comparison;
}>();

const baseUrl = computed(() => `/classes/${props.schoolClass.ulid}/pauta-avaliacao/historico/comparar`);

const selected = ref<string[]>(
    props.filters.momentos ?? props.comparison.available.slice(-props.comparison.limit).map((moment) => moment.ulid),
);
const reading = ref<'accumulated' | 'period'>(props.filters.leitura);

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric' });

/** O momento pelo título E pela data: dois momentos podem ter o mesmo título. */
function momentName(moment: { title: string; reference_date: string } | undefined): string {
    return moment === undefined ? '—' : `«${moment.title}» (${formatDate(moment.reference_date)})`;
}

function formatDate(value: string): string {
    return dateFormatter.format(new Date(value));
}

function query(aluno: string | null): string {
    const params = new URLSearchParams();
    selected.value.forEach((ulid) => params.append('momentos[]', ulid));
    params.set('leitura', reading.value);

    if (aluno !== null) {
        params.set('aluno', aluno);
    }

    return `${baseUrl.value}?${params.toString()}`;
}

function submit(): void {
    router.get(baseUrl.value, { momentos: selected.value, leitura: reading.value, ...(props.filters.aluno ? { aluno: props.filters.aluno } : {}) });
}

/** Pontos percentuais, com sinal: «+10,4 p.p.». Nunca uma percentagem. */
function points(value: string): string {
    const number = Number(value);

    return `${number > 0 ? '+' : ''}${value.replace('.', ',')} p.p.`.replace('+-', '-');
}

function trendClass(value: string | null): string {
    if (value === null || Number(value) === 0) {
        return 'text-muted-foreground';
    }

    return Number(value) > 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400';
}

/** Porque não há variação nesta coluna, quando a razão é a comparabilidade. */
function noVariationReason(index: number): string | null {
    const status = props.comparison.moments[index]?.comparability?.status ?? null;

    if (status === 'not_comparable') {
        return 'Não diretamente comparável';
    }

    return status === 'unknown' ? 'Comparabilidade desconhecida' : null;
}

const warnings = computed(() =>
    props.comparison.moments
        .map((moment, index) => ({ moment, index, previous: props.comparison.moments[index - 1] }))
        .filter(({ moment }) => moment.comparability !== null && moment.comparability.status !== 'comparable'),
);

const needsMore = computed(() => props.comparison.available.length < 2);

function levelText(cell: Cell | null): string {
    return cell?.level?.label ?? '';
}

function studentName(row: StudentRow): string {
    return row.name ?? 'Aluno';
}
</script>

<template>
    <Head :title="`Comparar momentos — ${schoolClass.label}`" />

    <div class="mx-auto w-full max-w-6xl space-y-6 p-4">
        <div class="space-y-1">
            <Heading
                :title="`Comparar momentos — ${schoolClass.label}`"
                :description="`${schoolClass.subject} — a evolução entre momentos consolidados, tal como ficaram guardados.`"
            />
            <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                <Link
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico`"
                    class="inline-flex min-h-11 items-center text-muted-foreground hover:underline sm:min-h-0"
                >
                    ← Voltar às pautas guardadas
                </Link>
            </div>
        </div>

        <EmptyState
            v-if="needsMore"
            title="Ainda não há dois momentos em vigor para comparar."
            description="Guarde a pauta noutro momento do ano (ou uma avaliação intercalar) para poder compará-los. Os momentos substituídos ou anulados não entram."
        />

        <template v-else>
            <!-- ============================================== seleção -->
            <form class="space-y-4 rounded-lg border border-border bg-background p-4" aria-label="Escolher os momentos" @submit.prevent="submit">
                <fieldset class="space-y-2">
                    <legend class="text-sm font-semibold">Momentos a comparar</legend>
                    <ul class="grid gap-1 sm:grid-cols-2">
                        <li v-for="moment in comparison.available" :key="moment.ulid">
                            <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 text-sm hover:bg-muted/40">
                                <input v-model="selected" type="checkbox" :value="moment.ulid" class="size-5" />
                                <span>
                                    <span class="font-medium">{{ moment.title }}</span>
                                    <span class="block text-xs text-muted-foreground">
                                        {{ moment.kind_label }} · {{ formatDate(moment.reference_date) }}
                                    </span>
                                </span>
                            </label>
                        </li>
                    </ul>
                    <p class="text-xs text-muted-foreground">
                        No máximo {{ comparison.limit }} momentos de cada vez, por ordem cronológica.
                    </p>
                </fieldset>

                <fieldset class="space-y-1">
                    <legend class="text-sm font-semibold">Leitura</legend>
                    <div class="flex flex-wrap gap-x-6 gap-y-1">
                        <label class="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                            <input v-model="reading" type="radio" value="accumulated" class="size-5" />
                            Acumulada do ano
                        </label>
                        <label class="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                            <input v-model="reading" type="radio" value="period" class="size-5" />
                            Circunscrita ao período
                        </label>
                    </div>
                </fieldset>

                <button
                    type="submit"
                    class="inline-flex min-h-11 items-center rounded-md border border-primary bg-primary px-4 text-sm font-medium text-primary-foreground hover:opacity-90"
                >
                    Comparar
                </button>
            </form>

            <p v-if="comparison.truncated" class="text-sm text-sky-800 dark:text-sky-300">
                Só se comparam os {{ comparison.limit }} momentos mais recentes da seleção.
            </p>

            <section v-if="comparison.excluded.length" aria-label="Momentos não mostrados" class="space-y-2" data-test="excluded">
                <div
                    v-for="moment in comparison.excluded"
                    :key="moment.ulid"
                    class="flex items-start gap-2 rounded-lg border border-sky-300 bg-sky-50 p-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                >
                    <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <p>
                        <strong>{{ moment.title }}</strong> ({{ formatDate(moment.reference_date) }}) não é mostrado. {{ moment.reason_label }}
                    </p>
                </div>
            </section>

            <EmptyState
                v-if="!comparison.enough"
                title="Escolha pelo menos dois momentos para os comparar."
                description="A comparação precisa de dois momentos em vigor com conteúdo que se possa ler."
            />

            <template v-else>
                <!-- ============================================ avisos -->
                <section v-if="warnings.length" aria-label="Comparabilidade" class="space-y-2" data-test="comparability-warnings">
                    <div
                        v-for="warning in warnings"
                        :key="warning.moment.ulid"
                        class="flex items-start gap-2 rounded-lg border border-sky-300 bg-sky-50 p-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                    >
                        <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <div class="space-y-1">
                            <p class="font-medium">
                                <template v-if="warning.moment.comparability?.status === 'not_comparable'">
                                    Entre {{ momentName(warning.previous) }} e {{ momentName(warning.moment) }} os resultados não são diretamente comparáveis.
                                </template>
                                <template v-else>
                                    Entre {{ momentName(warning.previous) }} e {{ momentName(warning.moment) }} não se sabe se os resultados são comparáveis.
                                </template>
                            </p>
                            <p>
                                Mudou ou não ficou registado:
                                {{ warning.moment.comparability?.factors.map((factor) => factor.label).join('; ') }}.
                                Os valores mostram-se lado a lado, sem variação nem tendência.
                            </p>
                        </div>
                    </div>
                </section>

                <p class="text-xs text-muted-foreground">
                    Legenda: «p.p.» são pontos percentuais. A variação compara cada momento com o anterior da seleção e só
                    existe quando os critérios foram os mesmos. «—» é sem dados; nunca um zero.
                </p>

                <!-- ================================================ turma -->
                <section aria-labelledby="class-heading" class="space-y-2">
                    <h2 id="class-heading" class="text-sm font-semibold">Turma</h2>
                    <div class="overflow-x-auto rounded-lg border border-border">
                        <table class="w-full text-sm" data-test="class-table">
                            <thead class="bg-muted/40 text-left">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium">Indicador</th>
                                    <th v-for="moment in comparison.moments" :key="moment.ulid" scope="col" class="min-w-36 px-3 py-2 font-medium">
                                        <span class="block">{{ moment.title }}</span>
                                        <span class="block text-xs font-normal text-muted-foreground">
                                            {{ moment.kind_label }} · {{ formatDate(moment.reference_date) }}
                                        </span>
                                        <span class="block text-xs font-normal text-muted-foreground">{{ moment.reading_label }}</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left font-medium">Alunos avaliados</th>
                                    <td v-for="(figures, index) in comparison.class" :key="index" class="px-3 py-2">
                                        <template v-if="comparison.moments[index].has_individual_data">
                                            {{ figures.evaluated }} de {{ figures.students_total }}
                                        </template>
                                        <span v-else class="text-muted-foreground">Sem dados individuais</span>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left font-medium">Média global</th>
                                    <td v-for="(figures, index) in comparison.class" :key="index" class="px-3 py-2">{{ pct(figures.mean) }}</td>
                                </tr>
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left font-medium">Variação face ao anterior</th>
                                    <td v-for="(variation, index) in comparison.class_variations" :key="index" class="px-3 py-2">
                                        <span v-if="variation !== null" :class="trendClass(variation)" class="font-medium">{{ points(variation) }}</span>
                                        <span v-else-if="noVariationReason(index)" class="text-xs text-sky-800 dark:text-sky-300">{{ noVariationReason(index) }}</span>
                                        <span v-else class="text-muted-foreground">—</span>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left font-medium">Distribuição por nível</th>
                                    <td v-for="(figures, index) in comparison.class" :key="index" class="px-3 py-2 align-top">
                                        <ul v-if="figures.distribution" class="space-y-0.5 text-xs">
                                            <li v-for="band in figures.distribution" :key="band.code">
                                                {{ band.label }}: {{ band.count }}
                                                <span v-if="band.percentage !== null" class="text-muted-foreground">({{ pct(band.percentage) }})</span>
                                            </li>
                                        </ul>
                                        <span v-else class="text-muted-foreground">—</span>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left font-medium">Classificações positivas / negativas</th>
                                    <td v-for="(figures, index) in comparison.class" :key="index" class="px-3 py-2">
                                        <template v-if="figures.classifications">
                                            {{ figures.classifications.positive }} / {{ figures.classifications.negative }}
                                            <span class="block text-xs text-muted-foreground">de {{ figures.classifications.decided }} decididas</span>
                                        </template>
                                        <span v-else class="text-muted-foreground">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- ============================================== domínios -->
                <section v-if="comparison.domains.length" aria-labelledby="domains-heading" class="space-y-2">
                    <h2 id="domains-heading" class="text-sm font-semibold">Domínios de avaliação</h2>
                    <div class="overflow-x-auto rounded-lg border border-border">
                        <table class="w-full text-sm" data-test="domains-table">
                            <thead class="bg-muted/40 text-left">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium">Domínio</th>
                                    <th v-for="moment in comparison.moments" :key="moment.ulid" scope="col" class="min-w-32 px-3 py-2 font-medium">
                                        {{ moment.title }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr v-for="domain in comparison.domains" :key="domain.domain_id">
                                    <th scope="row" class="px-3 py-2 text-left font-medium">{{ domain.name }}</th>
                                    <td v-for="(cell, index) in domain.cells" :key="index" class="px-3 py-2">
                                        <template v-if="cell">
                                            <span>{{ pct(cell.mean) }}</span>
                                            <span v-if="domain.variations[index] !== null" :class="trendClass(domain.variations[index])" class="block text-xs font-medium">
                                                {{ points(domain.variations[index] as string) }}
                                            </span>
                                            <span v-else-if="index > 0 && noVariationReason(index)" class="block text-xs text-sky-800 dark:text-sky-300">
                                                {{ noVariationReason(index) }}
                                            </span>
                                        </template>
                                        <span v-else class="text-muted-foreground" title="Este domínio não existe neste momento.">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Os domínios emparelham-se pelo identificador guardado em cada momento; um domínio que só existe num momento aparece só nesse.
                    </p>
                </section>

                <!-- =========================================== um aluno -->
                <section v-if="comparison.focus" aria-labelledby="student-heading" class="space-y-2" data-test="student-section">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 id="student-heading" class="text-sm font-semibold">
                            {{ studentName(comparison.focus) }}
                            <span v-if="comparison.focus.number" class="font-normal text-muted-foreground">· N.º {{ comparison.focus.number }}</span>
                        </h2>
                        <Link :href="query(null)" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline sm:min-h-0">
                            Ver todos os alunos →
                        </Link>
                    </div>
                    <div class="overflow-x-auto rounded-lg border border-border">
                        <table class="w-full text-sm" data-test="student-table">
                            <thead class="bg-muted/40 text-left">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium">Resultado</th>
                                    <th v-for="moment in comparison.moments" :key="moment.ulid" scope="col" class="min-w-32 px-3 py-2 font-medium">
                                        {{ moment.title }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr>
                                    <th scope="row" class="px-3 py-2 text-left font-medium">Global</th>
                                    <td v-for="(cell, index) in comparison.focus.cells" :key="index" class="px-3 py-2">
                                        <template v-if="cell">
                                            <span>{{ pct(cell.value) }}</span>
                                            <span v-if="levelText(cell)" class="block text-xs text-muted-foreground">{{ levelText(cell) }}</span>
                                            <span v-if="cell.classification" class="block text-xs">Classificação: {{ cell.classification.label }}</span>
                                            <span v-if="comparison.focus.variations[index] !== null" :class="trendClass(comparison.focus.variations[index])" class="block text-xs font-medium">
                                                {{ points(comparison.focus.variations[index] as string) }}
                                            </span>
                                            <span v-else-if="index > 0 && noVariationReason(index)" class="block text-xs text-sky-800 dark:text-sky-300">
                                                {{ noVariationReason(index) }}
                                            </span>
                                        </template>
                                        <span v-else class="text-muted-foreground" title="O aluno não consta deste momento.">—</span>
                                    </td>
                                </tr>
                                <tr v-for="(domain, domainIndex) in comparison.domains" :key="domain.domain_id">
                                    <th scope="row" class="px-3 py-2 text-left font-normal">{{ domain.name }}</th>
                                    <td v-for="(cell, index) in comparison.focus.domain_cells?.[domainIndex] ?? []" :key="index" class="px-3 py-2">
                                        <template v-if="cell">
                                            <span>{{ pct(cell.value) }}</span>
                                            <span v-if="levelText(cell)" class="block text-xs text-muted-foreground">{{ levelText(cell) }}</span>
                                            <span
                                                v-if="comparison.focus.domain_variations?.[domainIndex]?.[index] != null"
                                                :class="trendClass(comparison.focus.domain_variations?.[domainIndex]?.[index] ?? null)"
                                                class="block text-xs font-medium"
                                            >
                                                {{ points(comparison.focus.domain_variations?.[domainIndex]?.[index] as string) }}
                                            </span>
                                        </template>
                                        <span v-else class="text-muted-foreground">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="comparison.focus.cells.every((cell) => cell === null)" class="text-sm text-muted-foreground">
                        Este aluno não consta de nenhum dos momentos escolhidos.
                    </p>
                </section>

                <!-- =========================================== os alunos -->
                <section v-else aria-labelledby="students-heading" class="space-y-2">
                    <h2 id="students-heading" class="text-sm font-semibold">Alunos</h2>
                    <div class="overflow-x-auto rounded-lg border border-border">
                        <table class="w-full text-sm" data-test="students-table">
                            <thead class="bg-muted/40 text-left">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium">Aluno</th>
                                    <th v-for="moment in comparison.moments" :key="moment.ulid" scope="col" class="min-w-32 px-3 py-2 font-medium">
                                        {{ moment.title }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <tr v-for="(row, rowIndex) in comparison.students" :key="row.enrollment_ulid ?? rowIndex">
                                    <th scope="row" class="px-3 py-2 text-left font-normal">
                                        <Link v-if="row.enrollment_ulid" :href="query(row.enrollment_ulid)" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">
                                            <span v-if="row.number" class="mr-1 text-muted-foreground">{{ row.number }}</span>
                                            {{ studentName(row) }}
                                        </Link>
                                        <span v-else>{{ studentName(row) }}</span>
                                    </th>
                                    <td v-for="(cell, index) in row.cells" :key="index" class="px-3 py-2">
                                        <template v-if="cell">
                                            <span>{{ pct(cell.value) }}</span>
                                            <span v-if="levelText(cell)" class="block text-xs text-muted-foreground">{{ levelText(cell) }}</span>
                                            <span v-if="row.variations[index] !== null" :class="trendClass(row.variations[index])" class="block text-xs font-medium">
                                                {{ points(row.variations[index] as string) }}
                                            </span>
                                        </template>
                                        <span v-else class="text-muted-foreground" title="O aluno não consta deste momento.">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        O nome e o número são os do momento mais recente em que o aluno aparece. Abra um aluno para ver os domínios.
                    </p>
                </section>
            </template>
        </template>
    </div>
</template>
