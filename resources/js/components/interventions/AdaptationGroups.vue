<script setup lang="ts">
import { studentLabel } from '@/lib/assessmentAdaptations';
import type { AdaptationGroup } from '@/lib/assessmentAdaptations';

/**
 * As adaptações de um elemento AGRUPADAS POR ADAPTAÇÃO: «Leitura de enunciados — n.º 4 Bruno,
 * n.º 17 Marta», com a referência legal discreta. A mesma lista no aviso do elemento e na folha
 * de preparação. Só designações do catálogo; «Como se avalia» só quando o servidor o mandou.
 */
defineProps<{ groups: AdaptationGroup[] }>();

function names(group: AdaptationGroup): string {
    const listed = group.students.map(studentLabel);

    return (group.class_wide ? ['toda a turma', ...listed] : listed).join(', ');
}

function notes(group: AdaptationGroup): { who: string; text: string }[] {
    return [
        ...group.how.map((text) => ({ who: 'Toda a turma', text })),
        ...group.students.flatMap((student) => student.how.map((text) => ({ who: studentLabel(student), text }))),
    ];
}
</script>

<template>
    <ul class="space-y-2.5">
        <li v-for="group in groups" :key="`${group.label}-${group.reference}`" class="break-inside-avoid" data-testid="adaptation-group">
            <p class="break-words">
                <span class="font-medium">{{ group.label }}</span>
                <span v-if="group.reference" class="text-xs text-muted-foreground"> · {{ group.reference }}</span>
                — <span data-testid="adaptation-students">{{ names(group) }}</span>
            </p>
            <p v-for="(note, index) in notes(group)" :key="index" class="mt-1 border-l-2 border-border pl-2 break-words whitespace-pre-line text-muted-foreground" data-testid="adaptation-how">
                <span class="font-medium text-foreground">Como se avalia — {{ note.who }}:</span> {{ note.text }}
            </p>
        </li>
    </ul>
</template>
