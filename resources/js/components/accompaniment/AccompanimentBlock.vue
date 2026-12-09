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

defineProps<{ accompaniments: AccompanimentNoticeRow[] }>();

function since(date: string): string {
    const [year, month, day] = date.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <section
        v-if="accompaniments.length > 0"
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
    </section>
</template>
