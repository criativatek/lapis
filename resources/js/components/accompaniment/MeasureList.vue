<script setup lang="ts">
import CurricularAdaptationBlock from '@/components/interventions/CurricularAdaptationBlock.vue';
import MeasureGoals from '@/components/interventions/MeasureGoals.vue';
import MeasureReferenceLine from '@/components/interventions/MeasureReferenceLine.vue';
import { Badge } from '@/components/ui/badge';
import type { CurricularAdaptation, MeasureGoal } from '@/lib/curricularAdaptation';
import type { MeasureReference } from '@/lib/measureReferences';

/**
 * As medidas ativas e as adaptações à avaliação de UM aluno, como as lê quem o
 * acompanha (E13, D6): designação, nível, estado, datas e a turma a que se
 * aplicam. O motivo e o objetivo só chegam (`detail`) quando quem lê leciona
 * essa turma — ou, numa medida ligada diretamente ao aluno (incremento F), a quem
 * o acompanha hoje. Só leitura: as da turma vivem em «Estratégias e Medidas», as do
 * aluno na página «Medidas do acompanhamento».
 */
export type MeasureRow = {
    ulid: string;
    /** `class`: medida de uma turma do aluno. `accompaniment`: ligada diretamente ao aluno (incremento F). */
    anchor?: 'class' | 'accompaniment';
    measures: { level: string | null; label: string }[];
    adaptation: string | null;
    /** «Grupo · designação · referência» de cada medida e adaptação (contributo 3). Prefere-se a `measures`/`adaptation`. */
    references?: MeasureReference[];
    status: string;
    status_label: string;
    started_on: string;
    expected_end_on: string | null;
    /** Nulos numa medida ligada ao aluno, que não tem turma. */
    class_ulid?: string | null;
    class_label: string | null;
    subject: string | null;
    academic_year: string | null;
    /** Só numa medida ligada ao aluno: a estratégia, o contexto, as disciplinas e os responsáveis. */
    strategy?: string | null;
    /** «Adaptação curricular» (EE06). Numa medida da turma só chega a quem a leciona. */
    curricular_adaptation?: CurricularAdaptation | null;
    goals?: MeasureGoal[];
    class_guidance?: string | null;
    context?: string | null;
    subjects?: string[];
    responsibles?: string[];
    detail?: { motive: string | null; objective: string | null };
};

defineProps<{ measures: MeasureRow[] }>();

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <ul class="space-y-3">
        <li v-for="measure in measures" :key="measure.ulid" class="space-y-1 rounded-lg border border-border p-3 text-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div v-if="measure.references && measure.references.length > 0" class="min-w-0 space-y-1" data-testid="measure-references">
                    <MeasureReferenceLine v-for="reference in measure.references" :key="`${reference.kind}-${reference.label}`" :reference="reference" />
                </div>
                <div v-else class="min-w-0 space-y-0.5">
                    <p v-for="designation in measure.measures" :key="designation.label" class="font-medium">
                        {{ designation.label }}
                        <span v-if="designation.level" class="font-normal text-muted-foreground"> · {{ designation.level }}</span>
                    </p>
                    <p v-if="measure.adaptation" class="font-medium">
                        {{ measure.adaptation }}
                        <span class="font-normal text-muted-foreground"> · Adaptação à avaliação</span>
                    </p>
                </div>
                <Badge variant="secondary">{{ measure.status_label }}</Badge>
            </div>
            <p v-if="measure.anchor === 'accompaniment'" class="text-xs text-muted-foreground" data-testid="anchored-row">
                Do acompanhamento · {{ measure.subjects && measure.subjects.length > 0 ? measure.subjects.join(', ') : 'todas as disciplinas' }} · desde {{ date(measure.started_on) }}
                <template v-if="measure.expected_end_on"> · vigência até {{ date(measure.expected_end_on) }}</template>
            </p>
            <p v-else class="text-xs text-muted-foreground">
                {{ measure.class_label }} · {{ measure.subject }} · {{ measure.academic_year }} · desde {{ date(measure.started_on) }}
                <template v-if="measure.expected_end_on"> · vigência até {{ date(measure.expected_end_on) }}</template>
            </p>
            <!-- A CONCRETIZAÇÃO para este aluno — o que se escreveu para ele —, à parte da medida legal. -->
            <div v-if="measure.class_guidance || measure.strategy || measure.context || measure.curricular_adaptation || measure.goals?.length" class="space-y-0.5 border-l-2 border-border pl-2" data-testid="measure-concretisation">
                <p class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Concretização para o aluno</p>
                <p v-if="measure.class_guidance" class="text-xs"><span class="font-medium">Em aula:</span> {{ measure.class_guidance }}</p>
                <CurricularAdaptationBlock v-if="measure.curricular_adaptation" :adaptation="measure.curricular_adaptation" />
                <p v-else-if="measure.strategy" class="text-xs"><span class="font-medium">Estratégia:</span> {{ measure.strategy }}</p>
                <p v-if="measure.context" class="text-xs"><span class="font-medium">Contexto:</span> {{ measure.context }}</p>
                <MeasureGoals v-if="measure.goals?.length" :goals="measure.goals" />
            </div>
            <p v-if="measure.responsibles && measure.responsibles.length > 0" class="text-xs text-muted-foreground">Também a implementam: {{ measure.responsibles.join(', ') }}</p>
            <div v-if="measure.detail && (measure.detail.motive || measure.detail.objective)" class="space-y-1 pt-1 text-xs">
                <p v-if="measure.detail.motive"><span class="font-medium">Motivo:</span> {{ measure.detail.motive }}</p>
                <p v-if="measure.detail.objective"><span class="font-medium">Objetivo:</span> {{ measure.detail.objective }}</p>
            </div>
        </li>
    </ul>
</template>
