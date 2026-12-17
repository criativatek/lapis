<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { dayLabel } from '@/lib/assessmentAdaptations';
import { percent } from '@/lib/assessmentComparison';
import type { ComparisonStudent, MeasureComparisonView } from '@/lib/measureComparison';

/**
 * Os elementos antes e depois do início da medida, no domínio da leitura que a fundamentou (E17, P3).
 * DESCREVE NOTAS: subir, ficar igual e descer escrevem-se da mesma maneira, sem cor nem veredicto, e
 * nada aqui diz que a medida teve efeito.
 */
const props = defineProps<{ comparison: MeasureComparisonView }>();

const ready = computed(() => (props.comparison.state === 'ready' ? props.comparison : null));

function count(value: number, one: string, many: string): string {
    return `${value} ${value === 1 ? one : many}`;
}

const headline = computed(() => {
    const data = ready.value;

    if (!data) {
        return '';
    }

    return [
        `Antes do início: ${count(data.before.elements.length, 'elemento', 'elementos')}.`,
        `Depois: ${count(data.after.elements.length, 'elemento', 'elementos')}.`,
        `${count(data.with_both, 'aluno', 'alunos')} com valor nos dois períodos.`,
        data.note,
    ].join(' ');
});

const gaps = computed(() => {
    const data = ready.value;

    if (!data || data.with_both === data.total_students) {
        return '';
    }

    const parts = [
        data.only_before > 0 ? `${data.only_before} só com valor antes` : null,
        data.only_after > 0 ? `${data.only_after} só com valor depois` : null,
        data.without > 0 ? `${data.without} sem valor em nenhum` : null,
    ].filter(Boolean);

    return `Sem os dois valores, em ${count(data.total_students, 'aluno', 'alunos')} da medida: ${parts.join(', ')}.`;
});

function figure(entry: ComparisonStudent['before']): string {
    return entry.value === null ? 'sem dados' : `${percent(entry.value)}${entry.partial ? ' (parcial)' : ''}`;
}

function movementLabel(movement: NonNullable<ComparisonStudent['movement']>): string {
    if (movement.direction === 'flat') {
        return 'igual';
    }

    const size = Math.abs(Number(movement.points)).toLocaleString('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

    return `${movement.direction === 'up' ? 'subiu' : 'desceu'} ${size} p.p.`;
}
</script>

<template>
    <div class="space-y-2" data-testid="measure-comparison">
        <p v-if="comparison.state === 'unavailable'" class="text-muted-foreground">{{ comparison.reason }}</p>
        <template v-else-if="ready">
            <p class="text-xs text-muted-foreground">{{ ready.domain ?? 'Resultado global' }} · início a {{ dayLabel(ready.started_on) }}</p>
            <p data-testid="comparison-headline">{{ headline }}</p>
            <ul v-if="ready.notices.length > 0" class="space-y-1 rounded-md bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-400">
                <li v-for="notice in ready.notices" :key="notice.code">{{ notice.text }}</li>
            </ul>
            <p v-if="ready.movements" class="text-xs tabular-nums" data-testid="comparison-movements">
                Subiu: {{ ready.movements.up }} · Igual: {{ ready.movements.flat }} · Desceu: {{ ready.movements.down }}
            </p>
            <p v-if="gaps" class="text-xs text-muted-foreground">{{ gaps }}</p>

            <ul class="divide-y divide-border">
                <li v-for="student in ready.students" :key="student.enrollment_id" class="flex flex-wrap justify-between gap-x-3 py-1.5" data-testid="comparison-student">
                    <span class="min-w-0 break-words">{{ student.name }}</span>
                    <span class="tabular-nums">
                        antes {{ figure(student.before) }} · depois {{ figure(student.after) }}
                        <template v-if="student.movement"> · {{ movementLabel(student.movement) }}</template>
                        <span v-if="student.note" class="block text-xs text-muted-foreground">{{ student.note }}</span>
                    </span>
                </li>
            </ul>

            <details class="text-xs">
                <summary class="min-h-11 cursor-pointer py-3 font-medium">Elementos de avaliação usados</summary>
                <div class="grid gap-3 sm:grid-cols-2">
                    <section v-for="side in [{ label: 'Antes do início', elements: ready.before.elements }, { label: 'Desde o início', elements: ready.after.elements }]" :key="side.label">
                        <h4 class="font-medium text-muted-foreground">{{ side.label }}</h4>
                        <p v-if="side.elements.length === 0" class="text-muted-foreground">Nenhum elemento.</p>
                        <ul v-else>
                            <li v-for="element in side.elements" :key="element.href" class="py-0.5" data-testid="comparison-element">
                                <span class="text-muted-foreground tabular-nums">{{ dayLabel(element.applied_on) }}</span>
                                <Link :href="element.href" class="ml-2 break-words text-primary hover:underline">{{ element.title }}</Link>
                                <span v-if="element.provisional" class="text-muted-foreground"> · provisório</span>
                            </li>
                        </ul>
                    </section>
                </div>
            </details>
        </template>
    </div>
</template>
