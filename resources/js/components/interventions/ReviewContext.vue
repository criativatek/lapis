<script setup lang="ts">
import { computed, onMounted } from 'vue';
import MeasureComparisonBody from '@/components/interventions/MeasureComparisonBody.vue';
import { useLazyJson } from '@/composables/useLazyJson';
import { dayLabel } from '@/lib/assessmentAdaptations';
import type { ReviewContextView } from '@/lib/measureComparison';

/**
 * O QUE JÁ ESTÁ REGISTADO, ao lado de uma revisão (E17, P5): o antes e depois, como a medida tem sido
 * aplicada e as sessões do Diário ligadas. Só mostra — não sugere, não preenche campo nenhum e não é
 * um passo do formulário. Sem nada registado, não aparece.
 */
type PreviousReview = { ulid: string; reviewed_on: string; implementation_label: string | null; adequacy_label: string | null };

const props = defineProps<{ url: string; reviews: PreviousReview[]; frequency?: string | null; indicator?: string | null }>();

const { data, failed, load } = useLazyJson<ReviewContextView>(() => props.url);
onMounted(() => void load());

const implemented = computed(() => props.reviews.filter((review) => review.implementation_label || review.adequacy_label));
const hasApplication = computed(
    () => Boolean(props.frequency || props.indicator) || implemented.value.length > 0 || (data.value?.exceptions.length ?? 0) > 0,
);
const hasSomething = computed(
    () => data.value !== null && (data.value.comparison !== null || hasApplication.value || data.value.sessions.length > 0),
);

function sessionStudent(student: ReviewContextView['sessions'][number]['students'][number]): string {
    const detail = [student.presence_label, student.appraisal_label ? `Apreciação: ${student.appraisal_label}` : null].filter(Boolean).join(' · ');

    return student.name ? `${student.name}: ${detail}` : detail;
}
</script>

<template>
    <p v-if="failed" class="text-xs text-muted-foreground">
        Não foi possível ler o que está registado sobre esta medida.
        <button type="button" class="min-h-11 text-primary underline underline-offset-4" @click="load">Tentar novamente</button>
    </p>
    <details v-else-if="hasSomething && data" open class="rounded-md border border-border bg-muted/20 px-3 text-sm" data-testid="review-context">
        <summary class="min-h-11 cursor-pointer py-3 font-medium">O que está registado sobre esta medida</summary>
        <div class="space-y-4 pb-3">
            <section v-if="data.comparison" class="space-y-1">
                <h3 class="text-xs font-medium text-muted-foreground">Antes e depois do início</h3>
                <MeasureComparisonBody :comparison="data.comparison" />
            </section>

            <section v-if="hasApplication" class="space-y-1" data-testid="review-application">
                <h3 class="text-xs font-medium text-muted-foreground">Como tem sido aplicada</h3>
                <p v-if="frequency">Frequência: {{ frequency }}</p>
                <p v-if="indicator">Indicador: {{ indicator }}</p>
                <p v-for="review in implemented" :key="review.ulid">
                    <span class="text-xs text-muted-foreground tabular-nums">{{ dayLabel(review.reviewed_on.slice(0, 10)) }}</span>
                    <template v-if="review.implementation_label"> · Implementação: {{ review.implementation_label }}</template>
                    <template v-if="review.adequacy_label"> · Adequação: {{ review.adequacy_label }}</template>
                </p>
                <ul v-if="data.exceptions.length > 0" class="divide-y divide-border">
                    <li v-for="(exception, index) in data.exceptions" :key="index" class="py-1 break-words" data-testid="review-exception">
                        <span class="text-xs text-muted-foreground tabular-nums">{{ dayLabel(exception.applied_on) }}</span>
                        · {{ exception.element }} · {{ exception.name }} — adaptação {{ exception.outcome_label.toLowerCase() }}<template v-if="exception.note">: {{ exception.note }}</template>
                    </li>
                </ul>
            </section>

            <section v-if="data.sessions.length > 0" class="space-y-1">
                <h3 class="text-xs font-medium text-muted-foreground">Sessões do Diário ligadas a esta medida</h3>
                <ul class="divide-y divide-border">
                    <li v-for="(session, index) in data.sessions" :key="index" class="py-1" data-testid="review-session">
                        <span class="text-xs text-muted-foreground tabular-nums">{{ dayLabel(session.occurs_on) }}</span>
                        · {{ [session.modality_label, session.status_label, session.professional].filter(Boolean).join(' · ') }}
                        <span v-for="(student, position) in session.students" :key="position" class="block text-xs text-muted-foreground">{{ sessionStudent(student) }}</span>
                    </li>
                </ul>
            </section>

            <p class="text-xs text-muted-foreground">Para apoiar a sua apreciação. Não preenche nada por si e não mede o efeito da medida.</p>
        </div>
    </details>
</template>
