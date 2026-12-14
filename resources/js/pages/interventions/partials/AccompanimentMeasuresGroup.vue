<script setup lang="ts">
import CurricularAdaptationBlock from '@/components/interventions/CurricularAdaptationBlock.vue';
import MeasureGoals from '@/components/interventions/MeasureGoals.vue';
import MeasureReferenceLine from '@/components/interventions/MeasureReferenceLine.vue';
import type { CurricularAdaptation, MeasureGoal } from '@/lib/curricularAdaptation';
import type { MeasureReference } from '@/lib/measureReferences';

/**
 * «MEDIDAS DO ACOMPANHAMENTO DO ALUNO», do lado da turma (E13, incremento F; D7).
 *
 * As medidas que quem acompanha um aluno desta turma registou diretamente no
 * aluno e que se aplicam a esta turma — SÓ LEITURA e só o que serve a quem as
 * implementa: designação, nível, estado, datas, estratégia, contexto, disciplinas,
 * responsáveis e adaptações à avaliação. Nunca o motivo, a descrição nem as
 * revisões (StudentReadingTable::ANCHORED_MEASURES). Uma medida, muitos leitores:
 * não são medidas da turma e não se alteram aqui.
 */
export type AccompanimentMeasureRow = {
    ulid: string;
    student_name: string;
    class_number: number | null;
    /** «Adaptações necessárias em aula» — o que se lê primeiro. */
    class_guidance: string | null;
    measures: { level: string | null; label: string }[];
    adaptation: string | null;
    /** «Grupo · designação · referência» (contributo 3); prefere-se a `measures`/`adaptation`. */
    references?: MeasureReference[];
    status: string;
    status_label: string;
    started_on: string;
    expected_end_on: string | null;
    strategy: string | null;
    /** «Adaptação curricular»: o que serve a quem a implementa e avalia. Traz também a estratégia. */
    curricular_adaptation?: CurricularAdaptation | null;
    /** Os objetivos partilhados com a turma que a medida serve. */
    goals?: MeasureGoal[];
    context: string | null;
    subjects: string[];
    responsibles: string[];
    viewer_is_responsible: boolean;
};

defineProps<{ measures: AccompanimentMeasureRow[] }>();

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <section class="space-y-2 rounded-lg border border-dashed border-border p-3" aria-labelledby="accompaniment-measures-heading" data-testid="accompaniment-measures">
        <div>
            <h2 id="accompaniment-measures-heading" class="text-sm font-semibold">Medidas do acompanhamento do aluno</h2>
            <p class="text-xs text-muted-foreground">
                Registadas por quem acompanha o aluno e aplicáveis a esta turma. Só leitura: alteram-se no acompanhamento.
            </p>
        </div>
        <ul class="space-y-2">
            <li v-for="measure in measures" :key="measure.ulid" class="space-y-1 rounded-md bg-muted/30 p-3 text-sm">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <p class="font-medium">
                        <span v-if="measure.class_number !== null" class="text-muted-foreground tabular-nums">{{ measure.class_number }}. </span>{{ measure.student_name }}
                    </p>
                    <span class="rounded-full bg-muted px-2 py-0.5 text-xs">{{ measure.status_label }}</span>
                </div>
                <p v-if="measure.class_guidance" class="rounded-md bg-background px-2 py-1" data-testid="class-guidance">
                    <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Em aula:</span> {{ measure.class_guidance }}
                </p>
                <div v-if="measure.references && measure.references.length > 0" class="space-y-1" data-testid="measure-references">
                    <MeasureReferenceLine v-for="reference in measure.references" :key="`${reference.kind}-${reference.label}`" :reference="reference" />
                </div>
                <template v-else>
                    <p v-for="designation in measure.measures" :key="designation.label">
                        {{ designation.label }}<span v-if="designation.level" class="text-muted-foreground"> · {{ designation.level }}</span>
                    </p>
                    <p v-if="measure.adaptation">{{ measure.adaptation }} <span class="text-muted-foreground">· Adaptação à avaliação</span></p>
                </template>
                <div v-if="measure.strategy || measure.context || measure.curricular_adaptation || measure.goals?.length" class="space-y-0.5 border-l-2 border-border pl-2" data-testid="measure-concretisation">
                    <p class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Concretização para o aluno</p>
                    <CurricularAdaptationBlock v-if="measure.curricular_adaptation" :adaptation="measure.curricular_adaptation" />
                    <p v-else-if="measure.strategy" class="text-muted-foreground"><span class="text-xs uppercase tracking-wide">Estratégia:</span> {{ measure.strategy }}</p>
                    <p v-if="measure.context" class="text-muted-foreground"><span class="text-xs uppercase tracking-wide">Contexto:</span> {{ measure.context }}</p>
                    <MeasureGoals v-if="measure.goals?.length" :goals="measure.goals" />
                </div>
                <p class="text-xs text-muted-foreground">
                    Desde {{ date(measure.started_on) }}<template v-if="measure.expected_end_on"> · vigência até {{ date(measure.expected_end_on) }}</template>
                    · {{ measure.subjects.length > 0 ? measure.subjects.join(', ') : 'todas as disciplinas' }}
                </p>
                <p v-if="measure.responsibles.length > 0" class="text-xs text-muted-foreground">
                    Também a implementam: {{ measure.responsibles.join(', ') }}<template v-if="measure.viewer_is_responsible"> (inclui-o a si)</template>
                </p>
            </li>
        </ul>
    </section>
</template>
