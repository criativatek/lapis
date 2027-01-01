<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { CircleAlert, Lock, PencilLine, RefreshCw, Send } from '@lucide/vue';
import { computed, ref } from 'vue';
import ProfileRequirementResolver from '@/components/assessment/ProfileRequirementResolver.vue';
import RectificationHistory from '@/components/classifications/RectificationHistory.vue';
import RectifyDialog from '@/components/classifications/RectifyDialog.vue';
import Heading from '@/components/Heading.vue';
import ClassReadingEmptyState from '@/components/results/ClassReadingEmptyState.vue';
import FinalUnitNotice from '@/components/results/FinalUnitNotice.vue';
import SelfAssessmentValue from '@/components/SelfAssessmentValue.vue';
import StudentAvatar from '@/components/StudentAvatar.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useClassAccess } from '@/composables/useClassAccess';
import { decidedScaleNote } from '@/lib/decidedValue';
import { decisionHeading, FINAL_CLASSIFICATION, proposalHeading, staleProposalReason } from '@/lib/finalClassification';
import type { FullAbsenceState } from '@/lib/participation';
import { withFullAbsence } from '@/lib/participation';
import { ACCUMULATED, ACCUMULATED_EXPLANATION, ACCUMULATED_LONG } from '@/lib/readings';
import type { RectificationReasonOption, RectificationScale, RectificationState } from '@/lib/rectification';
import { pct } from '@/lib/results';
import { anyOtherCriteria, EARLIER_LEGEND } from '@/lib/selfAssessmentReading';
import type { SelfAssessmentReading } from '@/lib/selfAssessmentReading';
import { statusToneClasses } from '@/lib/statusTone';

type Proposal = {
    value: string | null;
    state: 'resolved' | 'unconfigured' | 'no_result';
    is_percentage: boolean;
};
/** What the teacher decided, on the scale: «4» plus «Bom», or just a number. */
type Decision = {
    code: string;
    label: string | null;
    scale_level_id: number | null;
    /** The value was decided on a percentage scale: it is read as «65%», never as a level. */
    is_percentage?: boolean;
    /** The scale the value was decided on, when it is not the class's scale today. */
    scale_name?: string | null;
};
/** The student's own overall judgement, as Resultados shows it. */
type SelfAssessment = SelfAssessmentReading;
type Level = { id: number; code: string; label: string };
type Classification = {
    ulid: string;
    status: string;
    status_label: string;
    proposal: Proposal;
    proposed_scale_level_id: number | null;
    /** A proposta guardada já não corresponde aos dados de hoje — «Usar proposta» seria recusada. */
    proposal_is_stale?: boolean;
    decision: Decision | null;
    overridden: boolean;
    observation: string | null;
    /** «Usar proposta» — a first decision only. */
    can_confirm: boolean;
    /** «Alterar» — true until the classification is published. */
    can_change: boolean;
    is_published: boolean;
    /** Retificar uma publicada: o que o servidor permite e quantas vezes já aconteceu. */
    rectification?: RectificationState | null;
};
type Row = {
    enrollment_ulid: string;
    name: string;
    photo_url: string | null;
    class_number: number | null;
    weighted_average: string | null;
    /** M1: há com que propor — a média deste período ou a avaliação contínua de onde a proposta nasce. */
    has_proposal_basis?: boolean;
    /** Faltou a tudo (D-6), no âmbito lido: só existe quando é verdade. */
    full_absence?: FullAbsenceState;
    self_assessment: SelfAssessment;
    classification: Classification | null;
};

const props = defineProps<{
    schoolClass: {
        ulid: string;
        label: string;
        subject: string;
        has_profile: boolean;
        scale_name: string | null;
        /** «Nível atribuído» or «Classificação atribuída» — the scale's own terms. */
        decision_label: string;
        classifies_by_level: boolean;
        levels: Level[];
        min_value: string | null;
        max_value: string | null;
    };
    periods: { ulid: string; label: string; selected: boolean }[];
    rows: Row[];
    /** A unidade que fecha o ano: a proposta nasce da avaliação contínua do ano. */
    isFinalUnit?: boolean;
    /** A proposta nasce da avaliação contínua até esta unidade (qualquer unidade com pelo menos uma anterior). */
    proposalFromContinuous?: boolean;
    /** O que publicar faz ao momento final da unidade; null sem perfil ou sem unidade. */
    finalMoment?: { state: 'consolidated' | 'automatic' | 'optional'; unit_label: string } | null;
    rectificationReasons?: RectificationReasonOption[];
}>();

