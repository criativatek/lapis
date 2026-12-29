<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { HandHeart, ListFilter, Plus, X } from '@lucide/vue';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import EndAccompanimentDialog from '@/components/accompaniment/EndAccompanimentDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import DuplicateStudentsLink from '@/components/students/DuplicateStudentsLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';

export type AccompanimentRow = {
    ulid: string;
    student_ulid: string | null;
    identification: string;
    responsibility_label: string;
    starts_on: string;
    ends_on: string | null;
    state: 'current' | 'scheduled' | 'ended';
    classes: string[];
    /** O próximo apoio do aluno (incremento D), com discrição: dia, hora e modalidade. */
    next_support?: { weekday_label: string; start_time: string; end_time: string; modality_label: string | null } | null;
    /**
     * As sínteses de avaliação que o PRÓPRIO preparou neste acompanhamento, já terminado
     * (adenda C1): só quando ainda lê a história do aluno, e só para ler.
     */
    syntheses?: { ulid: string; title: string; status: 'draft' | 'finalized'; status_label: string; href: string }[];
    can_edit: boolean;
    can_edit_terms?: boolean;
    can_end: boolean;
    /** Os objetivos em curso deste acompanhamento: ficam «Por rever» se terminar (§10.19). */
    goals_in_progress?: number;
};

/** Os filtros da lista (EE03), como o servidor os aplicou: um valor inválido chega a null. */
export type ListFilters = {
    turma: string | null;
    ano: string | null;
    responsabilidade: string | null;
    nivel: string | null;
    medida: string | null;
    modalidade: string | null;
    revisao: string | null;
};

type Option = { value: string; label: string };

/** As medidas agrupadas pelo nível do enquadramento em vigor; `level` null = redações anteriores. */
export type MeasureGroup = { level: string | null; label: string; any_label: string | null; options: Option[] };

export type FilterOptions = {
    classes: Option[];
    grade_levels: Option[];
    responsibilities: Option[];
    measure_groups: MeasureGroup[];
    modalities: Option[];
};

export type Props = {
    accompaniments: AccompanimentRow[];
    filter: 'vigentes' | 'terminados';
    filters?: ListFilters;
    filterOptions?: FilterOptions;
    /** Quantos acompanhamentos correspondem (antes do limite das linhas mostradas). */
    total?: number;
    truncated?: boolean;
    canCreate: boolean;
    area: { organization: boolean };
    /** Só quem pode unir alunos (§10.25); a contagem chega diferida. */
    canMergeStudents?: boolean;
    duplicateStudents?: { count: number; truncated: boolean } | null;
};

const props = defineProps<Props>();

const STATES: Record<AccompanimentRow['state'], string> = {
    current: 'Em curso',
    scheduled: 'Por começar',
    ended: 'Terminado',
};

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

const EMPTY_FILTERS: ListFilters = { turma: null, ano: null, responsabilidade: null, nivel: null, medida: null, modalidade: null, revisao: null };

/** Só na vista «Em curso»: leem as turmas, as medidas e os apoios de quem se acompanha hoje. */
const CURRENT_ONLY: (keyof ListFilters)[] = ['turma', 'ano', 'nivel', 'medida', 'modalidade', 'revisao'];

/** As props mudam a cada visita (e na mudança de página). */
const RELOADED = ['accompaniments', 'filter', 'filters', 'total', 'truncated'];

/** Espera antes de aplicar: as setas num select fechado mudam o valor a cada passo (WCAG 3.2.2). */
const APPLY_DELAY_MS = 600;

const appliedFilters = computed<ListFilters>(() => ({ ...EMPTY_FILTERS, ...(props.filters ?? {}) }));
const options = computed<FilterOptions>(
    () => props.filterOptions ?? { classes: [], grade_levels: [], responsibilities: [], measure_groups: [], modalities: [] },
);
const activeCount = computed(() => Object.values(appliedFilters.value).filter((value) => value !== null).length);

/**
 * O RASCUNHO dos filtros: parte do que o servidor aplicou e acumula as escolhas ainda por
 * aplicar — duas escolhas rápidas seguidas nunca se perdem uma à outra. Volta a alinhar com
 * o servidor a cada resposta (e no «Atrás»).
 */
