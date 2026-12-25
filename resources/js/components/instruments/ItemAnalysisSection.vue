<script setup lang="ts">
import { computed, ref } from 'vue';
import CriterionNote from '@/components/instruments/CriterionNote.vue';
import PlickersResponses from '@/components/instruments/PlickersResponses.vue';
import TableShell from '@/components/TableShell.vue';
import { show as itemNoteShow } from '@/routes/instruments/items/note';
import type { ItemAnalysis, ItemAnalysisAggregate } from '@/types/resultsAnalysis';

/**
 * «Análise por questão» — o que cada questão, grupo, domínio e conteúdo pediu aos
 * alunos avaliados. SÓ NÚMEROS: sem rótulos («difícil», «para refletir»), sem cores
 * de alerta (os limiares são uma decisão por tomar, DR-7). As barras são neutras e
 * numa escala ABSOLUTA de 0 a 100 %. Sem nomes de alunos: tudo agregado.
 *
 * Nada é calculado aqui: o servidor envia os números (os mesmos do PDF da grelha);
 * este componente só os escreve com vírgula decimal.
 */
const props = defineProps<{
    analysis: ItemAnalysis;
    instrumentUlid: string;
    /** Quem pode avaliar a turma altera os critérios de correção; quem só vê, lê-os. */
    canEdit: boolean;
}>();

type Tab = 'questions' | 'groups' | 'domains' | 'contents';

const tabs = computed<{ key: Tab; label: string }[]>(() => {
    const available: { key: Tab; label: string }[] = [{ key: 'questions', label: 'Por questão' }];

    if (props.analysis.groups.length > 1) {
        available.push({ key: 'groups', label: 'Por grupo' });
    }

    if (props.analysis.domains.length > 1) {
        available.push({ key: 'domains', label: 'Por domínio' });
    }

    if (props.analysis.contents.length > 1) {
        available.push({ key: 'contents', label: 'Por conteúdo' });
    }

    return available;
});

const selected = ref<Tab>('questions');

const aggregates = computed<ItemAnalysisAggregate[]>(() => {
    switch (selected.value) {
        case 'groups':
            return props.analysis.groups;
        case 'domains':
            return props.analysis.domains;
        case 'contents':
            return props.analysis.contents;
        default:
            return [];
    }
});

const firstColumnLabel = computed(
    () => ({ questions: 'Questão', groups: 'Grupo', domains: 'Domínio', contents: 'Conteúdo' })[selected.value],
);

const hasAssessedAnything = computed(() => props.analysis.questions.some((question) => question.assessed > 0));

/** «72.4» é «72,4»; null nunca é zero. */
function dec(value: string | null): string {
    return value === null ? '—' : value.replace('.', ',');
}

function percent(value: string | null): string {
    return value === null ? '—' : `${dec(value)} %`;
}

/** Comprimento da barra: escala absoluta 0–100, nunca reescalada. */
function barWidth(value: string | null): string {
    if (value === null) {
        return '0%';
    }

    return `${Math.min(100, Math.max(0, Number(value)))}%`;
}

function coverage(assessed: number, covered: number): string {
    return `${assessed} de ${covered}`;
}
</script>

