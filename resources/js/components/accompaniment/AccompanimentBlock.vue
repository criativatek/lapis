<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, HandHeart } from '@lucide/vue';

/**
 * O bloco discreto «Acompanhamento» que um professor da turma lê sobre um aluno
 * seu (E13, D7): que o aluno é acompanhado, por quem, com que responsabilidade,
 * desde quando — e a informação que quem acompanha PARTILHOU com os professores
 * da turma. Nunca a finalidade nem nada mais. Só leitura; os observadores
 * leem-no como os restantes.
 */
export type AccompanimentNoticeRow = {
    professional: string;
    responsibility_label: string;
    starts_on: string;
    shared_note: string | null;
};

/**
 * O que um professor da turma lê dos APOIOS do aluno (E13, incremento D; D7): que
 * tem um apoio, quando, em que modalidade e com que profissional — e só o que o
 * autor MARCOU partilhar (observações individuais e próximos passos). Nunca o
 * diário, nem notas por partilhar, nem outros alunos. Poucos itens, recentes:
 * não é uma cronologia.
 */
export type SupportNoticeRow = {
    weekday_label: string;
    start_time: string;
    end_time: string;
    modality_label: string | null;
    professional: string;
};

export type SupportSharedRow = {
    occurs_on: string;
    professional: string;
    observation: string | null;
    next_steps: string | null;
};

/**
 * Um acompanhamento JÁ TERMINADO (decisão de 2026-12-09): quem, com que
 * responsabilidade, de quando a quando, a informação partilhada e o que foi
 * partilhado item a item enquanto vigorava. Só leitura — consultar a história
 * nunca dá o direito de agir.
 */
export type PreviousSharedItem = {
    occurs_on: string;
    observation: string | null;
    next_steps: string | null;
};

/**
 * As sínteses de avaliação que O PRÓPRIO preparou num acompanhamento seu já terminado
 * (adenda C1): abrem-se só para ler. Só vêm na linha do próprio.
 */
export type PreviousSynthesisLink = {
    ulid: string;
    title: string;
    status: 'draft' | 'finalized';
    status_label: string;
    href: string;
};

export type PreviousAccompanimentRow = {
    professional: string;
    responsibility_label: string;
    starts_on: string;
    ends_on: string | null;
    shared_note: string | null;
    shared: PreviousSharedItem[];
    syntheses?: PreviousSynthesisLink[];
};

export type SupportNotice = {
    supports: SupportNoticeRow[];
    shared: SupportSharedRow[];
};

/**
 * Os objetivos individuais que quem acompanha MARCOU «partilhar com os professores da
 * turma» (E13, EE10; D7): descrição, área, prazo, estado e estratégias. Nunca a situação
 * inicial, os critérios, as observações nem as revisões. Recolhidos por omissão.
 */
export type SharedGoalRow = {
    description: string | null;
    area_label: string | null;
    due_on: string | null;
    status_label: string;
    strategies: string | null;
    professional: string;
};

withDefaults(
    defineProps<{
        accompaniments?: AccompanimentNoticeRow[];
        support?: SupportNotice | null;
        goals?: SharedGoalRow[];
        previous?: PreviousAccompanimentRow[];
    }>(),
    { accompaniments: () => [], support: null, goals: () => [], previous: () => [] },
);

