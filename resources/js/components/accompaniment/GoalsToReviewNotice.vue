<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/**
 * OBJETIVOS «POR REVER» (E13, EE19; §10.19), por aluno: os objetivos que estavam em curso quando
 * um acompanhamento do aluno terminou e que ninguém continuou. Só o número e a ligação ao painel
 * «Continuidade» da ficha, onde se decide — nunca o texto. Nada aqui se renova sozinho.
 */
export type GoalsToReviewRow = {
    student_ulid: string;
    identification: string;
    count: number;
    href: string;
};

defineProps<{
    rows: GoalsToReviewRow[];
}>();
</script>

<template>
    <section v-if="rows.length > 0" class="space-y-1 rounded-lg border border-amber-300 p-3 text-sm dark:border-amber-700" data-testid="goals-to-review">
        <h2 class="font-medium">Objetivos por rever</h2>
        <p class="text-xs text-muted-foreground">Estavam em curso quando um acompanhamento anterior terminou. Decida na ficha do aluno se continuam.</p>
        <ul class="space-y-0">
            <li v-for="row in rows" :key="row.student_ulid">
                <Link :href="row.href" class="inline-flex min-h-11 items-center underline-offset-4 hover:underline" data-testid="goals-to-review-row">
                    {{ row.identification }} · {{ row.count }} {{ row.count === 1 ? 'objetivo' : 'objetivos' }}
                </Link>
            </li>
        </ul>
    </section>
</template>
