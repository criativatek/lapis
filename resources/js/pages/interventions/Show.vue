<script setup lang="ts">
import type { PendingVisit } from '@inertiajs/core';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { CalendarClock, CheckCircle2, ChevronDown, FileText, Pencil, Trash2 } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import MeasureCollaboration from '@/components/collaboration/MeasureCollaboration.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import CurricularAdaptationBlock from '@/components/interventions/CurricularAdaptationBlock.vue';
import MeasureComparison from '@/components/interventions/MeasureComparison.vue';
import MeasureGoals from '@/components/interventions/MeasureGoals.vue';
import MeasureReferenceLine from '@/components/interventions/MeasureReferenceLine.vue';
import ReadingAnchorBlock from '@/components/interventions/ReadingAnchorBlock.vue';
import ReadingOrigin from '@/components/interventions/ReadingOrigin.vue';
import ReviewContext from '@/components/interventions/ReviewContext.vue';
import SinceMeasureStarted from '@/components/interventions/SinceMeasureStarted.vue';
import { Button } from '@/components/ui/button';
import { useClassAccess } from '@/composables/useClassAccess';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import type { LinkedDirectRequest } from '@/lib/collaborationRequests';
import { goalChoices, isCurricularAdaptation } from '@/lib/curricularAdaptation';
import type { CurricularAdaptation, MeasureGoal } from '@/lib/curricularAdaptation';
import { holdInPlace } from '@/lib/holdInPlace';
import type { CatalogueType as InterventionType } from '@/lib/interventionPresentation';
import { boundaryNotice, frameworkForDate, reconcileAcrossVersions } from '@/lib/legalFrameworkVersions';
import type { FrameworkVersion } from '@/lib/legalFrameworkVersions';
import type { MeasureReference } from '@/lib/measureReferences';
import { statusToneClasses } from '@/lib/statusTone';
import type { ReadingAnchorKeys, ReadingAnchorView, ReadingSummary } from '@/lib/studentReading';
import { useUnsavedCheck } from '@/lib/unsavedWork';
import AccompanimentMeasuresGroup from './partials/AccompanimentMeasuresGroup.vue';
import type { AccompanimentMeasureRow } from './partials/AccompanimentMeasuresGroup.vue';
import BulkStatusActions from './partials/BulkStatusActions.vue';
import type { BulkPreview } from './partials/BulkStatusActions.vue';
import CurricularAdaptationFields from './partials/CurricularAdaptationFields.vue';
import InterventionSummary from './partials/InterventionSummary.vue';
import MeasurePicker from './partials/MeasurePicker.vue';
import SelectedMeasures from './partials/SelectedMeasures.vue';

/**
 * A forma do catálogo é UMA SÓ e vive na camada de apresentação, para que a
 * página e os componentes de escolha nunca divirjam sobre ela — e para que
 * os metadados canónicos que o servidor envia (`family`, `presentation`, …)
 * sejam lidos num sítio só. Ver `@/lib/interventionPresentation`.
 */

type Review = {
    ulid: string;
    reviewed_on: string;
    effectiveness: string | null;
    effectiveness_label: string | null;
    /** A valor anterior à decisão como campo próprio («necessita de reformulação»): lê-se como foi escrito. */
    effectiveness_legacy: boolean;
    implementation: string | null;
    implementation_label: string | null;
    adequacy: string | null;
    adequacy_label: string | null;
    decision: string | null;
    decision_label: string | null;
    notes: string | null;
};

/** A library entry, or the teacher's own words with no code. */
type LibraryEntry = { code: string | null; label: string; objective: string | null; related_code: string | null; is_system: boolean };

type Intervention = {
    ulid: string;
    created_batch_ulid: string | null;
    /** Null for a row typed through the form — a pill is shown only when this names an import. */
    origin_label: string | null;
    /**
     * Null when the row has no name of its own — an old record whose only
     * «title» was a label an old process generated. The list then names it by
     * its participants and its date, which is all it ever said.
     */
    title: string | null;
    description: string | null;
    /** PORQUÊ — the situation the teacher identified. Null on older rows. */
    motive_code: string | null;
    motive: string | null;
    /** O QUÊ — how the teacher named what they did. */
    strategy_code: string | null;
    strategy: string | null;
    /** PARA QUÊ. */
    objective: string | null;
    /** O bloco «Adaptação curricular» (EE06) — null quando não se aplica ou nada foi escrito. */
    curricular_adaptation?: CurricularAdaptation | null;
    /** Os objetivos individuais que a medida serve, só os que quem vê já podia ler. */
    goals?: MeasureGoal[];
    /** A leitura de resultados de que nasceu (E17), quando houve uma. */
    reading_anchor?: ReadingAnchorView | null;
    /** «Antes e depois»: só com leitura guardada e para quem a pode comparar. */
    comparison_href?: string | null;
    /** O que já está registado, para mostrar ao lado de uma revisão. */
    review_context_href?: string | null;
    review_on: string | null;
    needs_review: boolean;
    /** Recuperação / Consolidação / Melhoria. Null on a row recorded before this existed. */
    purpose: string | null;
    purpose_label: string | null;
    frequency: string | null;
    tracking_indicator: string | null;
    /** Derived from the follow-ups — what the teacher last observed. */
    effectiveness: string | null;
    effectiveness_label: string | null;
    effectiveness_short: string | null;
    last_followup_on: string | null;
    followup_count: number;
    intervention_type_label: string | null;
    intervention_type: string | null;
    context: string | null;
    context_label: string | null;
    target_type: TargetType;
    target_label: string;
    /** Only resolved for a single-student intervention — links back to their own Evolução page. */
    target_enrollment_ulid: string | null;
    participant_ids: number[];
    domain_relation: DomainRelation;
    domain_id: number | null;
    domain: string | null;
    /** A real domain name, «Todos os domínios», or nothing at all (§5). */
    domain_label: string | null;
    status: string;
    status_label: string;
    is_closed: boolean;
    creator_name: string | null;
    started_on: string;
    /** «DL 54/2018, na redação do DL 208/2026» — o texto da lei que enquadrou este registo. Null sem enquadramento. */
    legal_framework_wording?: string | null;
    expected_end_on: string | null;
    /** Passou o fim previsto e a medida continua aberta — uma indicação, nunca um estado. */
    validity_ended: boolean;
    concluded_on: string | null;
    available_for_reports: boolean;
    legal_framing: {
        level: string | null;
        level_label: string | null;
        measure: string | null;
        measure_label: string | null;
        evaluation_adaptation: string | null;
        evaluation_adaptation_label: string | null;
        source: string | null;
        source_label: string | null;
    } | null;
    support_measures: { ulid: string; level: string; level_label: string; code: string; code_label: string; source: string | null; citation?: string | null; current_status_label?: string | null }[];
    /** «Grupo · designação · referência» de cada medida e adaptação, na redação da data do registo. */
    legal_references?: MeasureReference[];
    reviews: Review[];
    /** «Desde o início desta medida»: só numa adaptação (à avaliação ou curricular) aberta que nomeia alunos. */
    since_start_href?: string | null;
    /**
     * Só numa medida ANCORADA NO ALUNO, num acompanhamento (E13, incremento F): o
     * âmbito, os responsáveis e o estado da âncora. Numa medida da turma não vêm.
     */
    anchor?: 'accompaniment';
    application_context?: string | null;
    /** «Adaptações necessárias em aula» — o que fazer em aula, em linguagem simples. */
    class_guidance?: string | null;
    subject_ids?: number[];
    subject_names?: string[];
    responsible_ids?: number[];
    responsible_names?: string[];
    /** O acompanhamento a que está ancorada continua em vigor: escreve-se. Senão é história. */
    is_live?: boolean;
    anchor_professional?: string | null;
    anchor_ended_on?: string | null;
    can_write?: boolean;
    can_continue?: boolean;
};

/**
 * A PÁGINA EM MODO «ACOMPANHAMENTO» (E13, incremento F): as medidas ancoradas num
 * aluno, sem turma. O MESMO formulário e a mesma lista das «Estratégias e Medidas» —
 * um só sistema de medidas —, sem o que só faz sentido numa turma (destinatário,
 * domínio, filtros, lote) e com o âmbito de aplicação (contexto, disciplinas,
 * responsáveis). Os pedidos vão para as rotas do acompanhamento.
 */
type Anchor = {
    kind: 'accompaniment';
    student: { ulid: string; identification: string };
    endpoints: { store: string; measure: string };
    subjects: { id: number; name: string }[];
    professionals: { id: number; name: string }[];
};

/** Uma adaptação ao processo de avaliação como o enquadramento a oferece (grupo e referência do servidor). */
type AdaptationOption = {
    value: string;
    label: string;
    group?: string;
    group_label?: string;
    short_citation?: string | null;
    shortcut?: number | null;
};

type TargetType = 'student' | 'group' | 'class';
type DomainRelation = 'none' | 'specific' | 'all';
type LegalFraming = 'auto' | 'manual' | 'none' | null;

const props = defineProps<{
    /** Nulo no modo «acompanhamento» (`anchor`): a medida não tem turma. */
    schoolClass: { ulid: string; label: string; subject: string } | null;
    anchor?: Anchor | null;
    /**
     * «Pedir colaboração» a partir de cada medida (0.262.0), por ulid: os alunos de quem se pode pedir
     * e o estado dos pedidos de quem vê, internos e diretos. Só as medidas com algo a mostrar.
     */
    measureCollaboration?: Record<string, { students: { name: string; href: string }[]; requests: LinkedDirectRequest[] }>;
    /**
     * «Medidas do acompanhamento do aluno» que se aplicam a esta turma — só leitura,
     * e só o que serve à turma (StudentReadingTable::ANCHORED_MEASURES).
     */
    accompanimentMeasures?: AccompanimentMeasureRow[];
    /**
     * O mapa de adaptações ao processo de avaliação da turma: por aluno, as
     * designações das medidas da turma e das do acompanhamento (fonte única:
     * AssessmentAdaptations). Só na página de uma turma.
     */
    assessmentAdaptationsMap?: { number: number | null; name: string; adaptations: string[] }[];
    enrollments: { id: number; name: string }[];
    /** Ids of the students who are in the class today. */
    activeEnrollmentIds: number[];
    domains: { id: number; name: string }[];
    periods: { id: number; label: string }[];
    types: InterventionType[];
    contexts: { value: string; label: string }[];
    domainRelations: { value: string; label: string }[];
    targetTypes: { value: string; label: string }[];
    supportMeasureLevels: {
        value: string;
        label: string;
        group_label?: string;
        measures: { value: string; label: string; article?: string | null; citation?: string | null; short_citation?: string | null; designation?: string | null }[];
    }[];
    evaluationAdaptations: AdaptationOption[];
    /**
     * O que a lei nomeia e nenhum tipo pedagógico representa — medidas e adaptações
     * escolhidas pelo nome (`measure:…`, `adaptation:…`), nos cinco grupos.
     */
    catalogueEntries?: InterventionType[];
    /** The version of the law this page is speaking in, or null where none applies. */
    legalFramework?: {
        code: string;
        title: string;
        legal_reference: string;
        status: string;
        valid_from: string | null;
        valid_until: string | null;
    } | null;
    /**
     * TODAS as versões do enquadramento que se podem aplicar, cada uma com a
     * sua janela de datas e as suas listas. O formulário oferece a da data de
     * início escolhida — nunca só a de hoje.
     */
    legalFrameworkVersions?: (FrameworkVersion & { types: InterventionType[]; entries?: InterventionType[] })[];
    effectivenessOptions: { value: string; label: string; short_label: string }[];
    implementationOptions: { value: string; label: string }[];
    adequacyOptions: { value: string; label: string }[];
    decisionOptions: { value: string; label: string; requires_grounds: boolean }[];
    statusOptions: { value: string; label: string }[];
    /** Recuperação / Consolidação / Melhoria (§8) — three, equally weighted. */
    purposeOptions: { value: string; label: string; description: string }[];
    /**
     * The SAME library Relatórios uses, not a second one. Possibly empty — a
     * school that never seeded one types its own words and the module works
     * exactly as well (§74).
     */
    library: { difficulties: LibraryEntry[]; strategies: Record<string, LibraryEntry[]> };
    filters: {
        enrollment_id?: number | null;
        intervention_type?: string | null;
        context?: string | null;
        domain_id?: number | null;
        period_id?: number | null;
        available_for_reports?: boolean | null;
        support_measure_level?: string | null;
        status?: string | null;
        needs_review?: boolean | null;
    };
    interventions: Intervention[];
    /** Os objetivos individuais ativos que quem escreve pode ler e uma medida pode servir (EE06). */
    goalOptions?: MeasureGoal[];
    /** O que cada operação em lote tocaria agora, na turma inteira (não na lista filtrada). */
    bulkStatus: Record<string, BulkPreview>;
    /**
     * Arriving from a student's page, with that student already chosen
     * (§17) — and, arriving from «Adicionar estratégia» / «Adaptar
     * sugestão» on Acompanhamento do Aluno, a suggested strategy the
     * teacher still has to submit (§13 of the AI brief).
     */
    prefill: {
        target_type: TargetType;
        enrollment_ids: number[];
        name: string | null;
        domain_relation: DomainRelation;
        domain_id: number | null;
        /** Só ao chegar da Análise (E17): sem enquadramento, e com a leitura de que nasce. */
        legal_framing?: LegalFraming;
        reading_anchor?: ReadingAnchorKeys | null;
        reading_summary?: ReadingSummary | null;
        suggestion?: {
            motive_label: string | null;
            strategy_label: string | null;
            objective: string | null;
            description: string | null;
            purpose: string | null;
            frequency: string | null;
            tracking_indicator: string | null;
            review_suggestion: string | null;
        };
    } | null;
    /**
     * Onde «Voltar» leva — resolvido no servidor a partir de `?aluno=`, nunca
     * de um URL arbitrário (ver InterventionController::backTo()). É sempre
     * um destino que este professor já podia ver.
     */
    backTo: { label: string; href: string };
}>();

// As medidas são dado da turma: quem só a consulta (observador) vê-as sem as poder alterar.
const { canUpdate } = useClassAccess();

const anchor = computed<Anchor | null>(() => props.anchor ?? null);
const isAnchored = computed(() => anchor.value !== null);
/** Quem abre a página em modo «acompanhamento» já passou a política do servidor: cria. */
const mayCreate = computed(() => isAnchored.value || canUpdate.value);

/** Numa medida ancorada no aluno escreve-se só enquanto o acompanhamento está em vigor. */
function mayWrite(intervention: Intervention): boolean {
    return isAnchored.value ? intervention.can_write === true : canUpdate.value;
}

