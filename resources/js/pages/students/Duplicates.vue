<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/**
 * «POSSÍVEIS ALUNOS DUPLICADOS» (§10.25) — só para quem pode unir alunos. Sugere pares que podem
 * ser a mesma pessoa; NUNCA une nada sozinho. Cada cartão mostra só a identificação, o pseudónimo
 * e as turmas: o conteúdo de cada registo vê-se na revisão, em contagens.
 */
export type StudentCard = {
    ulid: string;
    pseudonym: string;
    name: string | null;
    classes: string[];
};

export type DuplicatePair = {
    likeness: 'same' | 'similar';
    a: StudentCard;
    b: StudentCard;
    /** O registo com mais informação: o que se sugere manter. */
    keep: string;
};

export type Props = {
    q: string;
    results: StudentCard[];
    /** Diferida: chega depois de a página abrir. */
    duplicates?: { pairs: DuplicatePair[]; truncated: boolean };
};

const props = defineProps<Props>();

const term = ref(props.q);
// A escolha atravessa pesquisas: dois registos da mesma pessoa podem ter nomes que nenhuma
// pesquisa encontra ao mesmo tempo (um nome e um código, por exemplo).
const chosenCards = ref<StudentCard[]>([]);
const chosen = computed(() => chosenCards.value.map((card) => card.ulid));

const LIKENESS: Record<DuplicatePair['likeness'], string> = {
    same: 'Mesmo nome ou mesmo n.º de processo',
    similar: 'Nome parecido (abreviado, iniciais ou uma gralha)',
};

function label(card: StudentCard): string {
    return card.name ?? card.pseudonym;
}

function otherOf(pair: DuplicatePair): string {
    return pair.keep === pair.a.ulid ? pair.b.ulid : pair.a.ulid;
}

function reviewHref(keep: string, absorb: string): string {
    return `/alunos-duplicados/rever?keep=${keep}&absorb=${absorb}`;
}

function distinct(pair: DuplicatePair): void {
    router.post(
        '/alunos-duplicados/diferentes',
        { keep: pair.a.ulid, absorb: pair.b.ulid },
        { preserveScroll: true },
    );
}

function search(): void {
    router.get(
        '/alunos-duplicados',
        { q: term.value || undefined },
        { replace: true, preserveState: true, only: ['q', 'results'] },
    );
}

function toggle(card: StudentCard): void {
    if (chosen.value.includes(card.ulid)) {
        chosenCards.value = chosenCards.value.filter(
            (item) => item.ulid !== card.ulid,
        );

        return;
    }

    if (chosenCards.value.length < 2) {
        chosenCards.value = [...chosenCards.value, card];
    }
}

const ready = computed(() => chosen.value.length === 2);

function reviewChosen(): void {
    if (!ready.value) {
        return;
    }

    router.get('/alunos-duplicados/rever', {
        keep: chosen.value[0],
        absorb: chosen.value[1],
    });
}
</script>

