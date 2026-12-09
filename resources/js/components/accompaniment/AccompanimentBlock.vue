<script setup lang="ts">
import { HandHeart } from '@lucide/vue';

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

export type SupportNotice = {
    supports: SupportNoticeRow[];
    shared: SupportSharedRow[];
};

withDefaults(
    defineProps<{ accompaniments?: AccompanimentNoticeRow[]; support?: SupportNotice | null }>(),
    { accompaniments: () => [], support: null },
);

function since(date: string): string {
    const [year, month, day] = date.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <section
        v-if="accompaniments.length > 0 || (support && (support.supports.length > 0 || support.shared.length > 0))"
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
    </section>
</template>
