<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    BookOpenText,
    ChevronDown,
    ExternalLink,
    Info,
    Search,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/**
 * «Consultar medidas e adaptações»: o referencial das medidas universais, seletivas e adicionais e
 * das adaptações ao processo de avaliação, para LER. Não depende de nenhum aluno, turma ou
 * acompanhamento, não tem formulários e nada fica registado.
 *
 * Tudo o que aqui se mostra vem do servidor, das MESMAS listas, designações, referências e
 * descrições que os formulários de medidas usam, pela redação em vigor hoje para a organização.
 * A pesquisa é do cliente: filtra o que já está na página, sem ir ao servidor.
 */
export type ReferenceMeasure = {
    value: string;
    label: string;
    article: string;
    citation: string;
    short_citation: string;
    designation: string;
    description: string | null;
};

export type ReferenceLevel = {
    value: string;
    label: string;
    group: string;
    group_label: string;
    measures: ReferenceMeasure[];
};

export type ReferenceAdaptation = {
    value: string;
    label: string;
    group: string;
    group_label: string;
    citation: string | null;
    short_citation: string | null;
    designation: string | null;
    description: string | null;
    list_label: string | null;
};

/** Uma página oficial da lei (Diário da República). */
export type OfficialSource = { label: string; url: string };

export type Props = {
    legalFramework: {
        code: string;
        title: string;
        legal_reference: string;
        wording: string;
        status: string;
        valid_from: string | null;
        valid_until: string | null;
        sources: OfficialSource[];
    } | null;
    upcomingFramework: {
        title: string;
        wording: string;
        valid_from: string | null;
        sources: OfficialSource[];
    } | null;
    levels: ReferenceLevel[];
    adaptations: ReferenceAdaptation[];
    practiceGuide: {
        title: string;
        publisher: string;
        document_url: string;
        page_url: string;
    } | null;
};

const props = defineProps<Props>();

/** As páginas oficiais do referencial em vigor e, sem repetir, as do que se segue. */
const officialSources = computed<OfficialSource[]>(() => {
    const all = [
        ...(props.legalFramework?.sources ?? []),
        ...(props.upcomingFramework?.sources ?? []),
    ];

    return all.filter(
        (source, index) =>
            all.findIndex((other) => other.url === source.url) === index,
    );
});

const query = ref('');