// Classificar é avaliar: não se oferece a quem só consulta nem numa turma arquivada.
const { canAssess } = useClassAccess();

const page = usePage();
const selectedPeriod = computed(() => props.periods.find((period) => period.selected) ?? null);
const hasEarlierMark = computed(() => anyOtherCriteria(props.rows.map((row) => row.self_assessment)));
const pending = computed(() => props.rows.filter((row) => row.classification?.can_confirm).length);
const confirmedCount = computed(() => props.rows.filter((row) => row.classification?.status === 'confirmed').length);

function basePath(periodUlid?: string): string {
    const period = periodUlid ?? selectedPeriod.value?.ulid ?? '';

    return `/classes/${props.schoolClass.ulid}/classifications/${period}`;
}

// «15.000» stored is «15» read; «15.500» stays «15,5». Never string surgery on
// the zeros — «100.000» would lose its own.
function onScale(value: string): string {
    return String(Number(value)).replace('.', ',');
}

/**
 * The decision as the cell shows it. A band is named by the scale — which may
 * be «MB» and not a number at all — so its code is printed as it stands; an
 * interval scale's decision is a number and is read as one.
 */
function decisionText(decision: Decision): string {
    if (decision.scale_level_id !== null) {
        return decision.code;
    }

    return decision.is_percentage === true ? `${onScale(decision.code)}%` : onScale(decision.code);
}

/** «4 — Bom» when the scale has bands, «15» when it is an interval. */
function decisionTitle(decision: Decision): string {
    const text = decision.label === null ? decisionText(decision) : `${decision.code} — ${decision.label}`;

    // A value decided on another scale is said as it was taken, never re-read on today's.
    const note = decidedScaleNote(decision.scale_name);

    return note === null ? text : `${text} — ${note}`;
}

// The proposal already comes translated to the profile's scale — a 4, a "Bom",
// an 80%. The "%" is only appended when the scale is itself a percentage.
function proposalLabel(proposal: Proposal): string {
    if (proposal.value === null) {
        return '—';
    }

    return proposal.is_percentage ? `${proposal.value}%` : proposal.value;
}

/** A escala em que se retifica é a mesma em que se decide. */
const rectifyScale = computed<RectificationScale>(() => ({
    label: props.schoolClass.decision_label,
    classifies_by_level: props.schoolClass.classifies_by_level,
    levels: props.schoolClass.levels,
    min_value: props.schoolClass.min_value,
    max_value: props.schoolClass.max_value,
}));

function rectifyCurrent(decision: Decision): { text: string; levelId: number | null; value: string | null } {
    return {
        text: decisionTitle(decision),
        levelId: decision.scale_level_id,
        // Um valor decidido noutra escala não é um valor desta: não se compara.
        value: decision.scale_level_id === null && !decision.scale_name ? decision.code : null,
    };
}

function rectifySubmitUrl(row: Row): string {
    return `${basePath()}/${row.enrollment_ulid}/rectify`;
}

function rectificationUrl(classification: Classification): string {
    return `/classes/${props.schoolClass.ulid}/classifications/${classification.ulid}/rectification`;
}

function selectPeriod(ulid: string): void {
    consolidateFinal.value = false;
    router.get(basePath(ulid), {}, { preserveScroll: true });
}

const proposing = ref(false);
const publishing = ref(false);
/** A consolidação antecipada do momento final: desmarcada por omissão, nunca sugerida por si. */
const consolidateFinal = ref(false);
const offersEarlyFinal = computed(() => props.finalMoment?.state === 'optional');