function since(date: string): string {
    const [year, month, day] = date.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <section
        v-if="
            accompaniments.length > 0 ||
            goals.length > 0 ||
            previous.length > 0 ||
            (support && (support.supports.length > 0 || support.shared.length > 0))
        "
        aria-labelledby="accompaniment-block-title"
        class="space-y-3 rounded-xl border border-border bg-muted/30 p-4"
        data-testid="accompaniment-block"
    >
        <h3 id="accompaniment-block-title" class="flex items-center gap-2 text-sm font-semibold">
            <HandHeart class="size-4 text-muted-foreground" aria-hidden="true" />
            Acompanhamento
        </h3>

        <ul class="space-y-3">
            <li v-for="(row, index) in accompaniments" :key="index" class="space-y-1 text-sm">
                <p>
                    <span class="font-medium">{{ row.professional }}</span>
                    <span class="text-muted-foreground"> · {{ row.responsibility_label }} · desde {{ since(row.starts_on) }}</span>
                </p>
                <p v-if="row.shared_note" class="whitespace-pre-line rounded-md bg-background p-3 text-sm">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Informação partilhada com os professores da turma</span>
                    {{ row.shared_note }}
                </p>
            </li>
        </ul>

        <div v-if="support && support.supports.length > 0" class="space-y-1" data-testid="support-notice">
            <p class="text-xs font-medium text-muted-foreground">Apoios</p>
            <ul class="space-y-1 text-sm">
                <li v-for="(row, index) in support.supports" :key="index">
                    <span class="font-medium">{{ row.weekday_label }}, {{ row.start_time }}–{{ row.end_time }}</span>
                    <span class="text-muted-foreground">
                        <template v-if="row.modality_label"> · {{ row.modality_label }}</template>
                        · {{ row.professional }}
                    </span>
                </li>
            </ul>
        </div>

        <div v-if="support && support.shared.length > 0" class="space-y-2" data-testid="support-shared">
            <p class="text-xs font-medium text-muted-foreground">Partilhado pelo profissional do apoio</p>
            <div v-for="(row, index) in support.shared" :key="index" class="space-y-1 rounded-md bg-background p-3 text-sm">
                <p class="text-xs text-muted-foreground">{{ since(row.occurs_on) }} · {{ row.professional }}</p>
                <p v-if="row.observation" class="whitespace-pre-line">{{ row.observation }}</p>
                <p v-if="row.next_steps" class="whitespace-pre-line">
                    <span class="text-xs font-medium text-muted-foreground">Próximos passos: </span>{{ row.next_steps }}
                </p>
            </div>
        </div>

        <details v-if="goals.length > 0" class="group rounded-md bg-background" data-testid="shared-goals">
            <summary class="flex min-h-11 cursor-pointer items-center px-3 text-xs font-medium text-muted-foreground">
                Objetivos partilhados ({{ goals.length }})
            </summary>
            <ul class="space-y-3 px-3 pb-3">
                <li v-for="(goal, index) in goals" :key="index" class="space-y-1 text-sm">
                    <p class="font-medium">{{ goal.description }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ goal.status_label }}
                        <template v-if="goal.due_on"> · prazo {{ since(goal.due_on) }}</template>
                        <template v-if="goal.area_label"> · {{ goal.area_label }}</template>
                        · {{ goal.professional }}
                    </p>
                    <p v-if="goal.strategies" class="whitespace-pre-line text-sm">
                        <span class="text-xs font-medium text-muted-foreground">Estratégias: </span>{{ goal.strategies }}
                    </p>
                </li>
            </ul>
        </details>

        <!-- Recolhido por omissão: é história, não o trabalho de hoje. -->
        <details v-if="previous.length > 0" class="group" data-testid="previous-accompaniments">
            <summary class="flex min-h-11 cursor-pointer items-center gap-1 text-xs font-medium text-muted-foreground">
                Acompanhamentos anteriores ({{ previous.length }})
                <ChevronDown class="size-3.5 transition-transform group-open:rotate-180" aria-hidden="true" />
            </summary>
            <ul class="mt-2 space-y-3">
                <li v-for="(row, index) in previous" :key="index" class="space-y-1 text-sm" data-testid="previous-accompaniment">
                    <p>
                        <span class="font-medium">{{ row.professional }}</span>
                        <span class="text-muted-foreground">
                            · {{ row.responsibility_label }} · de {{ since(row.starts_on) }}<template v-if="row.ends_on"> a {{ since(row.ends_on) }}</template>
                        </span>
                    </p>
                    <p v-if="row.shared_note" class="whitespace-pre-line rounded-md bg-background p-3 text-sm">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Informação partilhada com os professores da turma</span>
                        {{ row.shared_note }}
                    </p>
                    <div v-if="row.syntheses && row.syntheses.length > 0" class="space-y-1 rounded-md bg-background p-3 text-sm" data-testid="previous-syntheses">
                        <p class="text-xs font-medium text-muted-foreground">As suas sínteses de avaliação (só de leitura)</p>
                        <ul class="space-y-1">
                            <li v-for="synthesis in row.syntheses" :key="synthesis.ulid">
                                <Link :href="synthesis.href" class="inline-flex min-h-11 items-center underline underline-offset-4">{{ synthesis.title }}</Link>
                                <span class="text-xs text-muted-foreground"> · {{ synthesis.status_label }}</span>
                            </li>
                        </ul>
                    </div>
                    <div v-for="(item, itemIndex) in row.shared" :key="itemIndex" class="space-y-1 rounded-md bg-background p-3 text-sm">
                        <p class="text-xs text-muted-foreground">{{ since(item.occurs_on) }}</p>
                        <p v-if="item.observation" class="whitespace-pre-line">{{ item.observation }}</p>
                        <p v-if="item.next_steps" class="whitespace-pre-line">
                            <span class="text-xs font-medium text-muted-foreground">Próximos passos: </span>{{ item.next_steps }}
                        </p>
                    </div>
                </li>
            </ul>
        </details>
    </section>
</template>
