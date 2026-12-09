<script setup lang="ts">
import { computed, ref } from 'vue';

/**
 * «N alunos desta turma têm adaptações à avaliação».
 *
 * Um aviso discreto, recolhido por omissão, que se abre para a lista
 * (aluno → designações). Só mostra DESIGNAÇÕES do catálogo: nunca o motivo, o
 * objetivo, a descrição nem as notas de revisão — esses ficam em Estratégias e
 * Medidas. É uma leitura derivada das medidas abertas e não se edita aqui.
 */
export type AssessmentAdaptations = {
    count: number;
    students: { number: number | null; name: string; adaptations: string[] }[];
    class_wide: string[];
};

const props = defineProps<{
    adaptations: AssessmentAdaptations;
}>();

const open = ref(false);

const headline = computed(() => {
    const { count, class_wide: classWide } = props.adaptations;

    if (count === 0) {
        return 'Esta turma tem adaptações à avaliação para toda a turma';
    }

    const students = count === 1 ? '1 aluno desta turma tem adaptações à avaliação' : `${count} alunos desta turma têm adaptações à avaliação`;

    return classWide.length > 0 ? `${students}, e há adaptações para toda a turma` : students;
});

function heading(student: AssessmentAdaptations['students'][number]): string {
    return student.number === null ? student.name : `N.º ${student.number} · ${student.name}`;
}
</script>

<template>
    <section class="rounded-md border border-border bg-muted/30 text-sm print:hidden" data-testid="assessment-adaptations">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            aria-controls="assessment-adaptations-list"
            @click="open = !open"
        >
            <span>{{ headline }}</span>
            <span class="text-xs text-muted-foreground" aria-hidden="true">{{ open ? 'Ocultar' : 'Ver' }}</span>
        </button>

        <div v-if="open" id="assessment-adaptations-list" class="space-y-3 border-t border-border px-3 py-3">
            <p v-if="adaptations.class_wide.length > 0" class="text-sm">
                <span class="font-medium">Para toda a turma:</span>
                {{ adaptations.class_wide.join('; ') }}
            </p>
            <ul v-if="adaptations.students.length > 0" class="space-y-2">
                <li v-for="(student, index) in adaptations.students" :key="index">
                    <p class="font-medium break-words">{{ heading(student) }}</p>
                    <p class="text-muted-foreground">{{ student.adaptations.join('; ') }}</p>
                </li>
            </ul>
            <p class="text-xs text-muted-foreground">
                Derivado das medidas planeadas ou em curso em Estratégias e Medidas. Só as designações.
            </p>
        </div>
    </section>
</template>
