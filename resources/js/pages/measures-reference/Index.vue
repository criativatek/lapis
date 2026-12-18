<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { BookOpenText, ExternalLink, Info, Search, X } from '@lucide/vue';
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
    upcomingFramework: { title: string; wording: string; valid_from: string | null; sources: OfficialSource[] } | null;
    levels: ReferenceLevel[];
    adaptations: ReferenceAdaptation[];
};

const props = defineProps<Props>();

/** As páginas oficiais do referencial em vigor e, sem repetir, as do que se segue. */
const officialSources = computed<OfficialSource[]>(() => {
    const all = [...(props.legalFramework?.sources ?? []), ...(props.upcomingFramework?.sources ?? [])];

    return all.filter((source, index) => all.findIndex((other) => other.url === source.url) === index);
});

const query = ref('');

/** Sem maiúsculas nem acentos: «adaptacao» encontra «adaptação». */
function fold(value: string | null | undefined): string {
    return (value ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

const needle = computed(() => fold(query.value).trim());

function matches(...parts: (string | null | undefined)[]): boolean {
    return needle.value === '' || fold(parts.filter(Boolean).join(' ')).includes(needle.value);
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
                matches(measure.label, measure.designation, measure.citation, measure.short_citation, measure.description, level.group_label, level.label),
            ),
        }))
        .filter((level) => level.measures.length > 0),
);

const visibleAdaptations = computed(() =>
    props.adaptations.filter((adaptation) =>
        matches(adaptation.label, adaptation.designation, adaptation.citation, adaptation.short_citation, adaptation.description, adaptation.list_label, adaptation.group_label),
    ),
);