<template>
    <section aria-labelledby="section-item-analysis" class="space-y-3" data-testid="item-analysis">
        <h2 id="section-item-analysis" class="text-base font-semibold">Análise por questão</h2>

        <p class="text-xs text-muted-foreground" data-testid="item-analysis-note">{{ analysis.note }}</p>

        <p v-if="analysis.caution" class="text-xs text-muted-foreground" data-testid="item-analysis-caution">
            {{ analysis.caution }}
        </p>

        <p v-if="analysis.questions.length === 0" class="text-sm text-muted-foreground" data-testid="item-analysis-empty">
            Este elemento de avaliação ainda não tem questões.
        </p>
        <p v-else-if="analysis.covered === 0" class="text-sm text-muted-foreground" data-testid="item-analysis-empty">
            Não há alunos abrangidos por este elemento de avaliação.
        </p>

        <template v-else>
            <div v-if="tabs.length > 1" class="flex flex-wrap gap-1.5" role="group" aria-label="Ver a análise">
                <button
                    v-for="tab in tabs"
                    :key="tab.key"
                    type="button"
                    class="rounded-full border px-3 py-1 text-sm"
                    :class="tab.key === selected
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-border text-muted-foreground hover:text-foreground'"
                    :aria-pressed="tab.key === selected"
                    @click="selected = tab.key"
                >
                    {{ tab.label }}
                </button>
            </div>

            <p v-if="!hasAssessedAnything" class="text-sm text-muted-foreground" data-testid="item-analysis-nothing-assessed">
                Ainda sem pontuações avaliadas: a cobertura mostra o que falta.
            </p>

            <!-- Por questão -->
            <TableShell v-if="selected === 'questions'">
                <template #head>
                    <tr>
                        <th scope="col" class="sticky left-0 z-10 bg-muted px-3 py-2 text-left font-medium">Questão</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Cotação</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Avaliados</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Média (pontos)</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Média (% da cotação)</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Com cotação máxima</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Com parte da cotação</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Com zero pontos</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Mínimo</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Máximo</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Por avaliar</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Ausentes</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Dispensados</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Não aplicável</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Outros</th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="(question, index) in analysis.questions" :key="question.item_ulid ?? `${question.code}-${index}`" data-testid="item-analysis-question">
                        <th scope="row" class="sticky left-0 z-10 bg-background px-3 py-1.5 text-left font-medium whitespace-nowrap">
                            <CriterionNote
                                v-if="question.item_id !== undefined && question.item_ulid !== undefined"
                                :item-id="question.item_id"
                                :code="question.code"
                                :has-note="question.has_criterion_note === true"
                                :note-url="itemNoteShow.url({ instrument: instrumentUlid, item: question.item_ulid })"
                                :url="`/instruments/${instrumentUlid}/items/notes`"
                                :editable="canEdit"
                            />
                            <template v-else>{{ question.code }}</template>
                            <span v-if="question.is_bonus" class="ml-1 text-xs font-normal text-muted-foreground">bónus</span>
                            <span class="block max-w-48 truncate text-xs font-normal text-muted-foreground">{{ question.content }}</span>
                        </th>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.without_quota ? 'sem cotação' : dec(question.quota) }}</td>
                        <td class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums" data-testid="coverage">{{ coverage(question.assessed, question.covered) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums" data-testid="mean-points">{{ dec(question.mean_points) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">
                            <span data-testid="mean-percent">{{ percent(question.mean_percent) }}</span>
                            <div v-if="question.mean_percent !== null" class="mt-1 ml-auto h-1.5 w-24 rounded bg-muted" aria-hidden="true">
                                <div class="h-full rounded bg-primary/70" :style="{ width: barWidth(question.mean_percent) }" />
                            </div>
                        </td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.full ?? '—' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.partial ?? '—' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.zero ?? '—' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ dec(question.minimum) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ dec(question.maximum) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.pending }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.absent }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.exempt }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.not_applicable }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ question.other }}</td>
                    </tr>
                </template>
            </TableShell>

            <!-- Por grupo / domínio / conteúdo -->
            <TableShell v-else>
                <template #head>
                    <tr>
                        <th scope="col" class="sticky left-0 z-10 bg-muted px-3 py-2 text-left font-medium">{{ firstColumnLabel }}</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Questões</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Avaliações</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Média (% da cotação)</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Por avaliar</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Ausentes</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Dispensados</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Não aplicável</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Outros</th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="(row, index) in aggregates" :key="row.key ?? index" data-testid="item-analysis-aggregate">
                        <th scope="row" class="sticky left-0 z-10 bg-background px-3 py-1.5 text-left font-medium">{{ row.label }}</th>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ row.questions }}</td>
                        <td class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums">{{ coverage(row.assessed, row.cells) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">
                            <span data-testid="mean-percent">{{ percent(row.mean_percent) }}</span>
                            <div v-if="row.mean_percent !== null" class="mt-1 ml-auto h-1.5 w-24 rounded bg-muted" aria-hidden="true">
                                <div class="h-full rounded bg-primary/70" :style="{ width: barWidth(row.mean_percent) }" />
                            </div>
                        </td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ row.pending }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ row.absent }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ row.exempt }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ row.not_applicable }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ row.other }}</td>
                    </tr>
                </template>
            </TableShell>

            <ul class="list-disc space-y-0.5 pl-5 text-xs text-muted-foreground">
                <li>Barras numa escala absoluta de 0 a 100 % da cotação.</li>
                <li>{{ analysis.bonus_note }}</li>
                <li v-if="selected === 'domains'" data-testid="item-analysis-domain-note">{{ analysis.domain_note }}</li>
                <li v-if="selected === 'domains' && analysis.questions_without_domain > 0">
                    {{ analysis.questions_without_domain }}
                    {{ analysis.questions_without_domain === 1 ? 'questão sem domínio não entra' : 'questões sem domínio não entram' }}
                    nesta vista.
                </li>
            </ul>

            <PlickersResponses v-if="analysis.plickers" :distribution="analysis.plickers" />
        </template>
    </section>
</template>
