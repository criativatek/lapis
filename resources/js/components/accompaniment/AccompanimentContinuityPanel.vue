<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import MeasureTransitionForm from '@/components/accompaniment/MeasureTransitionForm.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { continuityDate, reviewSummary } from '@/lib/continuity';
import type { Continuity, ContinuityGoal } from '@/lib/continuity';
import { observationSummary } from '@/lib/studentGoals';

/**
 * O PAINEL «CONTINUIDADE» da ficha do aluno acompanhado (E13, EE19; §10.19). Aparece a quem
 * acompanha hoje o aluno quando ele tem acompanhamentos terminados — de qualquer profissional
 * ou do próprio — e junta o que fica deles: as medidas por rever na transição, os objetivos
 * anteriores, as estratégias úteis e a síntese de transição.
 *
 * NADA SE RENOVA SOZINHO: cada medida por rever pede uma decisão expressa (manter, ajustar,
 * terminar) e cada objetivo continua-se por um toque que cria um objetivo NOVO. O servidor
 * decide o que se lê (as regras GOALS_* e ANCHORED_MEASURE_*); aqui só se mostra.
 */
const props = defineProps<{
    continuity: Continuity;
}>();

const toReview = computed(() => props.continuity.measures.filter((measure) => measure.to_review));
const otherMeasures = computed(() => props.continuity.measures.filter((measure) => !measure.to_review));
/** Objetivos «Por rever»: em curso quando o acompanhamento terminou e ainda por continuar. */
const goalsToReview = computed(() => props.continuity.goals.filter((goal) => goal.to_review).length);
const pending = computed(() => toReview.value.length + goalsToReview.value);

function goalTitle(goal: ContinuityGoal): string {
    return goal.description ?? goal.area_label ?? 'Objetivo';
}

function continueGoal(goal: ContinuityGoal): void {
    router.post(`/acompanhamento/objetivos/${goal.ulid}/continuar`, {}, { preserveScroll: true });
}
</script>