const draft = reactive<ListFilters>({ ...appliedFilters.value });

let pending: ReturnType<typeof setTimeout> | null = null;

watch(appliedFilters, (applied) => {
    if (pending === null) {
        Object.assign(draft, applied);
    }
});

function cancelPending(): void {
    if (pending !== null) {
        clearTimeout(pending);
        pending = null;
    }
}

onBeforeUnmount(cancelPending);

/** «Medida»: um só campo, «Qualquer medida <nível>» (`nivel`) ou uma medida (`medida`). */
const measureChoice = computed(() => (draft.medida ? `medida:${draft.medida}` : draft.nivel ? `nivel:${draft.nivel}` : ''));
const filtering = computed(() => activeCount.value > 0);
const total = computed(() => props.total ?? props.accompaniments.length);

/** O painel abre-se sozinho quando há filtros aplicados (um URL partilhado, ou «Atrás»). */
const panelOpen = ref(filtering.value);

/** Leva o estado ao URL: partilhável, e o «Atrás» do navegador volta ao filtro anterior. */
function visit(estado: Props['filter'], filters: ListFilters): void {
    const query: Record<string, string> = {};

    if (estado !== 'vigentes') {
        query.estado = estado;
    }

    for (const [key, value] of Object.entries(filters)) {
        if (value !== null && value !== '' && (estado === 'vigentes' || !CURRENT_ONLY.includes(key as keyof ListFilters))) {
            query[key] = value;
        }
    }

    router.get('/acompanhamento/alunos', query, { preserveState: true, preserveScroll: true, only: RELOADED });
}

/** Aplica já o que estiver no rascunho (ao sair do campo, ou passado o atraso). */
function flush(): void {
    if (pending === null) {
        return;
    }

    cancelPending();
    visit(props.filter, { ...draft });
}

function setFilter(filter: Props['filter']): void {
    cancelPending();
    visit(filter, { ...draft });
}

function change(key: keyof ListFilters, value: string | number | null): void {
    draft[key] = value === null || value === '' ? null : String(value);
    cancelPending();
    pending = setTimeout(flush, APPLY_DELAY_MS);
}

function changeMeasure(value: string | number | null): void {
    const [kind, code] = String(value ?? '').split(':');

    draft.nivel = kind === 'nivel' && code ? code : null;
    change('medida', kind === 'medida' && code ? code : null);
}

function clearFilters(): void {
    cancelPending();
    Object.assign(draft, EMPTY_FILTERS);
    visit(props.filter, EMPTY_FILTERS);
}

/** O acompanhamento a terminar, à espera de confirmação (EndAccompanimentDialog). */
const ending = ref<AccompanimentRow | null>(null);

function end(row: AccompanimentRow): void {
    ending.value = row;
}
</script>

