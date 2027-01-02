<script setup lang="ts">
import { computed } from 'vue';
import type { IndividualAnalysisEvidence } from '@/lib/individualAnalysis';
import { shortDate } from '@/lib/individualAnalysis';

/**
 * What a reading rests on. Built and shown by the application alone: titles,
 * dates and links are never part of a request.
 *
 * ONE FOLD, CLOSED. Inside it there are headings and flat lists, never another
 * fold nor a list within a list: a telephone opens it once and scrolls.
 *
 * Links open in another tab: a reading is not saved, and leaving the page would
 * lose it.
 */
const props = defineProps<{
    table: IndividualAnalysisEvidence['table'];
    /** Beside a reading of another choice: said, so the two are not confused. */
    ofSelection?: boolean;
}>();

type Learning = IndividualAnalysisEvidence['table']['learnings'][number];

/** The learnings of each element together: every one of them was read in one. */
const learningsByElement = computed(() => {
    const groups = new Map<string, { element: string; title: string; date: string; learnings: Learning[] }>();

    for (const learning of props.table.learnings) {
        const group = groups.get(learning.element) ?? {
            element: learning.element,
            title: learning.element_title,
            date: learning.applied_on,
            learnings: [],
        };
        group.learnings.push(learning);
        groups.set(learning.element, group);
    }

    return [...groups.values()];
});

const anyRepeated = computed(() => props.table.learnings.some((learning) => learning.same_name_elsewhere));
const questions = (codes: string[]): string => `${codes.length === 1 ? 'questão' : 'questões'} ${codes.join(', ')}`;
const counted = (count: number, one: string, many: string): string => `${count} ${count === 1 ? one : many}`;

const HEADING = 'mt-3 text-xs font-semibold';
</script>

<template>
    <details v-if="table.elements.length > 0" data-test="individual-evidence-table">
        <summary class="min-h-11 cursor-pointer py-3 text-xs font-medium">
            Tabela de evidências{{ ofSelection ? ' da seleção atual' : '' }} ({{ counted(table.learnings.length, 'aprendizagem', 'aprendizagens') }},
            {{ counted(table.elements.length, 'elemento', 'elementos') }})
        </summary>

        <template v-if="table.domains.length > 0">
            <h4 :class="HEADING">Suficiência por domínio, nos elementos desta seleção</h4>
            <ul class="space-y-1">
                <li v-for="domain in table.domains" :key="domain.name" class="text-xs">
                    <span class="font-medium">{{ domain.name }}</span> · {{ domain.label }}. {{ domain.reason }}
                    {{ counted(domain.questions, 'questão', 'questões') }} em {{ counted(domain.elements.length, 'elemento', 'elementos') }}.
                </li>
            </ul>
        </template>

        <template v-if="table.learnings.length > 0">
            <h4 :class="HEADING">Aprendizagens</h4>
            <p class="text-xs text-muted-foreground">
                Cada uma vem de um só elemento, por isso a evidência é limitada: recolhida num só dia.
                <template v-if="anyRepeated">† Igual noutro elemento, não confirmada como a mesma.</template>
            </p>
            <div v-for="group in learningsByElement" :key="group.element">
                <p class="mt-2 text-xs text-muted-foreground">{{ group.title }} · {{ shortDate(group.date) }}</p>
                <ul class="space-y-1">
                    <li v-for="learning in group.learnings" :key="learning.key" class="text-xs">
                        <span class="font-medium">{{ learning.name }}</span><template v-if="learning.same_name_elsewhere"> †</template>: {{ learning.result }},
                        {{ questions(learning.codes) }}.
                        <span v-if="!learning.sent" class="text-muted-foreground">Não entra no pedido.</span>
                    </li>
                </ul>
            </div>
        </template>

        <h4 :class="HEADING">Elementos e questões</h4>
        <p class="text-xs text-muted-foreground">
            O resultado de um elemento é só desse elemento; o resultado de um momento junta vários. «Gravado em» é a
            última gravação de uma classificação deste aluno, e não o primeiro lançamento.
        </p>
        <div v-for="element in table.elements" :key="element.ulid" class="mt-2">
            <h5 class="text-xs font-medium">
                {{ element.title }} · {{ shortDate(element.applied_on) }} · {{ element.result ?? 'sem resultado' }}
            </h5>
            <p class="text-xs text-muted-foreground">
                {{ element.type }}{{ element.initial_assessment ? ' (diagnóstico)' : '' }} · {{ element.moment }} · realizado em
                {{ shortDate(element.applied_on) }}<template v-if="element.saved_on"> · gravado em {{ shortDate(element.saved_on) }}</template>
                ·
                <a :href="element.url" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center underline underline-offset-2">
                    Abrir o elemento
                </a>
            </p>
            <ul class="space-y-1">
                <li v-for="question in element.questions" :key="question.code" class="text-xs">
                    <span class="font-medium">{{ question.code }}</span>
                    <template v-if="question.label && question.label !== question.code"> · {{ question.label }}</template>
                    <template v-if="question.domains.length"> · {{ question.domains.join(', ') }}</template>
                    · {{ question.points !== null ? `${question.points}${question.possible !== null ? ` de ${question.possible}` : ''}` : question.state_label }}
                    <template v-if="question.bonus"> · bónus</template>
                </li>
            </ul>
        </div>
    </details>
</template>
