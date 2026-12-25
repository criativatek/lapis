<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Archive, BookOpen, ExternalLink, Pencil, RotateCcw, Share2, Star, Users } from '@lucide/vue';
import { computed, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import LibraryTabs from '@/components/accompaniment/LibraryTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { resourceHost, safeResourceUrl } from '@/lib/pedagogicalResources';
import type { Option, PedagogicalResourceRow } from '@/lib/pedagogicalResources';

/**
 * «Acompanhamento → Biblioteca» (E13, EE17, primeira versão; docs/domain-model.md §10.24): o banco de
 * recursos e estratégias de quem acompanha — os seus (privados por omissão) e, numa instituição, os
 * que colegas partilharam com a escola, só leitura e com o nome do autor. Pesquisa e filtros por
 * tipo, área, etiqueta e favoritos; favoritos primeiro. Nunca por diagnóstico.
 *
 * Os recursos não são sobre alunos e a aplicação não guarda ficheiros: título, descrição, ligação
 * (abre noutra janela, sem dar acesso à página de origem), fonte e nota de licença.
 *
 * O título da página é genérico.
 */
export type Props = {
    view: 'mine' | 'shared';
    library: {
        rows: PedagogicalResourceRow[];
        archived: PedagogicalResourceRow[];
        truncated: boolean;
        tag_options: Option[];
        total: number;
    };
    filters: { q: string; kind: string | null; area: string | null; tag: string | null; favourites: boolean };
    options: { kinds: Option[]; areas: Option[] };
    canShare: boolean;
    area: { organization: boolean };
};

const props = defineProps<Props>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));

const q = ref(props.filters.q);
const kind = ref(props.filters.kind ?? '');
const areaFilter = ref(props.filters.area ?? '');
const tag = ref(props.filters.tag ?? '');
const favourites = ref(props.filters.favourites);

const base = computed(() => (props.view === 'shared' ? '/acompanhamento/biblioteca/escola' : '/acompanhamento/biblioteca'));
const filtered = computed(() => q.value.trim() !== '' || kind.value !== '' || areaFilter.value !== '' || tag.value !== '' || favourites.value);

