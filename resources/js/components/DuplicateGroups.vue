<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import type {
    DuplicatePair,
    StudentCard,
} from '@/pages/students/Duplicates.vue';

/**
 * Um cartão por aluno: as fichas aparecem sempre TODAS; dos pares, só os «a rever» (ou todos,
 * se `showAll`). Os restantes ficam recolhidos e abrem com «Mostrar todos os pares (N)», onde
 * N é exatamente o número de pares que passam a mostrar-se.
 */
export type DuplicateGroup = {
    key: string;
    cards: StudentCard[];
    pairs: DuplicatePair[];
    /** Os pares em que nenhuma ficha é uma vazia que o lote resolve. */
    review: DuplicatePair[];
    /** Fichas deste grupo sem turma nem dados que o lote resolve. */
    emptyCount: number;
};

const props = defineProps<{ groups: DuplicateGroup[]; showAll?: boolean }>();

const expanded = ref<Set<string>>(new Set());

function isOpen(group: DuplicateGroup): boolean {
    return props.showAll === true || expanded.value.has(group.key);
}

function visiblePairs(group: DuplicateGroup): DuplicatePair[] {
    return isOpen(group) ? group.pairs : group.review;
}

function collapsible(group: DuplicateGroup): boolean {
    return props.showAll !== true && group.review.length < group.pairs.length;
}

function toggleOpen(group: DuplicateGroup): void {
    const next = new Set(expanded.value);

    if (next.has(group.key)) {
        next.delete(group.key);
    } else {
        next.add(group.key);
    }

    expanded.value = next;
}

function label(card: StudentCard): string {
    return card.name ?? card.pseudonym;
}

function enrollmentLabel(card: StudentCard): string {
    if (card.enrollment_state === 'historical') {
        return 'Sem inscrição ativa · histórico: ' + card.classes.join(' · ');
    }

    return card.classes.length > 0
        ? card.classes.join(' · ')
        : 'Sem turmas associadas';
}

const LIKENESS: Record<DuplicatePair['likeness'], string> = {
    same: 'Mesmo nome ou mesmo n.º de processo',
    similar: 'Nome parecido (abreviado, iniciais ou uma gralha)',
};

function keeperOf(pair: DuplicatePair): StudentCard {
    return pair.keep === pair.a.ulid ? pair.a : pair.b;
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
</script>

<template>
    <ul class="space-y-3" data-testid="duplicates-list">
        <li
            v-for="group in groups"
            :key="group.key"
            class="space-y-3 rounded-xl border border-border p-4"
            data-testid="duplicate-pair"
        >
            <p class="text-sm font-medium">
                {{ group.cards.length }} registos a comparar
            </p>
            <ul class="grid gap-3 sm:grid-cols-2">
                <li
                    v-for="card in group.cards"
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
            <ul
                v-if="visiblePairs(group).length > 0"
                class="space-y-3 border-t border-border pt-3"
            >
                <li
                    v-for="pair in visiblePairs(group)"
                    :key="pair.a.ulid + pair.b.ulid"
                    class="space-y-2"
                    data-testid="duplicate-comparison"
                >
                    <p class="text-xs text-muted-foreground">
                        {{ pair.a.pseudonym }} / {{ pair.b.pseudonym }}:
                        {{ LIKENESS[pair.likeness] }}.
                    </p>
                    <p class="text-xs font-medium">
                        Sugestão para este par: manter
                        {{ keeperOf(pair).pseudonym }}. Pode trocar na revisão.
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
            <div
                v-if="collapsible(group)"
                class="space-y-2 border-t border-border pt-3"
                data-testid="duplicate-collapsed"
            >
                <p
                    v-if="group.emptyCount > 0"
                    class="text-xs text-muted-foreground"
                    data-testid="duplicate-collapsed-note"
                >
                    {{ group.emptyCount }} ficha(s) sem turma nem dados deste
                    aluno resolvem-se no lote (depois de unir o par acima).
                </p>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 max-w-full whitespace-normal"
                    :aria-expanded="isOpen(group)"
                    data-testid="duplicate-expand"
                    @click="toggleOpen(group)"
                >
                    {{
                        isOpen(group)
                            ? 'Mostrar só os pares a rever'
                            : `Mostrar todos os pares (${group.pairs.length})`
                    }}
                </Button>
            </div>
        </li>
    </ul>
</template>