/** As que a lei nomeia, por lista do artigo 28.º, pela ordem do artigo. */
const legalAdaptationLists = computed(() => {
    const lists: { label: string; items: ReferenceAdaptation[] }[] = [];

    for (const adaptation of visibleAdaptations.value.filter((item) => item.short_citation !== null)) {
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

/** As opções práticas que nenhuma redação da lei nomeia: sem artigo, e ditas como tal. */
const practicalAdaptations = computed(() => visibleAdaptations.value.filter((item) => item.short_citation === null));

const practicalLabel = computed(() => practicalAdaptations.value[0]?.group_label ?? 'Outras acomodações e estratégias pedagógicas');

const total = computed(
    () => visibleLevels.value.reduce((sum, level) => sum + level.measures.length, 0) + visibleAdaptations.value.length,
);
</script>

<template>
    <Head title="Consultar medidas e adaptações" />

    <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
        <PageHeader title="Consultar medidas e adaptações" description="O referencial legal das medidas de suporte à aprendizagem e das adaptações ao processo de avaliação." />

        <p class="flex items-start gap-2 rounded-xl border border-border bg-muted/40 p-3 text-sm" data-testid="reference-notice">
            <Info class="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            <span>
                Isto é uma <strong>consulta</strong>: serve para ler o que o referencial prevê. Nada fica registado e nenhuma medida é aplicada a um aluno a partir daqui.
            </span>
        </p>

        <EmptyState
            v-if="!legalFramework"
            title="Ainda não há um referencial legal para a sua organização."
            description="O Lapispro não tem as medidas e as adaptações previstas para a jurisdição desta organização."
            :icon="BookOpenText"
        />

        <template v-else>
            <section class="space-y-1 text-sm" data-testid="reference-framework" aria-label="Referencial em vigor">
                <p>
                    <span class="font-semibold">Referencial em vigor:</span>
                    {{ legalFramework.title }} ({{ legalFramework.wording }}), desde {{ date(legalFramework.valid_from) }}<template v-if="legalFramework.valid_until"> até {{ date(legalFramework.valid_until) }}</template>.
                </p>
                <p v-if="upcomingFramework" class="text-muted-foreground" data-testid="reference-upcoming">
                    A partir de {{ date(upcomingFramework.valid_from) }} aplica-se {{ upcomingFramework.title }} ({{ upcomingFramework.wording }}). Esta página passa a mostrá-lo nessa data; até lá mostra o que está em vigor.
                </p>
                <div v-if="officialSources.length > 0" data-testid="reference-sources">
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
                                <ExternalLink class="size-3.5 shrink-0" aria-hidden="true" />
                                <span class="sr-only">(abre noutro separador)</span>
                            </a>
                        </li>
                    </ul>
                </div>
            </section>

            <div class="relative">
                <label for="reference-search" class="sr-only">Pesquisar medidas e adaptações</label>
                <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                <Input id="reference-search" v-model="query" type="search" class="min-h-11 pr-11 pl-9" placeholder="Pesquisar por nome, artigo ou descrição (por exemplo, «tempo» ou «art. 10»)" autocomplete="off" />
                <Button v-if="query !== ''" type="button" variant="ghost" size="icon" class="absolute top-1/2 right-1 size-9 -translate-y-1/2" aria-label="Limpar a pesquisa" @click="query = ''">
                    <X class="size-4" aria-hidden="true" />
                </Button>
            </div>
            <p class="text-sm text-muted-foreground" role="status" data-testid="reference-count">
                {{ total === 1 ? '1 resultado' : `${total} resultados` }}
            </p>

            <p v-if="total === 0" class="rounded-xl border border-dashed border-border p-4 text-sm text-muted-foreground" data-testid="reference-none">
                Nenhuma medida ou adaptação corresponde à pesquisa.
            </p>

            <section v-for="level in visibleLevels" :key="level.value" class="space-y-2" :aria-labelledby="`reference-level-${level.value}`" :data-testid="`reference-level-${level.value}`">
                <h3 :id="`reference-level-${level.value}`" class="text-base font-semibold">{{ level.group_label }}</h3>
                <ul class="divide-y divide-border rounded-xl border border-border">
                    <li v-for="measure in level.measures" :key="measure.value" class="space-y-1 p-3" data-testid="reference-item">
                        <p class="font-medium wrap-anywhere">{{ measure.label }}</p>
                        <p v-if="measure.short_citation" class="text-xs text-muted-foreground">{{ measure.short_citation }}</p>
                        <p v-if="measure.description" class="text-sm text-muted-foreground">{{ measure.description }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="legalAdaptationLists.length > 0" class="space-y-3" aria-labelledby="reference-adaptations" data-testid="reference-adaptations">
                <h3 id="reference-adaptations" class="text-base font-semibold">{{ legalAdaptationLists[0].items[0].group_label }}</h3>
                <div v-for="list in legalAdaptationLists" :key="list.label" class="space-y-1">
                    <h4 class="text-sm font-medium text-muted-foreground">{{ list.label }}</h4>
                    <ul class="divide-y divide-border rounded-xl border border-border">
                        <li v-for="adaptation in list.items" :key="adaptation.value" class="space-y-1 p-3" data-testid="reference-item">
                            <p class="font-medium wrap-anywhere">{{ adaptation.label }}</p>
                            <p v-if="adaptation.short_citation" class="text-xs text-muted-foreground">{{ adaptation.short_citation }}</p>
                            <p v-if="adaptation.description" class="text-sm text-muted-foreground">{{ adaptation.description }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="practicalAdaptations.length > 0" class="space-y-2" aria-labelledby="reference-practical" data-testid="reference-practical">
                <h3 id="reference-practical" class="text-base font-semibold">{{ practicalLabel }}</h3>
                <p class="text-sm text-muted-foreground">Opções práticas de uso corrente que a lei não nomeia: não têm artigo nem alínea.</p>
                <ul class="divide-y divide-border rounded-xl border border-border">
                    <li v-for="adaptation in practicalAdaptations" :key="adaptation.value" class="space-y-1 p-3" data-testid="reference-item">
                        <p class="font-medium wrap-anywhere">{{ adaptation.label }}</p>
                        <p v-if="adaptation.description" class="text-sm text-muted-foreground">{{ adaptation.description }}</p>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
