<script setup lang="ts">
import { Badge } from '@/components/ui/badge';

/**
 * As medidas ativas e as adaptações à avaliação de UM aluno, como as lê quem o
 * acompanha (E13, D6): designação, nível, estado, datas e a turma a que se
 * aplicam. O motivo e o objetivo só chegam (`detail`) quando quem lê leciona
 * essa turma. Só leitura — as medidas vivem em «Estratégias e Medidas».
 */
export type MeasureRow = {
    ulid: string;
    measures: { level: string | null; label: string }[];
    adaptation: string | null;
    status: string;
    status_label: string;
    started_on: string;
    expected_end_on: string | null;
    class_label: string;
    subject: string;
    academic_year: string;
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
                <div class="min-w-0 space-y-0.5">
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
            <p class="text-xs text-muted-foreground">
                {{ measure.class_label }} · {{ measure.subject }} · {{ measure.academic_year }} · desde {{ date(measure.started_on) }}
                <template v-if="measure.expected_end_on"> · previsto até {{ date(measure.expected_end_on) }}</template>
            </p>
            <div v-if="measure.detail && (measure.detail.motive || measure.detail.objective)" class="space-y-1 pt-1 text-xs">
                <p v-if="measure.detail.motive"><span class="font-medium">Motivo:</span> {{ measure.detail.motive }}</p>
                <p v-if="measure.detail.objective"><span class="font-medium">Objetivo:</span> {{ measure.detail.objective }}</p>
            </div>
        </li>
    </ul>
</template>
