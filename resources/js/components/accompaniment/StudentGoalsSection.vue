<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import GoalObservationQuickAdd from '@/components/accompaniment/GoalObservationQuickAdd.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { goalTitle, observationSummary, shortDate } from '@/lib/studentGoals';
import type { ObservationOptions, StudentGoal } from '@/lib/studentGoals';

/**
 * A secção «Objetivos» da ficha do aluno acompanhado (E13, EE10, EE11): os objetivos
 * ativos — de quem os escreveu, lidos e escritos por quem acompanha hoje —, cada um com a
 * observação em dois toques e as observações mais recentes por ordem cronológica (sem
 * gráficos, sem pontuações). Os objetivos que já são história ficam recolhidos à parte.
 */
const props = defineProps<{
    studentUlid: string;
    goals: StudentGoal[];
    options: ObservationOptions;
}>();

const active = computed(() => props.goals.filter((goal) => goal.active));
const history = computed(() => props.goals.filter((goal) => !goal.active));
/** «Por rever» (§10.19): em curso quando o acompanhamento terminou, ainda por continuar. */
const toReview = computed(() => history.value.filter((goal) => goal.to_review).length);
</script>

<template>
    <div class="space-y-4" data-testid="student-goals">
        <Button as-child size="sm" class="min-h-11">
            <Link :href="`/acompanhamento/alunos/${studentUlid}/objetivos/novo`">Novo objetivo</Link>
        </Button>

        <p v-if="active.length === 0" class="text-sm text-muted-foreground">Ainda não há objetivos em curso para este aluno.</p>

        <article v-for="goal in active" :key="goal.ulid" class="space-y-3 rounded-lg border border-border p-3" data-testid="goal-card">
            <div class="space-y-1">
                <Link :href="`/acompanhamento/objetivos/${goal.ulid}`" class="inline-flex min-h-11 items-center font-medium underline-offset-4 hover:underline">
                    {{ goalTitle(goal) }}
                </Link>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <Badge variant="secondary">{{ goal.status_label }}</Badge>
                    <span v-if="goal.area_label" class="text-muted-foreground">{{ goal.area_label }}</span>
                    <span v-if="goal.due_on" :class="goal.overdue ? 'font-medium text-amber-700 dark:text-amber-400' : 'text-muted-foreground'">
                        Prazo {{ shortDate(goal.due_on) }}<template v-if="goal.overdue"> (passou)</template>
                    </span>
                    <span class="text-muted-foreground">{{ goal.indicator.label }}</span>
                    <span v-if="goal.shared" class="text-muted-foreground">· partilhado com a turma</span>
                </div>
            </div>

            <GoalObservationQuickAdd v-if="goal.can_write" :goal-ulid="goal.ulid" :indicator="goal.indicator" :options="options" />

            <ol v-if="goal.observations.length > 0" class="space-y-1 text-sm" data-testid="goal-observations">
                <li v-for="observation in goal.observations" :key="observation.ulid">
                    <span class="font-medium">{{ shortDate(observation.observed_on) }}</span>
                    <span v-if="observationSummary(observation)" class="text-muted-foreground"> · {{ observationSummary(observation) }}</span>
                    <span v-if="observation.note" class="block whitespace-pre-line text-xs">{{ observation.note }}</span>
                </li>
            </ol>
            <p v-if="goal.observations_count > goal.observations.length" class="text-xs text-muted-foreground">
                <Link :href="`/acompanhamento/objetivos/${goal.ulid}`" class="inline-flex min-h-11 items-center underline underline-offset-4">
                    Ver as {{ goal.observations_count }} observações
                </Link>
            </p>
        </article>

        <details v-if="history.length > 0" class="group rounded-lg border border-border" :open="toReview > 0" data-testid="goal-history">
            <summary class="flex min-h-11 cursor-pointer flex-wrap items-center gap-2 px-3 text-sm font-medium">
                Objetivos de acompanhamentos terminados ({{ history.length }})
                <Badge v-if="toReview > 0" variant="outline" class="border-amber-300 dark:border-amber-700">{{ toReview }} por rever</Badge>
            </summary>
            <ul class="space-y-2 px-3 pb-3 text-sm">
                <li v-for="goal in history" :key="goal.ulid">
                    <Link :href="`/acompanhamento/objetivos/${goal.ulid}`" class="inline-flex min-h-11 items-center underline-offset-4 hover:underline">{{ goalTitle(goal) }}</Link>
                    <Badge v-if="goal.to_review" variant="outline" class="border-amber-300 dark:border-amber-700" data-testid="goal-to-review">Por rever</Badge>
                    <p class="text-xs text-muted-foreground">
                        {{ goal.status_label }} · desde {{ shortDate(goal.starts_on) }}<template v-if="goal.due_on"> · prazo {{ shortDate(goal.due_on) }}</template> · {{ goal.author }}
                    </p>
                </li>
            </ul>
        </details>
    </div>
</template>