/** Onde vive cada medida: na turma (`/interventions`) ou no acompanhamento. */
function measureUrl(ulid: string, suffix = ''): string {
    const base = anchor.value ? anchor.value.endpoints.measure : '/interventions';

    return `${base}/${ulid}${suffix}`;
}

/**
 * Filtrar as medidas do acompanhamento por disciplina: «aplica-se a esta
 * disciplina» é não ter disciplinas marcadas (todas) ou tê-la entre as marcadas.
 */
const anchoredSubjectFilter = ref<number | null>(null);
const shownInterventions = computed<Intervention[]>(() => {
    const subjectId = anchoredSubjectFilter.value;

    if (!isAnchored.value || subjectId === null) {
        return props.interventions;
    }

    return props.interventions.filter((intervention) => (intervention.subject_ids ?? []).length === 0 || (intervention.subject_ids ?? []).includes(subjectId));
});

function classUlid(): string {
    return props.schoolClass?.ulid ?? '';
}

const today = new Date().toISOString().slice(0, 10);

type FormData = {
    target_type: TargetType;
    enrollment_ids: number[];
    intervention_type: string;
    intervention_types: string[];
    domain_relation: DomainRelation;
    domain_id?: number | null;
    /**
     * The teacher's reasoning. A code when it came from the library, and the
     * words either way — what gets stored is the words, so rewording the
     * library later cannot rewrite this intervention (§56).
     */
    motive_code: string | null;
    motive_label: string;
    strategy_code: string | null;
    strategy_label: string;
    objective: string;
    review_on: string;
    /** «Fim previsto» — opcional; nunca fecha a medida. */
    expected_end_on: string;
    /** Recuperação / Consolidação / Melhoria — null until the teacher picks one (§8). */
    purpose: string | null;
    frequency: string;
    tracking_indicator: string;
    description: string;
    started_on: string;
    available_for_reports: boolean;
    legal_framing: LegalFraming;
    confirm_suggested_framing: boolean;
    support_measure_level: string | null;
    support_measure_code: string | null;
    /** The level is derived from the code; it travels only so the summary can name it without a lookup. */
    support_measures: { level: string | null; code: string }[];
    evaluation_adaptation_code: string | null;
    /** Só no modo «acompanhamento»: o âmbito de aplicação. */
    application_context: string;
    class_guidance: string;
    subject_ids: number[];
    responsible_ids: number[];
    /** O bloco «Adaptação curricular»; só se envia quando a medida é uma adaptação curricular. */
    curricular_changes: string;
    curricular_expectations: string;
    curricular_assessment: string;
    goal_ulids: string[];
};

const suggestion = props.prefill?.suggestion ?? null;

/**
 * A LEITURA DE QUE A ESTRATÉGIA NASCE (E17). Guardada aqui, e não lida das props, porque um filtro
 * ou uma mudança de estado devolve a página sem `prefill` e o formulário a meio continua a ser o
 * mesmo. `pendingReading` é a ligação que se grava (retirável); `fromReading` lembra que o
 * formulário abriu sem enquadramento legal, mesmo depois de retirada a ligação.
 */
const pendingReading = ref(
    props.prefill?.reading_anchor ? { keys: props.prefill.reading_anchor, summary: props.prefill.reading_summary ?? null } : null,
);
const fromReading = ref(props.prefill?.legal_framing === 'none');

const form = useForm<FormData>({
    target_type: props.prefill?.target_type ?? 'student',
    enrollment_ids: props.prefill?.enrollment_ids ?? (props.enrollments[0] ? [props.enrollments[0].id] : []),
    intervention_type: props.types[0]?.value ?? '',
    intervention_types: props.types[0] ? [props.types[0].value] : [],
    domain_relation: props.prefill?.domain_relation ?? 'none',
    domain_id: props.prefill?.domain_id ?? null,
    motive_code: null,
    motive_label: suggestion?.motive_label ?? '',
    strategy_code: null,
    strategy_label: suggestion?.strategy_label ?? '',
    objective: suggestion?.objective ?? '',
    review_on: '',
    expected_end_on: '',
    purpose: suggestion?.purpose ?? null,
    frequency: suggestion?.frequency ?? '',
    tracking_indicator: suggestion?.tracking_indicator ?? '',
    description: suggestion?.description ?? '',
    started_on: today,
    available_for_reports: true,
    legal_framing: null,
    confirm_suggested_framing: false,
    support_measure_level: null,
    support_measure_code: null,
    support_measures: [],
    evaluation_adaptation_code: null,
    application_context: '',
    class_guidance: '',
    subject_ids: [],
    responsible_ids: [],
    curricular_changes: '',
    curricular_expectations: '',
    curricular_assessment: '',
    goal_ulids: [],
});

/**
 * O CATÁLOGO É O DA DATA DE INÍCIO, NÃO O DE HOJE.
 *
 * A redação da lei que enquadra uma medida é a que vigorava no dia em que ela
 * começou. Uma medida marcada para janeiro de 2027 tem as listas de 2027 mesmo
 * que hoje ainda sejam as de 2026, e uma de dezembro registada em janeiro tem
 * as de 2026. Sem versões no payload (outra jurisdição, ou nenhuma) fica o
 * catálogo que a página trouxe.
 */
const activeVersion = computed(() => frameworkForDate(props.legalFrameworkVersions ?? [], form.started_on));
const activeTypes = computed<InterventionType[]>(() => activeVersion.value?.types ?? props.types);
const activeEntries = computed<InterventionType[]>(() => activeVersion.value?.entries ?? props.catalogueEntries ?? []);
/**
 * O QUE SE ESCOLHE: os tipos pedagógicos e, ao registar, as entradas das medidas e
 * adaptações que a lei nomeia sem tipo próprio. Ao editar, só os tipos — uma
 * entrada é a forma de criar, e o registo que dela nasceu edita-se como «Outro»
 * com o seu enquadramento.
 */
const chooserTypes = computed<InterventionType[]>(() => (editingUlid.value ? activeTypes.value : [...activeTypes.value, ...activeEntries.value]));
const activeMeasureLevels = computed(() => activeVersion.value?.supportMeasureLevels ?? props.supportMeasureLevels);
const activeAdaptations = computed<AdaptationOption[]>(() => activeVersion.value?.evaluationAdaptations ?? props.evaluationAdaptations);
/** As adaptações em grupos (art. 28.º; outras), pela ordem do servidor. */
const adaptationGroups = computed(() => {
    const groups: { label: string; options: AdaptationOption[] }[] = [];

    for (const option of activeAdaptations.value) {
        const label = option.group_label ?? '';
        let group = groups.find((candidate) => candidate.label === label);

        if (!group) {
            group = { label, options: [] };
            groups.push(group);
        }

        group.options.push(option);
    }

    return groups;
});
const adaptationShortcuts = computed(() =>
    activeAdaptations.value.filter((option) => option.shortcut != null).sort((a, b) => (a.shortcut ?? 0) - (b.shortcut ?? 0)),
);

function chooseAdaptationShortcut(value: string): void {
    form.evaluation_adaptation_code = form.evaluation_adaptation_code === value ? null : value;
    markFramingManual();
}
const activeFramework = computed(() => activeVersion.value ?? props.legalFramework ?? null);

/** Diz o que mudou quando a data passa de uma redação da lei para outra. */
const frameworkNotice = ref<string | null>(null);
let lastFrameworkCode: string | null = activeVersion.value?.code ?? null;

/** Chamado por quem carrega o formulário com valores de uma só vez: a base passa a ser o que ficou carregado. */
function syncFrameworkBaseline(): void {
    lastFrameworkCode = activeVersion.value?.code ?? null;
    frameworkNotice.value = null;
}

watch(activeVersion, (next) => {
    const code = next?.code ?? null;

    if (code === lastFrameworkCode) {
        return;
    }

    lastFrameworkCode = code;

    if (next === null) {
        frameworkNotice.value = null;

        return;
    }

    const labelOf = (value: string): string =>
        props.legalFrameworkVersions
            ?.flatMap((version) => version.supportMeasureLevels.flatMap((level) => level.measures))
            .find((measure) => measure.value === value)?.label ?? value;

    const reconciled = reconcileAcrossVersions(next, form.support_measures, form.support_measure_code, form.evaluation_adaptation_code);
    const removed = [...reconciled.removedCodes];

    if (form.support_measure_code !== null && reconciled.pendingCode === null) {
        removed.push(form.support_measure_code);
    }

    form.support_measures = reconciled.kept;
    form.support_measure_code = reconciled.pendingCode;
    form.evaluation_adaptation_code = reconciled.adaptation;

    // Uma ENTRADA escolhida pelo nome (`measure:…`) que a nova redação não nomeia sai da
    // escolha, e diz-se qual — como as medidas do enquadramento.
    const offered = new Set([...(next.types ?? props.types), ...(next.entries ?? [])].map((type) => type.value));
    const previous = [...(props.legalFrameworkVersions ?? []).flatMap((version) => [...version.types, ...(version.entries ?? [])])];
    const dropped = form.intervention_types.filter((value) => !offered.has(value));

    if (!editingUlid.value && dropped.length > 0) {
        form.intervention_types = form.intervention_types.filter((value) => offered.has(value));
    }

    const droppedLabels = editingUlid.value ? [] : dropped.map((value) => previous.find((type) => type.value === value)?.label ?? value);
    frameworkNotice.value = boundaryNotice(next, [...new Set([...removed.map(labelOf), ...droppedLabels])]);
});

const typeGroups = computed(() => {
    const groups: { label: string; types: InterventionType[] }[] = [];

    for (const type of activeTypes.value) {
        let group = groups.find((candidate) => candidate.label === type.context_label);

        if (!group) {
            group = { label: type.context_label, types: [] };
            groups.push(group);
        }

        group.types.push(type);
    }

    return groups;
});

/**
 * The strategies that answer the difficulty the teacher chose.
 *
 * NARROWED BY THE LIBRARY'S OWN `related_code`, and by nothing else. Offering
 * every strategy under every difficulty is what makes a module read like a form
 * letter, and — more importantly — nothing here is inferred: «guiões de
 * planificação» appears because somebody wrote down that it answers
 * «planificação da escrita», not because a result was low (§13, §65).
 *
 * A difficulty the teacher typed themselves has no code and therefore no
 * suggestions, which is the honest answer: the library has nothing to say about
 * a formulation it has never seen.
 */
const suggestedStrategies = computed<LibraryEntry[]>(() =>
    form.motive_code === null ? [] : (props.library.strategies[form.motive_code] ?? []),
);

/** Whether the library has anything at all to offer here (§74). */
const hasLibrary = computed(() => props.library.difficulties.length > 0);

function chooseMotive(entry: LibraryEntry | null): void {
    form.motive_code = entry?.code ?? null;
    form.motive_label = entry?.label ?? '';

    // Choosing a different situation invalidates a strategy picked for the
    // previous one. The teacher's own words are left alone.
    if (form.strategy_code !== null) {
        form.strategy_code = null;
        form.strategy_label = '';
    }
}

/**
 * Picking a strategy also OFFERS its objective — and only offers it. The text
 * lands in an editable field, and what is stored is what the teacher left there
 * (§14, §55).
 */
function chooseStrategy(entry: LibraryEntry): void {
    form.strategy_code = entry.code;
    form.strategy_label = entry.label;

    if (form.objective.trim() === '' && entry.objective) {
        form.objective = entry.objective;
    }
}

const editingUlid = ref<string | null>(null);
const selectedType = computed(() => chooserTypes.value.find((type) => type.value === (editingUlid.value ? form.intervention_type : form.intervention_types[0])) ?? null);

/**
 * TODAS as medidas que este formulário vai gravar — não só a primeira.
 *
 * `selectedType` responde pelo enquadramento legal, que só faz sentido
 * quando há uma medida só. A descrição obrigatória é outra coisa: o
 * servidor exige-a se QUALQUER uma das medidas do lote a exigir, e um
 * «Outro» escolhido em segundo lugar exige-a tal como em primeiro.
 */
const selectedTypes = computed<InterventionType[]>(() => {
    const values = editingUlid.value ? (form.intervention_type ? [form.intervention_type] : []) : form.intervention_types;

    return values
        .map((value) => chooserTypes.value.find((type) => type.value === value))
        .filter((type): type is InterventionType => type !== undefined);
});

/**
 * «Outro» pede descrição — a não ser que o registo seja ele próprio uma medida ou
 * adaptação nomeada (escolhida pelo nome, enquadrada à mão no formulário, ou
 * «Adicionar medida» da Caracterização): a designação já diz o que é. Ao registar
 * e ao editar, com a MESMA condição do servidor
 * (`HandlesInterventionPayload::framesItself`): há enquadramento que não é «sem
 * enquadramento» e ele nomeia uma medida ou uma adaptação.
 */
const framesItself = computed(() => form.legal_framing !== 'none' && (form.support_measures.length > 0 || form.evaluation_adaptation_code !== null));
const requiresDescription = computed(() => selectedTypes.value.some((type) => type.requires_description) && !framesItself.value);
const selectedMapping = computed(() => selectedType.value?.legal_mapping ?? null);
/**
 * THE LEVEL IS DERIVED, NEVER CHOSEN.
 *
 * A measure's level is fixed by the diploma that names it, so asking a teacher
 * to pick «Seletiva» and then pick «Apoio tutorial» is asking them to restate
 * something the law already settled — and it lets the two disagree. The form
 * offers the measures, grouped by level so the grouping is still visible, and
 * reads the level back off whichever measure was picked. The server derives it
 * again from the framework in force on the intervention's date and does not
 * trust this value.
 */
const levelForMeasure = (code: string | null): string | null =>
    activeMeasureLevels.value.find((level) => level.measures.some((measure) => measure.value === code))?.value ?? null;

const selectedMeasureLevel = computed(() => activeMeasureLevels.value.find((level) => level.value === form.support_measure_level) ?? null);
/** Who the intervention being edited already names, including students who have left. */
const editingParticipantIds = ref<number[]>([]);

/**
 * WHO THIS FORM MAY NAME.
 *
 * A new intervention is about the class as it stands. Editing one is about the
 * students it already has — including anybody who has since moved class, whose
 * checkbox must still be there or saving the edit would silently drop them
 * from a record nobody asked to change (§3.1, §3.3).
 */
