<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ExternalLink } from '@lucide/vue';
import { computed } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import GoalObservationQuickAdd from '@/components/accompaniment/GoalObservationQuickAdd.vue';
import GoalTimeline from '@/components/accompaniment/GoalTimeline.vue';
import InputError from '@/components/InputError.vue';
import MeasureReferenceLine from '@/components/interventions/MeasureReferenceLine.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import type { PreviousInTime } from '@/lib/goalTimeline';
import { safeResourceUrl } from '@/lib/pedagogicalResources';
import { goalTitle, observationSummary, shortDate } from '@/lib/studentGoals';
import type { Option, StudentGoal } from '@/lib/studentGoals';

/**
 * Um objetivo individual (E13, EE10, EE11): o que se pretende, o indicador, as observações
 * ao longo do tempo (GoalTimeline: só o registado, sem pontuações), as revisões e o estado.
 *
 * NADA É AUTOMÁTICO: uma observação não muda o estado, um prazo passado não muda o estado,
 * e uma revisão — mesmo «concluir» — regista a decisão sem mudar o estado. Mudar o estado
 * é um ato próprio, com a sua data.
 *
 * Um objetivo que já é história (o acompanhamento que o ancorava terminou) só se consulta;
 * de outro autor, lê-se só a existência, o período, o estado e o que foi partilhado.
 */
export type Props = {
    goal: StudentGoal;
    student: { ulid: string; identification: string };
    options: {
        statuses: Option[];
        decisions: Option[];
        scaleLevels: Option[];
        autonomyLevels: Option[];
        performances: Option[];
    };
    today: string;
    area: { organization: boolean };
    /** Continuidade (§10.19): de onde veio, onde continua, e se se pode continuar. */
    continuity?: {
        from: { ulid: string; href: string } | null;
        continued_in: { ulid: string; href: string } | null;
        can_continue: boolean;
    };
    /** O objetivo anterior, para «Ao longo do tempo»: nulo se não há ou se quem lê não o lê por inteiro. */
    previousInTime?: PreviousInTime | null;
};

const props = defineProps<Props>();

const statusForm = useForm({ status: props.goal.status, status_changed_on: '' });
const reviewForm = useForm({ decision: '', grounds: '', decided_on: '' });

const observationOptions = computed(() => ({
    scaleLevels: props.options.scaleLevels,
    autonomyLevels: props.options.autonomyLevels,
    performances: props.options.performances,
    today: props.today,
}));

function changeStatus(): void {
    statusForm.put(`/acompanhamento/objetivos/${props.goal.ulid}/estado`, { preserveScroll: true });
}

function review(): void {
    reviewForm.post(`/acompanhamento/objetivos/${props.goal.ulid}/revisoes`, {
        preserveScroll: true,
        onSuccess: () => reviewForm.reset(),
    });
}

function continueGoal(): void {
    router.post(`/acompanhamento/objetivos/${props.goal.ulid}/continuar`, {}, { preserveScroll: true });
}