function propose(): void {
    if (selectedPeriod.value === null) {
        return;
    }

    router.post(
        `${basePath()}/propose`,
        // SEM ÂMBITO. O controlador aceita-o e assume «período» quando não vem —
        // que é o único que a decisão sabe escrever, e agora o único que este
        // ecrã propõe.
        {},
        {
            preserveScroll: true,
            onStart: () => (proposing.value = true),
            onFinish: () => (proposing.value = false),
        },
    );
}

/**
 * PUBLICAR PEDE CONFIRMAÇÃO. Depois de publicada, uma classificação só muda por
 * retificação, com motivo e histórico — e o botão publicava logo ao primeiro clique
 * (ensaio transversal de 31/12/2026). O diálogo diz quantas, de que período e o que
 * acontece a seguir; só «Publicar» do diálogo envia.
 */
const publishDialogOpen = ref(false);

const publishTitle = computed(() =>
    confirmedCount.value === 1 ? 'Publicar 1 classificação?' : `Publicar ${confirmedCount.value} classificações?`,
);

const publishConsequences = computed(() => {
    const period = selectedPeriod.value?.label ?? '';
    const lines = [
        // O servidor retém as de quem tem elementos de avaliação em revisão (PublishClassifications):
        // a exceção vai na mesma frase, para a primeira linha não prometer um número que não cumpre.
        confirmedCount.value === 1
            ? `A classificação confirmada de «${period}» passa a publicada, exceto se o aluno tiver elementos de avaliação em revisão.`
            : `As ${confirmedCount.value} classificações confirmadas de «${period}» passam a publicadas, exceto as de alunos com elementos de avaliação em revisão.`,
        'Depois de publicada, uma classificação só se altera por retificação, com motivo e histórico.',
    ];

    if (pending.value > 0) {
        lines.push(pending.value === 1 ? 'A proposta por confirmar não é publicada.' : `As ${pending.value} propostas por confirmar não são publicadas.`);
    }

    // Com a unidade já terminada («automatic»), publicar consolida o momento final sempre
    // (ConsolidateAssessmentMoment::onClassificationsPublished); a meio, só com a caixa marcada.
    if (props.finalMoment?.state === 'automatic' || (offersEarlyFinal.value && consolidateFinal.value)) {
        lines.push(`O momento final de «${props.finalMoment?.unit_label ?? ''}» fica consolidado.`);
    }

    return lines;
});

function askToPublish(): void {
    if (selectedPeriod.value === null || confirmedCount.value === 0) {
        return;
    }

    publishDialogOpen.value = true;
}

function publish(): void {
    publishDialogOpen.value = false;

    if (selectedPeriod.value === null || confirmedCount.value === 0) {
        return;
    }

    router.post(
        `${basePath()}/publish`,
        offersEarlyFinal.value && consolidateFinal.value ? { consolidate_final: true } : {},
        {
            preserveScroll: true,
            onStart: () => (publishing.value = true),
            onFinish: () => {
                publishing.value = false;
                consolidateFinal.value = false;
            },
        },
    );
}

/**
 * The one endpoint a decision is written through, from either screen.
 *
 * Addressed by the student and the period rather than by a stored row: a period
 * whose proposals were never generated has none yet, and the teacher's
 * classification does not wait on one.
 */
function decisionUrl(row: Row): string {
    return `${basePath()}/${row.enrollment_ulid}/decide`;
}

/**
 * Whether the teacher may still classify this student here. Not «is there a
 * proposal» — what closes the door is publication, and only that.
 */
function canDecide(row: Row): boolean {
    // Quem só consulta (observador, turma arquivada) não classifica: o servidor recusa na mesma.
    if (! canAssess.value || ! props.schoolClass.has_profile || selectedPeriod.value === null) {
        return false;
    }

    return row.classification === null || row.classification.can_change;
}

// One editor at a time — which row's, if any.
const openUlid = ref<string | null>(null);
const confirmForm = useForm<{ final_scale_level_id: number | null; final_value: string | null; override_reason: string }>({
    final_scale_level_id: null,
    final_value: null,
    override_reason: '',
});