const selectableEnrollments = computed(() => props.enrollments.filter(
    (enrollment) => props.activeEnrollmentIds.includes(enrollment.id)
        || editingParticipantIds.value.includes(enrollment.id),
));
// Where the framing of the intervention being edited came from. A framing the
// teacher chose by hand survives a change of type; one the system derived
// belonged to the old type and must be recomputed.
const editingFramingSource = ref<string | null>(null);
const framingDetails = ref<HTMLDetailsElement | null>(null);

const canSubmit = computed(() => {
    if (!editingUlid.value && form.intervention_types.length === 0) {
        return false;
    }

    // Uma medida ancorada no aluno é sempre dele: não se escolhe destinatário.
    if (isAnchored.value) {
        return true;
    }

    if (form.target_type === 'student') {
        return form.enrollment_ids.length === 1;
    }

    if (form.target_type === 'group') {
        return form.enrollment_ids.length >= 2;
    }

    return true;
});

watch(
    () => form.target_type,
    (targetType) => {
        if (targetType === 'class') {
            form.enrollment_ids = [];
        } else if (targetType === 'student') {
            form.enrollment_ids = form.enrollment_ids.slice(0, 1);
        }
    },
);

watch(
    () => form.intervention_type,
    () => {
        // A hand-picked framing is the teacher's own decision and outlives a
        // change of type — sending no decision lets the server keep it, and the
        // server refuses the edit if the new type unambiguously disagrees.
        if (editingUlid.value && editingFramingSource.value === 'manual') {
            form.legal_framing = null;

            return;
        }

        // Everything else was derived from the type that just changed, so it is
        // recomputed from the new one. Without this, editing an intervention
        // that carried "Medida universal — Diferenciação pedagógica" and
        // switching it to an assessment adaptation left both on screen at once.
        resetAutomaticFraming();
    },
);

watch(
    () => form.intervention_types.length,
    (count) => {
        if (!editingUlid.value && count > 1) {
            form.legal_framing = fromReading.value && form.legal_framing === 'none' ? 'none' : 'auto';
            form.confirm_suggested_framing = false;
            form.support_measures = [];
            form.support_measure_level = null;
            form.support_measure_code = null;
        }
    },
);

watch(
    () => form.support_measure_code,
    (code) => {
        // One direction only: the measure decides the level. The reverse watch
        // this replaces cleared the measure whenever the level changed, which
        // only existed because the level was an input.
        form.support_measure_level = levelForMeasure(code);
    },
);

// The two manual sub-forms inside the advanced section. Kept closed unless the
// teacher asks for them, so an ordinary intervention never faces three empty
// selects it has no use for.
const manualMeasureOpen = ref(false);
const manualAdaptationOpen = ref(false);

// The assessment-adaptation field appears on its own for the types that ARE an
// adaptation, and otherwise only on request. It is never driven by the domain:
// "avaliação" is a context, not a subject domain.
const showAdaptationField = computed(() => selectedMapping.value?.mode === 'evaluation_only' || manualAdaptationOpen.value);

/**
 * An assessment-adaptation type shows its catalogue value as plain text until
 * the teacher asks to change it — a select sitting on "Não especificada" would
 * read as if nothing had been recorded, when in fact the adaptation IS the
 * intervention.
 */
const adaptationEditable = ref(false);

/** Whether the current type proposes a support measure of its own. */
const selectedMappingHasMeasure = computed(() => selectedMapping.value?.measure != null);

/** No formal framing proposed and none chosen — plain everyday teaching. */
const isPedagogicalStrategy = computed(() =>
    selectedMapping.value === null && !manualMeasureOpen.value && form.support_measure_level === null,
);

function editAdaptation(): void {
    adaptationEditable.value = true;

    if (form.evaluation_adaptation_code === null && selectedMapping.value?.evaluation_adaptation) {
        form.evaluation_adaptation_code = selectedMapping.value.evaluation_adaptation;
    }

    markFramingManual();
}

function resetAutomaticFraming(): void {
    form.legal_framing = selectedMapping.value ? 'auto' : null;
    form.confirm_suggested_framing = false;
    form.support_measure_level = null;
    form.support_measure_code = null;
    form.evaluation_adaptation_code = null;
    manualMeasureOpen.value = false;
    manualAdaptationOpen.value = false;
    adaptationEditable.value = false;
}

function openFramingDetails(): void {
    if (framingDetails.value) {
        framingDetails.value.open = true;
    }
}

/**
 * Opens the measure sub-form, seeded with whatever the catalogue proposed so
 * "Alterar" starts from the current framing instead of an empty form.
 */
function openManualMeasure(): void {
    manualMeasureOpen.value = true;

    if (form.support_measure_code === null && selectedMapping.value?.measure) {
        form.support_measure_code = selectedMapping.value.measure;
        form.support_measure_level = levelForMeasure(selectedMapping.value.measure);
    }

    markFramingManual();
    openFramingDetails();
}

function openManualAdaptation(): void {
    manualAdaptationOpen.value = true;
    // Attaching one by hand always starts from an empty choice, so it is
    // editable straight away.
    adaptationEditable.value = true;
    markFramingManual();
    openFramingDetails();
}

/** Clears the framing entirely — the intervention stays, its framing does not. */
function removeFraming(): void {
    form.legal_framing = 'none';
    form.confirm_suggested_framing = false;
    form.support_measure_level = null;
    form.support_measure_code = null;
    form.support_measures = [];
    form.evaluation_adaptation_code = null;
    manualMeasureOpen.value = false;
    manualAdaptationOpen.value = false;
}

/** Uma estratégia corrente não é uma medida formal: ao chegar de uma leitura, o enquadramento é nenhum. */
function applyReadingFraming(): void {
    if (fromReading.value) {
        form.legal_framing = 'none';
    }
}

/** Uma medida ou adaptação escolhida PELO NOME é uma escolha legal expressa do professor. */
const picksLegalEntry = computed(() => form.intervention_types.some((value) => value.startsWith('measure:') || value.startsWith('adaptation:')));

watch(picksLegalEntry, (picks) => {
    if (!fromReading.value || editingUlid.value) {
        return;
    }

    if (picks && form.legal_framing === 'none') {
        form.legal_framing = null;
    } else if (!picks && form.legal_framing === null) {
        form.legal_framing = 'none';
    }
});

/** Diz-se que não há enquadramento onde o formulário habitual mostraria o que o sistema sugere. */
const showsNoFramingNotice = computed(
    () =>
        fromReading.value &&
        !editingUlid.value &&
        form.legal_framing === 'none' &&
        (form.intervention_types.length > 1 || selectedMapping.value?.mode === 'direct' || selectedMapping.value?.mode === 'evaluation_only'),
);

resetAutomaticFraming();
applyReadingFraming();
// O enquadramento automático acima já é o ESTADO INICIAL do formulário (um tipo
// com enquadramento legal nasce em «auto»), não uma edição do professor: sem
// reancorar os valores por omissão, `isDirty` nascia verdadeiro e sair da página
// pedia confirmação sem ninguém ter tocado em nada. Não altera o que se envia.
form.defaults();

/** A medida que se está a escrever é, ou inclui, uma adaptação curricular (ACNS ou ACS)? */
const showsCurricularFields = computed(() =>
    isCurricularAdaptation(
        editingUlid.value ? [form.intervention_type] : form.intervention_types,
        form.support_measures.map((measure) => measure.code),
    ),
);
/** Deixou de o ser e há texto escrito: diz-se antes de guardar, porque o servidor o apaga. */
const curricularTextWillBeLost = computed(
    () =>
        !showsCurricularFields.value &&
        [form.curricular_changes, form.curricular_expectations, form.curricular_assessment].some((text) => text.trim() !== ''),
);
const editingGoals = computed<MeasureGoal[]>(() => props.interventions.find((intervention) => intervention.ulid === editingUlid.value)?.goals ?? []);
/** Os objetivos que se mostram: os do aluno, ou os dos alunos escolhidos. Uma medida da turma inteira não serve objetivos individuais. */
const goalOptionsShown = computed<MeasureGoal[]>(() =>
    !anchor.value && form.target_type === 'class' ? [] : goalChoices(props.goalOptions ?? [], editingGoals.value, anchor.value ? null : form.enrollment_ids),
);

function selectAllEnrollments(): void {
    form.enrollment_ids = selectableEnrollments.value.map((enrollment) => enrollment.id);
}

function clearSelectedEnrollments(): void {
    form.enrollment_ids = [];
}

function chooseContextualFraming(choice: 'confirm' | 'manual' | 'none'): void {
    if (choice === 'confirm') {
        form.legal_framing = 'auto';
        form.confirm_suggested_framing = true;

        return;
    }

    if (choice === 'none') {
        removeFraming();

        return;
    }

    openManualMeasure();
}

function markFramingManual(): void {
    form.legal_framing = 'manual';
    form.confirm_suggested_framing = false;
}

function edit(intervention: Intervention): void {
    // Enquanto uma medida grava, o formulário é dela: a resposta limpava o que se abrisse agora.
    if (form.processing) {
        return;
    }

    editingUlid.value = intervention.ulid;
    editingFramingSource.value = intervention.legal_framing?.source ?? null;
    form.clearErrors();
    form.target_type = intervention.target_type;
    editingParticipantIds.value = [...intervention.participant_ids];
    form.enrollment_ids = [...intervention.participant_ids];
    form.intervention_type = intervention.intervention_type ?? props.types[0]?.value ?? '';
    form.intervention_types = intervention.intervention_type ? [intervention.intervention_type] : [];
    form.domain_relation = intervention.domain_relation;
    form.domain_id = intervention.domain_id;
    // The reasoning as it was RECORDED, not as the library reads today: what is
    // loaded back is the snapshot, so editing a date does not silently adopt a
    // reworded entry (§56).
    form.motive_code = intervention.motive_code;
    form.motive_label = intervention.motive ?? '';
    form.strategy_code = intervention.strategy_code;
    form.strategy_label = intervention.strategy ?? '';
    form.objective = intervention.objective ?? '';
    form.review_on = intervention.review_on ?? '';
    form.expected_end_on = intervention.expected_end_on ?? '';
    form.purpose = intervention.purpose;
    form.frequency = intervention.frequency ?? '';
    form.tracking_indicator = intervention.tracking_indicator ?? '';
    form.description = intervention.description ?? '';
    form.started_on = intervention.started_on.slice(0, 10);
    form.available_for_reports = intervention.available_for_reports;
    form.legal_framing = intervention.legal_framing?.source === 'manual' ? 'manual' : intervention.legal_framing ? 'auto' : null;
    form.confirm_suggested_framing = intervention.legal_framing?.source === 'system_suggested_confirmed';
    form.support_measure_level = intervention.legal_framing?.level ?? null;
    form.support_measure_code = intervention.legal_framing?.measure ?? null;
    form.support_measures = intervention.support_measures.map((measure) => ({ level: measure.level, code: measure.code }));
    form.evaluation_adaptation_code = intervention.legal_framing?.evaluation_adaptation ?? null;
    form.application_context = intervention.application_context ?? '';
    form.class_guidance = intervention.class_guidance ?? '';
    form.subject_ids = [...(intervention.subject_ids ?? [])];
    form.responsible_ids = [...(intervention.responsible_ids ?? [])];
    form.curricular_changes = intervention.curricular_adaptation?.changes ?? '';
    form.curricular_expectations = intervention.curricular_adaptation?.expectations ?? '';
    form.curricular_assessment = intervention.curricular_adaptation?.assessment ?? '';
    form.goal_ulids = (intervention.goals ?? []).map((goal) => goal.ulid);
    // Reveal whichever sub-forms this intervention actually uses, so an
    // existing framing is visible and editable instead of hidden behind a
    // button that looks like it would create a new one.
    manualMeasureOpen.value = intervention.legal_framing?.level != null;
    manualAdaptationOpen.value = intervention.legal_framing?.evaluation_adaptation != null;
    // A stored adaptation is shown in an editable select: it is a value this
    // intervention already has, not a catalogue proposal to be read back.
    adaptationEditable.value = intervention.legal_framing?.evaluation_adaptation != null;
    // Loaded in one go: whatever wording the record's own date falls in is the
    // baseline, so the date watcher does not read the load as a change of law.
    syncFrameworkBaseline();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function cancelEdit(): void {
    if (form.processing) {
        return;
    }

    editingUlid.value = null;
    editingParticipantIds.value = [];
    editingFramingSource.value = null;
    form.reset();
    form.clearErrors();
    resetAutomaticFraming();
    applyReadingFraming();
    syncFrameworkBaseline();
}

function submit(): void {
    if (!canSubmit.value) {
        return;
    }

    if (form.target_type === 'class') {
        form.enrollment_ids = [];
    }

    form.transform((data) => {
        const payload: FormData = { ...data, description: data.description.trim() };

        if (editingUlid.value) {
            delete (payload as Partial<FormData>).intervention_types;
        } else {
            delete (payload as Partial<FormData>).intervention_type;
        }

        if (data.domain_relation !== 'specific') {
            delete payload.domain_id;
        }

        // O âmbito de aplicação só existe numa medida ancorada no aluno: o pedido de
        // uma medida da turma fica exatamente como era.
        if (!isAnchored.value) {
            const classPayload = payload as Partial<FormData>;
            delete classPayload.application_context;
            delete classPayload.class_guidance;
            delete classPayload.subject_ids;
            delete classPayload.responsible_ids;
        }

        const optional = payload as Partial<FormData>;

        // O bloco «Adaptação curricular» só viaja com uma adaptação curricular.
        if (!showsCurricularFields.value) {
            delete optional.curricular_changes;
            delete optional.curricular_expectations;
            delete optional.curricular_assessment;
        }

        // Os objetivos: só os dos alunos da medida; sem nenhum para escolher, o pedido não os traz.
        if (goalOptionsShown.value.length === 0 && data.goal_ulids.length === 0) {
            delete optional.goal_ulids;
        } else {
            const shown = new Set(goalOptionsShown.value.map((goal) => goal.ulid));
            optional.goal_ulids = data.goal_ulids.filter((ulid) => shown.has(ulid));
        }

        // A leitura só viaja numa estratégia nova e enquanto o professor a mantiver.
        return pendingReading.value && !editingUlid.value && !isAnchored.value
            ? { ...payload, reading_anchor: pendingReading.value.keys }
            : payload;
    });

    submittingFromThisPage.value = true;

    const creating = !editingUlid.value;
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            editingUlid.value = null;
            editingParticipantIds.value = [];
            editingFramingSource.value = null;
            form.reset();

            // A leitura ficou na estratégia gravada (ou o servidor avisou que não): a seguinte começa limpa.
            if (creating) {
                pendingReading.value = null;
                fromReading.value = false;
            }

            resetAutomaticFraming();
            applyReadingFraming();
            syncFrameworkBaseline();
        },
        onFinish: () => {
            submittingFromThisPage.value = false;
        },
    };

    if (editingUlid.value) {
        form.put(measureUrl(editingUlid.value), options);
    } else if (anchor.value) {
        form.post(anchor.value.endpoints.store, options);
    } else {
        form.post(`/classes/${classUlid()}/interventions`, options);
    }
}

