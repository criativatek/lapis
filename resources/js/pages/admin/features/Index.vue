<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Download, TriangleAlert } from '@lucide/vue';
import {
    computed,
    onBeforeUnmount,
    reactive,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import PageHeader from '@/components/PageHeader.vue';
import TableShell from '@/components/TableShell.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { formatDate, stateClasses } from './types';
import type { FeatureRow, Options } from './types';

/**
 * Admin > Funcionalidades — o que existe, o que está disponível e o que está à espera.
 * Só consulta: não há aqui nenhum interruptor. Os filtros são do servidor, para o CSV levar
 * exatamente as linhas que estão no ecrã.
 */
const props = defineProps<{
    rows: FeatureRow[];
    indicators: { key: string; label: string; count: number }[];
    options: Options;
    filters: Record<string, string>;
    version: string;
}>();

const FIELDS = [
    'q',
    'view',
    'area',
    'state',
    'version',
    'plan',
    'owner',
    'priority',
    'reason',
    'review',
    'sort',
    'direction',
] as const;

const form = reactive(
    Object.fromEntries(
        FIELDS.map((field) => [field, props.filters[field] ?? '']),
    ) as Record<(typeof FIELDS)[number], string>,
);

const selects = computed(() => [
    { key: 'area' as const, label: 'Área', options: props.options.areas },
    { key: 'state' as const, label: 'Estado', options: props.options.states },
    {
        key: 'version' as const,
        label: 'Versão',
        options: props.options.versions,
    },
    { key: 'plan' as const, label: 'Plano', options: props.options.plans },
    {
        key: 'owner' as const,
        label: 'Responsável',
        options: props.options.owners,
    },
    {
        key: 'priority' as const,
        label: 'Prioridade',
        options: props.options.priorities,
    },
    { key: 'reason' as const, label: 'Motivo', options: props.options.reasons },
    {
        key: 'review' as const,
        label: 'Reapreciação',
        options: props.options.reviews,
    },
]);

const activeSelects = computed(
    () => selects.value.filter((select) => form[select.key] !== '').length,
);
// Os filtros menos usados começam fechados; abrem-se se já houver algum escolhido.
const showFilters = ref(activeSelects.value > 0);
// No telemóvel os indicadores secundários também começam recolhidos; com um escolhido, abrem.
const showIndicators = ref(
    !['', 'unavailable', 'awaiting'].includes(form.view),
);
const filtering = computed(() =>
    FIELDS.some(
        (field) => !['sort', 'direction'].includes(field) && form[field] !== '',
    ),
);

const highlighted = computed(() =>
    props.indicators.filter(
        (item) => item.key === 'unavailable' || item.key === 'awaiting',
    ),
);
const cards = computed(() =>
    props.indicators.filter(
        (item) => item.key !== 'unavailable' && item.key !== 'awaiting',
    ),
);

function query(): Record<string, string> {
    return Object.fromEntries(
        Object.entries(form).filter(([, value]) => value !== ''),
    );
}

const exportHref = computed(() => {
    const search = new URLSearchParams(query()).toString();

    return search === ''
        ? '/admin/features/export'
        : `/admin/features/export?${search}`;
});

function apply(): void {
    router.get('/admin/features', query(), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

let timer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => form.q,
    () => {
        clearTimeout(timer);
        timer = setTimeout(apply, 300);
    },
);

// Sair antes de a pesquisa disparar não pode trazer a pessoa de volta à lista.
onBeforeUnmount(() => clearTimeout(timer));

const results = useTemplateRef<HTMLElement>('results');

function showView(key: string): void {
    form.view = key === 'total' || form.view === key ? '' : key;
    apply();

    // No telemóvel a lista fica abaixo dos indicadores: sem isto o toque não se via.
    if (window.matchMedia?.('(max-width: 767px)').matches) {
        results.value?.scrollIntoView({ block: 'start' });
    }
}

function clear(): void {
    for (const field of FIELDS) {
        form[field] = '';
    }

    clearTimeout(timer);
    apply();
}

function pressed(key: string): boolean {
    return key === 'total' ? form.view === '' : form.view === key;
}
</script>

<template>
    <Head title="Funcionalidades" />

    <div class="space-y-5 p-4 md:p-6">
        <PageHeader
            variant="small"
            title="Funcionalidades"
            :description="`O que existe, o que está disponível e o que está à espera, nesta instalação (versão ${version}). Esta área não liga nem desliga nada.`"
        >
            <template #actions>
                <Button as-child variant="outline" class="min-h-11 md:min-h-0">
                    <a :href="exportHref" data-test="features-export"
                        ><Download class="size-4" /> Exportar CSV</a
                    >
                </Button>
            </template>
        </PageHeader>

        <div
            class="flex flex-wrap gap-2"
            role="group"
            aria-label="Filtros principais"
        >
            <Button
                v-for="item in highlighted"
                :key="item.key"
                type="button"
                class="min-h-11"
                :variant="pressed(item.key) ? 'default' : 'outline'"
                :aria-pressed="pressed(item.key)"
                :data-test="`view-${item.key}`"
                @click="showView(item.key)"
            >
                {{ item.label }}
                <span class="font-semibold tabular-nums">{{ item.count }}</span>
            </Button>
        </div>

        <div>
            <Button
                type="button"
                variant="outline"
                class="min-h-11 sm:hidden"
                :aria-expanded="showIndicators"
                data-test="features-indicators"
                @click="showIndicators = !showIndicators"
            >
                {{ showIndicators ? 'Esconder indicadores' : 'Indicadores' }}
            </Button>
            <div
                class="grid grid-cols-2 gap-2 max-sm:mt-2 sm:grid-cols-3 xl:grid-cols-5"
                :class="showIndicators ? '' : 'max-sm:hidden'"
                role="group"
                aria-label="Indicadores"
            >
                <button
                    v-for="item in cards"
                    :key="item.key"
                    type="button"
                    class="min-h-11 rounded-lg border px-3 py-2 text-left transition-colors hover:bg-muted/40"
                    :class="[
                        pressed(item.key)
                            ? 'border-primary bg-accent'
                            : 'border-border',
                        item.count === 0 && !pressed(item.key)
                            ? 'max-sm:hidden'
                            : '',
                    ]"
                    :aria-pressed="pressed(item.key)"
                    :data-test="`view-${item.key}`"
                    @click="showView(item.key)"
                >
                    <span
                        class="block text-lg font-semibold tabular-nums"
                        :class="item.count === 0 ? 'text-muted-foreground' : ''"
                        >{{ item.count }}</span
                    >
                    <span class="block text-xs text-muted-foreground">{{
                        item.label
                    }}</span>
                </button>
            </div>
            <p
                class="mt-2 text-xs text-muted-foreground"
                :class="showIndicators ? '' : 'max-sm:hidden'"
            >
                Uma funcionalidade pode contar em mais do que um indicador.
                «Suspensas» e «A aguardar a minha decisão» vêm do acompanhamento
                registado à mão.
            </p>
        </div>

        <div class="space-y-3">
            <div class="flex flex-wrap items-end gap-2">
                <label class="min-w-48 flex-1 text-xs text-muted-foreground">
                    Pesquisar
                    <Input
                        v-model="form.q"
                        type="search"
                        class="mt-1"
                        placeholder="Nome, descrição ou área"
                        data-test="features-search"
                    />
                </label>
                <label class="text-xs text-muted-foreground">
                    Ordenar por
                    <NativeSelect
                        v-model="form.sort"
                        class="mt-1 w-40"
                        @change="apply"
                    >
                        <option value="">Área do catálogo</option>
                        <option
                            v-for="option in options.sorts"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </label>
                <label v-if="form.sort" class="text-xs text-muted-foreground">
                    Sentido
                    <NativeSelect
                        v-model="form.direction"
                        class="mt-1 w-32"
                        @change="apply"
                    >
                        <option value="">Crescente</option>
                        <option value="desc">Decrescente</option>
                    </NativeSelect>
                </label>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 md:min-h-0"
                    :aria-expanded="showFilters"
                    @click="showFilters = !showFilters"
                >
                    Filtros<span v-if="activeSelects">
                        ({{ activeSelects }})</span
                    >
                </Button>
                <Button
                    v-if="filtering"
                    type="button"
                    variant="ghost"
                    class="min-h-11 md:min-h-0"
                    data-test="features-clear"
                    @click="clear"
                    >Limpar</Button
                >
            </div>

            <div
                v-if="showFilters"
                class="grid grid-cols-2 gap-2 sm:grid-cols-4"
            >
                <label
                    v-for="select in selects"
                    :key="select.key"
                    class="text-xs text-muted-foreground"
                >
                    {{ select.label }}
                    <NativeSelect
                        v-model="form[select.key]"
                        class="mt-1"
                        :data-test="`filter-${select.key}`"
                        @change="apply"
                    >
                        <option value="">Todos</option>
                        <option
                            v-for="option in select.options"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </label>
            </div>

            <p
                ref="results"
                class="scroll-mt-4 text-sm text-muted-foreground"
                role="status"
            >
                {{ rows.length }}
                {{ rows.length === 1 ? 'funcionalidade' : 'funcionalidades' }}
            </p>
        </div>

        <p
            v-if="rows.length === 0"
            class="rounded-xl border border-border p-6 text-center text-sm text-muted-foreground"
        >
            Nenhuma funcionalidade corresponde. Limpe os filtros para ver todas.
        </p>

        <template v-else>
            <!-- Telemóvel: uma ficha por linha, sem deslizar de lado. -->
            <ul class="space-y-2 md:hidden">
                <li v-for="row in rows" :key="row.id">
                    <Link
                        :href="`/admin/features/${row.id}`"
                        class="block rounded-lg border border-border p-3 hover:bg-muted/40"
                    >
                        <span class="flex items-start justify-between gap-2">
                            <span class="font-medium">{{ row.name }}</span>
                            <span
                                class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium"
                                :class="stateClasses(row.state)"
                                >{{ row.state_label }}</span
                            >
                        </span>
                        <span
                            class="mt-1 block text-xs text-muted-foreground"
                            >{{ row.area }}</span
                        >
                        <span
                            class="mt-1 block text-sm [overflow-wrap:anywhere]"
                            >{{ row.explanation }}</span
                        >
                        <span
                            v-if="row.followup?.next_step"
                            class="mt-1 block text-xs text-muted-foreground"
                            >A seguir: {{ row.followup.next_step }}</span
                        >
                        <span
                            v-if="row.incoherences.length"
                            class="mt-1 flex items-start gap-1 text-xs text-amber-800 dark:text-amber-300"
                        >
                            <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                            {{ row.incoherences[0] }}
                        </span>
                    </Link>
                </li>
            </ul>

            <TableShell class="hidden md:block">
                <template #head>
                    <tr>
                        <th class="px-3 py-2 font-medium">Funcionalidade</th>
                        <th class="px-3 py-2 font-medium">Estado</th>
                        <th class="px-3 py-2 font-medium">Porquê</th>
                        <th class="px-3 py-2 font-medium">Acompanhamento</th>
                        <th class="px-3 py-2 font-medium">Versão</th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="row in rows" :key="row.id" class="align-top">
                        <td class="px-3 py-2">
                            <Link
                                :href="`/admin/features/${row.id}`"
                                class="font-medium text-primary underline-offset-4 hover:underline"
                                >{{ row.name }}</Link
                            >
                            <div class="text-xs text-muted-foreground">
                                {{ row.area }}
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            <span
                                class="inline-block rounded-full px-2 py-0.5 text-xs font-medium"
                                :class="stateClasses(row.state)"
                                >{{ row.state_label }}</span
                            >
                        </td>
                        <td class="max-w-sm px-3 py-2 [overflow-wrap:anywhere]">
                            {{ row.explanation }}
                            <div
                                v-for="incoherence in row.incoherences"
                                :key="incoherence"
                                class="mt-1 flex items-start gap-1 text-xs text-amber-800 dark:text-amber-300"
                            >
                                <TriangleAlert
                                    class="mt-0.5 size-3.5 shrink-0"
                                />
                                {{ incoherence }}
                            </div>
                        </td>
                        <td class="max-w-xs px-3 py-2 text-xs">
                            <div v-if="row.followup?.owner_label">
                                {{ row.followup.owner_label }}
                            </div>
                            <div
                                v-if="row.followup?.next_step"
                                class="text-muted-foreground"
                            >
                                {{ row.followup.next_step }}
                            </div>
                            <div
                                v-if="row.followup?.review_on"
                                :class="
                                    row.overdue
                                        ? 'font-medium text-amber-800 dark:text-amber-300'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{
                                    row.overdue
                                        ? 'Reapreciação ultrapassada:'
                                        : 'Reapreciar:'
                                }}
                                {{ formatDate(row.followup.review_on) }}
                            </div>
                            <div v-if="row.stale" class="text-muted-foreground">
                                {{
                                    row.followup
                                        ? 'Sem acompanhamento há mais de 30 dias'
                                        : 'Sem acompanhamento registado'
                                }}
                            </div>
                        </td>
                        <td
                            class="px-3 py-2 text-xs text-muted-foreground tabular-nums"
                        >
                            {{ row.version ?? '—' }}
                        </td>
                    </tr>
                </template>
            </TableShell>
        </template>
    </div>
</template>