/**
 * «Usar proposta» — confirms with no decision of its own, which the service
 * reads as «the proposal IS the decision» and writes down explicitly. Nothing
 * is ever filled in for the teacher without this click (§6, §11).
 */
function useProposal(row: Row): void {
    if (! row.classification?.can_confirm) {
        return;
    }

    confirmForm.transform(() => ({ final_scale_level_id: null, final_value: null, override_reason: '' }));
    confirmForm.post(decisionUrl(row), { preserveScroll: true });
}

function openEditor(row: Row): void {
    if (! canDecide(row)) {
        return;
    }

    openUlid.value = row.enrollment_ulid;
    confirmForm.clearErrors();
    // The editor opens on what the row currently says — the decision already
    // taken, or the proposal while there is none — in plain sight, and still
    // takes a click to become a decision.
    const decided = row.classification?.decision ?? null;

    confirmForm.final_scale_level_id = decided?.scale_level_id ?? row.classification?.proposed_scale_level_id ?? null;
    // A value decided on another scale is not a value of this one: it is not
    // carried into the editor.
    confirmForm.final_value =
        decided !== null && decided.scale_level_id === null && !decided.scale_name ? decided.code : (row.classification?.proposal.value ?? null);
    confirmForm.override_reason = row.classification?.observation ?? '';
}

function submitDecision(row: Row): void {
    // Only the field this scale is decided in travels — a level id on a scale
    // made of levels, a value on one that is an interval.
    confirmForm.transform((data) => ({
        final_scale_level_id: props.schoolClass.classifies_by_level ? data.final_scale_level_id : null,
        final_value: props.schoolClass.classifies_by_level ? null : data.final_value,
        override_reason: data.override_reason,
    }));
    confirmForm.post(decisionUrl(row), {
        preserveScroll: true,
        onSuccess: () => {
            openUlid.value = null;
        },
    });
}

const errorFor = computed(() => (page.props.errors as Record<string, string>)?.final_value ?? null);
</script>