<template>
    <details id="seccao-continuidade" class="group scroll-mt-4 rounded-xl border border-primary/40" open data-testid="section-continuity">
        <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold">
            <span class="flex flex-wrap items-center gap-2">
                Continuidade
                <Badge v-if="pending > 0" variant="secondary" data-testid="continuity-to-review-count">{{ pending }} por rever</Badge>
            </span>
            <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
        </summary>

        <div class="space-y-5 px-4 pb-4 text-sm">
            <p class="text-xs text-muted-foreground" data-testid="continuity-previous">
                O aluno teve acompanhamentos anteriores:
                <template v-for="(row, index) in continuity.previous" :key="index">
                    <template v-if="index > 0">; </template>
                    {{ row.professional }} ({{ row.responsibility_label }}, {{ continuityDate(row.starts_on) }} a {{ continuityDate(row.ends_on) }})
                </template>.
                Nada passa sozinho para este acompanhamento: o que continua decide-se aqui.
            </p>

            <!-- Medidas anteriores por rever: decisão expressa, nunca renovação automática. -->
            <section class="space-y-3" data-testid="continuity-measures">
                <h3 class="text-sm font-semibold">Medidas anteriores</h3>
                <p v-if="continuity.measures.length === 0" class="text-muted-foreground">Não há medidas de acompanhamentos anteriores.</p>

                <article v-for="measure in toReview" :key="measure.ulid" class="space-y-2 rounded-lg border border-amber-300 p-3 dark:border-amber-700" data-testid="continuity-measure-to-review">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{ measure.title ?? measure.type_label ?? 'Medida' }}</span>
                            <Badge variant="outline">Por rever na transição</Badge>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ measure.status_label }} · desde {{ continuityDate(measure.started_on) }} · {{ measure.anchor_professional }}, até
                            {{ continuityDate(measure.anchor_ended_on) }}
                        </p>
                        <p v-if="measure.last_review" class="text-xs" data-testid="continuity-measure-last-review">
                            <span class="font-medium text-muted-foreground">Última revisão ({{ continuityDate(measure.last_review.reviewed_on) }}): </span>
                            {{ reviewSummary(measure.last_review) || 'Não avaliada' }}
                        </p>
                        <p v-else class="text-xs text-muted-foreground">Sem revisões registadas.</p>
                    </div>
                    <MeasureTransitionForm
                        v-if="measure.can_decide"
                        :measure-ulid="measure.ulid"
                        :decisions="continuity.decisionOptions"
                        :implementations="continuity.implementationOptions"
                        :adequacies="continuity.adequacyOptions"
                    />
                </article>

                <details v-if="otherMeasures.length > 0" class="rounded-lg border border-border" data-testid="continuity-measures-decided">
                    <summary class="flex min-h-11 cursor-pointer items-center px-3 text-sm font-medium">Já decididas ou fechadas ({{ otherMeasures.length }})</summary>
                    <ul class="space-y-2 px-3 pb-3">
                        <li v-for="measure in otherMeasures" :key="measure.ulid" class="space-y-0.5">
                            <p class="font-medium">{{ measure.title ?? measure.type_label ?? 'Medida' }}</p>
                            <p class="text-xs text-muted-foreground">{{ measure.status_label }} · {{ measure.anchor_professional }}, até {{ continuityDate(measure.anchor_ended_on) }}</p>
                            <p v-if="measure.transition_decision" class="text-xs">
                                <span class="font-medium text-muted-foreground">Decisão na transição: </span>
                                {{ measure.transition_decision.decision_label }} · {{ continuityDate(measure.transition_decision.reviewed_on) }} ·
                                {{ measure.transition_decision.reviewer }}
                            </p>
                        </li>
                    </ul>
                </details>
            </section>

            <!-- Objetivos anteriores: continuar cria um objetivo novo; o original não muda. -->
            <section class="space-y-3" data-testid="continuity-goals">
                <h3 class="text-sm font-semibold">Objetivos anteriores</h3>
                <p v-if="goalsToReview > 0" class="text-xs text-muted-foreground" data-testid="continuity-goals-to-review-note">
                    «Por rever»: estavam em curso quando o acompanhamento terminou. Terminar não os concluiu; continuar um deles cria um objetivo novo
                    neste acompanhamento.
                </p>
                <p v-if="continuity.goals.length === 0" class="text-muted-foreground">Não há objetivos de acompanhamentos anteriores.</p>
                <ul v-else class="space-y-3">
                    <li v-for="goal in continuity.goals" :key="goal.ulid" class="space-y-1" data-testid="continuity-goal">
                        <Link :href="goal.href" class="inline-flex min-h-11 items-center font-medium underline-offset-4 hover:underline">{{ goalTitle(goal) }}</Link>
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <Badge variant="secondary">{{ goal.status_label }}</Badge>
                            <Badge v-if="goal.to_review" variant="outline" class="border-amber-300 dark:border-amber-700" data-testid="continuity-goal-to-review">Por rever</Badge>
                            <span v-if="goal.area_label && goal.description" class="text-muted-foreground">{{ goal.area_label }}</span>
                            <span class="text-muted-foreground">desde {{ continuityDate(goal.starts_on) }} até {{ continuityDate(goal.ended_on) }} · {{ goal.author }}</span>
                        </div>
                        <p v-if="!goal.description" class="text-xs text-muted-foreground" data-testid="continuity-goal-not-shared">
                            O texto deste objetivo não foi partilhado: só quem o escreveu o lê.
                        </p>
                        <p v-if="goal.last_observation" class="text-xs" data-testid="continuity-goal-last-observation">
                            <span class="font-medium text-muted-foreground">Última observação ({{ continuityDate(goal.last_observation.observed_on) }}): </span>
                            {{ observationSummary(goal.last_observation) || 'Sem leitura registada' }}
                        </p>
                        <p v-if="goal.continued" class="text-xs">
                            <Link :href="goal.continued.href" class="inline-flex min-h-11 items-center underline underline-offset-4" data-testid="continuity-goal-continued">
                                Já continuado: abrir o objetivo novo
                            </Link>
                        </p>
                        <Button
                            v-else-if="goal.can_continue"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="min-h-11"
                            data-testid="continuity-goal-continue"
                            @click="continueGoal(goal)"
                        >
                            Continuar este objetivo
                        </Button>
                    </li>
                </ul>
            </section>

            <section v-if="continuity.strategies.length > 0" class="space-y-2" data-testid="continuity-strategies">
                <h3 class="text-sm font-semibold">Estratégias úteis</h3>
                <ul class="space-y-1">
                    <li
                        v-for="(strategy, index) in continuity.strategies"
                        :key="index"
                        class="rounded-md bg-muted/40 p-2"
                        :data-testid="strategy.adequacy === 'partly_adequate' ? 'continuity-strategy-partly' : 'continuity-strategy'"
                    >
                        <p class="whitespace-pre-line">{{ strategy.text }}</p>
                        <p class="text-xs text-muted-foreground">{{ strategy.source_label }}<template v-if="strategy.context"> · {{ strategy.context }}</template></p>
                        <p v-if="strategy.limitations" class="text-xs whitespace-pre-line" data-testid="continuity-strategy-limitations">
                            <span class="font-medium text-muted-foreground">Limitações registadas na revisão: </span>{{ strategy.limitations }}
                        </p>
                    </li>
                </ul>
            </section>

            <section class="space-y-2" data-testid="continuity-synthesis">
                <h3 class="text-sm font-semibold">Síntese de transição</h3>
                <Link
                    v-if="continuity.synthesis"
                    :href="continuity.synthesis.href"
                    class="flex min-h-11 flex-wrap items-center gap-x-2 underline-offset-4 hover:underline"
                    data-testid="continuity-synthesis-link"
                >
                    <span class="font-medium">Última síntese finalizada: {{ continuityDate(continuity.synthesis.starts_on) }} a {{ continuityDate(continuity.synthesis.ends_on) }}</span>
                    <span class="text-xs text-muted-foreground">· {{ continuity.synthesis.author }}</span>
                </Link>
                <p v-else class="text-muted-foreground">Ainda não há uma síntese finalizada deste aluno.</p>
                <a href="#seccao-sinteses" class="inline-flex min-h-11 items-center text-sm underline underline-offset-4" data-testid="continuity-prepare-synthesis">
                    Preparar uma síntese nova
                </a>
            </section>
        </div>
    </details>
</template>