// --- Sair sem perder o que ainda não foi submetido --------------------------
//
// O mesmo padrão de resources/js/pages/lessons/Show.vue: `form.isDirty` é a
// própria comparação do Inertia contra os valores com que o formulário
// nasceu, e volta a `false` sozinha quando um `submit()` tem sucesso (o
// `useForm` reancora os seus defaults no `onSuccess`). «Voltar»/«Concluir»,
// ao fundo da página, são navegação pura — nunca submetem nada — por isso
// intercetam a saída em vez de a deixar perder um formulário a meio.
//
// Um pedido de submissão disparado por este próprio formulário fica isento:
// não é uma perda, é a forma normal de gravar.
const submittingFromThisPage = ref(false);

const UNSAVED_CHANGES_MESSAGE =
    'Tem alterações por submeter neste formulário. Se sair agora, perde o que preencheu. Quer mesmo sair?';

function hasUnsavedChanges(): boolean {
    // No modo «acompanhamento» responde a guarda única da aplicação (mais abaixo).
    return !isAnchored.value && form.isDirty && !submittingFromThisPage.value;
}

// AS MEDIDAS DO ALUNO, em «Educação Especial e Inclusão» (modo «acompanhamento»): o mesmo
// formulário, protegido pela guarda única da aplicação (useUnsavedForms) e pelo diálogo
// «Tens alterações por guardar» — que também apanha o «voltar» do browser, o seletor de
// organização e o terminar a sessão. Numa turma fica o aviso de sempre, tal como estava.
useUnsavedForm(form, {
    label: 'Medida do aluno',
    submit,
    isDirty: () => isAnchored.value && form.isDirty,
    discard: () => cancelEdit(),
});

useUnsavedCheck(() => hasUnsavedChanges());

function warnOnUnload(event: BeforeUnloadEvent): void {
    if (!hasUnsavedChanges()) {
        return;
    }

    event.preventDefault();
}

/**
 * Só uma visita que SAI desta página perde o formulário. Uma mudança de estado
 * (PATCH/PUT/DELETE/POST: «Em curso», «Concluir», remover…) volta à mesma
 * página e conserva o que lá está; o mesmo vale para um GET que fica no mesmo
 * caminho com `preserveState` (os filtros).
 */
function leavesThisPage(event: Event): boolean {
    const visit = (event as CustomEvent<{ visit?: PendingVisit }>).detail?.visit;

    if (!visit) {
        return true;
    }

    if (visit.method !== 'get') {
        return false;
    }

    const keepsState = visit.preserveState === true || visit.preserveState === 'errors';

    return !(keepsState && visit.url.pathname === window.location.pathname);
}

function guardInAppNavigation(event: Event): void {
    if (!hasUnsavedChanges() || !leavesThisPage(event)) {
        return;
    }

    if (!window.confirm(UNSAVED_CHANGES_MESSAGE)) {
        event.preventDefault();
    }
}

let stopGuardingNavigation: (() => void) | null = null;

onMounted(() => {
    window.addEventListener('beforeunload', warnOnUnload);
    stopGuardingNavigation = router.on('before', guardInAppNavigation);
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', warnOnUnload);
    stopGuardingNavigation?.();
    stopGuardingNavigation = null;
});

function setStatus(intervention: Intervention, status: string): void {
    router.patch(measureUrl(intervention.ulid), { status }, { preserveScroll: true });
}

function remove(intervention: Intervention): void {
    if (confirm('Eliminar esta intervenção?')) {
        router.delete(measureUrl(intervention.ulid), { preserveScroll: true });
    }
}

/**
 * «Continuar esta medida»: uma medida da história de um acompanhamento terminado
 * volta a aplicar-se, ancorada no acompanhamento de quem a continua. Só por este
 * gesto expresso — nunca sozinha.
 */
function continueMeasure(intervention: Intervention): void {
    if (confirm('Continuar esta medida no seu acompanhamento? A autoria, as datas e as revisões ficam como estão.')) {
        router.post(measureUrl(intervention.ulid, '/continuar'), {}, { preserveScroll: true });
    }
}

function removeBatch(intervention: Intervention): void {
    if (confirm('Eliminar todas as medidas pedagógicas registadas neste lote?')) {
        router.delete(`/interventions/${intervention.ulid}/batch`, { preserveScroll: true });
    }
}

/**
 * A ESCOLHA DE MEDIDAS, VISTA PELO PICKER — uma lista, sempre.
 *
 * O formulário continua a ter os DOIS campos que o servidor espera e que
 * sempre teve: `intervention_types[]` ao criar (uma a dez, cada uma com
 * acompanhamento próprio) e `intervention_type` ao editar (uma intervenção
 * é uma medida). O que muda é só o desenho: o mesmo componente serve os
 * dois casos e escreve no campo certo.
 *
 * Isto é deliberadamente uma projecção e não um terceiro campo: os
 * `watch()` que já existiam sobre `form.intervention_type` e sobre
 * `form.intervention_types.length` continuam a disparar exactamente como
 * antes, e o enquadramento legal continua a ser recalculado pelas mesmas
 * regras.
 */
const pickerSelection = computed<string[]>({
    get: () => (editingUlid.value ? (form.intervention_type ? [form.intervention_type] : []) : form.intervention_types),
    set: (values) => {
        if (editingUlid.value) {
            // Ao editar nunca se fica sem medida: recusar a desmarcação é o
            // que impede um clique distraído de guardar uma intervenção sem
            // tipo nenhum.
            if (values[0]) {
                form.intervention_type = values[0];
            }

            return;
        }

        form.intervention_types = values;
    },
});

function removeSelectedType(value: string): void {
    choose(form.intervention_types.filter((type) => type !== value));
}

/**
 * Escolher muda a altura de «Selecionadas», que está por cima do catálogo: a
 * opção em que se carregou fica onde estava, para escolher várias seguidas.
 */
const pickerBlock = ref<HTMLElement | null>(null);

function choose(values: string[]): void {
    void holdInPlace(pickerBlock.value, () => {
        pickerSelection.value = values;
    });
}

/**
 * MODO SIMPLES / DETALHADO.
 *
 * Em cima ficam os campos que quase toda a gente preenche; a finalidade, a
 * frequência, o indicador e a descrição vivem numa secção que se abre. A
 * intenção é carga cognitiva, não esconder nada: a secção abre sozinha — e
 * não se deixa fechar — assim que houver ali seja o que for a preencher ou
 * preenchido.
 */
const detailedOpen = ref(false);

/** Nenhuma informação obrigatória ou já escrita fica atrás de um triângulo. */
const detailedMustStayOpen = computed(
    () =>
        requiresDescription.value
        || form.purpose !== null
        || form.frequency.trim() !== ''
        || form.tracking_indicator.trim() !== ''
        || form.description.trim() !== ''
        // «Disponível para relatórios» está ligado por omissão. Desligado é
        // uma decisão do professor, e uma decisão não pode ficar atrás de um
        // triângulo fechado: quem abre a edição de uma intervenção que NÃO
        // vai para os relatórios tem de o ver sem ter de procurar.
        || form.available_for_reports === false
        || form.errors.purpose !== undefined
        || form.errors.frequency !== undefined
        || form.errors.tracking_indicator !== undefined
        || form.errors.description !== undefined,
);

const detailedSectionOpen = computed({
    get: () => detailedOpen.value || detailedMustStayOpen.value,
    set: (open: boolean) => {
        detailedOpen.value = open;
    },
});

function addSupportMeasure(): void {
    if (!form.support_measure_code) {
        return;
    }

    const level = levelForMeasure(form.support_measure_code);

    // Compared by code alone: the level is a function of the code, so the same
    // measure twice is a duplicate however its level was spelled.
    if (!form.support_measures.some((pair) => pair.code === form.support_measure_code)) {
        form.support_measures.push({ level, code: form.support_measure_code });
    }

    markFramingManual();
}

function removeSupportMeasure(index: number): void {
    form.support_measures.splice(index, 1);
    markFramingManual();
}

/**
 * Adding to the history is NOT editing the intervention (§42).
 *
 * A teacher who observed something in March opens this, writes it, and leaves —
 * they never have to go through the edit form, and the edit form never touches
 * what earlier follow-ups said.
 */
const openReview = ref<string | null>(null);
const blankReview: {
    reviewed_on: string;
    effectiveness: string | null;
    implementation: string | null;
    adequacy: string | null;
    decision: string | null;
    notes: string;
    review_on: string;
} = {
    reviewed_on: today,
    effectiveness: null,
    implementation: null,
    adequacy: null,
    decision: null,
    notes: '',
    review_on: '',
};
const reviewForm = useForm<typeof blankReview>({ ...blankReview });

/**
 * Implementação, adequação e decisão: opcionais e recolhidas por omissão, para
 * que uma revisão rápida continue a ser só a data e uma nota. Abrem sozinhas
 * quando têm valor ou um erro, para nunca esconder o que está preenchido.
 */
const reviewExtrasOpen = ref(false);
const reviewExtrasVisible = computed(
    () =>
        reviewExtrasOpen.value ||
        reviewForm.implementation !== null ||
        reviewForm.adequacy !== null ||
        reviewForm.decision !== null ||
        Boolean(reviewForm.errors.implementation || reviewForm.errors.adequacy || reviewForm.errors.decision),
);

const decisionNeedsGrounds = computed(
    () => props.decisionOptions.find((option) => option.value === reviewForm.decision)?.requires_grounds ?? false,
);

function openReviewFor(intervention: Intervention): void {
    if (reviewForm.processing) {
        return;
    }

    openReview.value = intervention.ulid;
    // Depois de uma gravação, o `useForm` passa a ter por omissão a revisão enviada: sem isto,
    // a de um aluno reaparecia na de outro.
    reviewForm.defaults?.({ ...blankReview });
    reviewForm.reset();
    reviewForm.clearErrors();
    reviewExtrasOpen.value = false;
    reviewForm.reviewed_on = today;
    // Recording what was seen is the natural moment to decide when to look
    // again, so the current date is offered rather than a blank field.
    reviewForm.review_on = intervention.review_on ?? '';
}

// A revisão de uma medida do aluno (modo «acompanhamento»): o que se escreveu na nota também
// não se perde ao sair sem perguntar.
useUnsavedForm(reviewForm, {
    label: 'Revisão da medida',
    isDirty: () => isAnchored.value && openReview.value !== null && reviewForm.notes.trim() !== '',
    discard: () => {
        openReview.value = null;
        reviewForm.reset();
        reviewForm.clearErrors();
    },
});

function submitReview(intervention: Intervention): void {
    reviewForm.post(measureUrl(intervention.ulid, anchor.value ? '/revisoes' : '/reviews'), {
        preserveScroll: true,
        onSuccess: () => (openReview.value = null),
    });
}

function when(date: string): string {
    return new Date(date).toLocaleDateString('pt-PT', { day: '2-digit', month: 'short', year: 'numeric' });
}

/** As referências legais do registo (medidas e adaptações), sem a linha neutra do tipo. */
function legalReferencesOf(intervention: Intervention): MeasureReference[] {
    return (intervention.legal_references ?? []).filter((reference) => reference.kind === 'measure' || reference.kind === 'adaptation');
}

/** O que o professor escreveu para ESTE aluno — a concretização, à parte da medida legal. */
function hasConcretisation(intervention: Intervention): boolean {
    return intervention.curricular_adaptation != null || (intervention.goals ?? []).length > 0 || [intervention.motive, intervention.objective, intervention.tracking_indicator, intervention.description, intervention.class_guidance, intervention.application_context].some(
        (value) => typeof value === 'string' && value.trim() !== '',
    );
}

function framingLabel(intervention: Intervention): string {
    const framing = intervention.legal_framing;

    if (!framing) {
        return '';
    }

    return [framing.level_label, framing.measure_label, framing.evaluation_adaptation_label].filter(Boolean).join(' — ');
}

/** «Rever em 25 de setembro», the way a person says it (§82). */
function reviewWhen(date: string): string {
    return new Date(date).toLocaleDateString('pt-PT', { day: 'numeric', month: 'long' });
}

const filterEnrollmentId = ref<number | null>(props.filters.enrollment_id ?? null);
const filterInterventionType = ref<string | null>(props.filters.intervention_type ?? null);
const filterContext = ref<string | null>(props.filters.context ?? null);
const filterDomainId = ref<number | null>(props.filters.domain_id ?? null);
const filterPeriodId = ref<number | null>(props.filters.period_id ?? null);
const filterAvailableForReports = ref<boolean | null>(props.filters.available_for_reports ?? null);
const filterSupportMeasureLevel = ref<string | null>(props.filters.support_measure_level ?? null);
const filterStatus = ref<string | null>(props.filters.status ?? null);
const filterNeedsReview = ref<boolean>(props.filters.needs_review === true);

