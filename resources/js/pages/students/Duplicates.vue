<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
    enrollment_state?: 'none' | 'active' | 'historical';
};

export type DuplicatePair = {
    likeness: 'same' | 'similar';
    a: StudentCard;
    b: StudentCard;
    /** O registo com mais informação: o que se sugere manter. */
    keep: string;
};

/** Uma ficha sem turma nem dados e a gémea com turma onde se une (só identificação e turmas). */
export type RedundantItem = {
    absorbed: StudentCard;
    kept: StudentCard;
};

export type Props = {
    q: string;
    results: StudentCard[];
    /** Diferida: fichas repetidas sem turma nem dados, que se regularizam de uma vez. */
    redundant?: {
        items: RedundantItem[];
        truncated: boolean;
        limit: number;
        /** Fichas sem turma nem dados que NÃO entram, por motivo (só contagens). */
        excluded?: {
            waiting_pairs: number;
            own_attributes: number;
            marked: number;
            no_twin: number;
        };
    };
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

// Keep independent suggestions explicit. A chain of similar names does not make
// every member a match, and there is no keeper or action for the whole group.
const groups = computed(() => {
    type Group = { cards: Map<string, StudentCard>; pairs: DuplicatePair[] };
    const result: Group[] = [];

    for (const pair of props.duplicates?.pairs ?? []) {
        const [left, right] = [pair.a, pair.b];
        const from = result.find((group) => group.cards.has(left.ulid));
        const to = result.find((group) => group.cards.has(right.ulid));
        const group: Group = from ?? to ?? {
            cards: new Map<string, StudentCard>(),
            pairs: [],
        };

        if (from && to && from !== to) {
            for (const [id, card] of to.cards) {
                from.cards.set(id, card);
            }

            from.pairs.push(...to.pairs);
            result.splice(result.indexOf(to), 1);
        } else if (!from && !to) {
            result.push(group);
        }

        group.cards.set(left.ulid, left);
        group.cards.set(right.ulid, right);
        group.pairs.push(pair);
    }

    return result;
});

// Marcadas por omissão: o servidor volta a verificar cada uma ao unir. Só as que o professor
// deixar marcadas seguem; a lista de ulids é a única coisa que viaja.
const unchecked = ref<Set<string>>(new Set());
const redundantItems = computed(() => props.redundant?.items ?? []);
const selected = computed(() =>
    redundantItems.value
        .map((item) => item.absorbed.ulid)
        .filter((ulid) => !unchecked.value.has(ulid)),
);
// Quantas fichas sem turma nem dados ficam de fora, e porquê — para ninguém esperar que a lista
// as inclua, e saber o que fazer primeiro.
const excludedTotal = computed(() => {
    const excluded = props.redundant?.excluded;

    return excluded
        ? excluded.waiting_pairs +
              excluded.own_attributes +
              excluded.marked +
              excluded.no_twin
        : 0;
});
const confirmingRegularize = ref(false);
const regularizing = ref(false);

function toggleRedundant(ulid: string): void {
    const next = new Set(unchecked.value);

    if (next.has(ulid)) {
        next.delete(ulid);
    } else {
        next.add(ulid);
    }

    unchecked.value = next;
}

function regularize(): void {
    regularizing.value = true;

    router.post(
        '/alunos-duplicados/regularizar',
        { students: selected.value, confirmed: true },
        {
            preserveScroll: true,
            onFinish: () => {
                regularizing.value = false;
                confirmingRegularize.value = false;
            },
        },
    );
}

function keeperOf(pair: DuplicatePair): StudentCard {
    return pair.keep === pair.a.ulid ? pair.a : pair.b;
}

function enrollmentLabel(card: StudentCard): string {
    if (card.enrollment_state === 'historical') {
        return 'Sem inscrição ativa · histórico: ' + card.classes.join(' · ');
    }

    return card.classes.length > 0
        ? card.classes.join(' · ')
        : 'Sem turmas associadas';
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
            description="Compare apenas os pares sugeridos; nomes parecidos não provam que seja a mesma pessoa. Estar sem turma também não é sinal de duplicação. Nada se une sem a sua confirmação."
        />

        <section
            v-if="redundantItems.length > 0 || excludedTotal > 0"
            class="space-y-3 rounded-xl border border-border p-4"
            aria-labelledby="duplicates-redundant"
            data-testid="redundant-section"
        >
            <h3 id="duplicates-redundant" class="text-base font-medium">
                Registos repetidos sem turma nem dados
            </h3>
            <div
                v-if="excludedTotal > 0"
                class="space-y-1 rounded-lg border border-amber-500/50 bg-amber-500/5 p-3 text-sm"
                data-testid="redundant-excluded"
            >
                <p class="font-medium">
                    {{ excludedTotal }} ficha(s) sem turma nem dados não entram
                    nesta lista:
                </p>
                <ul class="list-disc space-y-0.5 pl-5 text-xs">
                    <li
                        v-if="redundant?.excluded?.waiting_pairs"
                        data-testid="redundant-excluded-waiting"
                    >
                        {{ redundant.excluded.waiting_pairs }} aguardam que una
                        primeiro os registos da mesma pessoa que têm turma
                        (duas ou mais fichas com turma).
                    </li>
                    <li
                        v-if="redundant?.excluded?.own_attributes"
                        data-testid="redundant-excluded-own"
                    >
                        {{ redundant.excluded.own_attributes }} têm fotografia,
                        n.º de processo ou data de nascimento que a outra ficha
                        não tem: têm de ser revistas uma a uma, na
                        <a href="#duplicates-suggested" class="underline"
                            >lista de pares</a
                        >
                        ou, se o par não aparecer (por exemplo, com n.º de
                        processo diferente), em
                        <a
                            href="#duplicates-manual"
                            class="underline"
                            data-testid="redundant-excluded-own-manual"
                            >«Escolher dois registos»</a
                        >.
                    </li>
                    <li v-if="redundant?.excluded?.marked">
                        {{ redundant.excluded.marked }} estão marcadas como
                        «São alunos diferentes».
                    </li>
                    <li v-if="redundant?.excluded?.no_twin">
                        {{ redundant.excluded.no_twin }} não têm nenhuma ficha
                        com turma e o mesmo nome.
                    </li>
                </ul>
                <p class="text-xs" data-testid="redundant-sequence">
                    Sequência recomendada: 1) una os pares com turma da mesma
                    pessoa (na
                    <a href="#duplicates-suggested" class="underline"
                        >lista de pares abaixo</a
                    >, um a um); 2) volte aqui: as fichas sem dados passam a
                    poder unir-se de uma vez.
                </p>
            </div>
            <p
                v-if="redundantItems.length === 0"
                class="text-sm text-muted-foreground"
                data-testid="redundant-none-eligible"
            >
                Nenhuma ficha cumpre já todas as condições para se unir de uma
                vez.
            </p>
            <p v-if="redundantItems.length > 0" class="text-sm text-muted-foreground">
                Fichas sem nenhuma inscrição e sem nenhum dado, com o mesmo
                nome de uma única ficha que tem turma. Cada uma é unida nessa
                ficha: não há nada a transferir, e a ficha com turma fica
                exatamente como está. Desmarque as que não quer unir.
            </p>
            <ul
                v-if="redundantItems.length > 0"
                class="space-y-2"
                data-testid="redundant-list"
            >
                <li
                    v-for="item in redundantItems"
                    :key="item.absorbed.ulid"
                    data-testid="redundant-item"
                >
                    <label
                        class="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-border px-3 py-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            class="mt-0.5 size-5 shrink-0"
                            :checked="!unchecked.has(item.absorbed.ulid)"
                            :data-testid="`redundant-check-${item.absorbed.ulid}`"
                            @change="toggleRedundant(item.absorbed.ulid)"
                        />
                        <span class="min-w-0 space-y-0.5">
                            <span class="block font-medium">{{
                                label(item.kept)
                            }}</span>
                            <span class="block text-xs text-muted-foreground">
                                Apaga-se por união o código
                                {{ item.absorbed.pseudonym }}; fica o código
                                {{ item.kept.pseudonym }}
                                ({{ item.kept.classes.join(' · ') }}). Nada a
                                transferir.
                            </span>
                        </span>
                    </label>
                </li>
            </ul>
            <p
                v-if="redundant?.truncated"
                class="text-xs text-muted-foreground"
                data-testid="redundant-truncated"
            >
                A lista mostra no máximo {{ redundant.limit }} registos. Depois
                de unir estes, volte a abrir a página.
            </p>
            <Button
                v-if="redundantItems.length > 0"
                class="min-h-11"
                :disabled="selected.length === 0 || regularizing"
                data-testid="redundant-merge"
                @click="confirmingRegularize = true"
                >Unir os selecionados ({{ selected.length }})</Button
            >

            <Dialog v-model:open="confirmingRegularize">
                <DialogContent class="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Unir {{ selected.length }} registos repetidos?
                        </DialogTitle>
                        <DialogDescription>
                            Cada ficha selecionada é unida na ficha com turma
                            que tem o mesmo nome, e o registo repetido deixa de
                            existir. Não há dados a transferir. Se alguma deixar
                            de cumprir as condições entretanto, é saltada. Isto
                            não se desfaz neste ecrã: só o suporte o pode
                            reverter.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter class="gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            data-testid="redundant-cancel"
                            @click="confirmingRegularize = false"
                            >Cancelar</Button
                        >
                        <Button
                            type="button"
                            data-testid="redundant-confirm"
                            :disabled="regularizing"
                            @click="regularize"
                            >Unir os selecionados</Button
                        >
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </section>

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
                        v-for="group in groups"
                        :key="group.cards.values().next().value?.ulid"
                        class="space-y-3 rounded-xl border border-border p-4"
                        data-testid="duplicate-pair"
                    >
                        <p class="text-sm font-medium">
                            {{ group.cards.size }} registos a comparar
                        </p>
                        <ul class="grid gap-3 sm:grid-cols-2">
                            <li
                                v-for="card in Array.from(group.cards.values())"
                                :key="card.ulid"
                                class="min-w-0 space-y-0.5 text-sm"
                                data-testid="duplicate-card"
                            >
                                <p class="font-medium">{{ label(card) }}</p>
                                <p class="text-xs text-muted-foreground">
                                    Código {{ card.pseudonym }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ enrollmentLabel(card) }}
                                </p>
                            </li>
                        </ul>
                        <ul class="space-y-3 border-t border-border pt-3">
                            <li
                                v-for="pair in group.pairs"
                                :key="pair.a.ulid + pair.b.ulid"
                                class="space-y-2"
                                data-testid="duplicate-comparison"
                            >
                                <p class="text-xs text-muted-foreground">
                                    {{ pair.a.pseudonym }} / {{ pair.b.pseudonym }}:
                                    {{ LIKENESS[pair.likeness] }}.
                                </p>
                                <p class="text-xs font-medium">
                                    Sugestão para este par: manter {{ keeperOf(pair).pseudonym }}.
                                    Pode trocar na revisão.
                                </p>
                                <div class="flex flex-wrap gap-2">
                                    <Button
                                        as-child
                                        class="min-h-11"
                                        data-testid="duplicate-review"
                                    >
                                        <Link :href="reviewHref(pair.keep, otherOf(pair))">
                                            Rever estes dois registos
                                        </Link>
                                    </Button>
                                    <Button
                                        variant="outline"
                                        class="min-h-11"
                                        data-testid="duplicate-distinct"
                                        @click="distinct(pair)"
                                    >
                                        São alunos diferentes
                                    </Button>
                                </div>
                            </li>
                        </ul>
                    </li>
                </ul>
                <p
                    v-if="duplicates.truncated"
                    class="text-xs text-muted-foreground"
                    data-testid="duplicates-truncated"
                >
                    A lista está incompleta: mostram-se apenas os primeiros pares encontrados.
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
                                {{ enrollmentLabel(card) }}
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