function apply(): void {
    router.get(
        base.value,
        {
            ...(q.value.trim() !== '' ? { q: q.value.trim() } : {}),
            ...(kind.value !== '' ? { tipo: kind.value } : {}),
            ...(areaFilter.value !== '' ? { area: areaFilter.value } : {}),
            ...(tag.value !== '' ? { etiqueta: tag.value } : {}),
            ...(favourites.value ? { favoritos: 1 } : {}),
        },
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function clear(): void {
    q.value = '';
    kind.value = '';
    areaFilter.value = '';
    tag.value = '';
    favourites.value = false;
    apply();
}

function toggleFavouritesOnly(): void {
    favourites.value = !favourites.value;
    apply();
}

function setFavourite(resource: PedagogicalResourceRow): void {
    router.put(`/acompanhamento/biblioteca/${resource.ulid}/favorito`, { favourite: !resource.favourite }, { preserveScroll: true, preserveState: true });
}

function setShared(resource: PedagogicalResourceRow): void {
    router.put(`/acompanhamento/biblioteca/${resource.ulid}/partilha`, { shared: !resource.shared }, { preserveScroll: true, preserveState: true });
}

function archive(resource: PedagogicalResourceRow): void {
    router.post(`/acompanhamento/biblioteca/${resource.ulid}/arquivar`, {}, { preserveScroll: true, preserveState: true });
}

function restore(resource: PedagogicalResourceRow): void {
    router.post(`/acompanhamento/biblioteca/${resource.ulid}/reativar`, {}, { preserveScroll: true, preserveState: true });
}

function favouriteLabel(resource: PedagogicalResourceRow): string {
    return resource.favourite ? `Tirar «${resource.title}» dos favoritos` : `Marcar «${resource.title}» como favorito`;
}
</script>

<template>
    <Head title="Biblioteca" />

    <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="Recursos e estratégias para reutilizar no diário e nos objetivos." />

        <AccompanimentTabs current="library" :area="area" />

        <LibraryTabs :current="view === 'shared' ? 'shared' : 'resources'" :institution="canShare" />

        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 space-y-1">
                <h2 class="text-base font-semibold">{{ view === 'shared' ? 'Partilhados na escola' : 'Os meus recursos e estratégias' }}</h2>
                <p v-if="view === 'mine'" class="text-sm text-muted-foreground">
                    Só ficam visíveis para si, a não ser que os partilhe com a escola. Um recurso serve qualquer aluno: não escreva dados de alunos.
                    A aplicação não guarda ficheiros — registe a ligação e a fonte.
                </p>
                <p v-else class="text-sm text-muted-foreground">
                    Recursos que colegas escolheram partilhar com a escola. Só leitura: pode marcá-los como favoritos e referi-los nos
                    objetivos e no diário.
                </p>
            </div>
            <Button v-if="view === 'mine'" as-child class="min-h-11" :disabled="impersonating">
                <Link href="/acompanhamento/biblioteca/novo" data-testid="resource-new">Novo recurso</Link>
            </Button>
        </div>

        <form class="grid gap-2 rounded-xl border border-border p-3 sm:grid-cols-2 lg:grid-cols-4" role="search" data-testid="resource-filters" @submit.prevent="apply">
            <div class="grid gap-1 sm:col-span-2 lg:col-span-4">
                <label for="resource-q" class="text-xs text-muted-foreground">Procurar no título, na descrição e nas etiquetas</label>
                <div class="flex gap-2">
                    <Input id="resource-q" v-model="q" type="search" class="min-h-11 flex-1" placeholder="Por exemplo: pictogramas" data-testid="resource-q" />
                    <Button type="submit" variant="outline" class="min-h-11">Procurar</Button>
                </div>
            </div>
            <div class="grid gap-1">
                <label for="resource-kind" class="text-xs text-muted-foreground">Tipo</label>
                <NativeSelect id="resource-kind" v-model="kind" class="min-h-11" data-testid="resource-kind-filter" @change="apply">
                    <option value="">Todos</option>
                    <option v-for="option in options.kinds" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
            </div>
            <div class="grid gap-1">
                <label for="resource-area" class="text-xs text-muted-foreground">Área</label>
                <NativeSelect id="resource-area" v-model="areaFilter" class="min-h-11" @change="apply">
                    <option value="">Todas</option>
                    <option v-for="option in options.areas" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
            </div>
            <div class="grid gap-1">
                <label for="resource-tag" class="text-xs text-muted-foreground">Etiqueta</label>
                <NativeSelect id="resource-tag" v-model="tag" class="min-h-11" data-testid="resource-tag-filter" @change="apply">
                    <option value="">Todas</option>
                    <option v-for="option in library.tag_options" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
            </div>
            <div class="flex items-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 flex-1"
                    :aria-pressed="favourites"
                    data-testid="resource-favourites-only"
                    @click="toggleFavouritesOnly"
                >
                    <Star class="size-4" :class="favourites ? 'fill-current text-amber-500' : ''" aria-hidden="true" /> Só favoritos
                </Button>
                <Button v-if="filtered" type="button" variant="ghost" class="min-h-11" @click="clear">Limpar</Button>
            </div>
        </form>

        <p v-if="library.truncated" class="text-sm text-muted-foreground">Mostram-se os primeiros {{ library.rows.length }}: procure para encontrar os outros.</p>

        <EmptyState
            v-if="library.rows.length === 0"
            :icon="view === 'shared' ? Users : BookOpen"
            :title="
                filtered
                    ? 'Nenhum recurso com estes filtros.'
                    : view === 'shared'
                      ? 'Ainda nenhum colega partilhou recursos com a escola.'
                      : 'Ainda não guardou nenhum recurso.'
            "
            :description="
                filtered
                    ? 'Limpe os filtros ou procure de outra forma.'
                    : view === 'shared'
                      ? 'Quando um colega partilhar um recurso, aparece aqui, com o nome de quem o partilhou.'
                      : 'Guarde as estratégias, atividades, materiais, ligações e modelos que usa com frequência, para os referir no diário e nos objetivos.'
            "
        />

        <ul v-else class="space-y-2" data-testid="resource-list">
            <li v-for="resource in library.rows" :key="resource.ulid" class="space-y-2 rounded-lg border border-border p-3" data-testid="resource-row" :data-resource="resource.ulid">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0 flex-1 space-y-1">
                        <h3 class="text-sm font-semibold wrap-anywhere">{{ resource.title }}</h3>
                        <p class="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                            <Badge variant="secondary">{{ resource.kind_label }}</Badge>
                            <Badge v-if="resource.own && resource.shared" variant="outline" data-testid="resource-shared-badge">
                                <Share2 class="size-3" aria-hidden="true" /> Partilhado com a escola
                            </Badge>
                            <span v-if="!resource.own">Partilhado por {{ resource.author }}</span>
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-11 min-w-11"
                        :aria-pressed="resource.favourite"
                        :aria-label="favouriteLabel(resource)"
                        :disabled="impersonating"
                        data-testid="resource-favourite"
                        @click="setFavourite(resource)"
                    >
                        <Star class="size-4" :class="resource.favourite ? 'fill-current text-amber-500' : ''" aria-hidden="true" />
                    </Button>
                </div>

                <p v-if="resource.description" class="text-sm whitespace-pre-line wrap-anywhere">{{ resource.description }}</p>

                <a
                    v-if="safeResourceUrl(resource.url)"
                    :href="safeResourceUrl(resource.url) ?? undefined"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex min-h-11 items-center gap-1.5 text-sm text-primary underline-offset-4 hover:underline"
                    data-testid="resource-link"
                >
                    <ExternalLink class="size-4" aria-hidden="true" /> {{ resourceHost(resource.url) ?? 'Abrir a ligação' }}
                    <span class="sr-only">(abre noutra janela)</span>
                </a>

                <p v-if="resource.source || resource.licence_note" class="text-xs text-muted-foreground wrap-anywhere">
                    <template v-if="resource.source">Fonte: {{ resource.source }}</template>
                    <template v-if="resource.source && resource.licence_note"> · </template>
                    <template v-if="resource.licence_note">Licença: {{ resource.licence_note }}</template>
                </p>

                <ul v-if="resource.areas.length > 0 || resource.tags.length > 0" class="flex flex-wrap gap-1" aria-label="Etiquetas">
                    <li v-for="item in resource.areas" :key="`area-${item.value}`">
                        <Badge variant="outline">{{ item.label }}</Badge>
                    </li>
                    <li v-for="item in resource.tags" :key="`${item.facet}-${item.value}`">
                        <Badge variant="outline" :title="item.facet_label">{{ item.value }}</Badge>
                    </li>
                </ul>

                <div v-if="resource.own" class="flex flex-wrap gap-1 border-t border-border pt-2">
                    <Button as-child variant="ghost" class="min-h-11">
                        <Link :href="`/acompanhamento/biblioteca/${resource.ulid}/editar`"><Pencil class="size-4" aria-hidden="true" /> Editar</Link>
                    </Button>
                    <Button
                        v-if="canShare"
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        :disabled="impersonating"
                        data-testid="resource-share"
                        @click="setShared(resource)"
                    >
                        <Share2 class="size-4" aria-hidden="true" /> {{ resource.shared ? 'Deixar de partilhar' : 'Partilhar com a escola' }}
                    </Button>
                    <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" data-testid="resource-archive" @click="archive(resource)">
                        <Archive class="size-4" aria-hidden="true" /> Arquivar
                    </Button>
                </div>
            </li>
        </ul>

        <p v-if="view === 'mine' && canShare" class="text-xs text-muted-foreground">
            Partilhar com a escola é uma escolha sua, recurso a recurso: os colegas passam a vê-lo em «Partilhados na escola», só
            leitura, com o seu nome. Pode deixar de partilhar a qualquer momento.
        </p>

        <details v-if="library.archived.length > 0" class="group" data-testid="resource-archived">
            <summary class="flex min-h-11 cursor-pointer items-center text-sm font-semibold">Arquivados ({{ library.archived.length }})</summary>
            <p class="text-xs text-muted-foreground">Os objetivos e as sessões que os referem continuam a mostrá-los.</p>
            <ul class="mt-2 space-y-2">
                <li v-for="resource in library.archived" :key="resource.ulid" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed p-3">
                    <p class="text-sm wrap-anywhere">
                        {{ resource.title }} <span class="text-xs text-muted-foreground">· {{ resource.kind_label }}</span>
                    </p>
                    <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" @click="restore(resource)">
                        <RotateCcw class="size-4" aria-hidden="true" /> Reativar
                    </Button>
                </li>
            </ul>
        </details>
    </div>
</template>