function applyFilters(): void {
    router.get(
        `/classes/${classUlid()}/interventions`,
        {
            enrollment_id: filterEnrollmentId.value,
            intervention_type: filterInterventionType.value,
            context: filterContext.value,
            domain_id: filterDomainId.value,
            period_id: filterPeriodId.value,
            available_for_reports: filterAvailableForReports.value,
            support_measure_level: filterSupportMeasureLevel.value,
            status: filterStatus.value,
            needs_review: filterNeedsReview.value ? 1 : null,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function clearFilters(): void {
    filterEnrollmentId.value = null;
    filterInterventionType.value = null;
    filterContext.value = null;
    filterDomainId.value = null;
    filterPeriodId.value = null;
    filterAvailableForReports.value = null;
    filterSupportMeasureLevel.value = null;
    filterStatus.value = null;
    filterNeedsReview.value = false;
    applyFilters();
}

</script>

<template>
    <!-- O TÍTULO DO MODO «ACOMPANHAMENTO» É GENÉRICO: o nome do aluno nunca vai para
         o título da página (partilhado com o histórico do navegador). -->
    <Head :title="anchor ? 'Medidas do acompanhamento' : `Estratégias e Medidas — ${schoolClass?.label ?? ''}`" />

    <div class="mx-auto w-full max-w-3xl space-y-5 p-4">
        <div v-if="anchor">
            <Heading title="Medidas do acompanhamento" :description="anchor.student.identification" />
            <Link :href="backTo.href" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline" data-test="back-to-student">← {{ backTo.label }}</Link>
            <p class="text-xs text-muted-foreground">
                Medidas, estratégias e adaptações ligadas diretamente ao aluno. Os professores das turmas dele veem, só para leitura, as que lhes dizem respeito
                (designação, estado, datas, estratégia, contexto, adaptações e o bloco «Adaptação curricular») — nunca o motivo, a descrição nem as revisões.
            </p>
        </div>
        <div v-else-if="schoolClass">
            <Heading :title="`Estratégias e Medidas — ${schoolClass.label}`" :description="schoolClass.subject" />
            <div class="flex flex-wrap gap-x-4">
                <Link :href="`/classes/${schoolClass.ulid}`" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline" data-test="back-to-class">← Voltar à turma</Link>
                <Link href="/interventions" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline" data-test="back-to-list">Todas as turmas</Link>
            </div>
        </div>

        <p class="text-xs text-muted-foreground">As estratégias e medidas apoiam o acompanhamento pedagógico e não alteram automaticamente a classificação.</p>

        <!-- O que está em curso, em cima e antes do formulário: quantas,
             de que níveis, e quando é a próxima revisão (§4). Calculado
             sobre as intervenções que a página já recebeu — nenhum pedido
             novo ao servidor. -->
        <InterventionSummary
            :interventions="interventions"
            :today="today"
            :level-order="supportMeasureLevels.map((level) => level.value)"
            @show-pending="filterNeedsReview = true; applyFilters()"
        />

        <!-- §13 do apoio de IA: uma proposta, nunca um registo. Os campos
             abaixo ficam pré-preenchidos e editáveis — nada fica gravado
             enquanto o formulário não for submetido. -->
        <p v-if="suggestion && mayCreate" class="rounded-lg border border-primary/30 bg-primary/5 p-3 text-xs text-muted-foreground">
            Formulário pré-preenchido a partir de uma sugestão de estratégia (IA). Reveja e adapte antes de registar.
        </p>

        <form v-if="mayCreate" class="space-y-3 rounded-lg border border-border p-4" @submit.prevent="submit">
            <ReadingOrigin v-if="pendingReading && !editingUlid" :summary="pendingReading.summary" @remove="pendingReading = null" />

            <!-- ESCOLHER UM DE TRÊS É UM GRUPO DE RÁDIOS, não três botões.
                 Como botões, o escolhido distinguia-se apenas por um fundo
                 mais escuro: nada o dizia a um leitor de ecrã e nada o dizia
                 a quem não separa as duas cores. Com rádios reais (escondidos
                 à vista, presentes para o resto) o estado é semântico, as
                 setas do teclado funcionam, e o ✓ di-lo sem depender da
                 cor (§16). -->
            <fieldset v-if="!anchor">
                <legend class="mb-1 block text-xs text-muted-foreground">Destinatário</legend>
                <div class="flex flex-wrap gap-1">
                    <label
                        v-for="targetType in targetTypes"
                        :key="targetType.value"
                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-md px-3 py-1 text-xs has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
                        :class="form.target_type === targetType.value ? 'bg-accent font-medium text-accent-foreground' : 'text-muted-foreground hover:bg-muted/40'"
                    >
                        <input
                            type="radio"
                            name="target-type"
                            class="sr-only"
                            :value="targetType.value"
                            :checked="form.target_type === targetType.value"
                            @change="form.target_type = targetType.value as TargetType"
                        />
                        <span v-if="form.target_type === targetType.value" aria-hidden="true">✓</span>
                        {{ targetType.label }}
                    </label>
                </div>
            </fieldset>

            <label v-if="!anchor && form.target_type === 'student'" class="block text-sm">
                <span class="mb-1 block text-xs text-muted-foreground">Aluno</span>
                <select v-model="form.enrollment_ids[0]" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                    <option :value="undefined" disabled>Escolher…</option>
                    <option v-for="enrollment in selectableEnrollments" :key="enrollment.id" :value="enrollment.id">{{ enrollment.name }}</option>
                </select>
            </label>

            <div v-if="!anchor && form.target_type === 'group'" class="rounded-md border border-border p-2">
                <div class="mb-1 flex items-center justify-between text-xs">
                    <button type="button" class="inline-flex min-h-11 items-center text-primary hover:underline" @click="selectAllEnrollments">Selecionar todos</button>
                    <button type="button" class="inline-flex min-h-11 items-center text-muted-foreground hover:underline" @click="clearSelectedEnrollments">Limpar seleção</button>
                </div>
                <div class="max-h-48 space-y-1 overflow-y-auto">
                    <label v-for="enrollment in selectableEnrollments" :key="enrollment.id" class="flex min-h-11 items-center gap-2 text-sm">
                        <input v-model="form.enrollment_ids" type="checkbox" :value="enrollment.id" class="rounded border-border" />
                        {{ enrollment.name }}
                    </label>
                </div>
                <p v-if="form.enrollment_ids.length < 2" class="mt-1 text-xs text-muted-foreground">Selecione pelo menos dois alunos.</p>
            </div>
            <p v-if="form.errors.enrollment_ids" class="text-xs text-red-600">{{ form.errors.enrollment_ids }}</p>

            <!-- ---------------------------------- escolher o que se vai fazer
                 O QUE JÁ ESTÁ ESCOLHIDO VEM PRIMEIRO, e só depois o
                 catálogo. Era exactamente ao contrário: para saber o que
                 tinha escolhido, o professor tinha de procurar as caixas
                 marcadas dentro de uma lista com scroll próprio (§5). -->
            <fieldset class="space-y-3 rounded-lg border border-border p-3">
                <legend class="px-1 text-xs font-medium text-muted-foreground">
                    {{ editingUlid ? 'Medida pedagógica' : 'Estratégias e medidas' }}
                </legend>

                <SelectedMeasures
                    :types="chooserTypes"
                    :selected="pickerSelection"
                    :removable="!editingUlid"
                    @remove="removeSelectedType"
                />

                <div ref="pickerBlock" class="space-y-2 border-t border-border pt-3">
                    <h3 class="text-sm font-medium">
                        {{ editingUlid ? 'Trocar por outra' : 'Adicionar estratégia ou medida' }}
                    </h3>

                    <MeasurePicker
                        :model-value="pickerSelection"
                        @update:model-value="choose"
                        :types="chooserTypes"
                        :multiple="!editingUlid"
                        :max="editingUlid ? undefined : 10"
                    />
                </div>

                <p v-if="form.errors.intervention_type" class="text-xs text-red-600">{{ form.errors.intervention_type }}</p>
                <p v-if="form.errors.intervention_types" class="text-xs text-red-600">{{ form.errors.intervention_types }}</p>
            </fieldset>

            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Data</span>
                    <input v-model="form.started_on" type="date" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" />
                    <p v-if="frameworkNotice" class="mt-1 text-xs text-muted-foreground" role="status" data-testid="framework-notice">{{ frameworkNotice }}</p>
                    <p v-if="form.errors.started_on" class="mt-1 text-xs text-red-600">{{ form.errors.started_on }}</p>
                </label>
                <label v-if="!anchor" class="text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Domínio</span>
                    <select v-model="form.domain_relation" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                        <option v-for="relation in domainRelations" :key="relation.value" :value="relation.value">{{ relation.label }}</option>
                    </select>
                </label>
                <label v-if="!anchor && form.domain_relation === 'specific'" class="text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Domínio específico</span>
                    <select v-model="form.domain_id" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                        <option :value="null" disabled>Escolher…</option>
                        <option v-for="domain in domains" :key="domain.id" :value="domain.id">{{ domain.name }}</option>
                    </select>
                    <p v-if="form.errors.domain_id" class="mt-1 text-xs text-red-600">{{ form.errors.domain_id }}</p>
                </label>
            </div>

            <!-- O ÂMBITO DE APLICAÇÃO de uma medida ancorada no aluno: onde se aplica
                 (contexto curto e, se for o caso, disciplinas — nenhuma = todas) e quem
                 também a implementa (profissionais nomeados; nunca nomes em texto). -->
            <fieldset v-if="anchor" class="space-y-3 rounded-lg border border-border p-3" data-testid="anchored-scope">
                <legend class="px-1 text-xs font-medium text-muted-foreground">Âmbito de aplicação <span class="font-normal">(opcional)</span></legend>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Adaptações necessárias em aula — o que os professores fazem, em linguagem simples (é o que leem primeiro)</span>
                    <textarea
                        v-model="form.class_guidance"
                        rows="2"
                        maxlength="300"
                        placeholder="Por exemplo: enunciados curtos, um de cada vez; sentar perto do quadro"
                        class="w-full rounded-md border border-border bg-background px-2 py-1.5"
                        data-testid="class-guidance"
                    ></textarea>
                    <p v-if="form.errors.class_guidance" class="mt-1 text-xs text-red-600">{{ form.errors.class_guidance }}</p>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Contexto</span>
                    <input
                        v-model="form.application_context"
                        type="text"
                        maxlength="200"
                        placeholder="Por exemplo: em todas as disciplinas; Matemática e Português; recreio"
                        class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5"
                    />
                    <p v-if="form.errors.application_context" class="mt-1 text-xs text-red-600">{{ form.errors.application_context }}</p>
                </label>
                <div v-if="anchor.subjects.length > 0">
                    <p class="mb-1 text-xs text-muted-foreground">Disciplinas a que se aplica — sem nenhuma marcada, aplica-se a todas</p>
                    <div class="grid gap-1 sm:grid-cols-2">
                        <label v-for="subject in anchor.subjects" :key="subject.id" class="flex min-h-11 items-center gap-2 text-sm">
                            <input v-model="form.subject_ids" type="checkbox" :value="subject.id" class="size-4 rounded border-border" />
                            {{ subject.name }}
                        </label>
                    </div>
                    <p v-if="form.errors.subject_ids" class="mt-1 text-xs text-red-600">{{ form.errors.subject_ids }}</p>
                </div>
                <div v-if="anchor.professionals.length > 0">
                    <p class="mb-1 text-xs text-muted-foreground">Também a implementam (além de si)</p>
                    <div class="grid gap-1 sm:grid-cols-2">
                        <label v-for="professional in anchor.professionals" :key="professional.id" class="flex min-h-11 items-center gap-2 text-sm">
                            <input v-model="form.responsible_ids" type="checkbox" :value="professional.id" class="size-4 rounded border-border" />
                            {{ professional.name }}
                        </label>
                    </div>
                    <p v-if="form.errors.responsible_ids" class="mt-1 text-xs text-red-600">{{ form.errors.responsible_ids }}</p>
                </div>
            </fieldset>

            <!-- ------------------------------------- o raciocínio pedagógico
                 NECESSIDADE → INTERVENÇÃO → OBJETIVO → REVISÃO. Os mesmos
                 quatro campos de sempre, com os mesmos nomes e o mesmo
                 significado — o que muda é lerem-se como uma sequência
                 numerada e não como quatro caixas soltas (§11).

                 Todos continuam opcionais: registar uma coisa pequena tem
                 de continuar a ser tão rápido como era, e quem só quer
                 anotar o que fez nunca é travado por um objetivo
                 obrigatório (§5, §16). -->
            <fieldset class="space-y-4 rounded-lg border border-border p-3">
                <legend class="px-1 text-xs font-medium text-muted-foreground">
                    Raciocínio pedagógico <span class="font-normal">(opcional)</span>
                </legend>

                <div class="space-y-1.5">
                    <label for="motive" class="flex items-center gap-2 text-xs font-medium">
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-muted text-[0.625rem] font-semibold text-muted-foreground" aria-hidden="true">1</span>
                        <span>Necessidade — o que foi observado?</span>
                    </label>

                    <!-- The library is offered as chips, never as the only way
                         in: the text field below takes whatever the teacher
                         wants to write, with or without a library entry behind
                         it (§53). -->
                    <div v-if="hasLibrary" class="flex flex-wrap gap-1.5">
                        <button
                            v-for="entry in library.difficulties"
                            :key="entry.code ?? entry.label"
                            type="button"
                            class="inline-flex min-h-11 items-center rounded-full border px-3 py-1 text-xs"
                            :class="form.motive_code === entry.code
                                ? 'border-primary bg-primary/10'
                                : 'border-border text-muted-foreground hover:bg-muted/40'"
                            :aria-pressed="form.motive_code === entry.code"
                            @click="chooseMotive(form.motive_code === entry.code ? null : entry)"
                        >
                            {{ entry.label }}
                        </button>
                    </div>

                    <input
                        id="motive"
                        v-model="form.motive_label"
                        type="text"
                        maxlength="300"
                        class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        placeholder="Ex.: dificuldade na planificação da escrita"
                        @input="form.motive_code = null"
                    />
                    <p v-if="form.errors.motive_label" class="text-xs text-red-600">{{ form.errors.motive_label }}</p>
                </div>

                <div class="space-y-1.5">
                    <label for="strategy" class="flex items-center gap-2 text-xs font-medium">
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-muted text-[0.625rem] font-semibold text-muted-foreground" aria-hidden="true">2</span>
                        <span>Intervenção — o que vamos fazer?</span>
                    </label>

                    <!-- Only the strategies that answer the chosen situation.
                         They appear because somebody wrote down that they answer
                         it, not because a result was low (§13). -->
                    <div v-if="suggestedStrategies.length > 0" class="flex flex-wrap gap-1.5">
                        <button
                            v-for="entry in suggestedStrategies"
                            :key="entry.code ?? entry.label"
                            type="button"
                            class="inline-flex min-h-11 items-center rounded-full border px-3 py-1 text-xs"
                            :class="form.strategy_code === entry.code
                                ? 'border-primary bg-primary/10'
                                : 'border-border text-muted-foreground hover:bg-muted/40'"
                            :aria-pressed="form.strategy_code === entry.code"
                            @click="chooseStrategy(entry)"
                        >
                            {{ entry.label }}
                        </button>
                    </div>

                    <input
                        id="strategy"
                        v-model="form.strategy_label"
                        type="text"
                        maxlength="300"
                        class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        placeholder="Ex.: escrita orientada com guião de planificação"
                        @input="form.strategy_code = null"
                    />
                    <p v-if="form.errors.strategy_label" class="text-xs text-red-600">{{ form.errors.strategy_label }}</p>
                </div>

                <div class="space-y-1.5">
                    <label for="objective" class="flex items-center gap-2 text-xs font-medium">
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-muted text-[0.625rem] font-semibold text-muted-foreground" aria-hidden="true">3</span>
                        <span>Objetivo — o que pretendemos alcançar?</span>
                    </label>
                    <textarea
                        id="objective"
                        v-model="form.objective"
                        rows="2"
                        maxlength="1000"
                        class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        placeholder="Ex.: melhorar a organização e a estruturação do texto escrito."
                    ></textarea>
                    <p class="text-xs text-muted-foreground">
                        O que se pretende alcançar — não um resultado numérico.
                    </p>
                    <p v-if="form.errors.objective" class="text-xs text-red-600">{{ form.errors.objective }}</p>
                </div>

                <div class="space-y-1.5">
                    <label for="review-on" class="flex items-center gap-2 text-xs font-medium">
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-muted text-[0.625rem] font-semibold text-muted-foreground" aria-hidden="true">4</span>
                        <span>Revisão — quando vamos rever? <span class="font-normal text-muted-foreground">(opcional)</span></span>
                    </label>
                    <input
                        id="review-on"
                        v-model="form.review_on"
                        type="date"
                        class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 text-sm sm:w-56"
                    />
                    <p class="text-xs text-muted-foreground">
                        A partir desta data a intervenção aparece como «revisão pendente».
                    </p>
                    <p v-if="suggestion?.review_suggestion" class="text-xs text-primary">
                        Sugestão da IA: {{ suggestion.review_suggestion }}. Escolha a data que considerar adequada.
                    </p>
                    <p v-if="form.errors.review_on" class="text-xs text-red-600">{{ form.errors.review_on }}</p>
                </div>

                <div class="space-y-1.5">
                    <label for="expected-end-on" class="flex items-center gap-2 text-xs font-medium">
                        <span>Fim previsto — vigência até <span class="font-normal text-muted-foreground">(opcional)</span></span>
                    </label>
                    <input
                        id="expected-end-on"
                        v-model="form.expected_end_on"
                        type="date"
                        :min="form.started_on || undefined"
                        class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 text-sm sm:w-56"
                    />
                    <p class="text-xs text-muted-foreground">
                        Passada esta data a medida não fecha sozinha: aparece como «vigência terminada — rever».
                    </p>
                    <p v-if="form.errors.expected_end_on" class="text-xs text-red-600">{{ form.errors.expected_end_on }}</p>
                </div>
            </fieldset>

            <CurricularAdaptationFields
                v-if="showsCurricularFields"
                v-model:changes="form.curricular_changes"
                v-model:expectations="form.curricular_expectations"
                v-model:assessment="form.curricular_assessment"
                :strategy="form.strategy_label"
                :errors="{
                    changes: form.errors.curricular_changes,
                    expectations: form.errors.curricular_expectations,
                    assessment: form.errors.curricular_assessment,
                }"
            />
            <p v-else-if="curricularTextWillBeLost" class="rounded-md bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-400" role="status" data-testid="curricular-lost">
                Esta medida deixou de ser uma adaptação curricular: ao guardar, o que escreveu em «Adaptação curricular» é apagado.
            </p>

            <!-- Os objetivos individuais que a medida serve: só quando há objetivos para escolher. -->
            <fieldset v-if="goalOptionsShown.length > 0" class="rounded-lg border border-border p-3" data-testid="goal-options">
                <legend class="px-1 text-xs font-medium text-muted-foreground">Objetivos individuais que esta medida serve <span class="font-normal">(opcional)</span></legend>
                <label v-for="goal in goalOptionsShown" :key="goal.ulid" class="flex min-h-11 items-center gap-2 text-sm">
                    <input v-model="form.goal_ulids" type="checkbox" :value="goal.ulid" class="size-4 shrink-0 rounded border-border" />
                    <span class="min-w-0 break-words">
                        {{ goal.description }}
                        <span class="text-xs text-muted-foreground"><template v-if="goal.area_label"> · {{ goal.area_label }}</template> · {{ goal.status_label }}</span>
                    </span>
                </label>
                <p v-if="form.errors.goal_ulids" class="mt-1 text-xs text-red-600">{{ form.errors.goal_ulids }}</p>
            </fieldset>

            <!-- ----------------------------------- modo simples / detalhado
                 Os campos que quase toda a gente preenche ficam acima; a
                 finalidade, a frequência, o indicador e a descrição vivem
                 aqui dentro (§12).

                 NADA DE OBRIGATÓRIO NEM DE JÁ ESCRITO FICA ESCONDIDO: quando
                 a medida escolhida exige descrição, ou quando qualquer um
                 destes campos tem conteúdo ou erro, a secção abre sozinha e
                 o botão deixa de a poder fechar. Reduzir carga cognitiva
                 não é esconder informação. -->
            <div class="rounded-lg border border-border">
                <button
                    type="button"
                    class="flex min-h-11 w-full items-center justify-between gap-2 px-3 py-2.5 text-left text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :aria-expanded="detailedSectionOpen"
                    :disabled="detailedMustStayOpen"
                    aria-controls="detailed-followup"
                    @click="detailedSectionOpen = !detailedSectionOpen"
                >
                    <span>
                        Acompanhamento detalhado
                        <span class="font-normal text-muted-foreground">— finalidade, frequência, descrição</span>
                    </span>
                    <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform" :class="detailedSectionOpen ? 'rotate-180' : ''" aria-hidden="true" />
                </button>

                <div v-show="detailedSectionOpen" id="detailed-followup" class="space-y-3 border-t border-border p-3">

            <!-- §8: finalidade, frequência e indicador de acompanhamento.
                 Three finalidades, equally weighted — Melhoria is a real
                 option and not an afterthought after Recuperação/Consolidação. -->
            <fieldset class="space-y-3">
                <legend class="text-xs font-medium text-muted-foreground">
                    Finalidade e acompanhamento <span class="font-normal">(opcional)</span>
                </legend>

                <div class="space-y-1.5">
                    <span class="block text-xs text-muted-foreground">Finalidade</span>
                    <div class="grid gap-2 sm:grid-cols-3">
                        <label
                            v-for="option in purposeOptions"
                            :key="option.value"
                            class="flex min-h-11 cursor-pointer flex-col gap-0.5 rounded-lg border p-2.5 text-xs"
                            :class="form.purpose === option.value ? 'border-primary bg-primary/5' : 'border-border'"
                        >
                            <span class="flex items-center gap-2">
                                <input v-model="form.purpose" type="radio" :value="option.value" class="size-4" />
                                <span class="font-medium">{{ option.label }}</span>
                            </span>
                            <span class="text-muted-foreground">{{ option.description }}</span>
                        </label>
                    </div>
                    <button
                        v-if="form.purpose !== null"
                        type="button"
                        class="inline-flex min-h-11 items-center text-xs text-muted-foreground hover:underline"
                        @click="form.purpose = null"
                    >
                        Limpar seleção — não especificada
                    </button>
                    <p v-if="form.errors.purpose" class="text-xs text-red-600">{{ form.errors.purpose }}</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="space-y-1.5">
                        <label for="frequency" class="block text-xs text-muted-foreground">Frequência (opcional)</label>
                        <input
                            id="frequency"
                            v-model="form.frequency"
                            type="text"
                            maxlength="200"
                            class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                            placeholder="Ex.: 2x por semana"
                        />
                        <p v-if="form.errors.frequency" class="text-xs text-red-600">{{ form.errors.frequency }}</p>
                    </div>

                    <div class="space-y-1.5">
                        <label for="tracking-indicator" class="block text-xs text-muted-foreground">
                            Indicador de acompanhamento (opcional)
                        </label>
                        <input
                            id="tracking-indicator"
                            v-model="form.tracking_indicator"
                            type="text"
                            maxlength="300"
                            class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                            placeholder="Ex.: n.º de leituras concluídas por semana"
                        />
                        <p v-if="form.errors.tracking_indicator" class="text-xs text-red-600">{{ form.errors.tracking_indicator }}</p>
                    </div>
                </div>
            </fieldset>

            <label class="block text-sm">
                <span class="mb-1 block text-xs text-muted-foreground">
                    Descrição <span v-if="requiresDescription" class="text-red-600">*</span><span v-else> (opcional)</span>
                </span>
                <textarea
                    v-model="form.description"
                    rows="2"
                    maxlength="5000"
                    class="w-full rounded-md border border-border bg-background px-3 py-2"
                    placeholder="Descreva brevemente a intervenção realizada."
                    :required="requiresDescription"
                ></textarea>
                <p v-if="form.errors.description" class="mt-1 text-xs text-red-600">{{ form.errors.description }}</p>
            </label>

            <!-- Uma medida do acompanhamento nunca alimenta relatórios (o servidor grava-a sempre fora deles). -->
            <label v-if="!anchor" class="flex min-h-11 items-center gap-2 text-sm">
                <input v-model="form.available_for_reports" type="checkbox" class="rounded border-border" aria-describedby="available-for-reports-help" />
                Disponível para relatórios
            </label>
            <p v-if="!anchor" id="available-for-reports-help" class="-mt-1 text-xs text-muted-foreground">
                Desligada, a medida não sai nos relatórios nem na ficha impressa do aluno. Continua visível para si no ecrã e nos documentos de trabalho da avaliação.
            </p>

                </div>
            </div>

            <div v-if="showsNoFramingNotice" class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground" data-testid="no-framing-notice">
                <span>Estratégia sem enquadramento legal.</span>
                <button type="button" class="inline-flex min-h-11 items-center text-primary hover:underline" @click="form.legal_framing = 'auto'">Aplicar o enquadramento sugerido</button>
            </div>
            <p v-else-if="!editingUlid && form.intervention_types.length > 1" class="text-xs text-muted-foreground">
                O enquadramento automático será calculado separadamente para cada medida. Pode ajustá-lo depois em cada registo.
            </p>
            <div v-else-if="selectedMapping?.mode === 'direct'" class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                <CheckCircle2 class="size-4 text-emerald-600" />
                <span>Enquadramento sugerido pelo sistema: {{ [selectedMapping.level_label, selectedMapping.measure_label].filter(Boolean).join(' — ') }}</span>
                <button type="button" class="inline-flex min-h-11 items-center text-primary hover:underline" @click="openManualMeasure">Alterar</button>
                <button type="button" class="inline-flex min-h-11 items-center text-muted-foreground hover:underline" @click="removeFraming">Remover enquadramento</button>
            </div>

            <div v-else-if="selectedMapping?.mode === 'contextual'" class="space-y-2 rounded-md bg-muted/30 p-3 text-xs">
                <p class="text-muted-foreground">Possível enquadramento: {{ [selectedMapping.level_label, selectedMapping.measure_label].filter(Boolean).join(' — ') }}</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="min-h-11 rounded-md border border-emerald-600 px-2.5 py-1 text-emerald-700 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:text-emerald-400" @click="chooseContextualFraming('confirm')">Confirmar</button>
                    <button type="button" class="min-h-11 rounded-md border border-border px-2.5 py-1 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" @click="chooseContextualFraming('manual')">Alterar</button>
                    <button type="button" class="min-h-11 rounded-md border border-border px-2.5 py-1 text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" @click="chooseContextualFraming('none')">Sem enquadramento</button>
                </div>
                <p v-if="form.confirm_suggested_framing" class="text-emerald-700 dark:text-emerald-400">Sugestão confirmada.</p>
                <p v-else-if="form.legal_framing === 'none'" class="text-muted-foreground">Sem enquadramento selecionado.</p>
                <p v-else class="text-muted-foreground">Enquanto não confirmar, não fica registado como enquadramento formal.</p>
            </div>

            <div v-else-if="selectedMapping?.mode === 'evaluation_only'" class="text-xs text-muted-foreground">
                <p class="flex items-center gap-2"><CheckCircle2 class="size-4 text-emerald-600" /> Adaptação no processo de avaliação: {{ selectedMapping.evaluation_adaptation_label }}</p>
                <p class="mt-1 ml-6">Nível da medida não especificado.</p>
            </div>

            <details v-if="editingUlid || form.intervention_types.length === 1" ref="framingDetails" class="rounded-md border border-border px-3">
                <summary class="min-h-11 cursor-pointer py-3 text-sm font-medium">Enquadramento pedagógico/legal</summary>

                <div class="space-y-4 pb-3">
                    <div v-if="isPedagogicalStrategy" class="text-xs">
                        <p>Enquadramento: <span class="font-medium">Estratégia pedagógica</span></p>
                        <p class="mt-0.5 text-muted-foreground">Esta intervenção não necessita de enquadramento formal.</p>
                    </div>

                    <div v-if="showAdaptationField" class="space-y-1">
                        <p class="text-xs font-medium text-muted-foreground uppercase">Adaptação no processo de avaliação</p>
                        <!-- For an assessment-adaptation type, the catalogue's own
                             value is the answer: shown as text, not as a select
                             sitting empty on "Não especificada". -->
                        <div v-if="!adaptationEditable" class="flex flex-wrap items-center gap-2 text-sm">
                            <span>{{ selectedMapping?.evaluation_adaptation_label }}</span>
                            <button type="button" class="inline-flex min-h-11 items-center text-xs text-primary hover:underline" @click="editAdaptation">Alterar adaptação</button>
                        </div>
                        <div v-else class="space-y-2">
                            <!-- Atalhos: marcam a MESMA opção da lista completa, que segue por baixo pela ordem da lei. -->
                            <div v-if="adaptationShortcuts.length > 0" class="flex flex-wrap gap-1.5" role="group" aria-label="Adaptações mais usadas" data-testid="adaptation-shortcuts">
                                <button
                                    v-for="shortcut in adaptationShortcuts"
                                    :key="shortcut.value"
                                    type="button"
                                    class="inline-flex min-h-11 items-center gap-1.5 rounded-full border px-3 py-1.5 text-left text-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    :class="form.evaluation_adaptation_code === shortcut.value ? 'border-primary bg-primary/10 font-medium' : 'border-border hover:bg-muted/40'"
                                    :aria-pressed="form.evaluation_adaptation_code === shortcut.value"
                                    @click="chooseAdaptationShortcut(shortcut.value)"
                                >
                                    {{ shortcut.label }}<span v-if="shortcut.short_citation" class="text-muted-foreground"> · {{ shortcut.short_citation }}</span>
                                </button>
                            </div>
                            <select
                                v-model="form.evaluation_adaptation_code"
                                class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5 text-sm sm:max-w-xl"
                                aria-label="Adaptação no processo de avaliação"
                                @change="markFramingManual"
                            >
                                <option :value="null">Não especificada</option>
                                <optgroup v-for="group in adaptationGroups" :key="group.label" :label="group.label">
                                    <option v-for="adaptation in group.options" :key="adaptation.value" :value="adaptation.value">
                                        {{ adaptation.short_citation ? `${adaptation.label} — ${adaptation.short_citation}` : adaptation.label }}
                                    </option>
                                </optgroup>
                            </select>
                        </div>
                    </div>
                    <button v-else type="button" class="block min-h-11 text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" @click="openManualAdaptation">
                        + Associar adaptação no processo de avaliação
                    </button>

                    <p class="text-xs font-medium text-muted-foreground uppercase">Medidas de suporte à aprendizagem</p>
                    <div v-if="form.support_measures.length" class="space-y-2">
                        <div v-for="(pair, index) in form.support_measures" :key="`${pair.level}-${pair.code}`" class="flex items-center justify-between gap-2 rounded-md bg-muted/30 px-3 py-2 text-sm">
                            <span>{{ activeMeasureLevels.find((level) => level.value === pair.level)?.label }} — {{ activeMeasureLevels.flatMap((level) => level.measures).find((measure) => measure.value === pair.code)?.label }}</span>
                            <button type="button" class="inline-flex min-h-11 shrink-0 items-center text-xs text-muted-foreground hover:text-red-600" @click="removeSupportMeasure(index)">Remover</button>
                        </div>
                    </div>
                    <p v-if="!manualMeasureOpen && !selectedMappingHasMeasure" class="-mt-3 text-xs text-muted-foreground">Nenhuma medida associada.</p>

                    <div v-if="manualMeasureOpen" class="grid gap-3 sm:grid-cols-2">
                        <label class="text-sm sm:col-span-2">
                            <span class="mb-1 block text-xs text-muted-foreground">Medida</span>
                            <select v-model="form.support_measure_code" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="markFramingManual">
                                <option :value="null">Não especificada</option>
                                <optgroup v-for="level in activeMeasureLevels" :key="level.value" :label="level.group_label ?? level.label">
                                    <option v-for="measure in level.measures" :key="measure.value" :value="measure.value">
                                        {{ measure.short_citation ? `${measure.label} — ${measure.short_citation}` : measure.label }}
                                    </option>
                                </optgroup>
                            </select>
                            <p v-if="selectedMeasureLevel" class="mt-1 text-xs text-muted-foreground">{{ selectedMeasureLevel.label }}<span v-if="activeFramework"> · {{ activeFramework.title }}<template v-if="'wording' in activeFramework && activeFramework.wording"> ({{ activeFramework.wording }})</template></span></p>
                            <p v-if="form.errors.support_measure_code" class="mt-1 text-xs text-red-600">{{ form.errors.support_measure_code }}</p>
                        </label>
                        <button type="button" class="min-h-11 self-end rounded-md border border-border px-3 py-2 text-sm sm:col-span-2 sm:justify-self-start" :disabled="!form.support_measure_code" @click="addSupportMeasure">Adicionar medida de suporte</button>
                    </div>
                    <button v-else type="button" class="min-h-11 text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" @click="openManualMeasure">
                        Associar medida de suporte à aprendizagem
                    </button>

                    <button
                        v-if="manualMeasureOpen || manualAdaptationOpen || selectedMapping"
                        type="button"
                        class="block min-h-11 text-xs text-muted-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        @click="removeFraming"
                    >
                        Remover enquadramento
                    </button>
                </div>
            </details>

            <div class="flex items-center justify-end gap-2">
                <button v-if="editingUlid" type="button" class="min-h-11 rounded-md px-3 py-2 text-sm text-muted-foreground hover:underline" :disabled="form.processing" @click="cancelEdit">Cancelar</button>
                <button type="submit" class="min-h-11 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50" :disabled="form.processing || !canSubmit">
                    {{ editingUlid ? 'Guardar alterações' : 'Adicionar intervenção' }}
                </button>
            </div>
        </form>

        <!-- OS FILTROS EM GRELHA, não numa linha só.
             Sete selects lado a lado numa linha flex davam, a 390px, sete
             caixas esmagadas e rótulos partidos. Em grelha, cada um ocupa a
             largura toda no telemóvel e três colunas no ecrã grande (§15). -->
        <section v-if="!anchor" class="space-y-2 rounded-lg border border-border p-3" aria-labelledby="interventions-filters-heading">
            <div class="flex items-center justify-between gap-2">
                <h2 id="interventions-filters-heading" class="text-xs font-semibold tracking-wide text-muted-foreground uppercase">Filtrar</h2>
                <button type="button" class="min-h-11 text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" @click="clearFilters">Limpar filtros</button>
            </div>

            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Aluno</span>
                    <select v-model="filterEnrollmentId" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option v-for="enrollment in enrollments" :key="enrollment.id" :value="enrollment.id">{{ enrollment.name }}</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Tipo</span>
                    <select v-model="filterInterventionType" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <optgroup v-for="group in typeGroups" :key="group.label" :label="group.label">
                            <option v-for="type in group.types" :key="type.value" :value="type.value">{{ type.label }}</option>
                        </optgroup>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Contexto</span>
                    <select v-model="filterContext" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option v-for="context in contexts" :key="context.value" :value="context.value">{{ context.label }}</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Domínio</span>
                    <select v-model="filterDomainId" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option v-for="domain in domains" :key="domain.id" :value="domain.id">{{ domain.name }}</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Período</span>
                    <select v-model="filterPeriodId" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option v-for="period in periods" :key="period.id" :value="period.id">{{ period.label }}</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Estado</span>
                    <select v-model="filterStatus" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option v-for="option in statusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Nível da medida</span>
                    <select v-model="filterSupportMeasureLevel" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option v-for="level in supportMeasureLevels" :key="level.value" :value="level.value">{{ level.label }}</option>
                    </select>
                </label>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Relatórios</span>
                    <select v-model="filterAvailableForReports" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" @change="applyFilters">
                        <option :value="null">Todos</option>
                        <option :value="true">Disponível</option>
                        <option :value="false">Não disponível</option>
                    </select>
                </label>
            </div>

            <!-- «A acompanhar»: as que têm a data de revisão que o professor
                 escolheu já chegada. Nenhuma regra inventa um prazo a partir
                 do tempo decorrido (§37, §80). -->
            <button
                v-if="filterNeedsReview"
                type="button"
                class="inline-flex min-h-11 items-center gap-1.5 rounded-full bg-amber-100 px-3 py-1 text-xs text-amber-900 hover:bg-amber-200 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:bg-amber-950 dark:text-amber-300 dark:hover:bg-amber-900"
                @click="filterNeedsReview = false; applyFilters()"
            >
                <CalendarClock class="size-3.5 shrink-0" aria-hidden="true" />
                A mostrar só as de revisão pendente — <span class="font-medium underline">ver todas</span>
            </button>
        </section>

        <!-- Estado em lote — turma e ano inteiros, nunca só o que o filtro
             mostra. O diálogo de confirmação é do próprio componente. -->
        <BulkStatusActions
            v-if="!anchor && schoolClass && canUpdate && Object.values(bulkStatus).some((entry) => entry.measures > 0)"
            :class-ulid="schoolClass.ulid"
            :preview="bulkStatus"
            :enrollments="enrollments"
            @submitting="submittingFromThisPage = $event"
        />

        <EmptyState
            v-if="interventions.length === 0"
            title="Ainda não existem estratégias ou medidas registadas."
            description="Use o formulário acima para registar a primeira."
        />

        <label v-if="anchor && anchor.subjects.length > 0 && interventions.length > 0" class="flex flex-wrap items-center gap-2 text-sm">
            <span class="text-xs text-muted-foreground">Aplica-se a</span>
            <select v-model="anchoredSubjectFilter" class="min-h-11 rounded-md border border-border bg-background px-2 py-1.5" data-testid="anchored-subject-filter">
                <option :value="null">Todas as disciplinas</option>
                <option v-for="subject in anchor.subjects" :key="subject.id" :value="subject.id">{{ subject.name }}</option>
            </select>
        </label>

        <ul v-if="interventions.length > 0" class="space-y-2">
            <li v-for="intervention in shownInterventions" :id="`medida-${intervention.ulid}`" :key="intervention.ulid" class="space-y-3 rounded-lg border border-border p-3">
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded-full px-2 py-0.5 text-xs" :class="[statusToneClasses(intervention.status), intervention.status === 'cancelled' ? 'line-through' : '']">{{ intervention.status_label }}</span>
                            <Link
                                v-if="intervention.target_enrollment_ulid && schoolClass"
                                :href="`/classes/${schoolClass.ulid}/evolucao/${intervention.target_enrollment_ulid}`"
                                class="inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline"
                            >
                                {{ intervention.target_label }}
                            </Link>
                            <span v-else class="text-sm font-medium">{{ intervention.target_label }}</span>
                            <!-- Só quando há nome. Sem nome, o cartão fica
                                 «Álvaro Simões» e mais nada — que é tudo o que o
                                 registo alguma vez disse (§1, §10). -->
                            <span v-if="intervention.title" class="text-sm">— {{ intervention.title }}</span>
                            <span class="ml-auto text-xs text-muted-foreground tabular-nums">
                                {{ when(intervention.started_on) }}<template v-if="intervention.creator_name"> · Registada por {{ intervention.creator_name }}</template>
                            </span>
                        </div>
                        <!-- A MEDIDA LEGAL: grupo · designação · referência, na redação da data
                             do registo (contributo 3). Separada do que se escreveu para o aluno. -->
                        <div v-if="legalReferencesOf(intervention).length > 0" class="mt-2 space-y-1 rounded-md bg-muted/30 px-2.5 py-2 text-sm" data-testid="legal-references">
                            <MeasureReferenceLine v-for="reference in legalReferencesOf(intervention)" :key="`${reference.kind}-${reference.label}`" :reference="reference" />
                        </div>
                        <p v-if="hasConcretisation(intervention)" class="mt-2 text-xs font-medium tracking-wide text-muted-foreground uppercase" data-testid="concretisation-heading">
                            Concretização para o aluno
                        </p>
                        <!-- PORQUÊ e PARA QUÊ, quando o professor os registou.
                             Uma intervenção antiga não tem nenhum dos dois e não
                             mostra nenhum — nunca «objetivo geral» (§4). -->
                        <p v-if="intervention.motive" class="mt-1 text-sm text-muted-foreground">
                            <span class="text-xs uppercase tracking-wide">Situação:</span>
                            {{ intervention.motive }}
                        </p>
                        <p v-if="intervention.objective" class="text-sm text-muted-foreground">
                            <span class="text-xs uppercase tracking-wide">Objetivo:</span>
                            {{ intervention.objective }}
                        </p>
                        <p v-if="intervention.tracking_indicator" class="text-sm text-muted-foreground">
                            <span class="text-xs uppercase tracking-wide">Indicador:</span>
                            {{ intervention.tracking_indicator }}
                        </p>

                        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                            <!-- Null shows nothing — «não especificada» is not
                                 printed on every older row (§8). -->
                            <span v-if="intervention.purpose_label" class="rounded-full bg-muted px-2 py-0.5">
                                {{ intervention.purpose_label }}
                            </span>
                            <span v-if="intervention.frequency">{{ intervention.frequency }}</span>
                            <span v-if="intervention.domain_label">{{ intervention.domain_label }}</span>
                            <!-- What the TEACHER observed, never derived from a
                                 result that moved (§26). -->
                            <span v-if="intervention.effectiveness_short" class="rounded-full bg-muted px-2 py-0.5">
                                {{ intervention.effectiveness_short }}
                            </span>
                            <!-- Já houve acompanhamentos mas nenhum apreciou: «Não avaliada», nunca um valor negativo. -->
                            <span v-else-if="intervention.followup_count > 0" class="rounded-full bg-muted px-2 py-0.5">Não avaliada</span>
                            <!-- The badge carries an icon and words, never colour
                                 alone (§48, §80). -->
                            <span v-if="intervention.needs_review" class="inline-flex items-center gap-1 rounded-full bg-amber-500/10 px-2 py-0.5 text-amber-800 dark:text-amber-400">
                                <CalendarClock class="size-3.5" />
                                Revisão pendente
                            </span>
                            <span v-else-if="intervention.review_on" class="inline-flex items-center gap-1">
                                <CalendarClock class="size-3.5" />
                                Rever em {{ reviewWhen(intervention.review_on) }}
                            </span>
                            <!-- Fim previsto: uma indicação discreta, nunca um
                                 estado — a medida não fecha sozinha. -->
                            <span v-if="intervention.validity_ended" class="inline-flex items-center gap-1 rounded-full bg-amber-500/10 px-2 py-0.5 text-amber-800 dark:text-amber-400">
                                <CalendarClock class="size-3.5" />
                                Vigência terminada — rever
                            </span>
                            <span v-if="intervention.expected_end_on" class="inline-flex items-center gap-1">Vigência até {{ when(intervention.expected_end_on) }}</span>
                            <span v-if="intervention.legal_framing && legalReferencesOf(intervention).length === 0" class="rounded-full bg-accent px-2 py-0.5 text-accent-foreground">{{ framingLabel(intervention) }}</span>
                            <span v-if="intervention.legal_framework_wording" class="text-muted-foreground" data-testid="legal-wording">{{ intervention.legal_framework_wording }}</span>
                            <span v-for="measure in intervention.support_measures.filter((candidate) => candidate.current_status_label)" :key="measure.ulid" class="text-muted-foreground">{{ measure.code_label }}: {{ measure.current_status_label?.toLowerCase() }} no regime em vigor</span>
                            <span v-if="intervention.created_batch_ulid" class="rounded-full bg-muted px-2 py-0.5">Registada em conjunto</span>
                            <span v-if="intervention.origin_label" class="rounded-full bg-muted px-2 py-0.5">{{ intervention.origin_label }}</span>
                            <span v-if="intervention.available_for_reports" class="inline-flex items-center gap-1"><FileText class="size-3.5 text-emerald-500" /> Disponível para relatórios</span>
                        </div>
                        <p v-if="intervention.description" class="mt-1 text-sm text-muted-foreground">{{ intervention.description }}</p>
                        <CurricularAdaptationBlock v-if="intervention.curricular_adaptation" :adaptation="intervention.curricular_adaptation" class="mt-2 border-l-2 border-border pl-2" />
                        <MeasureGoals v-if="(intervention.goals ?? []).length > 0" :goals="intervention.goals ?? []" class="mt-2" />
                        <!-- Só numa medida ancorada no aluno: onde se aplica, quem a
                             implementa e, se o acompanhamento terminou, que é história. -->
                        <div v-if="intervention.anchor === 'accompaniment'" class="mt-1 space-y-0.5 text-xs text-muted-foreground" data-testid="anchored-details">
                            <p v-if="intervention.class_guidance" class="text-sm text-foreground"><span class="text-xs uppercase tracking-wide text-muted-foreground">Em aula:</span> {{ intervention.class_guidance }}</p>
                            <p v-if="intervention.application_context"><span class="uppercase tracking-wide">Contexto:</span> {{ intervention.application_context }}</p>
                            <p>
                                <span class="uppercase tracking-wide">Disciplinas:</span>
                                {{ intervention.subject_names && intervention.subject_names.length > 0 ? intervention.subject_names.join(', ') : 'todas' }}
                            </p>
                            <p v-if="intervention.responsible_names && intervention.responsible_names.length > 0">
                                <span class="uppercase tracking-wide">Também a implementam:</span> {{ intervention.responsible_names.join(', ') }}
                            </p>
                            <p v-if="!intervention.is_live" class="rounded-md bg-muted/60 px-2 py-1" data-testid="anchored-history">
                                História de um acompanhamento terminado<template v-if="intervention.anchor_professional"> ({{ intervention.anchor_professional }}<template v-if="intervention.anchor_ended_on">, até {{ when(intervention.anchor_ended_on) }}</template>)</template>.
                                Só leitura.
                            </p>
                        </div>
                    </div>
                    <div v-if="mayWrite(intervention)" class="flex shrink-0 items-center gap-1">
                        <button type="button" class="flex min-h-11 min-w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" title="Editar" :aria-label="`Editar intervenção de ${intervention.target_label}`" :disabled="form.processing" @click="edit(intervention)"><Pencil class="size-4" aria-hidden="true" /></button>
                        <button type="button" class="flex min-h-11 min-w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-muted/40 hover:text-red-600 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" title="Remover" :aria-label="`Remover intervenção de ${intervention.target_label}`" @click="remove(intervention)"><Trash2 class="size-4" aria-hidden="true" /></button>
                        <button v-if="intervention.created_batch_ulid" type="button" class="min-h-11 rounded-md px-2 py-1 text-xs text-muted-foreground hover:bg-muted/40 hover:text-red-600 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" @click="removeBatch(intervention)">Remover lote</button>
                    </div>
                </div>

                <div v-if="intervention.can_continue" class="flex flex-wrap gap-2 text-xs">
                    <button type="button" class="min-h-11 rounded-md border border-primary px-2.5 py-1 text-primary hover:bg-primary/5" data-testid="continue-measure" @click="continueMeasure(intervention)">Continuar esta medida</button>
                </div>

                <div v-if="mayWrite(intervention)" class="flex flex-wrap gap-2 text-xs">
                    <template v-if="!intervention.is_closed">
                        <button v-if="intervention.status === 'new'" type="button" class="min-h-11 rounded-md border border-border px-2.5 py-1 hover:bg-muted/40" @click="setStatus(intervention, 'in_progress')">Marcar em curso</button>
                        <button type="button" class="min-h-11 rounded-md border border-emerald-600 px-2.5 py-1 text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950" @click="setStatus(intervention, 'concluded')">Concluir</button>
                        <!-- «Suspender», não «cancelar»: uma intervenção que
                             deixou de ser adequada continua a fazer parte do
                             ano (§45). -->
                        <button v-if="intervention.status !== 'suspended'" type="button" class="min-h-11 rounded-md border border-border px-2.5 py-1 text-muted-foreground hover:bg-muted/40" @click="setStatus(intervention, 'suspended')">Suspender</button>
                    </template>
                    <!-- Reabrir preserva a conclusão anterior no histórico (§44). -->
                    <button v-else type="button" class="min-h-11 rounded-md border border-border px-2.5 py-1 text-muted-foreground hover:bg-muted/40" @click="setStatus(intervention, 'in_progress')">Reabrir</button>
                    <!-- Acrescentar história nunca obriga a editar a intervenção
                         (§42). -->
                    <button v-if="openReview !== intervention.ulid" type="button" class="min-h-11 px-1 text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" :disabled="reviewForm.processing" @click="openReviewFor(intervention)">+ Acompanhamento</button>
                    <!-- Pedidos de colaboração (E14): uma medida pode originar uma necessidade de
                         articulação. Só no modo «acompanhamento», numa medida viva. -->
                    <Link
                        v-if="anchor && !intervention.is_closed"
                        :href="`/colaboracao/alunos/${anchor.student.ulid}/pedidos/novo?medida=${intervention.ulid}`"
                        class="inline-flex min-h-11 items-center px-1 text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        data-testid="request-from-measure"
                        >Pedir colaboração</Link
                    >
                </div>

                <ReadingAnchorBlock v-if="intervention.reading_anchor" :anchor="intervention.reading_anchor" :names="enrollments" />

                <MeasureComparison v-if="intervention.comparison_href" :url="intervention.comparison_href" />

                <MeasureCollaboration
                    v-if="props.measureCollaboration?.[intervention.ulid]"
                    :students="props.measureCollaboration[intervention.ulid].students"
                    :requests="props.measureCollaboration[intervention.ulid].requests"
                    :group="intervention.target_type === 'group'"
                />

                <SinceMeasureStarted v-if="intervention.since_start_href" :url="intervention.since_start_href" />

                <div class="border-t border-border pt-3">
                    <!-- A pequena narrativa temporal: começou, foi acompanhada,
                         foi avaliada. Lida para a frente, do início para o
                         presente (§29, §97). -->
                    <ol v-if="intervention.reviews.length" class="mb-3 space-y-2">
                        <li class="flex gap-3 text-sm">
                            <span class="w-20 shrink-0 text-xs text-muted-foreground tabular-nums">{{ when(intervention.started_on) }}</span>
                            <span class="border-l border-border pl-3 text-muted-foreground">Intervenção iniciada</span>
                        </li>
                        <li v-for="review in [...intervention.reviews].reverse()" :key="review.ulid" class="flex gap-3 text-sm">
                            <span class="w-20 shrink-0 text-xs text-muted-foreground tabular-nums">{{ when(review.reviewed_on) }}</span>
                            <span class="min-w-0 flex-1 border-l border-border pl-3">
                                <span v-if="review.effectiveness_label" class="block text-xs font-medium">
                                    {{ review.effectiveness_label }}<span v-if="review.effectiveness_legacy" class="font-normal text-muted-foreground"> (registo anterior)</span>
                                </span>
                                <span v-else class="block text-xs font-medium">Não avaliada</span>
                                <!-- Cada elemento só aparece quando foi registado: a
                                     ausência é «não avaliada» e nunca se mostra como
                                     um valor negativo. -->
                                <span v-if="review.implementation_label" class="block text-xs text-muted-foreground">Implementação: {{ review.implementation_label }}</span>
                                <span v-if="review.adequacy_label" class="block text-xs text-muted-foreground">Adequação: {{ review.adequacy_label }}</span>
                                <span v-if="review.decision_label" class="block text-xs font-medium">Decisão: {{ review.decision_label }}</span>
                                <span v-if="review.notes" class="mt-0.5 block text-muted-foreground">{{ review.notes }}</span>
                                <!-- A decisão regista-se, não se executa: o estado da
                                     medida muda por ação própria. -->
                                <span
                                    v-if="review === intervention.reviews[0] && review.decision === 'cease' && !intervention.is_closed"
                                    class="mt-0.5 block text-xs text-muted-foreground"
                                >
                                    A decisão não alterou o estado da medida. Se quiser, use «Concluir» ou «Suspender» acima.
                                </span>
                            </span>
                        </li>
                        <li v-if="intervention.concluded_on" class="flex gap-3 text-sm">
                            <span class="w-20 shrink-0 text-xs text-muted-foreground tabular-nums">{{ when(intervention.concluded_on) }}</span>
                            <span class="border-l border-border pl-3 text-muted-foreground">Concluída</span>
                        </li>
                    </ol>

                    <p v-else-if="openReview !== intervention.ulid" class="mb-2 text-xs text-muted-foreground">
                        Ainda não existem registos de acompanhamento.
                    </p>

                    <!-- Uma coluna em telemóvel, lado a lado a partir de sm:
                         estes campos são preenchidos de pé, num corredor (§76). -->
                    <div v-if="openReview === intervention.ulid" class="space-y-2">
                        <ReviewContext
                            v-if="intervention.review_context_href"
                            :url="intervention.review_context_href"
                            :reviews="intervention.reviews"
                            :frequency="intervention.frequency"
                            :indicator="intervention.tracking_indicator"
                        />

                        <div class="grid gap-2 sm:grid-cols-2">
                            <label class="text-sm">
                                <span class="mb-1 block text-xs text-muted-foreground">Data da observação</span>
                                <input v-model="reviewForm.reviewed_on" type="date" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5" />
                            </label>
                            <label class="text-sm">
                                <span class="mb-1 block text-xs text-muted-foreground">O que observou</span>
                                <select v-model="reviewForm.effectiveness" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                                    <option :value="null">Ainda não avaliado</option>
                                    <option v-for="option in effectivenessOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                                </select>
                            </label>
                        </div>
                        <textarea
                            v-model="reviewForm.notes"
                            rows="2"
                            maxlength="2000"
                            class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                            :placeholder="decisionNeedsGrounds ? 'Fundamento da decisão (obrigatório).' : 'Ex.: passou a utilizar o guião de planificação de forma mais autónoma.'"
                            :aria-invalid="reviewForm.errors.notes ? 'true' : undefined"
                        ></textarea>
                        <p v-if="reviewForm.errors.notes" class="text-xs text-red-600">{{ reviewForm.errors.notes }}</p>

                        <button
                            type="button"
                            class="flex min-h-11 w-full items-center justify-between rounded-md border border-border px-3 text-left text-sm text-muted-foreground hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            :aria-expanded="reviewExtrasVisible"
                            :aria-controls="`review-extras-${intervention.ulid}`"
                            @click="reviewExtrasOpen = !reviewExtrasVisible"
                        >
                            <span>Implementação, adequação e decisão <span class="text-xs">(opcional)</span></span>
                            <span aria-hidden="true">{{ reviewExtrasVisible ? '−' : '+' }}</span>
                        </button>
                        <div v-if="reviewExtrasVisible" :id="`review-extras-${intervention.ulid}`" class="grid gap-2 sm:grid-cols-3">
                            <label class="text-sm">
                                <span class="mb-1 block text-xs text-muted-foreground">A medida está a ser feita como previsto?</span>
                                <select v-model="reviewForm.implementation" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                                    <option :value="null">Não avaliada</option>
                                    <option v-for="option in implementationOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                                </select>
                                <span v-if="reviewForm.errors.implementation" class="text-xs text-red-600">{{ reviewForm.errors.implementation }}</span>
                            </label>
                            <label class="text-sm">
                                <span class="mb-1 block text-xs text-muted-foreground">Continua adequada ao aluno?</span>
                                <select v-model="reviewForm.adequacy" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                                    <option :value="null">Não avaliada</option>
                                    <option v-for="option in adequacyOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                                </select>
                                <span v-if="reviewForm.errors.adequacy" class="text-xs text-red-600">{{ reviewForm.errors.adequacy }}</span>
                            </label>
                            <label class="text-sm">
                                <span class="mb-1 block text-xs text-muted-foreground">Decisão (fundamentada na nota)</span>
                                <select v-model="reviewForm.decision" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5">
                                    <option :value="null">Sem decisão registada</option>
                                    <option v-for="option in decisionOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                                </select>
                                <span v-if="reviewForm.errors.decision" class="text-xs text-red-600">{{ reviewForm.errors.decision }}</span>
                            </label>
                        </div>
                        <label class="block text-sm">
                            <span class="mb-1 block text-xs text-muted-foreground">Rever novamente em (opcional)</span>
                            <input v-model="reviewForm.review_on" type="date" class="min-h-11 w-full rounded-md border border-border bg-background px-2 py-1.5 sm:w-56" />
                        </label>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="min-h-11 rounded-md bg-primary px-3 py-1.5 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50" :disabled="reviewForm.processing" @click="submitReview(intervention)">Guardar acompanhamento</button>
                            <button type="button" class="min-h-11 rounded-md px-3 py-1.5 text-sm text-muted-foreground hover:underline" @click="openReview = null">Cancelar</button>
                        </div>
                    </div>
                </div>
            </li>
        </ul>

        <!-- «Medidas do acompanhamento do aluno» (E13, incremento F): as medidas que
             quem acompanha um aluno da turma registou e que se aplicam a esta turma.
             Só leitura e à parte: não entram nos filtros, no resumo nem no lote. -->
        <AccompanimentMeasuresGroup v-if="!anchor && (accompanimentMeasures?.length ?? 0) > 0" :measures="accompanimentMeasures ?? []" />

        <!-- Mapa de adaptações ao processo de avaliação: aluno → adaptações, de todas as
             origens (as da turma e as do acompanhamento), como o aviso nos elementos. -->
        <section v-if="!anchor && (assessmentAdaptationsMap?.length ?? 0) > 0" class="space-y-2 rounded-lg border border-border p-3" data-testid="assessment-adaptations-map">
            <h2 class="text-sm font-semibold">Adaptações ao processo de avaliação</h2>
            <ul class="divide-y divide-border text-sm">
                <li v-for="(row, index) in assessmentAdaptationsMap" :key="index" class="grid gap-1 py-2 sm:grid-cols-[minmax(0,12rem)_1fr]">
                    <span class="font-medium"><span v-if="row.number !== null" class="tabular-nums">{{ row.number }}. </span>{{ row.name }}</span>
                    <span>{{ row.adaptations.join('; ') }}</span>
                </li>
            </ul>
        </section>

        <!-- Saída, não submissão: o registo já tem o seu próprio botão
             («Registar» dentro do formulário) e cada medida grava por ação
             própria (estado, acompanhamento). «Concluir» aqui é só o gesto de
             «terminei este ecrã» — o mesmo padrão de
             resources/js/pages/classes/Characterisation.vue. O destino de
             ambos vem do servidor (`backTo`), nunca de `history.back()`, e o
             guarda de alterações por submeter, acima, intercepta a saída se o
             formulário tiver algo a meio. -->
        <div class="flex flex-col-reverse justify-between gap-2 border-t border-border pt-4 sm:flex-row">
            <Button as-child variant="outline" size="sm" class="min-h-11 w-full sm:w-auto">
                <Link :href="backTo.href">{{ backTo.label }}</Link>
            </Button>
            <Button as-child size="sm" class="min-h-11 w-full sm:w-auto">
                <Link :href="backTo.href">Concluir</Link>
            </Button>
        </div>
    </div>
</template>