<template>
    <Head :title="`Classificações — ${schoolClass.label}`" />

    <div class="space-y-4 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <Heading :title="`Classificações — ${schoolClass.label}`" :description="schoolClass.subject" />
                <Link :href="`/classes/${schoolClass.ulid}/results`" class="text-sm text-muted-foreground hover:underline">
                    ← Ver resultados
                </Link>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <!-- O SELETOR DE ÂMBITO SAIU DAQUI, e o que ele mostrava mudou
                     de sítio em vez de se perder.
                     Prometia um segundo âmbito de DECISÃO que nunca existiu:
                     «propor» e «publicar» escreviam em linhas acumuladas, mas
                     confirmar escreve sempre na do período — o professor podia
                     gerar propostas que não havia como decidir, e ficar a
                     pensar que estava a classificar o ano quando não estava.
                     Com uma classificação global por ano, a da última unidade
                     formal, deixou de haver a pergunta a que este botão
                     respondia.

                     A LEITURA ACUMULADA CONTINUA, no Quadro Síntese, onde é o
                     que é — analítica, com a decomposição a abrir em cada
                     valor. Aqui era um número sem a conta que o produziu. -->
                <!-- A pauta e a análise da MESMA turma e do mesmo período: o
                     professor decide aqui e lê o contexto ali, sem voltar atrás. -->
                <Link
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao${selectedPeriod ? `/${selectedPeriod.ulid}` : ''}`"
                    class="text-sm text-primary hover:underline inline-flex min-h-11 items-center md:min-h-0"
                    data-test="link-pauta"
                >
                    Pauta →
                </Link>
                <Link
                    :href="`/classes/${schoolClass.ulid}/results/estatistica${selectedPeriod ? `/${selectedPeriod.ulid}` : ''}`"
                    class="text-sm text-primary hover:underline inline-flex min-h-11 items-center md:min-h-0"
                    data-test="link-analysis"
                >
                    Acompanhamento da turma →
                </Link>
                <Link
                    :href="`/classes/${schoolClass.ulid}/results/quadro-sintese`"
                    class="text-sm text-primary hover:underline"
                    :title="`${ACCUMULATED_LONG} — ${ACCUMULATED_EXPLANATION}`"
                >
                    Ver o {{ ACCUMULATED.toLowerCase() }} no Quadro Síntese →
                </Link>
                <div v-if="periods.length" class="flex gap-1">
                    <button
                        v-for="period in periods"
                        :key="period.ulid"
                        type="button"
                        class="rounded-md border px-3 py-1.5 text-sm"
                        :class="period.selected ? 'border-primary bg-primary text-primary-foreground' : 'border-border hover:bg-muted/40'"
                        @click="selectPeriod(period.ulid)"
                    >
                        {{ period.label }}
                    </button>
                </div>
            </div>
        </div>

        <ProfileRequirementResolver
            v-if="!schoolClass.has_profile"
            :class-ulid="schoolClass.ulid"
            :class-label="schoolClass.label"
            consequence="não há classificações a propor"
            :return-label="`Voltar às classificações de ${schoolClass.label}`"
        />

        <template v-else>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-muted-foreground">
                    O sistema propõe; o professor confirma.
                    {{ pending }} por confirmar.
                </p>
                <div v-if="canAssess" class="flex flex-wrap items-start gap-2">
                    <label v-if="confirmedCount > 0 && offersEarlyFinal" class="flex max-w-sm items-start gap-2 text-sm">
                        <input v-model="consolidateFinal" type="checkbox" class="mt-1 size-4" data-testid="consolidate-final" />
                        <span>
                            Consolidar já o momento final de «{{ finalMoment?.unit_label }}»
                            <span class="block text-xs text-muted-foreground">
                                A unidade ainda não terminou. Sem esta opção, as classificações são publicadas e o momento final fica por consolidar.
                            </span>
                        </span>
                    </label>
                    <Button variant="outline"
                        v-if="confirmedCount > 0"
                        type="button"
                        :disabled="publishing"
                        data-testid="publish-confirmed"
                        @click="askToPublish"
                    >
                        <Send class="size-4" />
                        Publicar confirmadas ({{ confirmedCount }})
                    </Button>
                    <Button
                        type="button"
                        :disabled="selectedPeriod === null || proposing"
                        @click="propose"
                    >
                        <RefreshCw class="size-4" :class="{ 'animate-spin': proposing }" />
                        Gerar / atualizar propostas
                    </Button>
                </div>
            </div>

            <Dialog :open="publishDialogOpen" @update:open="(open: boolean) => (publishDialogOpen = open)">
                <DialogContent class="max-w-lg" data-testid="publish-dialog">
                    <DialogHeader>
                        <DialogTitle>{{ publishTitle }}</DialogTitle>
                        <!-- As consequências SÃO a descrição do diálogo: é o que o leitor de ecrã lê
                             ao abrir, e não só «Confirme antes de publicar». -->
                        <DialogDescription as-child class="space-y-1.5 rounded-md bg-muted/40 p-3 text-foreground">
                            <ul data-testid="publish-consequences">
                                <li v-for="line in publishConsequences" :key="line">{{ line }}</li>
                            </ul>
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter class="gap-2">
                        <Button type="button" variant="secondary" class="min-h-11" data-testid="publish-cancel" @click="publishDialogOpen = false">
                            Cancelar
                        </Button>
                        <Button type="button" class="min-h-11" :disabled="publishing" data-testid="publish-confirm" @click="publish">
                            <Send class="size-4" />
                            Publicar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <!-- An accept/confirm that fails (stale proposal, already confirmed)
                 comes back with an error but no editor open — show it here so the
                 click is never silently swallowed. -->
            <p
                v-if="errorFor && openUlid === null"
                class="rounded-md border border-red-300 bg-red-50 px-4 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300"
            >
                {{ errorFor }}
            </p>

            <FinalUnitNotice
                v-if="(proposalFromContinuous || isFinalUnit) && rows.length > 0"
                :period-label="selectedPeriod?.label"
                :closes-the-year="isFinalUnit === true"
            />

            <ClassReadingEmptyState
                v-if="rows.length === 0"
                :class-ulid="schoolClass.ulid"
                :has-periods="periods.length > 0"
                attending-only
                secondary
            />

            <div v-else class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <!-- The same reading order as Resultados: the evidence,
                             what Lapispro proposes from it, what the student said,
                             and then the decision (§10). -->
                        <tr>
                            <th class="px-3 py-2 font-medium">Aluno</th>
                            <th class="px-3 py-2 text-center font-medium">Estado</th>
                            <th class="px-3 py-2 text-right font-medium">
                                Média Ponderada
                            </th>
                            <th class="px-3 py-2 text-right font-medium">{{ proposalHeading(proposalFromContinuous === true || isFinalUnit === true) }}</th>
                            <th class="px-3 py-2 text-right font-medium">Autoavaliação</th>
                            <th class="px-3 py-2 text-right font-medium" :title="isFinalUnit ? `${schoolClass.decision_label} no fim do ano letivo` : undefined">
                                {{ decisionHeading(isFinalUnit === true, schoolClass.decision_label) }}
                            </th>
                            <th class="px-3 py-2 text-right font-medium">Ação</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <template v-for="row in rows" :key="row.name">
                            <tr class="hover:bg-muted/20">
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <div class="flex items-center gap-1.5">
                                        <span class="text-muted-foreground">{{ row.class_number ?? '—' }}</span>
                                        <StudentAvatar :photo-url="row.photo_url" :student-name="row.name" zoomable size="xs" />
                                        <span class="font-medium">{{ row.name }}</span>
                                    </div>
                                </td>
                                <td class="px-3 py-2 text-center">
                                    <span
                                        v-if="row.classification"
                                        class="rounded-full px-2 py-0.5 text-xs"
                                        :class="statusToneClasses(row.classification.status)"
                                    >{{ row.classification.status_label }}</span>
                                    <!-- N3: sem linha de classificação, a proposta está por gerar — não «não há proposta». M1: sem
                                         média não há nada para propor, e diz-se isso, não «por gerar». -->
                                    <span
                                        v-else-if="row.has_proposal_basis === false || (row.has_proposal_basis === undefined && row.weighted_average === null)"
                                        class="text-xs text-muted-foreground"
                                        data-testid="no-result-to-propose"
                                        title="Ainda não há média: o Lapispro não tem resultado a partir do qual propor uma classificação."
                                    >Sem resultado para propor</span>
                                    <span
                                        v-else
                                        class="text-xs text-muted-foreground"
                                        data-testid="proposal-to-generate"
                                        title="Use «Gerar / atualizar propostas» para o Lapispro propor uma classificação a partir da média."
                                    >Proposta por gerar</span>
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    <span :class="{ 'text-muted-foreground': row.weighted_average === null }">{{ withFullAbsence(row.full_absence, pct(row.weighted_average)) }}</span>
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    <!-- A proposta está SEMPRE escrita a lápis. É a
                                         letra do sistema, e nunca se veste de decisão
                                         (DESIGN.md, lápis→tinta). -->
                                    <span
                                        v-if="row.classification && row.classification.proposal.value !== null"
                                        class="pencil-note"
                                    >{{ proposalLabel(row.classification.proposal) }}</span>
                                    <span v-else class="text-muted-foreground">—</span>
                                    <!-- A guardada já não corresponde aos dados de hoje: a
                                         mesma regra que recusa «Usar proposta» e a mesma
                                         fonte da Pauta, dita antes de se clicar. -->
                                    <span
                                        v-if="row.classification?.proposal_is_stale"
                                        class="ml-1 inline-flex items-center gap-0.5 rounded border border-sky-300 bg-sky-50 px-1 text-xs text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                                        :title="`Proposta desatualizada: ${staleProposalReason(isFinalUnit === true, proposalFromContinuous === true)} Use «Gerar / atualizar propostas» antes de a usar.`"
                                        data-test="stale-proposal"
                                    >
                                        <CircleAlert class="size-3" aria-hidden="true" /> Desatualizada
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    <SelfAssessmentValue v-if="row.self_assessment" :reading="row.self_assessment" compact />
                                    <span v-else class="text-muted-foreground" title="O aluno não respondeu à autoavaliação global deste período.">—</span>
                                </td>
                                <!-- The decision, on the scale — a 4, a 15. Never
                                     the normalized percentage, which is a
                                     different number about a different thing. -->
                                <td class="px-3 py-2 text-right font-semibold tabular-nums">
                                    <template v-if="row.classification?.decision">
                                        <!-- A TINTA: assenta com o gesto de ~200ms quando a
                                             decisão nasce ou muda (key pelo texto). -->
                                        <span
                                            :key="decisionText(row.classification.decision)"
                                            class="ink-settle"
                                            :title="decisionTitle(row.classification.decision)"
                                        >
                                            {{ decisionText(row.classification.decision) }}
                                        </span>
                                        <CircleAlert
                                            v-if="row.classification.overridden"
                                            class="ml-0.5 inline size-3 text-sky-700 dark:text-sky-400"
                                            :title="
                                                row.classification.observation
                                                    ? `Diferente da proposta. ${row.classification.observation}`
                                                    : 'Diferente da proposta do Lapispro.'
                                            "
                                        />
                                    </template>
                                    <span v-else class="text-muted-foreground">—</span>
                                    <RectificationHistory
                                        v-if="row.classification?.rectification"
                                        :count="row.classification.rectification.count"
                                        :history-url="rectificationUrl(row.classification)"
                                        :student-name="row.name"
                                    />
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <!-- Until it is published, the decision is
                                         still the teacher's to revise; «Usar
                                         proposta» is how a first one is made and
                                         belongs to a proposal alone. -->
                                    <!-- Fila de uma grelha de classificação usada ao teclado,
                                         com muitos alunos visíveis ao mesmo tempo — 44px de
                                         altura por linha empurrava a maioria da turma para
                                         fora do ecrã. py-2 é o mínimo praticável; gap-2
                                         já separa os dois botões. -->
                                    <div v-if="canDecide(row)" class="flex justify-end gap-2">
                                        <Button variant="outline" size="sm"
                                            type="button"
                                            class="text-xs"
                                            @click="openEditor(row)"
                                        >
                                            <PencilLine class="mr-1 inline size-3" />Alterar
                                        </Button>
                                        <Button variant="outline" size="sm"
                                            v-if="row.classification?.can_confirm"
                                            type="button"
                                            class="text-xs"
                                            :disabled="confirmForm.processing"
                                            @click="useProposal(row)"
                                        >
                                            Usar proposta
                                        </Button>
                                    </div>
                                    <div v-else-if="row.classification?.is_published" class="flex items-center justify-end gap-2">
                                        <span
                                            class="inline-flex items-center gap-1 text-xs text-muted-foreground"
                                            title="Esta classificação já foi publicada. Só muda por retificação, que fica registada."
                                        >
                                            <Lock class="size-3" />Publicada
                                        </span>
                                        <RectifyDialog
                                            v-if="row.classification.rectification && row.classification.decision"
                                            :rectification="row.classification.rectification"
                                            :scale="rectifyScale"
                                            :reasons="rectificationReasons ?? []"
                                            :current="rectifyCurrent(row.classification.decision)"
                                            :student-name="row.name"
                                            :submit-url="rectifySubmitUrl(row)"
                                            :details-url="rectificationUrl(row.classification)"
                                        />
                                    </div>
                                    <span v-else-if="row.classification" class="text-xs text-muted-foreground">✓</span>
                                </td>
                            </tr>
                            <tr v-if="openUlid === row.enrollment_ulid" class="bg-muted/20">
                                <td colspan="7" class="px-3 py-3">
                                    <div class="flex flex-wrap items-end gap-3">
                                        <label class="text-sm">
                                            <span class="mb-1 block text-xs text-muted-foreground">{{ schoolClass.decision_label }}</span>
                                            <!-- A closed list on a scale made of
                                                 levels: there is no 3,5 to assign,
                                                 and a free field would invite one. -->
                                            <select
                                                v-if="schoolClass.classifies_by_level"
                                                v-model="confirmForm.final_scale_level_id"
                                                class="w-48 rounded-md border border-border bg-background px-2 py-1"
                                            >
                                                <option v-for="level in schoolClass.levels" :key="level.id" :value="level.id">
                                                    {{ level.code }} — {{ level.label }}
                                                </option>
                                            </select>
                                            <!-- An interval: its own limits, taken
                                                 from the scale and not written here. -->
                                            <input
                                                v-else
                                                v-model="confirmForm.final_value"
                                                type="number"
                                                step="0.001"
                                                :min="schoolClass.min_value ?? undefined"
                                                :max="schoolClass.max_value ?? undefined"
                                                class="w-28 rounded-md border border-border bg-background px-2 py-1 tabular-nums"
                                            />
                                        </label>
                                        <label class="flex-1 text-sm">
                                            <span class="mb-1 block text-xs text-muted-foreground">Observação (opcional)</span>
                                            <input
                                                v-model="confirmForm.override_reason"
                                                type="text"
                                                maxlength="1000"
                                                class="w-full rounded-md border border-border bg-background px-2 py-1"
                                                placeholder="Ex.: participação sustentada não refletida nos elementos de avaliação"
                                            />
                                        </label>
                                        <div class="flex gap-2">
                                            <Button variant="outline" size="sm"
                                                type="button"
                                                @click="openUlid = null"
                                            >
                                                Cancelar
                                            </Button>
                                            <Button size="sm"
                                                type="button"
                                                :disabled="confirmForm.processing"
                                                @click="submitDecision(row)"
                                            >
                                                Confirmar
                                            </Button>
                                        </div>
                                    </div>
                                    <p v-if="errorFor" class="mt-2 text-xs text-red-600">{{ errorFor }}</p>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </template>

        <p v-if="hasEarlierMark" class="text-xs text-muted-foreground" data-test="self-assessment-legend">{{ EARLIER_LEGEND }}</p>

        <p class="flex items-start gap-2 text-xs text-muted-foreground">
            <CircleAlert class="mt-0.5 size-3.5 shrink-0" />
            <span>
                A <strong>Média Ponderada</strong> é o resultado deste período em percentagem.
                <template v-if="isFinalUnit">
                    A <strong>{{ proposalHeading(true) }}</strong> é a avaliação contínua do ano — a média dos
                    resultados de cada período — lida na escala do perfil
                </template>
                <template v-else-if="proposalFromContinuous">
                    A <strong>{{ proposalHeading(true) }}</strong> é a avaliação contínua até este período — a média dos
                    resultados desta unidade e das anteriores — lida na escala do perfil
                </template>
                <template v-else>
                    A <strong>Proposta</strong> é esse resultado lido na escala do perfil
                </template><template v-if="schoolClass.scale_name">
                ({{ schoolClass.scale_name }})</template>.
                <template v-if="isFinalUnit">
                    A <strong>{{ FINAL_CLASSIFICATION }}</strong> ({{ schoolClass.decision_label.toLowerCase() }} no fim do ano)
                </template>
                <template v-else>
                    O <strong>{{ schoolClass.decision_label }}</strong>
                </template>
                é a decisão do professor, dada nessa mesma escala e nunca em percentagem — «Usar proposta» adota
                a proposta, «Alterar» atribui outra. Atribuir diferente da proposta não exige justificação; a
                observação é opcional e fica registada, tal como a proposta original, o autor e a data.
                Uma classificação <strong>confirmada continua a poder ser alterada</strong> até ser publicada;
                depois de <strong>publicada</strong> só muda por <strong>retificação</strong>, com motivo e histórico. A confirmação congela um registo de como o
                valor foi obtido. A <strong>Autoavaliação</strong> é a resposta do aluno e é independente das
                duas. "—" significa sem elementos, nunca zero.
            </span>
        </p>
    </div>
</template>
