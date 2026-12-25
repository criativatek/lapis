<script setup lang="ts">
import { CircleAlert } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import SelfAssessmentValue from '@/components/SelfAssessmentValue.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { CALCULATED_PROPOSAL, decisionHeading, staleProposalReason } from '@/lib/finalClassification';
import { pct, truncatePercent } from '@/lib/results';
import { anyOtherCriteria, EARLIER_LEGEND } from '@/lib/selfAssessmentReading';
import type {
    EvaluationSheetDecisionScale,
    EvaluationSheetDomain,
    EvaluationSheetStudent,
} from '@/types';

/**
 * Onde o professor ATRIBUI a classificação, a partir da própria pauta.
 *
 * DUAS COISAS DIFERENTES, LADO A LADO E NUNCA MISTURADAS: a PROPOSTA do
 * Lapispro, que o professor não altera nem pode alterar, e a DECISÃO, que é
 * dele e só dele (§3.3). O painel mostra a primeira como contexto e recolhe a
 * segunda; nenhum campo aqui escreve na proposta.
 *
 * COMPACTO POR DESENHO. Não é uma segunda pauta: leva o que é preciso para
 * decidir — o nome, a proposta, os domínios, o que o aluno disse de si próprio
 * e o que já está atribuído — e mais nada. Quem quiser a turma inteira tem-na
 * atrás, que é de onde este painel foi aberto.
 *
 * NÃO GUARDA NADA. Emite o que o professor escolheu; quem escreve é o ecrã,
 * pelo caminho canónico (`classifications.decide`).
 */

const props = defineProps<{
    /** Null enquanto fechado. O aluno cuja decisão está a ser tomada. */
    student: EvaluationSheetStudent | null;
    decision: EvaluationSheetDecisionScale;
    domains: EvaluationSheetDomain[];
    saving: boolean;
    /** A recusa do servidor, dita por palavras. Nunca uma célula a fingir que guardou. */
    error: string | null;
    /** A unidade que fecha o ano: a proposta é a calculada e a decisão é a classificação final. */
    isFinalUnit?: boolean;
    /** A proposta nasce da avaliação contínua até esta unidade (qualquer unidade com pelo menos uma anterior). */
    proposalFromContinuous?: boolean;
}>();

const emit = defineEmits<{
    close: [];
    save: [payload: { final_scale_level_id: number | null; final_value: string | null }];
    useProposal: [];
}>();

const chosenLevelId = ref<number | null>(null);
const chosenValue = ref<string>('');

/**
 * ABRE NO QUE JÁ ESTÁ ATRIBUÍDO, não na proposta.
 *
 * Alterar uma decisão começa na decisão que existe — é isso que o professor
 * está a rever. Onde ainda não há decisão nenhuma o campo abre vazio: uma
 * proposta pré-selecionada seria o sistema a decidir por omissão, que é
 * exatamente o que §3.3 proíbe.
 */
watch(
    () => props.student,
    (student) => {
        chosenLevelId.value = student?.classification?.final_scale_level_id ?? null;
        // Um valor decidido noutra escala não é um valor desta: não se pré-preenche.
        chosenValue.value = student?.classification?.final_value_scale ? '' : (student?.classification?.final_value ?? '');
    },
    { immediate: true },
);

const isOpen = computed(() => props.student !== null);

/** «3 — Suficiente» quando há menção, «16» quando a escala é um intervalo. */
function readable(code: string | null | undefined, label: string | null | undefined, value: string | null): string {
    const head = code ?? value;

    if (head === null || head === undefined) {
        return '—';
    }

    return label ? `${head} — ${label}` : head;
}

const isStale = computed(
    () =>
        props.student?.classification?.proposal_is_stale === true &&
        (props.student?.classification?.current_scale_level_id ?? null) !== null,
);

/**
 * A proposta que o professor vê ao decidir — a de HOJE.
 *
 * Enquanto a guardada corresponder aos dados, são a mesma coisa. Quando deixam
 * de coincidir é a atual que se mostra: o servidor recusa confirmar sobre uma
 * proposta desatualizada, e pôr aqui o número velho seria oferecer ao professor
 * exatamente aquilo que ele não vai conseguir guardar.
 */
