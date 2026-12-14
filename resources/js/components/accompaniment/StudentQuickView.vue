<script setup lang="ts">
import CurricularAdaptationBlock from '@/components/interventions/CurricularAdaptationBlock.vue';
import MeasureGoals from '@/components/interventions/MeasureGoals.vue';
import type { AccompanimentMeasureRow } from '@/pages/interventions/partials/AccompanimentMeasuresGroup.vue';

/**
 * «CONSULTA RÁPIDA» de um aluno, para os professores da turma (E13, incremento F;
 * D7): num só bloco e só leitura, as adaptações necessárias em aula e as medidas
 * ligadas ao aluno no acompanhamento que se aplicam a esta turma, e as adaptações à
 * avaliação dele nesta turma, de todas as origens (a mesma fonte do aviso nos
 * elementos). Nunca o motivo, a descrição nem as revisões.
 */
defineProps<{ measures: AccompanimentMeasureRow[]; assessmentAdaptations: string[] }>();
</script>

<template>
    <section class="space-y-2 rounded-lg border border-border p-3 text-sm" aria-labelledby="quick-view-heading" data-testid="student-quick-view">
        <h2 id="quick-view-heading" class="text-sm font-semibold">Consulta rápida — adaptações e medidas</h2>
        <ul v-if="measures.length > 0" class="space-y-2">
            <li v-for="measure in measures" :key="measure.ulid" class="space-y-0.5">
                <p v-if="measure.class_guidance"><span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Em aula:</span> {{ measure.class_guidance }}</p>
                <p class="text-muted-foreground">
                    {{ measure.measures.map((designation) => designation.label).join(' · ') }}<template v-if="measure.adaptation"> · {{ measure.adaptation }}</template>
                    · {{ measure.status_label }}<template v-if="measure.strategy && !measure.curricular_adaptation"> · {{ measure.strategy }}</template>
                </p>
                <div v-if="measure.curricular_adaptation || measure.goals?.length" class="space-y-1.5 border-l-2 border-border pl-2">
                    <p class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Concretização para o aluno</p>
                    <CurricularAdaptationBlock v-if="measure.curricular_adaptation" :adaptation="measure.curricular_adaptation" />
                    <MeasureGoals v-if="measure.goals?.length" :goals="measure.goals" />
                </div>
            </li>
        </ul>
        <p v-if="assessmentAdaptations.length > 0">
            <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Adaptações à avaliação:</span>
            {{ assessmentAdaptations.join('; ') }}
        </p>
        <p class="text-xs text-muted-foreground">As medidas do acompanhamento são registadas por quem acompanha o aluno; aqui são só de leitura.</p>
    </section>
</template>