/** Sem maiúsculas nem acentos: «adaptacao» encontra «adaptação». */
function fold(value: string | null | undefined): string {
    return (value ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

const needle = computed(() => fold(query.value).trim());

function matches(...parts: (string | null | undefined)[]): boolean {
    return (
        needle.value === '' ||
        fold(parts.filter(Boolean).join(' ')).includes(needle.value)
    );
}

function date(value: string | null): string {
    if (!value) {
        return '';
    }

    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

const visibleLevels = computed(() =>
    props.levels
        .map((level) => ({
            ...level,
            measures: level.measures.filter((measure) =>
                matches(
                    measure.label,
                    measure.designation,
                    measure.citation,
                    measure.short_citation,
                    measure.description,
                    level.group_label,
                    level.label,
                ),
            ),
        }))
        .filter((level) => level.measures.length > 0),
);

/**
 * Só as adaptações que a lei nomeia (com referência) integram o catálogo desta página. As outras
 * acomodações e estratégias pedagógicas continuam nos formulários de adaptações, mas não aqui:
 * ficam fora da lista, da pesquisa e da contagem.
 */
const visibleAdaptations = computed(() =>
    props.adaptations
        .filter((adaptation) => adaptation.short_citation !== null)
        .filter((adaptation) =>
            matches(
                adaptation.label,
                adaptation.designation,
                adaptation.citation,
                adaptation.short_citation,
                adaptation.description,
                adaptation.list_label,
                adaptation.group_label,
            ),
        ),
);

/** As que a lei nomeia, por lista do artigo 28.º, pela ordem do artigo. */
const legalAdaptationLists = computed(() => {
    const lists: { label: string; items: ReferenceAdaptation[] }[] = [];

    for (const adaptation of visibleAdaptations.value) {
        const label = adaptation.list_label ?? adaptation.group_label;
        const list = lists.find((candidate) => candidate.label === label);

        if (list) {
            list.items.push(adaptation);
        } else {
            lists.push({ label, items: [adaptation] });
        }
    }

    return lists;
});

/** Itens com a descrição aberta (chave por medida/adaptação). Recolhidos por omissão. */
const expanded = ref<Set<string>>(new Set());

/** Com pesquisa ativa, os encontrados aparecem abertos, para se ver porque corresponderam. */
const searching = computed(() => needle.value !== '');

const measureKey = (level: ReferenceLevel, measure: ReferenceMeasure) =>
    `m:${level.value}:${measure.value}`;
const adaptationKey = (adaptation: ReferenceAdaptation) =>
    `a:${adaptation.value}`;

function isOpen(key: string): boolean {
    return searching.value || expanded.value.has(key);
}

function toggle(key: string): void {
    const next = new Set(expanded.value);

    if (!next.delete(key)) {
        next.add(key);
    }

    expanded.value = next;
}

/** As chaves dos itens visíveis que têm descrição para abrir. */
const expandableKeys = computed(() => [
    ...visibleLevels.value.flatMap((level) =>
        level.measures
            .filter((measure) => measure.description)
            .map((measure) => measureKey(level, measure)),
    ),
    ...visibleAdaptations.value
        .filter((adaptation) => adaptation.description)
        .map(adaptationKey),
]);

/** Caixas abertas (só conta abaixo de lg: em lg+ estão sempre abertas). */
const openBoxes = ref<Set<string>>(new Set());

const levelBoxKey = (level: ReferenceLevel) => `box:${level.value}`;
const adaptationsBoxKey = 'box:adaptations';

const boxKeys = computed(() => [
    ...visibleLevels.value.map(levelBoxKey),
    ...(legalAdaptationLists.value.length > 0 ? [adaptationsBoxKey] : []),
]);

function isBoxOpen(key: string): boolean {
    return searching.value || openBoxes.value.has(key);
}

function toggleBox(key: string): void {
    const next = new Set(openBoxes.value);

    if (!next.delete(key)) {
        next.add(key);
    }

    openBoxes.value = next;
}

const allExpanded = computed(
    () =>
        expandableKeys.value.length > 0 &&
        expandableKeys.value.every((key) => expanded.value.has(key)) &&
        boxKeys.value.every((key) => openBoxes.value.has(key)),
);

function toggleAll(): void {
    const collapse = allExpanded.value;

    expanded.value = collapse ? new Set() : new Set(expandableKeys.value);
    openBoxes.value = collapse ? new Set() : new Set(boxKeys.value);
}

const boxButtonClass =
    'flex min-h-11 w-full items-center justify-between gap-2 rounded-md text-left text-base font-semibold focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none lg:pointer-events-none lg:min-h-0';

const total = computed(
    () =>
        visibleLevels.value.reduce(
            (sum, level) => sum + level.measures.length,
            0,
        ) + visibleAdaptations.value.length,
);
</script>

<template>
    <Head title="Consultar medidas e adaptações" />

    <div class="mx-auto w-full max-w-6xl space-y-4 p-4">
        <PageHeader
            title="Consultar medidas e adaptações"
            description="O referencial legal das medidas de suporte à aprendizagem e das adaptações ao processo de avaliação."
        />

        <p
            class="flex items-start gap-2 rounded-xl border border-border bg-muted/40 p-3 text-sm"
            data-testid="reference-notice"
        >
            <Info
                class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
            <span>
                Isto é uma <strong>consulta</strong>: serve para ler o que o
                referencial prevê. Nada fica registado e nenhuma medida é
                aplicada a um aluno a partir daqui.
            </span>
        </p>

        <EmptyState
            v-if="!legalFramework"
            title="Ainda não há um referencial legal para a sua organização."
            description="O Lapispro não tem as medidas e as adaptações previstas para a jurisdição desta organização."
            :icon="BookOpenText"
        />

        <template v-else>
            <section
                class="space-y-1 text-sm"
                data-testid="reference-framework"
                aria-label="Referencial em vigor"
            >
                <p>
                    <span class="font-semibold">Referencial em vigor:</span>
                    {{ legalFramework.title }} ({{ legalFramework.wording }}),
                    desde {{ date(legalFramework.valid_from)
                    }}<template v-if="legalFramework.valid_until">
                        até {{ date(legalFramework.valid_until) }}</template
                    >.
                </p>
                <p
                    v-if="upcomingFramework"
                    class="text-muted-foreground"
                    data-testid="reference-upcoming"
                >
                    A partir de
                    {{ date(upcomingFramework.valid_from) }} aplica-se
                    {{ upcomingFramework.title }} ({{
                        upcomingFramework.wording
                    }}). Esta página passa a mostrá-lo nessa data; até lá mostra
                    o que está em vigor.
                </p>
                <div
                    v-if="officialSources.length > 0"
                    data-testid="reference-sources"
                >
                    <p class="font-semibold">Legislação oficial:</p>
                    <ul class="mt-1 space-y-1">
                        <li v-for="source in officialSources" :key="source.url">
                            <a
                                :href="source.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex min-h-11 items-center gap-1 text-primary underline underline-offset-2 hover:no-underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                            >
                                {{ source.label }}
                                <ExternalLink
                                    class="size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                <span class="sr-only"
                                    >(abre noutro separador)</span
                                >
                            </a>
                        </li>
                    </ul>
                </div>
                <p
                    v-if="practiceGuide"
                    class="text-xs text-muted-foreground"
                    data-testid="reference-practice-guide"
                >
                    <a
                        :href="practiceGuide.document_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-11 items-center gap-1 text-primary underline underline-offset-2 hover:no-underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                    >
                        {{ practiceGuide.title }} —
                        {{ practiceGuide.publisher }}
                        <ExternalLink
                            class="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="sr-only">(abre noutro separador)</span>
                    </a>
                    ·
                    <a
                        :href="practiceGuide.page_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-11 items-center gap-1 text-primary underline underline-offset-2 hover:no-underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                    >
                        página do guia (versões mais recentes)
                        <ExternalLink
                            class="size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        <span class="sr-only">(abre noutro separador)</span>
                    </a>
                    <br />
                    O guia é publicado por módulos e vai sendo atualizado na
                    página institucional.
                </p>
            </section>

            <div class="relative">
                <label for="reference-search" class="sr-only"
                    >Pesquisar medidas e adaptações</label
                >
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    id="reference-search"
                    v-model="query"
                    type="search"
                    class="min-h-11 pr-11 pl-9 [&::-webkit-search-cancel-button]:appearance-none"
                    placeholder="Pesquisar por nome, artigo ou descrição (por exemplo, «tempo» ou «art. 10»)"
                    autocomplete="off"
                />
                <Button
                    v-if="query !== ''"
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="absolute top-1/2 right-1 size-9 -translate-y-1/2"
                    aria-label="Limpar a pesquisa"
                    @click="query = ''"
                >
                    <X class="size-4" aria-hidden="true" />
                </Button>
            </div>
            <p
                class="text-sm text-muted-foreground"
                role="status"
                data-testid="reference-count"
            >
                {{ total === 1 ? '1 resultado' : `${total} resultados` }}
            </p>

            <p
                v-if="total === 0"
                class="rounded-xl border border-dashed border-border p-4 text-sm text-muted-foreground"
                data-testid="reference-none"
            >
                Nenhuma medida ou adaptação corresponde à pesquisa.
            </p>

            <div
                v-if="expandableKeys.length > 0 && !searching"
                class="flex justify-end"
            >
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="min-h-11 text-muted-foreground sm:min-h-0"
                    data-testid="reference-toggle-all"
                    @click="toggleAll"
                >
                    {{ allExpanded ? 'Recolher tudo' : 'Expandir tudo' }}
                </Button>
            </div>

            <div
                v-if="visibleLevels.length > 0"
                class="grid gap-4 lg:grid-cols-3 lg:items-start"
            >
                <section
                    v-for="level in visibleLevels"
                    :key="level.value"
                    class="space-y-2 rounded-xl border border-border p-3"
                    :aria-labelledby="`reference-level-${level.value}`"
                    :data-testid="`reference-level-${level.value}`"
                >
                    <h3 :id="`reference-level-${level.value}`">
                        <button
                            type="button"
                            :class="boxButtonClass"
                            :aria-expanded="isBoxOpen(levelBoxKey(level))"
                            :aria-controls="`box-${level.value}`"
                            data-testid="reference-box-toggle"
                            @click="toggleBox(levelBoxKey(level))"
                        >
                            <span>
                                {{ level.group_label }}
                                <span
                                    class="text-sm font-normal text-muted-foreground"
                                    data-testid="reference-level-count"
                                    >({{ level.measures.length }})</span
                                >
                            </span>
                            <ChevronDown
                                class="size-4 shrink-0 transition-transform lg:hidden"
                                :class="
                                    isBoxOpen(levelBoxKey(level))
                                        ? 'rotate-180'
                                        : ''
                                "
                                aria-hidden="true"
                            />
                        </button>
                    </h3>
                    <ul
                        :id="`box-${level.value}`"
                        class="divide-y divide-border"
                        :class="
                            isBoxOpen(levelBoxKey(level))
                                ? ''
                                : 'hidden lg:block'
                        "
                        data-testid="reference-box-content"
                    >
                        <li
                            v-for="measure in level.measures"
                            :key="measure.value"
                            class="space-y-1 py-2"
                            data-testid="reference-item"
                        >
                            <p class="font-medium wrap-anywhere">
                                {{ measure.label }}
                            </p>
                            <p
                                v-if="measure.short_citation"
                                class="text-xs text-muted-foreground"
                            >
                                {{ measure.short_citation }}
                            </p>
                            <div v-if="measure.description">
                                <button
                                    type="button"
                                    class="inline-flex min-h-11 items-center gap-1 rounded-md text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                                    :aria-expanded="
                                        isOpen(measureKey(level, measure))
                                    "
                                    :aria-controls="`desc-${measureKey(level, measure)}`"
                                    @click="toggle(measureKey(level, measure))"
                                >
                                    <ChevronDown
                                        class="size-3.5 transition-transform"
                                        :class="
                                            isOpen(measureKey(level, measure))
                                                ? 'rotate-180'
                                                : ''
                                        "
                                        aria-hidden="true"
                                    />
                                    {{
                                        isOpen(measureKey(level, measure))
                                            ? 'Ocultar descrição'
                                            : 'Ver descrição'
                                    }}
                                </button>
                                <p
                                    v-if="isOpen(measureKey(level, measure))"
                                    :id="`desc-${measureKey(level, measure)}`"
                                    class="text-sm text-muted-foreground"
                                    data-testid="reference-description"
                                >
                                    {{ measure.description }}
                                </p>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>

            <section
                v-if="legalAdaptationLists.length > 0"
                class="space-y-3 rounded-xl border border-border p-3"
                aria-labelledby="reference-adaptations"
                data-testid="reference-adaptations"
            >
                <h3 id="reference-adaptations">
                    <button
                        type="button"
                        :class="boxButtonClass"
                        :aria-expanded="isBoxOpen(adaptationsBoxKey)"
                        aria-controls="box-adaptations"
                        data-testid="reference-box-toggle"
                        @click="toggleBox(adaptationsBoxKey)"
                    >
                        <span>
                            {{ legalAdaptationLists[0].items[0].group_label }}
                            <span
                                class="text-sm font-normal text-muted-foreground"
                                >({{ visibleAdaptations.length }})</span
                            >
                        </span>
                        <ChevronDown
                            class="size-4 shrink-0 transition-transform lg:hidden"
                            :class="
                                isBoxOpen(adaptationsBoxKey) ? 'rotate-180' : ''
                            "
                            aria-hidden="true"
                        />
                    </button>
                </h3>
                <div
                    id="box-adaptations"
                    class="grid gap-4 md:grid-cols-2 md:items-start"
                    :class="
                        isBoxOpen(adaptationsBoxKey) ? '' : 'hidden lg:grid'
                    "
                    data-testid="reference-box-content"
                >
                    <div
                        v-for="list in legalAdaptationLists"
                        :key="list.label"
                        class="space-y-1"
                    >
                        <h4 class="text-sm font-medium text-muted-foreground">
                            {{ list.label }}
                        </h4>
                        <ul class="divide-y divide-border">
                            <li
                                v-for="adaptation in list.items"
                                :key="adaptation.value"
                                class="space-y-1 py-2"
                                data-testid="reference-item"
                            >
                                <p class="font-medium wrap-anywhere">
                                    {{ adaptation.label }}
                                </p>
                                <p
                                    v-if="adaptation.short_citation"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ adaptation.short_citation }}
                                </p>
                                <div v-if="adaptation.description">
                                    <button
                                        type="button"
                                        class="inline-flex min-h-11 items-center gap-1 rounded-md text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                                        :aria-expanded="
                                            isOpen(adaptationKey(adaptation))
                                        "
                                        :aria-controls="`desc-${adaptationKey(adaptation)}`"
                                        @click="
                                            toggle(adaptationKey(adaptation))
                                        "
                                    >
                                        <ChevronDown
                                            class="size-3.5 transition-transform"
                                            :class="
                                                isOpen(
                                                    adaptationKey(adaptation),
                                                )
                                                    ? 'rotate-180'
                                                    : ''
                                            "
                                            aria-hidden="true"
                                        />
                                        {{
                                            isOpen(adaptationKey(adaptation))
                                                ? 'Ocultar descrição'
                                                : 'Ver descrição'
                                        }}
                                    </button>
                                    <p
                                        v-if="isOpen(adaptationKey(adaptation))"
                                        :id="`desc-${adaptationKey(adaptation)}`"
                                        class="text-sm text-muted-foreground"
                                        data-testid="reference-description"
                                    >
                                        {{ adaptation.description }}
                                    </p>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <p
                class="text-xs text-muted-foreground"
                data-testid="reference-practical-note"
            >
                As outras acomodações e estratégias pedagógicas, sem referência
                na lei, continuam disponíveis ao registar adaptações para um
                aluno.
            </p>
        </template>
    </div>
</template>