<template>
    <Head title="Educação Especial e Inclusão" />

    <div class="w-full space-y-2 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="Os alunos que acompanha.">
            <template v-if="canCreate" #actions>
                <Button as-child class="min-h-11">
                    <Link href="/acompanhamento/novo"><Plus class="size-4" /> Novo acompanhamento</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="students" :area="area" />

        <div class="flex gap-2" role="group" aria-label="Estado dos acompanhamentos">
            <Button
                :variant="props.filter === 'vigentes' ? 'default' : 'outline'"
                size="sm"
                class="min-h-11"
                :aria-pressed="props.filter === 'vigentes'"
                @click="setFilter('vigentes')"
            >
                Em curso
            </Button>
            <Button
                :variant="props.filter === 'terminados' ? 'default' : 'outline'"
                size="sm"
                class="min-h-11"
                :aria-pressed="props.filter === 'terminados'"
                @click="setFilter('terminados')"
            >
                Terminados
            </Button>
        </div>

        <section v-if="filtering || accompaniments.length > 0" class="space-y-3" aria-label="Filtros da lista" data-testid="accompaniment-filters">
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="min-h-11"
                    :aria-expanded="panelOpen"
                    aria-controls="accompaniment-filters-panel"
                    data-testid="toggle-filters"
                    @click="panelOpen = !panelOpen"
                >
                    <ListFilter class="size-4" aria-hidden="true" />
                    Filtros<template v-if="activeCount > 0"> ({{ activeCount }})</template>
                </Button>
                <Button v-if="filtering" type="button" variant="ghost" size="sm" class="min-h-11" data-testid="clear-filters" @click="clearFilters">
                    <X class="size-4" aria-hidden="true" /> Limpar filtros
                </Button>
                <p class="ml-auto text-sm text-muted-foreground" role="status" aria-live="polite" data-testid="result-count">
                    {{ total }} {{ total === 1 ? 'resultado' : 'resultados' }}
                </p>
            </div>

            <div
                v-show="panelOpen"
                id="accompaniment-filters-panel"
                class="grid grid-cols-1 gap-3 rounded-xl border border-border p-4 sm:grid-cols-2 lg:grid-cols-4"
                data-testid="filters-panel"
            >
                <div class="grid gap-1">
                    <Label for="filter-responsibility">Responsabilidade</Label>
                    <NativeSelect
                        id="filter-responsibility"
                        :model-value="draft.responsabilidade ?? ''"
                        class="min-h-11"
                        @update:model-value="(value) => change('responsabilidade', value)" @blur="flush"
                    >
                        <option value="">Todas</option>
                        <option v-for="option in options.responsibilities" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                </div>

                <template v-if="filter === 'vigentes'">
                    <div v-if="options.classes.length > 0" class="grid gap-1">
                        <Label for="filter-class">Turma</Label>
                        <NativeSelect id="filter-class" :model-value="draft.turma ?? ''" class="min-h-11" @update:model-value="(value) => change('turma', value)" @blur="flush">
                            <option value="">Todas</option>
                            <option v-for="option in options.classes" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </NativeSelect>
                    </div>
                    <div v-if="options.grade_levels.length > 0" class="grid gap-1">
                        <Label for="filter-grade">Ano de escolaridade</Label>
                        <NativeSelect id="filter-grade" :model-value="draft.ano ?? ''" class="min-h-11" @update:model-value="(value) => change('ano', value)" @blur="flush">
                            <option value="">Todos</option>
                            <option v-for="option in options.grade_levels" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-1">
                        <Label for="filter-modality">Modalidade de apoio</Label>
                        <NativeSelect
                            id="filter-modality"
                            :model-value="draft.modalidade ?? ''"
                            class="min-h-11"
                            @update:model-value="(value) => change('modalidade', value)" @blur="flush"
                        >
                            <option value="">Todas</option>
                            <option v-for="option in options.modalities" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-1">
                        <Label for="filter-measure">Medida</Label>
                        <NativeSelect id="filter-measure" :model-value="measureChoice" class="min-h-11" @update:model-value="changeMeasure" @blur="flush">
                            <option value="">Todas</option>
                            <optgroup v-for="group in options.measure_groups" :key="group.level ?? 'anteriores'" :label="group.label">
                                <option v-if="group.level && group.any_label" :value="`nivel:${group.level}`">{{ group.any_label }}</option>
                                <option v-for="option in group.options" :key="option.value" :value="`medida:${option.value}`">{{ option.label }}</option>
                            </optgroup>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-1">
                        <Label for="filter-review">Revisão</Label>
                        <NativeSelect id="filter-review" :model-value="draft.revisao ?? ''" class="min-h-11" @update:model-value="(value) => change('revisao', value)" @blur="flush">
                            <option value="">Indiferente</option>
                            <option value="a-rever">Com medidas a rever</option>
                        </NativeSelect>
                    </div>
                    <p class="text-xs text-muted-foreground sm:col-span-2 lg:col-span-4">
                        Turma, ano de escolaridade, medida, modalidade e revisão referem-se aos acompanhamentos em curso hoje e às
                        turmas atuais de cada aluno; os acompanhamentos por começar não entram com estes filtros.
                    </p>
                </template>
            </div>
        </section>

        <EmptyState
            v-if="accompaniments.length === 0 && filtering"
            title="Nenhum aluno corresponde aos filtros."
            description="Experimente outro filtro, ou limpe os filtros para voltar à lista completa."
            :icon="ListFilter"
        >
            <template #action>
                <Button type="button" variant="outline" class="min-h-11" data-testid="empty-clear-filters" @click="clearFilters">Limpar filtros</Button>
            </template>
        </EmptyState>

        <EmptyState
            v-else-if="accompaniments.length === 0"
            :title="filter === 'vigentes' ? 'Ainda não acompanha nenhum aluno.' : 'Não há acompanhamentos terminados.'"
            :description="
                filter === 'vigentes'
                    ? canCreate
                        ? 'Comece por escolher um aluno.'
                        : 'Os acompanhamentos são atribuídos pelo responsável da organização.'
                    : undefined
            "
            :icon="HandHeart"
        >
            <template v-if="canCreate && filter === 'vigentes'" #action>
                <Button as-child class="min-h-11">
                    <Link href="/acompanhamento/novo"><Plus class="size-4" /> Novo acompanhamento</Link>
                </Button>
            </template>
        </EmptyState>

        <ul v-else class="space-y-3 pt-2" data-testid="accompaniment-list">
            <li v-for="row in accompaniments" :key="row.ulid" class="space-y-2 rounded-xl border border-border p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium">
                            <Link
                                v-if="row.student_ulid"
                                :href="`/acompanhamento/alunos/${row.student_ulid}`"
                                class="inline-flex min-h-11 items-center underline-offset-4 hover:underline"
                            >
                                {{ row.identification }}
                            </Link>
                            <span v-else>{{ row.identification }}</span>
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{ row.responsibility_label }} · desde {{ date(row.starts_on) }}
                            <template v-if="row.ends_on"> até {{ date(row.ends_on) }}</template>
                        </p>
                    </div>
                    <Badge variant="secondary">{{ STATES[row.state] }}</Badge>
                </div>

                <p v-if="row.classes.length > 0" class="text-xs text-muted-foreground">
                    {{ row.classes.join(' · ') }}
                </p>
                <p v-if="row.next_support" class="text-xs text-muted-foreground" data-testid="next-support">
                    Próximo apoio: {{ row.next_support.weekday_label }}, {{ row.next_support.start_time }}<template v-if="row.next_support.modality_label"> · {{ row.next_support.modality_label }}</template>
                </p>

                <div v-if="row.syntheses && row.syntheses.length > 0" class="space-y-1 rounded-md bg-muted/40 p-3 text-sm" data-testid="ended-syntheses">
                    <p class="text-xs font-medium text-muted-foreground">As suas sínteses de avaliação (só de leitura)</p>
                    <ul class="space-y-1">
                        <li v-for="synthesis in row.syntheses" :key="synthesis.ulid">
                            <Link :href="synthesis.href" class="inline-flex min-h-11 items-center underline underline-offset-4">{{ synthesis.title }}</Link>
                            <span class="text-xs text-muted-foreground"> · {{ synthesis.status_label }}</span>
                        </li>
                    </ul>
                </div>

                <div v-if="row.can_edit || row.can_edit_terms || row.can_end" class="flex flex-wrap gap-2">
                    <Button v-if="row.can_edit" as-child variant="outline" size="sm" class="min-h-11">
                        <Link :href="`/acompanhamento/${row.ulid}/editar`">Finalidade e o que fazer na aula</Link>
                    </Button>
                    <Button v-if="row.can_edit_terms" as-child variant="outline" size="sm" class="min-h-11">
                        <Link :href="`/acompanhamento/${row.ulid}/condicoes`">Responsabilidades e datas</Link>
                    </Button>
                    <Button v-if="row.can_end" variant="outline" size="sm" class="min-h-11" @click="end(row)">
                        Terminar
                    </Button>
                </div>
            </li>
        </ul>

        <p v-if="truncated" class="text-xs text-muted-foreground" data-testid="truncated-note">Mostram-se os 200 mais recentes.</p>

        <DuplicateStudentsLink :can-merge="canMergeStudents === true" :duplicates="duplicateStudents" />

        <EndAccompanimentDialog :ulid="ending?.ulid ?? null" who="self" :goals-in-progress="ending?.goals_in_progress ?? 0" @close="ending = null" />
    </div>
</template>