const proposal = computed(() => {
    const classification = props.student?.classification;

    if (!classification) {
        return '—';
    }

    if (isStale.value) {
        return readable(
            classification.current_scale_level_code,
            classification.current_scale_level_label,
            classification.current_value ?? null,
        );
    }

    return readable(
        classification.proposed_scale_level_code,
        classification.proposed_scale_level_label,
        classification.proposed_value,
    );
});

/** Ainda não há linha de classificação: a proposta não foi gerada (não é «sem resultado»). */
const proposalNotGenerated = computed(() => props.student !== null && !props.student.classification);

/**
 * M1 (revisão da #498): sem média não há nada para propor — dito assim, e não «ainda não gerada», que mandaria
 * o professor gerar uma proposta que não pode existir. Só quando não há proposta nenhuma à vista.
 */
const withoutResult = computed(
    () =>
        props.student !== null &&
        proposal.value === '—' &&
        // O servidor diz se há com que propor (a média OU a avaliação contínua de onde a proposta nasce); sem
        // essa resposta (uma pauta guardada), só a falta de média.
        (props.student.no_proposal_basis ?? (props.student.overall?.normalized_value ?? null) === null) === true,
);

/**
 * O NÚMERO DE QUE A PROPOSTA NASCE, quando não é o desta unidade.
 *
 * Na unidade que fecha o ano a proposta é a avaliação contínua final — a média
 * ponderada dos resultados formais de todas as unidades — e não o resultado
 * isolado do último semestre que a grelha mostra ao lado. Sem esta linha o
 * professor via uma proposta que não conseguia conferir com número nenhum no
 * ecrã.
 *
 * Quando os dois valores são o mesmo (a primeira unidade, ou uma unidade cujas
 * anteriores não têm resultados), repeti-lo em duas linhas seria ruído.
 */
const proposalBasis = computed(() => {
    const basis = props.student?.classification?.current_normalized_value ?? null;
    const standalone = props.student?.overall.normalized_value ?? null;

    if (basis === null || standalone === null || truncatePercent(basis) === truncatePercent(standalone)) {
        return null;
    }

    return pct(basis);
});

const assigned = computed(() => {
    const classification = props.student?.classification;

    if (!classification) {
        return null;
    }

    if (classification.final_scale_level_id === null && classification.final_value === null) {
        return null;
    }

    return readable(
        classification.final_scale_level_code,
        classification.final_scale_level_label,
        // Um valor decidido numa escala de percentagem lê-se como percentagem.
        classification.final_value !== null && classification.final_value_is_percentage === true
            ? `${String(Number(classification.final_value)).replace('.', ',')}%`
            : classification.final_value,
    );
});

/**
 * O global do aluno NESTA UNIDADE, em percentagem — a mesma leitura da coluna
 * «Quant.» da grelha e a mesma de cada domínio na lista abaixo.
 *
 * Mostrava aqui o valor na escala quando ele existia, e numa escala de bandas
 * esse valor é o número do nível: um «3.000» solto por cima de uma lista de
 * percentagens, sem rótulo que dissesse o que era.
 */
const overall = computed(() => pct(props.student?.overall.normalized_value ?? null));

/** Os domínios do perfil, com o que este aluno tem em cada um. */
const domainRows = computed(() =>
    props.domains.map((domain) => {
        const row = props.student?.domains.find((candidate) => candidate.domain_id === domain.domain_id);

        return {
            id: domain.domain_id,
            name: domain.name,
            color: domain.color,
            quantitative: pct(row?.normalized_value ?? null),
            level: row?.scale_level_code ?? row?.scale_level_label ?? null,
            levelTitle:
                row?.scale_level_code && row.scale_level_label
                    ? `${row.scale_level_code} — ${row.scale_level_label}`
                    : undefined,
            warning: row?.has_coverage_warning === true,
            said: row?.self_assessment ?? null,
        };
    }),
);

/** Se alguma das leituras mostradas leva a marca «(ant.)» — o que obriga à legenda. */
const hasEarlierMark = computed(() =>
    anyOtherCriteria([props.student?.self_assessment ?? null, ...(props.student?.domains.map((domain) => domain.self_assessment ?? null) ?? [])]),
);

/** Se este aluno se pronunciou de todo — globalmente ou sobre algum domínio. */
const hasSelfAssessment = computed(
    () =>
        (props.student?.self_assessment ?? null) !== null ||
        (props.student?.domains.some((domain) => (domain.self_assessment ?? null) !== null) ?? false),
);