function removeObservation(ulid: string): void {
    if (!window.confirm('Anular esta observação? Fica registado que houve uma anulação.')) {
        return;
    }

    router.delete(`/acompanhamento/objetivos/${props.goal.ulid}/observacoes/${ulid}`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair com o formulário mexido pergunta primeiro (a guarda única
// da aplicação, useUnsavedForms).
// Só a revisão tem texto; o estado é uma escolha que se aplica com um toque.
useUnsavedForm(reviewForm, { label: 'Revisão do objetivo', submit: review });
</script>

<template>
    <!-- Título genérico: nem o nome do aluno nem o texto do objetivo vão para o título. -->
    <Head title="Educação Especial e Inclusão" />

    <div class="mx-auto w-full max-w-3xl space-y-2 p-4">
        <PageHeader :title="goalTitle(goal)" :description="student.identification">
            <template #actions>
                <Button v-if="goal.can_write" as-child variant="outline" size="sm" class="min-h-11">
                    <Link :href="`/acompanhamento/objetivos/${goal.ulid}/editar`">Editar</Link>
                </Button>
                <Button as-child variant="outline" size="sm" class="min-h-11">
                    <Link :href="`/acompanhamento/alunos/${student.ulid}`">Ficha do aluno</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="goals" :area="area" />

        <p v-if="!goal.active" class="rounded-lg border border-border bg-muted/40 p-3 text-sm" data-testid="goal-history-notice">
            Este objetivo pertence a um acompanhamento que já terminou: só se consulta.
            <template v-if="!goal.full"> Mostra-se a existência, o período, o estado e o que foi partilhado com a turma.</template>
            <template v-if="goal.to_review"> Estava em curso quando o acompanhamento terminou e ficou «Por rever»: terminar não o concluiu.</template>
        </p>

        <div v-if="continuity && (continuity.from || continuity.continued_in || continuity.can_continue)" class="flex flex-wrap items-center gap-2 text-sm" data-testid="goal-continuity">
            <Link v-if="continuity.from" :href="continuity.from.href" class="inline-flex min-h-11 items-center underline underline-offset-4">
                Continua um objetivo de um acompanhamento anterior
            </Link>
            <Link v-if="continuity.continued_in" :href="continuity.continued_in.href" class="inline-flex min-h-11 items-center underline underline-offset-4">
                Continuado num objetivo novo
            </Link>
            <Button v-else-if="continuity.can_continue" type="button" variant="outline" size="sm" class="min-h-11" data-testid="goal-continue" @click="continueGoal">
                Continuar este objetivo
            </Button>
        </div>

        <section class="space-y-3 rounded-xl border border-border p-4 text-sm" data-testid="goal-details">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <Badge variant="secondary">{{ goal.status_label }}</Badge>
                <Badge v-if="goal.to_review" variant="outline" class="border-amber-300 dark:border-amber-700" data-testid="goal-to-review">Por rever</Badge>
                <span v-if="goal.status_changed_on" class="text-muted-foreground">desde {{ shortDate(goal.status_changed_on) }}</span>
                <span v-if="goal.area_label" class="text-muted-foreground">· {{ goal.area_label }}</span>
                <span class="text-muted-foreground">· início {{ shortDate(goal.starts_on) }}</span>
                <span v-if="goal.due_on" :class="goal.overdue ? 'font-medium text-amber-700 dark:text-amber-400' : 'text-muted-foreground'">
                    · prazo {{ shortDate(goal.due_on) }}<template v-if="goal.overdue"> (passou)</template>
                </span>
                <span class="text-muted-foreground">· {{ goal.author }}</span>
                <span v-if="goal.shared" class="text-muted-foreground">· partilhado com a turma</span>
            </div>

            <dl class="grid gap-3">
                <div v-if="goal.initial_situation">
                    <dt class="text-xs font-medium text-muted-foreground">Situação inicial</dt>
                    <dd class="whitespace-pre-line">{{ goal.initial_situation }}</dd>
                </div>
                <div v-if="goal.expected_outcome">
                    <dt class="text-xs font-medium text-muted-foreground">Resultado pretendido</dt>
                    <dd class="whitespace-pre-line">{{ goal.expected_outcome }}</dd>
                </div>
                <div v-if="goal.strategies">
                    <dt class="text-xs font-medium text-muted-foreground">Estratégias</dt>
                    <dd class="whitespace-pre-line">{{ goal.strategies }}</dd>
                </div>
                <div v-if="(goal.measures ?? []).length > 0" data-testid="goal-measures">
                    <dt class="text-xs font-medium text-muted-foreground">Medidas que o suportam</dt>
                    <dd>
                        <ul class="space-y-2">
                            <li v-for="measure in goal.measures" :key="measure.ulid" class="wrap-anywhere">
                                <template v-if="measure.references.length > 0">
                                    <MeasureReferenceLine v-for="reference in measure.references" :key="`${reference.kind}-${reference.label}`" :reference="reference" />
                                </template>
                                <p v-else>{{ measure.type_label }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ measure.status_label }} · {{ measure.class_label ?? 'do acompanhamento' }}
                                    <template v-if="measure.href">
                                        · <Link :href="measure.href" class="inline-flex min-h-11 items-center text-primary underline-offset-4 hover:underline">Ver medida</Link>
                                    </template>
                                </p>
                            </li>
                        </ul>
                    </dd>
                </div>
                <div v-if="(goal.resources ?? []).length > 0" data-testid="goal-resources">
                    <dt class="text-xs font-medium text-muted-foreground">Recursos da biblioteca</dt>
                    <dd>
                        <ul class="space-y-1">
                            <li v-for="resource in goal.resources" :key="resource.ulid" class="wrap-anywhere">
                                <a
                                    v-if="safeResourceUrl(resource.url)"
                                    :href="safeResourceUrl(resource.url) ?? undefined"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex min-h-11 items-center gap-1.5 font-medium text-primary underline-offset-4 hover:underline"
                                >
                                    {{ resource.title }} <ExternalLink class="size-3.5" aria-hidden="true" /><span class="sr-only">(abre noutra janela)</span>
                                </a>
                                <span v-else class="inline-flex min-h-11 items-center font-medium">{{ resource.title }}</span>
                                <span class="text-xs text-muted-foreground">
                                    · {{ resource.kind_label }}<template v-if="resource.archived"> · arquivado</template>
                                </span>
                            </li>
                        </ul>
                    </dd>
                </div>
                <div v-if="goal.monitoring_criteria">
                    <dt class="text-xs font-medium text-muted-foreground">Critérios de acompanhamento</dt>
                    <dd class="whitespace-pre-line">{{ goal.monitoring_criteria }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted-foreground">Indicador</dt>
                    <dd>
                        {{ goal.indicator.label }}
                        <template v-if="goal.indicator.target_label"> · alvo {{ goal.indicator.target_label }}</template>
                    </dd>
                </div>
                <div v-if="goal.responsibles.length > 0">
                    <dt class="text-xs font-medium text-muted-foreground">Responsáveis</dt>
                    <dd>{{ goal.responsibles.join(', ') }}</dd>
                </div>
            </dl>
        </section>

        <GoalTimeline v-if="goal.full" :goal="goal" :previous="previousInTime ?? null" />

        <section v-if="goal.full" class="space-y-3 pt-2" aria-labelledby="goal-observations-title" data-testid="goal-observations-section">
            <h2 id="goal-observations-title" class="text-sm font-semibold">Observações</h2>

            <GoalObservationQuickAdd v-if="goal.can_write" :goal-ulid="goal.ulid" :indicator="goal.indicator" :options="observationOptions" />

            <p v-if="goal.observations.length === 0" class="text-sm text-muted-foreground">Ainda não há observações.</p>
            <ol v-else class="space-y-2 text-sm" data-testid="goal-observation-list">
                <li v-for="observation in goal.observations" :key="observation.ulid" class="flex items-start justify-between gap-2 rounded-md border border-border p-2">
                    <div class="space-y-0.5">
                        <p>
                            <span class="font-medium">{{ shortDate(observation.observed_on) }}</span>
                            <span v-if="observationSummary(observation)" class="text-muted-foreground"> · {{ observationSummary(observation) }}</span>
                        </p>
                        <p v-if="observation.note" class="whitespace-pre-line text-xs">{{ observation.note }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ observation.author }}<template v-if="observation.session_on"> · sessão de {{ shortDate(observation.session_on) }}</template>
                        </p>
                    </div>
                    <Button v-if="observation.can_remove" type="button" variant="ghost" size="sm" class="min-h-11" @click="removeObservation(observation.ulid)">Anular</Button>
                </li>
            </ol>
        </section>

        <section v-if="goal.full" class="space-y-3 pt-4" aria-labelledby="goal-reviews-title" data-testid="goal-reviews-section">
            <h2 id="goal-reviews-title" class="text-sm font-semibold">Revisões</h2>

            <form v-if="goal.can_write" class="rounded-lg border border-border p-3" data-testid="goal-review-form" @submit.prevent="review">
                <!-- Enquanto grava, nada se mexe: o que se escrevesse agora perdia-se ao repor o formulário. -->
                <fieldset :disabled="reviewForm.processing" class="min-w-0 space-y-3">
                <p class="text-xs text-muted-foreground">Registar uma decisão não muda o estado do objetivo.</p>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="option in options.decisions"
                        :key="option.value"
                        type="button"
                        class="min-h-11 rounded-full border px-3 text-sm"
                        :class="reviewForm.decision === option.value ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                        :aria-pressed="reviewForm.decision === option.value"
                        @click="reviewForm.decision = option.value"
                    >
                        {{ option.label }}
                    </button>
                </div>
                <InputError :message="reviewForm.errors.decision" />
                <div class="grid gap-1">
                    <Label for="review-grounds">Fundamento</Label>
                    <textarea id="review-grounds" v-model="reviewForm.grounds" rows="3" maxlength="2000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                    <InputError :message="reviewForm.errors.grounds" />
                </div>
                <div class="grid gap-1">
                    <Label for="review-day">Data (por omissão, hoje)</Label>
                    <input id="review-day" v-model="reviewForm.decided_on" type="date" :max="today" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm sm:w-1/2" />
                    <InputError :message="reviewForm.errors.decided_on" />
                </div>
                <Button type="submit" class="min-h-11" :disabled="reviewForm.decision === '' || reviewForm.processing">Registar revisão</Button>
                </fieldset>
            </form>

            <p v-if="goal.reviews.length === 0" class="text-sm text-muted-foreground">Ainda não há revisões.</p>
            <ol v-else class="space-y-2 text-sm">
                <li v-for="row in goal.reviews" :key="row.ulid" class="rounded-md border border-border p-2">
                    <p><span class="font-medium">{{ shortDate(row.reviewed_on) }}</span> · {{ row.decision_label }} · <span class="text-muted-foreground">{{ row.reviewer }}</span></p>
                    <p v-if="row.grounds" class="whitespace-pre-line text-xs">{{ row.grounds }}</p>
                </li>
            </ol>
        </section>

        <section v-if="goal.can_write" class="space-y-3 pt-4" aria-labelledby="goal-status-title" data-testid="goal-status-section">
            <h2 id="goal-status-title" class="text-sm font-semibold">Estado</h2>
            <form class="grid gap-3 rounded-lg border border-border p-3 sm:grid-cols-[1fr_auto_auto] sm:items-end" @submit.prevent="changeStatus">
                <div class="grid gap-1">
                    <Label for="goal-status">Estado do objetivo</Label>
                    <NativeSelect id="goal-status" v-model="statusForm.status" class="h-11">
                        <option v-for="option in options.statuses" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                    <InputError :message="statusForm.errors.status" />
                </div>
                <div class="grid gap-1">
                    <Label for="goal-status-day">Data</Label>
                    <input id="goal-status-day" v-model="statusForm.status_changed_on" type="date" :max="today" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm" />
                    <InputError :message="statusForm.errors.status_changed_on" />
                </div>
                <Button type="submit" class="min-h-11" :disabled="statusForm.processing">Mudar estado</Button>
            </form>
        </section>
    </div>
</template>