<template>
    <Head title="Possíveis alunos duplicados" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <PageHeader
            title="Possíveis alunos duplicados"
            description="Registos que podem ser o mesmo aluno. Nada se une sozinho: você revê e confirma."
        />

        <section class="space-y-3" aria-labelledby="duplicates-suggested">
            <h3 id="duplicates-suggested" class="text-base font-medium">
                Sugestões
            </h3>

            <p
                v-if="duplicates === undefined"
                class="text-sm text-muted-foreground"
                data-testid="duplicates-loading"
            >
                A procurar…
            </p>

            <EmptyState
                v-else-if="duplicates.pairs.length === 0"
                title="Não há pares sugeridos."
                description="Se souber de dois registos do mesmo aluno, escolha-os abaixo."
            />

            <template v-else>
                <ul class="space-y-3" data-testid="duplicates-list">
                    <li
                        v-for="pair in duplicates.pairs"
                        :key="pair.a.ulid + pair.b.ulid"
                        class="space-y-3 rounded-xl border border-border p-4"
                        data-testid="duplicate-pair"
                    >
                        <p class="text-xs text-muted-foreground">
                            {{ LIKENESS[pair.likeness] }}
                        </p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div
                                v-for="card in [pair.a, pair.b]"
                                :key="card.ulid"
                                class="min-w-0 space-y-0.5 text-sm"
                            >
                                <p class="font-medium">{{ label(card) }}</p>
                                <p class="text-xs text-muted-foreground">
                                    Código {{ card.pseudonym }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        card.classes.length > 0
                                            ? card.classes.join(' · ')
                                            : 'Sem turmas'
                                    }}
                                </p>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                as-child
                                class="min-h-11"
                                data-testid="duplicate-review"
                            >
                                <Link
                                    :href="reviewHref(pair.keep, otherOf(pair))"
                                    >Rever e unir</Link
                                >
                            </Button>
                            <Button
                                variant="outline"
                                class="min-h-11"
                                data-testid="duplicate-distinct"
                                @click="distinct(pair)"
                                >São alunos diferentes</Button
                            >
                        </div>
                    </li>
                </ul>
                <p
                    v-if="duplicates.truncated"
                    class="text-xs text-muted-foreground"
                    data-testid="duplicates-truncated"
                >
                    A lista está incompleta: mostram-se os primeiros pares.
                    Depois de tratar estes, volte a abrir a página.
                </p>
            </template>
        </section>

        <section class="space-y-3" aria-labelledby="duplicates-manual">
            <h3 id="duplicates-manual" class="text-base font-medium">
                Escolher dois registos
            </h3>
            <form
                class="flex flex-wrap gap-2"
                role="search"
                @submit.prevent="search"
            >
                <Input
                    v-model="term"
                    type="search"
                    class="h-11 min-w-0 flex-1"
                    placeholder="Nome ou código do aluno"
                    aria-label="Procurar aluno"
                    data-testid="duplicates-search"
                />
                <Button type="submit" variant="outline" class="min-h-11"
                    ><Search class="size-4" /> Procurar</Button
                >
            </form>

            <p
                v-if="q !== '' && results.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="duplicates-no-results"
            >
                Nenhum aluno encontrado.
            </p>

            <ul
                v-if="results.length > 0"
                class="space-y-2"
                data-testid="duplicates-results"
            >
                <li v-for="card in results" :key="card.ulid">
                    <label
                        class="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-border px-3 py-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            class="mt-0.5 size-5 shrink-0"
                            :checked="chosen.includes(card.ulid)"
                            :disabled="
                                !chosen.includes(card.ulid) &&
                                chosen.length >= 2
                            "
                            :data-testid="`duplicates-choose-${card.ulid}`"
                            @change="toggle(card)"
                        />
                        <span class="min-w-0">
                            <span class="block font-medium">{{
                                label(card)
                            }}</span>
                            <span class="block text-xs text-muted-foreground">
                                Código {{ card.pseudonym }} ·
                                {{
                                    card.classes.length > 0
                                        ? card.classes.join(' · ')
                                        : 'Sem turmas'
                                }}
                            </span>
                        </span>
                    </label>
                </li>
            </ul>

            <ul
                v-if="chosenCards.length > 0"
                class="space-y-1 text-sm"
                aria-label="Registos escolhidos"
                data-testid="duplicates-chosen"
            >
                <li
                    v-for="card in chosenCards"
                    :key="card.ulid"
                    class="flex flex-wrap items-center gap-x-3"
                >
                    <span
                        >Escolhido: <strong>{{ label(card) }}</strong> ·
                        {{ card.pseudonym }}</span
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        @click="toggle(card)"
                        >Retirar</Button
                    >
                </li>
            </ul>

            <div
                v-if="results.length > 0 || chosenCards.length > 0"
                class="flex flex-wrap items-center gap-3"
            >
                <Button
                    class="min-h-11"
                    :disabled="!ready"
                    data-testid="duplicates-review-chosen"
                    @click="reviewChosen"
                    >Rever os dois registos</Button
                >
                <p class="text-xs text-muted-foreground">
                    Escolha exatamente dois; pode fazer mais do que uma
                    pesquisa. Na revisão decide qual dos dois se
                    mantém.
                </p>
            </div>
        </section>
    </div>
</template>