/** Vazio não é uma decisão: guardar exige que alguma coisa tenha sido escolhida. */
const canSave = computed(() =>
    props.decision.classifies_by_level ? chosenLevelId.value !== null : chosenValue.value.trim() !== '',
);

function save(): void {
    if (!canSave.value || props.saving) {
        return;
    }

    emit(
        'save',
        props.decision.classifies_by_level
            ? { final_scale_level_id: chosenLevelId.value, final_value: null }
            : { final_scale_level_id: null, final_value: chosenValue.value.trim() },
    );
}

function onOpenChange(open: boolean): void {
    if (!open) {
        emit('close');
    }
}
</script>

<template>
    <Dialog :open="isOpen" @update:open="onOpenChange">
        <DialogContent v-if="student" class="max-h-[90vh] gap-3 overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>
                    {{ assigned === null ? 'Atribuir' : 'Alterar' }} — {{ student.name }}
                </DialogTitle>
                <DialogDescription>
                    O Lapispro propõe; a classificação é sua. A proposta fica como está, aconteça o que
                    acontecer a esta decisão.
                </DialogDescription>
            </DialogHeader>

            <!-- O QUE SE PRECISA DE VER PARA DECIDIR, e por esta ordem: o que o
                 sistema propôs, o que já está atribuído, e as evidências. -->
            <div class="grid gap-2 sm:grid-cols-2">
                <div class="rounded-md border border-border bg-muted/20 px-3 py-2">
                    <p class="text-xs text-muted-foreground">{{ isFinalUnit || proposalFromContinuous ? `${CALCULATED_PROPOSAL} do Lapispro` : 'Proposta do Lapispro' }}</p>
                    <p class="text-sm font-medium" data-testid="decision-proposal">{{ withoutResult ? 'Sem resultado para propor' : proposalNotGenerated ? 'Ainda não gerada' : proposal }}</p>
                    <!-- N3 (revisão crítica): sem proposta gerada, diz-se porquê e onde se gera, em vez de um
                         «—» ao lado da apreciação que a pauta mostra (essa é a leitura da média, não a proposta). -->
                    <p v-if="proposalNotGenerated && !withoutResult" class="mt-0.5 text-xs text-muted-foreground" data-testid="decision-proposal-missing">
                        A apreciação da pauta é a leitura da média; a proposta gera-se em Classificações, com «Gerar /
                        atualizar propostas».
                    </p>
                    <!-- DE QUE NÚMERO ELA NASCE, quando não é o desta unidade.
                         No fecho do ano a proposta é a avaliação contínua final,
                         e é ela que tem de estar escrita — uma recomendação que
                         não se pode conferir com nada no ecrã é um número para
                         acreditar, não para decidir. -->
                    <p v-if="proposalBasis" class="mt-0.5 text-xs text-muted-foreground">
                        {{ isFinalUnit ? 'Média ponderada final' : 'Avaliação contínua até este período' }}: <span class="font-medium tabular-nums">{{ proposalBasis }}</span>
                    </p>
                </div>
                <div class="rounded-md border border-border bg-muted/20 px-3 py-2">
                    <p class="text-xs text-muted-foreground">{{ decisionHeading(isFinalUnit === true, decision.label) }}</p>
                    <p class="text-sm font-medium">{{ assigned ?? 'Ainda não atribuído' }}</p>
                </div>
            </div>

            <!-- A PROPOSTA GUARDADA JÁ NÃO CORRESPONDE AOS DADOS. Dito aqui,
                 antes de o professor tentar guardar: o servidor recusa a
                 decisão neste estado, e descobrir isso pela mensagem de erro
                 depois de clicar é descobri-lo tarde. -->
            <p
                v-if="isStale"
                data-testid="stale-proposal-notice"
                class="rounded-md border border-sky-300 bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
            >
                <CircleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" /><strong>Proposta desatualizada.</strong>
                {{ staleProposalReason(isFinalUnit === true, proposalFromContinuous === true) }}
                Acima está a proposta para os dados atuais; gere-a novamente em Classificações antes de decidir.
            </p>

            <div class="rounded-md border border-border">
                <div class="flex items-center justify-between border-b border-border px-3 py-1.5 text-xs">
                    <span class="font-medium">Global</span>
                    <span class="flex items-center gap-3">
                        <!-- A perceção do aluno ao lado da evidência, que é o
                             ponto de a mostrar aqui: comparar. Rotulada, para
                             que nunca se leia como mais um resultado. -->
                        <span v-if="hasSelfAssessment" class="text-muted-foreground">
                            Autoavaliação:
                            <SelfAssessmentValue v-if="student.self_assessment" :reading="student.self_assessment" class="font-medium" />
                            <span v-else class="font-medium">—</span>
                        </span>
                        <span class="tabular-nums">{{ overall }}</span>
                    </span>
                </div>
                <ul class="divide-y divide-border">
                    <li
                        v-for="row in domainRows"
                        :key="row.id"
                        class="flex items-center justify-between gap-2 px-3 py-1.5 text-xs"
                    >
                        <span class="flex min-w-0 items-center gap-1.5">
                            <!-- Cor = identidade do domínio, nunca desempenho.
                                 E nunca a única informação: o nome está lá. -->
                            <span
                                class="size-2.5 shrink-0 rounded-full"
                                :style="{ backgroundColor: row.color }"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ row.name }}</span>
                            <span v-if="row.warning" class="shrink-0 text-sky-700 dark:text-sky-400" title="Cobertura parcial ou elementos em falta.">⚠</span>
                        </span>
                        <span class="flex shrink-0 items-center gap-3 tabular-nums">
                            <span v-if="hasSelfAssessment" class="min-w-6 text-right text-muted-foreground">
                                <SelfAssessmentValue v-if="row.said" :reading="row.said" :domain="row.name" prefix="A" compact />
                            </span>
                            <span class="text-muted-foreground">{{ row.quantitative }}</span>
                            <span class="min-w-6 text-right font-medium" :title="row.levelTitle">{{ row.level ?? '—' }}</span>
                        </span>
                    </li>
                </ul>
                <p v-if="hasSelfAssessment" class="border-t border-border px-3 py-1.5 text-xs text-muted-foreground">
                    «A» é o que o aluno disse de si próprio. É informação de apoio — nunca determina a
                    classificação.
                    <template v-if="hasEarlierMark">{{ EARLIER_LEGEND }}</template>
                </p>
            </div>

            <!-- ONDE A DECISÃO É TOMADA. Um seletor fechado na escala de níveis,
                 o intervalo da própria escala quando é isso que ela é. -->
            <div class="space-y-1">
                <label :for="`decisao-${student.enrollment_id}`" class="text-sm font-medium">
                    {{ decisionHeading(isFinalUnit === true, decision.label) }}
                </label>
                <select
                    v-if="decision.classifies_by_level"
                    :id="`decisao-${student.enrollment_id}`"
                    v-model="chosenLevelId"
                    class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                >
                    <option :value="null">— escolher —</option>
                    <option v-for="level in decision.levels" :key="level.id" :value="level.id">
                        {{ level.code }} — {{ level.label }}
                    </option>
                </select>
                <input
                    v-else
                    :id="`decisao-${student.enrollment_id}`"
                    v-model="chosenValue"
                    type="number"
                    step="0.001"
                    inputmode="decimal"
                    :min="decision.min_value ?? undefined"
                    :max="decision.max_value ?? undefined"
                    class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm tabular-nums"
                />
                <p v-if="!decision.classifies_by_level && decision.min_value" class="text-xs text-muted-foreground">
                    Entre {{ decision.min_value }} e {{ decision.max_value }}.
                </p>
                <InputError :message="error ?? undefined" />
            </div>

            <DialogFooter class="gap-2 sm:justify-between">
                <!-- «Usar proposta» é uma DECISÃO como outra qualquer: adotar a
                     proposta é um ato explícito, escrito como tal, e só existe
                     onde há proposta por adotar. -->
                <button
                    v-if="student.can_use_proposal"
                    type="button"
                    class="rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40 disabled:opacity-60"
                    :disabled="saving"
                    @click="emit('useProposal')"
                >
                    Usar proposta
                </button>
                <span v-else />

                <span class="flex gap-2">
                    <button
                        type="button"
                        class="rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                        @click="emit('close')"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        class="rounded-md border border-primary bg-primary px-3 py-1.5 text-sm font-medium text-primary-foreground disabled:opacity-60"
                        :disabled="!canSave || saving"
                        @click="save"
                    >
                        {{ saving ? 'A guardar…' : 'Guardar decisão' }}
                    </button>
                </span>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
