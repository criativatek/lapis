<script setup lang="ts">
import type { IndividualAnalysisEvidence } from '@/lib/individualAnalysis';
import { shortDate } from '@/lib/individualAnalysis';

/**
 * What a reading rests on, element by element. Built and shown by the
 * application alone: titles, dates and links are never part of a request.
 *
 * Links open in another tab: a reading is not saved, and leaving the page would
 * lose it.
 */
defineProps<{ table: IndividualAnalysisEvidence['table'] }>();

const SUMMARY = 'cursor-pointer py-3 text-xs font-medium sm:py-1';
</script>

<template>
    <div
        v-if="table.elements.length > 0"
        class="space-y-1"
        data-test="individual-evidence-table"
    >
        <details v-if="table.domains.length > 0">
            <summary :class="SUMMARY">
                Suficiência por domínio ({{ table.domains.length }})
            </summary>
            <ul class="ml-2 space-y-1">
                <li
                    v-for="domain in table.domains"
                    :key="domain.name"
                    class="text-xs"
                >
                    <span class="font-medium">{{ domain.name }}</span> ·
                    {{ domain.label }}. {{ domain.reason }}
                    {{ domain.questions }}
                    {{ domain.questions === 1 ? 'questão' : 'questões' }} em
                    {{ domain.elements.length }}
                    {{
                        domain.elements.length === 1 ? 'elemento' : 'elementos'
                    }}
                </li>
            </ul>
        </details>

        <details v-if="table.learnings.length > 0">
            <summary :class="SUMMARY">
                Aprendizagens, por elemento ({{ table.learnings.length }})
            </summary>
            <ul class="ml-2 space-y-1">
                <li
                    v-for="learning in table.learnings"
                    :key="learning.key"
                    class="text-xs"
                >
                    <span class="font-medium">{{ learning.name }}</span> ·
                    {{ learning.element_title }} ({{
                        shortDate(learning.applied_on)
                    }}) · {{ learning.codes.join(', ') }} ·
                    {{ learning.label }}. {{ learning.reason }}
                    <span
                        v-if="learning.same_name_elsewhere"
                        class="text-muted-foreground"
                    >
                        Designação igual noutro elemento, não confirmada como a
                        mesma aprendizagem.
                    </span>
                    <span v-if="!learning.sent" class="text-muted-foreground"
                        >Não entra no pedido à IA.</span
                    >
                </li>
            </ul>
        </details>

        <details>
            <summary :class="SUMMARY">
                Elementos e questões ({{ table.elements.length }})
            </summary>
            <p class="ml-2 text-xs text-muted-foreground">
                O resultado de um elemento é só desse elemento; o resultado de
                um momento junta vários. «Gravado em» é a última gravação de uma
                classificação deste aluno, e não o primeiro lançamento.
            </p>
            <details
                v-for="element in table.elements"
                :key="element.ulid"
                class="ml-2"
            >
                <summary :class="SUMMARY">
                    {{ element.title }} · {{ shortDate(element.applied_on) }} ·
                    {{ element.result ?? 'sem resultado' }}
                </summary>
                <p class="text-xs text-muted-foreground">
                    {{ element.type
                    }}{{ element.initial_assessment ? ' (diagnóstico)' : '' }} ·
                    {{ element.moment }} · realizado em
                    {{ shortDate(element.applied_on)
                    }}<template v-if="element.saved_on">
                        · gravado em {{ shortDate(element.saved_on) }}</template
                    >
                    ·
                    <a
                        :href="element.url"
                        target="_blank"
                        rel="noopener"
                        class="inline-block py-2 underline underline-offset-2 sm:py-0"
                    >
                        Abrir o elemento
                    </a>
                </p>
                <ul class="space-y-1">
                    <li
                        v-for="question in element.questions"
                        :key="question.code"
                        class="text-xs"
                    >
                        <span class="font-medium">{{ question.code }}</span>
                        <template
                            v-if="
                                question.label &&
                                question.label !== question.code
                            "
                        >
                            · {{ question.label }}</template
                        >
                        <template v-if="question.domains.length">
                            · {{ question.domains.join(', ') }}</template
                        >
                        ·
                        {{
                            question.points !== null
                                ? `${question.points}${question.possible !== null ? ` de ${question.possible}` : ''}`
                                : question.state_label
                        }}
                        <template v-if="question.bonus"> · bónus</template>
                    </li>
                </ul>
            </details>
        </details>
    </div>
</template>
