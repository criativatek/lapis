<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { CheckCircle2, ChevronDown, CircleAlert, Info, Redo2, Save, Undo2, WifiOff } from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import AdaptationMarker from '@/components/instruments/AdaptationMarker.vue';
import ContentBulkDialog from '@/components/instruments/ContentBulkDialog.vue';
import type { BulkQuestion } from '@/components/instruments/ContentBulkDialog.vue';
import CriterionNote from '@/components/instruments/CriterionNote.vue';
import DeleteInstrumentButton from '@/components/instruments/DeleteInstrumentButton.vue';
import DomainAssignmentCallout from '@/components/instruments/DomainAssignmentCallout.vue';
import type { DomainAssignment } from '@/components/instruments/DomainAssignmentCallout.vue';
import LearningPickerDialog from '@/components/instruments/LearningPickerDialog.vue';
import ShareInstrumentDialog from '@/components/instruments/ShareInstrumentDialog.vue';
import type { InstrumentSharing } from '@/components/instruments/ShareInstrumentDialog.vue';
import type { AccountSharing } from '@/components/instruments/ShareWithAccountForm.vue';
import StudentCommentButton from '@/components/instruments/StudentCommentButton.vue';
import AssessmentAdaptationsNotice from '@/components/interventions/AssessmentAdaptationsNotice.vue';
import StudentAvatar from '@/components/StudentAvatar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { computeStructuralFingerprint, useGridDraft } from '@/composables/useGridDraft';
import type { CellSnapshot, DraftCell } from '@/composables/useGridDraft';
import { isTextEditingTarget, undoShortcutFor, useUndoHistory } from '@/composables/useUndoHistory';
import type { UndoChange } from '@/composables/useUndoHistory';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import { markersKey, readMarkersHidden, writeMarkersHidden } from '@/lib/assessmentAdaptations';
import type { AssessmentAdaptations, MarkerAdaptation } from '@/lib/assessmentAdaptations';
import { awardedAppliedText, BONUS_STATE_TEXT, formatBonus } from '@/lib/bonusDisplay';
import { describeGlobalWeights, globalWeights } from '@/lib/globalWeights';
import { denominatorNote, exactPercentFor, scaleBandFor } from '@/lib/instrumentQualitativeRating';
import type { PointsFigure } from '@/lib/instrumentQualitativeRating';
import { saveItemLearnings } from '@/lib/learnings';
import type { GridLearnings, ItemLearningLink } from '@/lib/learnings';
import { notApplicableDetail, notApplicableLabel, notApplicableTitle } from '@/lib/notApplicable';
import type { FullAbsenceState } from '@/lib/participation';
import { withFullAbsence } from '@/lib/participation';
import { onPopstateFirst } from '@/lib/popstateGate';
import { qualitativeToneClasses, qualitativeToneFor } from '@/lib/qualitativeTone';
import { REOPEN_CORRECTION_DESCRIPTION } from '@/lib/reopenCorrection';
import { truncatePercent } from '@/lib/results';
import { meanOf, resultTone, resultToneClasses, resultToneTitle } from '@/lib/resultTone';
import type { ResultTone } from '@/lib/resultTone';
import { formatScoreInput, parseScore } from '@/lib/scoreInput';
import { statusToneClasses } from '@/lib/statusTone';
import { useUnsavedCheck } from '@/lib/unsavedWork';
import { show as itemNoteShow } from '@/routes/instruments/items/note';
import type { Cell as OfficialCell } from '@/types/resultsAnalysis';
import InstrumentTabs from './InstrumentTabs.vue';

// Preserves where the teacher came from without a general-purpose breadcrumb:
// arriving from assessments/Show.vue (via ?from=assessments) returns there;
// every other entry point (Elementos de Avaliação, the class page) keeps today's
// unchanged "voltar à turma".
const cameFromAssessments = new URLSearchParams(window.location.search).get('from') === 'assessments';

// O mesmo mecanismo, para o Calendário: quem chegou aqui de uma célula do mês
// volta ao MÊS de onde partiu, e não ao mês de hoje. O «month» vem no endereço
// e vai só para /calendar — nunca para um destino arbitrário — e a rota volta a
// validá-lo no servidor (CalendarMonthRequest), pelo que este teste de formato é
// apenas uma sanidade: evita construir um link visivelmente inválido.
const calendarParams = new URLSearchParams(window.location.search);
const calendarMonth = calendarParams.get('month');
const cameFromCalendar =
    calendarParams.get('from') === 'calendar' && calendarMonth !== null && /^\d{4}-\d{2}$/.test(calendarMonth);

type Item = {
    id: number;
    /** Posição do grupo (secção do teste) em `groups`. */
    group_index?: number;
    code: string;
    label: string | null;
    /** O servidor envia sempre os dois; opcionais só para não obrigar os fixtures antigos dos testes. */
    ulid?: string;
    /** Se a pergunta tem comentário (instrument_items.criterion_note); o texto lê-se ao abrir. */
    has_criterion_note?: boolean;
    points_possible: number;
    is_bonus: boolean;
    domains: { domain_id: number; name: string; percent: number; context_note?: string | null }[];
};

type Student = {
    enrollment_id: number;
    enrollment_ulid?: string;
    /** Comentário privado do professor sobre este aluno neste elemento. */
    comment?: { exists: true; lock_version: number } | null;
    name: string;
    photo_url: string | null;
    class_number: number | null;
    /** As adaptações à avaliação à data do elemento; ausente para quem não tem. */
    adaptations?: MarkerAdaptation[];
    enrolled_on: string;
    is_late_entry: boolean;
    joined_after_instrument: boolean;
    /**
     * E09: false para quem já não frequenta a turma quando não está provado que ESTE elemento foi aplicado
     * antes da saída e não há autorização excecional (Enrollment::scoreRefusalFor).
     */
    accepts_scores?: boolean;
    /** Qual dos casos se aplica, em linguagem do professor; null quando a linha aceita notas. */
    score_lock_reason?: string | null;
    status_label?: string | null;
    /** DD/MM/AAAA: a data de saída de quem já não frequenta, para o selo «Saiu a …». */
    left_on_label?: string | null;
};

type Score = {
    enrollment_id: number;
    instrument_item_id: number;
    result_state: string;
    points_earned: number | null;
    state_reason: string | null;
    lock_version: number;
};

type ScoreVersion = { enrollment_id: number; instrument_item_id: number; lock_version: number };
type StaleScore = Score;
type ScoreSaveResult = { written: number; versions: ScoreVersion[]; stale: StaleScore[] };

type StateOption = { value: string; label: string; carries_value: boolean; resolves: boolean };

// `can_edit` sem valor por omissão: uma prop booleana ausente seria `false` e deixaria a grelha só de
// leitura; ausente quer dizer «o servidor não disse», e aí nada se esconde (a recusa é do servidor).
/** O bónus de um aluno no elemento (motor v1.2), tal como o servidor o resume (App\\Services\\Assessment\\BonusSummary). */
type GridBonus = {
    awarded: string;
    applied: string;
    adjustment: string;
    deductions: string;
    items: Array<{ item: string; awarded: string }>;
    states: string[];
    floored_at_zero: boolean;
    without_domain: string[];
};

const props = withDefaults(defineProps<{
    /** Por inscrição: os pontos que contam e o denominador efetivo, no total e por grupo (posição). */
    points?: Record<string, PointsFigure & { groups: Record<string, PointsFigure> }>;
    instrument: {
        ulid: string;
        title: string;
        applied_on: string;
        status_label: string;
        // Correction workflow: whether it is closed, whether it may be closed,
        // and how many students still lack a decision if it may not.
        is_completed: boolean;
        can_complete: boolean;
        pending_count: number;
        applicable_count: number;
        completed_count: number;
        completed_at: string | null;
        pending_students: string[];
        /**
         * Estado da conclusão calculado pelo servidor (InstrumentCompleteness::completion): `blocked` — há
         * questões obrigatórias por decidir; `bonus_only` — só faltam células de bónus, e «Concluir correção»
         * abre a confirmação; `ready` — completo. Opcional para páginas que ainda não o enviam.
         */
        completion?: {
            state: 'blocked' | 'bonus_only' | 'ready';
            mandatory_pending_students: number;
            bonus_pending_students: number;
            bonus_pending_cells: number;
            bonus_pending: { item_ulid: string; code: string; label: string | null; students: number; cells: number }[];
            bonus_fingerprint: string | null;
        };
        status: string;
        cancellation_reason: string | null;
        total_points: number | null;
        class_label: string;
        class_ulid: string;
        period: string;
    };
    /** Pode o utilizador editar a grelha (comentários das perguntas). */
    can_edit?: boolean;
    /** O elemento não tem resultados registados e o utilizador pode editar a turma: pode eliminar-se. */
    can_delete?: boolean;
    // «Partilhar com um colega» (só a estrutura): ausentes quando a ação não se oferece. A lista
    // (`sharing`) só chega quando o diálogo a pede.
    sharingSummary?: { count: number } | null;
    sharing?: InstrumentSharing | null;
    // «Com outro utilizador do Lapispro»: só com a funcionalidade ligada e `collaboration_initiate`.
    accountSharingSummary?: { count: number } | null;
    accountSharing?: AccountSharing | null;
    /** E09: quem levanta o bloqueio de um antigo aluno e em que página (só apresentação). */
    enrollmentExceptions?: { can_grant: boolean; granted_by_owner: boolean; url: string };
    /** Perguntas ainda sem domínio e o passo que o resolve (ver DomainAssignmentCallout). */
    domainAssignment?: DomainAssignment;
    /** Adaptações à avaliação dos alunos da turma (derivadas das medidas abertas); ausente quando não há. */
    assessmentAdaptations?: AssessmentAdaptations;
    /** As secções do teste; só se desenham quando há mais do que uma (um teste simples não mostra estrutura). */
    groups?: { ulid: string; label: string | null }[];
    /** Conteúdos já usados nesta turma (máx. 50, recentes primeiro): só texto, para sugerir ao professor. */
    contentSuggestions?: string[];
    /** As aprendizagens de cada questão (biblioteca pessoal); ausente quando a funcionalidade está desligada. */
    learnings?: GridLearnings;
    items: Item[];
    students: Student[];
    scores: Score[];
    states: StateOption[];
    scaleBands: { label: string; band_min: string; band_max: string; sequence: number; is_negative: boolean }[];
    official: {
        status: 'official' | 'provisional';
        label: string;
        threshold: string | null;
        domains: Array<{ key: string; id: number; name: string; weight_percent?: string | null }>;
        students: Record<string, { status: string; status_label: string; full_absence?: FullAbsenceState; global: OfficialCell; weighted: OfficialCell; weighted_status?: string; weighted_status_label?: string; domains: Record<string, OfficialCell | null>; bonus?: GridBonus }>;
    };
}>(), { can_edit: undefined, contentSuggestions: () => [] });

/**
 * A data da avaliação como se escreve em Portugal — «13/09/2026», e não o
 * «2026-09-13» com que o servidor a transporta.
 *
 * O par `${data}T00:00:00Z` + `timeZone: 'UTC'` é o mesmo idioma que o
 * Calendário já usa para ler uma data «Y-m-d» sem a deixar escorregar um dia
 * para trás no fuso.
 */
const appliedOnDateFormatter = new Intl.DateTimeFormat('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    timeZone: 'UTC',
});

const appliedOnLabel = computed(() =>
    appliedOnDateFormatter.format(new Date(`${props.instrument.applied_on}T00:00:00Z`)),
);

type Cell = { state: string; points: number | null; reason: string | null; lock_version: number };

const cellKey = (enrollmentId: number, itemId: number) => `${enrollmentId}:${itemId}`;

// Cells the teacher has touched, keyed so only these get sent on save. Untouched
// cells are never transmitted, so two teachers marking different columns of the
// same class do not overwrite one another.
const dirty = reactive(new Set<string>());

const cells = reactive<Record<string, Cell>>({});

// O texto da célula que está a ser escrita. Fica fora de `cells` para não se perderem dígitos
// («3,» ainda não é um número) nem se trocar o separador a meio da escrita.
const editing = ref<{ key: string; raw: string } | null>(null);

// Células cujo texto não é um número: nunca entram em `cells`, nem contam como alteração.
const invalidRaw = reactive<Record<string, string>>({});

// O que a célula tinha quando ganhou o foco: é para AÍ que o Esc volta — cancelar uma edição é
// desfazer tudo o que se escreveu desde que se entrou na célula, não só o último carácter
// inválido (escrever «3,5» e depois «,1» e carregar Esc não pode deixar 3,5).
const editingOrigin = ref<{ key: string; state: string; points: number | null } | null>(null);

// O que se sabe estar gravado no servidor, célula a célula (o que veio ao abrir, atualizado a cada
// gravação): para uma célula reposta deixar de contar como alteração por guardar, e para o rascunho
// local saber sobre que valor foi escrito.
const serverByKey = reactive(new Map<string, CellSnapshot>(props.scores.map((score) => [
    cellKey(score.enrollment_id, score.instrument_item_id),
    { state: score.result_state, points: score.points_earned, reason: score.state_reason },
])));

const serverValue = (key: string): CellSnapshot => serverByKey.get(key) ?? { state: 'pending', points: null, reason: null };

/** Marcador escrito pelo servidor numa célula de bónus concluída sem bónus atribuído. */
const BONUS_NOT_AWARDED = 'lapis:bonus_not_awarded';

const sameValue = (first: CellSnapshot, second: CellSnapshot): boolean =>
    first.state === second.state && first.points === second.points && first.reason === second.reason;

for (const score of props.scores) {
    cells[cellKey(score.enrollment_id, score.instrument_item_id)] = {
        state: score.result_state,
        points: score.points_earned,
        reason: score.state_reason,
        lock_version: score.lock_version,
    };
}

const page = usePage();
const organizationUlid = page.props.auth.organization?.ulid ?? '';

// O marcador das adaptações junto ao nome pode esconder-se (quem corrige com o ecrã à vista de
// outros). Preferência de apresentação, por pessoa e neste browser; não toca em mais nada.
const adaptationMarkersKey = markersKey(page.props.auth.user.id);
const adaptationMarkersHidden = ref(readMarkersHidden(adaptationMarkersKey));
const hasAdaptationMarkers = computed(() => props.students.some((student) => (student.adaptations?.length ?? 0) > 0));

function setAdaptationMarkers(visible: boolean): void {
    adaptationMarkersHidden.value = !visible;
    writeMarkersHidden(adaptationMarkersKey, !visible);
}

const currentFingerprint = computeStructuralFingerprint(props.items);
const gridDraft = useGridDraft(
    {
        organizationUlid,
        userId: page.props.auth.user.id,
        instrumentUlid: props.instrument.ulid,
    },
    currentFingerprint,
);

type AvailableDraft = NonNullable<ReturnType<typeof gridDraft.readDraft>>;

const recoverableDraft = ref<AvailableDraft | null>(null);
const incompatibleDraftExists = ref(false);
const draftStructureChanged = ref(false);
const expiredDraftCount = ref(0);
const isOnline = ref(navigator.onLine);
const otherEditingTabs = reactive(new Set<string>());

function dirtyDraftCells(): Record<string, DraftCell> {
    return Object.fromEntries(
        [...dirty]
            .filter((key) => cells[key] !== undefined)
            .map((key) => {
                const current = cells[key];

                return [key, { state: current.state, points: current.points, reason: current.reason, base: serverValue(key) }];
            }),
    );
}

function writeCurrentDraft(): void {
    // O que ainda espera por uma decisão do professor não sai do rascunho só porque se escreveu
    // noutra célula.
    const draftCells = { ...recoverableDraft.value?.cells, ...dirtyDraftCells() };

    if (Object.keys(draftCells).length === 0) {
        gridDraft.clearDraft();

        return;
    }

    gridDraft.writeDraft(
        draftCells,
        draftStructureChanged.value ? recoverableDraft.value?.structuralFingerprint : undefined,
    );
}

function draftKeyBelongsToCurrentGrid(key: string): boolean {
    const [enrollmentId, itemId] = key.split(':').map(Number);

    return props.students.some((student) => student.enrollment_id === enrollmentId)
        && props.items.some((item) => item.id === itemId);
}

/**
 * Cada célula do rascunho face ao que está agora na grelha:
 *  - `same`: já é o que se vê; não há nada a recuperar;
 *  - `safe`: o servidor continua como estava quando se escreveu: recupera-se;
 *  - `differs`: o gravado (ou o que se escreveu entretanto) é outro, ou o rascunho é do formato
 *    anterior e não diz sobre que valor foi escrito: só o professor decide.
 */
function compareDraftCell(key: string, draftCell: DraftCell): 'same' | 'safe' | 'differs' {
    const typed = dirty.has(key) ? cells[key] : undefined;
    const server = serverValue(key);

    if (sameValue(draftCell, typed ?? server)) {
        return 'same';
    }

    // Sem base não se distingue uma célula que nunca teve nota de uma nota entretanto apagada.
    const serverUnchanged = draftCell.base !== undefined && sameValue(draftCell.base, server);

    return !typed && serverUnchanged ? 'safe' : 'differs';
}

const draftComparison = computed(() =>
    Object.entries(recoverableDraft.value?.cells ?? {})
        .filter(([key]) => draftKeyBelongsToCurrentGrid(key))
        .map(([key, draftCell]) => ({ key, draftCell, result: compareDraftCell(key, draftCell) })),
);

const safeDraftCount = computed(() => draftComparison.value.filter((entry) => entry.result === 'safe').length);

const differingDraftCells = computed(() =>
    draftComparison.value
        .filter((entry) => entry.result === 'differs')
        .map(({ key, draftCell }) => {
            const [enrollmentId, itemId] = key.split(':').map(Number);
            const student = props.students.find((entry) => entry.enrollment_id === enrollmentId);
            const item = props.items.find((entry) => entry.id === itemId);
            const typed = dirty.has(key) ? cells[key] : undefined;
            const shown = typed ?? serverValue(key);

            // Se os valores se leem iguais, a diferença está no motivo: tem de se ver.
            const describe = (value: CellSnapshot): string => {
                const text = describeValue(value.state, value.points);

                if (describeValue(draftCell.state, draftCell.points) !== describeValue(shown.state, shown.points)) {
                    return text;
                }

                if (value.reason === BONUS_NOT_AWARDED) {
                    return `${text} (sem bónus atribuído)`;
                }

                return `${text} (${value.reason ? `motivo: ${value.reason}` : 'sem motivo'})`;
            };

            return {
                key,
                name: `${student?.name ?? 'Aluno'} (${item?.code ?? ''})`,
                draft: describe(draftCell),
                shown: `${typed ? 'no ecrã' : 'gravado'}: ${describe(shown)}`,
            };
        }),
);

// Poucas diferenças veem-se logo; muitas ficam recolhidas até o professor as pedir.
const draftDifferencesToggle = ref<boolean | null>(null);
const showDraftDifferences = computed(() => draftDifferencesToggle.value ?? differingDraftCells.value.length <= 5);

function applyDraftCell(key: string, draftCell: DraftCell): void {
    const [enrollmentId, itemId] = key.split(':').map(Number);
    const current = cell(enrollmentId, itemId);

    cells[key] = { state: draftCell.state, points: draftCell.points, reason: draftCell.reason, lock_version: current.lock_version };
    delete invalidRaw[key];
    dirty.add(key);
    gridDraft.renewCell(key);
}

/** Tira do rascunho por decidir as células resolvidas; sem nada por decidir, o aviso fecha. */
function forgetDraftCells(keys: string[]): void {
    const draft = recoverableDraft.value;

    if (draft === null) {
        return;
    }

    for (const key of keys) {
        delete draft.cells[key];
    }

    if (!Object.keys(draft.cells).some(draftKeyBelongsToCurrentGrid)) {
        recoverableDraft.value = null;
        draftStructureChanged.value = false;
    }
}

/** Aplica só o que é seguro; o que difere fica à espera de escolha. */
function recoverDraft(): void {
    const resolved = draftComparison.value.filter((entry) => entry.result !== 'differs');

    for (const entry of resolved) {
        if (entry.result === 'safe') {
            applyDraftCell(entry.key, entry.draftCell);
        }
    }

    const gone = Object.keys(recoverableDraft.value?.cells ?? {}).filter((key) => !draftKeyBelongsToCurrentGrid(key));

    forgetDraftCells([...resolved.map((entry) => entry.key), ...gone]);
    draftDifferencesToggle.value = true;
    writeCurrentDraft();
}

function useDraftValue(key: string): void {
    const draftCell = recoverableDraft.value?.cells[key];

    if (draftCell) {
        applyDraftCell(key, draftCell);
        forgetDraftCells([key]);
        writeCurrentDraft();
    }
}

function keepCurrentValue(key: string): void {
    forgetDraftCells([key]);
    writeCurrentDraft();
}

function keepAllCurrentValues(): void {
    forgetDraftCells(differingDraftCells.value.map((difference) => difference.key));
    writeCurrentDraft();
}

function discardDraft(): void {
    gridDraft.clearDraft();
    recoverableDraft.value = null;
    incompatibleDraftExists.value = false;
    draftStructureChanged.value = false;

    // O que se escreveu depois de abrir continua protegido.
    if (dirty.size > 0) {
        writeCurrentDraft();
    }
}

const ignoredDraftCount = computed(
    () => Object.keys(recoverableDraft.value?.cells ?? {}).filter((key) => !draftKeyBelongsToCurrentGrid(key)).length,
);

const recoverableDraftCount = computed(() => Object.keys(recoverableDraft.value?.cells ?? {}).length);
// Cada célula tem a sua data: mostra-se a de quando foi escrita, não a da última gravação do rascunho.
const recoverableDraftDate = computed(() => {
    const times = Object.values(recoverableDraft.value?.cells ?? {})
        .map((entry) => Date.parse(entry.savedAt ?? recoverableDraft.value!.savedAt))
        .filter((time) => !Number.isNaN(time));

    if (times.length === 0) {
        return '';
    }

    const format = new Intl.DateTimeFormat('pt-PT', {
        dateStyle: 'short',
        timeStyle: 'short',
    });
    const oldest = format.format(new Date(Math.min(...times)));
    const newest = format.format(new Date(Math.max(...times)));

    return oldest === newest ? newest : `${oldest} a ${newest}`;
});

type EditingChannelMessage = { type: 'editing' | 'closing'; tabId: string };

let editingChannel: BroadcastChannel | null = null;
let tabId = '';

function announceEditing(): void {
    editingChannel?.postMessage({ type: 'editing', tabId } satisfies EditingChannelMessage);
}

function handleChannelMessage(event: MessageEvent<EditingChannelMessage>): void {
    const message = event.data;

    if (!message || message.tabId === tabId) {
        return;
    }

    if (message.type === 'closing') {
        otherEditingTabs.delete(message.tabId);

        return;
    }

    if (message.type === 'editing' && !otherEditingTabs.has(message.tabId)) {
        otherEditingTabs.add(message.tabId);
        announceEditing();
    }
}

// A grelha vive num painel com altura máxima que rola nos dois eixos (como a pauta e a sinopse):
// é o que permite ao cabeçalho (grupos, n.º das perguntas, cotações) ficar `sticky` no topo
// enquanto se desce pelos alunos — um `sticky` só prende dentro do contentor que rola, e um
// contentor só com scroll horizontal nunca o prenderia.
//
// Barra de deslocação horizontal colada ao fundo da janela. A tabela é larga e o fundo do painel
// (onde está a barra nativa) pode estar abaixo do ecrã. Enquanto assim for, a barra colada
// substitui-a e as duas são mantidas em sincronia; quando o fundo do painel entra no ecrã a barra
// nativa chega e a colada esconde-se (nunca há duas). O toque continua a deslocar o painel de
// forma nativa.
const scrollContainer = ref<HTMLElement | null>(null);
const scrollTable = ref<HTMLElement | null>(null);
const scrollBar = ref<HTMLElement | null>(null);
const scrollBarWidth = ref(0);
const hasHorizontalOverflow = ref(false);
let layoutObserver: ResizeObserver | null = null;

// A barra é `position: fixed`, não `sticky`: o <main> da aplicação tem `overflow-y: auto`, e um
// antepassado com overflow passa a ser a referência do sticky — a barra ficava presa ao fundo do
// <main> (lá em baixo, fora do ecrã) em vez do fundo da janela. Fixa ao fundo da janela, alinhada
// com a grelha (left/width medidos) e só visível enquanto a tabela estiver no ecrã.
const barStyle = ref<Record<string, string>>({});
const barInView = ref(true);

function measureHorizontalOverflow(): void {
    const container = scrollContainer.value;
    const table = scrollTable.value;

    if (container === null || table === null) {
        hasHorizontalOverflow.value = false;

        return;
    }

    scrollBarWidth.value = table.scrollWidth;
    hasHorizontalOverflow.value = table.scrollWidth > container.clientWidth;

    const rect = container.getBoundingClientRect();
    barStyle.value = { left: `${rect.left}px`, width: `${rect.width}px` };
    // A barra colada só faz falta enquanto o painel está no ecrã mas o seu fundo (a barra nativa)
    // ainda não. Sem layout (jsdom) o retângulo é todo zeros: considera-se nesse estado.
    barInView.value = rect.height === 0 || (rect.top < window.innerHeight && rect.bottom > window.innerHeight);
}

const barVisible = computed(() => hasHorizontalOverflow.value && barInView.value);

// Sem flag: atribuir um scrollLeft igual ao atual não dispara `scroll`, por isso a comparação
// corta o ciclo contêiner -> barra -> contêiner.
function syncScroll(from: 'container' | 'bar'): void {
    const container = scrollContainer.value;
    const bar = scrollBar.value;

    if (container === null || bar === null) {
        return;
    }

    if (from === 'bar' && container.scrollLeft !== bar.scrollLeft) {
        container.scrollLeft = bar.scrollLeft;
    } else if (from === 'container' && bar.scrollLeft !== container.scrollLeft) {
        bar.scrollLeft = container.scrollLeft;
    }
}

onMounted(() => {
    measureHorizontalOverflow();
    // Em captura: quem rola a página é o <main> (overflow), não a janela, e um `scroll` de um
    // elemento não borbulha — sem captura a barra colada nunca saberia que o painel se moveu.
    window.addEventListener('scroll', measureHorizontalOverflow, { passive: true, capture: true });
    window.addEventListener('resize', measureHorizontalOverflow, { passive: true });

    if (typeof ResizeObserver !== 'undefined') {
        layoutObserver = new ResizeObserver(measureHorizontalOverflow);

        if (scrollTable.value !== null) {
            layoutObserver.observe(scrollTable.value);
        }

        if (scrollContainer.value !== null) {
            layoutObserver.observe(scrollContainer.value);
        }
    }

    const draft = gridDraft.readDraft();

    expiredDraftCount.value = gridDraft.expiredCount();

    if (draft !== null && Object.keys(draft.cells).length > 0) {
        if (gridDraft.isCompatible()) {
            recoverableDraft.value = draft;
        } else if (!isReadOnly.value && Object.keys(draft.cells).some(draftKeyBelongsToCurrentGrid)) {
            recoverableDraft.value = draft;
            draftStructureChanged.value = true;
        } else {
            incompatibleDraftExists.value = true;
        }
    }

    // O que o rascunho tem igual ao gravado já lá está: não se pede ao professor que o recupere.
    if (recoverableDraft.value !== null) {
        const saved = draftComparison.value.filter((entry) => entry.result === 'same').map((entry) => entry.key);

        if (saved.length > 0) {
            forgetDraftCells(saved);

            if (recoverableDraft.value === null) {
                gridDraft.clearDraft();
            }
        }
    }

    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);
    window.addEventListener('beforeunload', flushBeforeUnload);
    stopLeaveGuard = router.on('before', flushBeforeLeaving);
    stopHistoryGate = onPopstateFirst(flushBeforeHistoryStep);
    browserNavigation()?.addEventListener('currententrychange', rememberHistoryIndex);
    // Depois de o Inertia repor o deslocamento da página (fá-lo a seguir à montagem): só assim
    // se sabe o que está mesmo à vista.
    firstFocusTimer = setTimeout(focusFirstScoreCell, 0);

    if ('BroadcastChannel' in window) {
        tabId = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random()}`;
        editingChannel = new BroadcastChannel(`lapis:grid-editing:${organizationUlid}:${props.instrument.ulid}`);
        editingChannel.addEventListener('message', handleChannelMessage);
        announceEditing();
    }
});

function handleOnline(): void {
    isOnline.value = true;

    // A ligação voltou: o que ficou protegido só neste dispositivo vai para o servidor.
    if (dirty.size > 0) {
        scheduleAutosave();
    }
}

function handleOffline(): void {
    isOnline.value = false;
}

onBeforeUnmount(() => {
    if (autosaveTimer !== null) {
        clearTimeout(autosaveTimer);
        autosaveTimer = null;
    }

    layoutObserver?.disconnect();
    window.removeEventListener('scroll', measureHorizontalOverflow, { capture: true });
    window.removeEventListener('resize', measureHorizontalOverflow);
    window.removeEventListener('online', handleOnline);
    window.removeEventListener('offline', handleOffline);
    window.removeEventListener('beforeunload', flushBeforeUnload);
    stopLeaveGuard?.();
    stopLeaveGuard = null;
    stopHistoryGate?.();
    stopHistoryGate = null;
    browserNavigation()?.removeEventListener('currententrychange', rememberHistoryIndex);

    if (historyRestoreFallback !== null) {
        clearTimeout(historyRestoreFallback);
        historyRestoreFallback = null;
    }

    afterHistoryRestore = null;

    if (firstFocusTimer !== null) {
        clearTimeout(firstFocusTimer);
        firstFocusTimer = null;
    }

    // O que ainda esperava pela sua vez de gravar («Conteúdo», critérios, comentário) já não parte.
    pendingWrites.value -= writeQueue.length;
    writeQueue.length = 0;

    if (editingChannel !== null) {
        editingChannel.postMessage({ type: 'closing', tabId } satisfies EditingChannelMessage);
        editingChannel.removeEventListener('message', handleChannelMessage);
        editingChannel.close();
    }
});

function cell(enrollmentId: number, itemId: number): Cell {
    const key = cellKey(enrollmentId, itemId);
    // A missing cell is "por avaliar" — the grid does not pre-create rows, and an
    // empty box is never read as a zero.
    cells[key] ??= { state: 'pending', points: null, reason: null, lock_version: 0 };

    return cells[key];
}

function markDirty(enrollmentId: number, itemId: number): void {
    markKeyDirty(cellKey(enrollmentId, itemId));
}

function markKeyDirty(key: string): void {
    dirty.add(key);
    gridDraft.renewCell(key);
    writeCurrentDraft();
    // Uma alteração nova é a deixa para a gravação automática — e levanta a
    // pausa de um erro anterior, porque a grelha já não é a mesma.
    autosavePaused.value = false;
    leaveFlushFailed.value = false;
    staleOnLastSave = false;
    scheduleAutosave();
}

/**
 * A cell holds a number, or it holds nothing. There is no third thing.
 *
 * `Number('')` is 0 and `Number('-')` is NaN, and both used to become an
 * «assessed» cell: the first would have invented a zero, the second sent
 * `assessed` with a value of NaN, which JSON writes as null — the one pair the
 * model forbids, and the 500 this fixes. A half-typed «-» in the deduction
 * column is exactly how that happened.
 *
 * Zero survives, deliberately and by test: `Number('0')` is finite, so a
 * written zero stays an assessed zero. Only «no number at all» is nothing.
 */
function onPointsInput(student: Student, item: Item, value: string): void {
    const key = cellKey(student.enrollment_id, item.id);
    const current = cell(student.enrollment_id, item.id);
    const parsed = parseScore(value);

    beginPendingEdit(key, student, item, current);
    // O que o professor escreveu fica tal e qual enquanto escreve; só depois de sair da célula
    // é que passa ao formato com vírgula.
    editing.value = { key, raw: value };

    if (parsed.kind === 'invalid') {
        // Texto que não é número («abc», «3,5,1», «3,»): não vai para `cells`, não é uma alteração
        // e bloqueia o Guardar até ser corrigido ou reposto. A célula guarda o último valor válido.
        invalidRaw[key] = value;

        return;
    }

    delete invalidRaw[key];

    if (parsed.kind === 'empty') {
        // Empty is «no data», never a zero and never an assessment.
        current.state = 'pending';
        current.points = null;
    } else {
        current.state = 'assessed';
        current.points = parsed.value;
    }

    markDirty(student.enrollment_id, item.id);
}

/** O texto de uma célula quando não está a ser editada: o valor confirmado, com vírgula decimal. */
function confirmedText(student: Student, item: Item): string {
    const current = cell(student.enrollment_id, item.id);

    return current.state === 'assessed' ? formatScoreInput(current.points) : '';
}

/** O que a caixa mostra: o texto em edição, o texto inválido que ficou por corrigir, ou o valor confirmado. */
function displayedText(student: Student, item: Item): string {
    const key = cellKey(student.enrollment_id, item.id);

    if (editing.value?.key === key) {
        return editing.value.raw;
    }

    return invalidRaw[key] ?? confirmedText(student, item);
}

function isInvalidCell(student: Student, item: Item): boolean {
    return cellKey(student.enrollment_id, item.id) in invalidRaw;
}

const hasInvalidCell = computed(() => Object.keys(invalidRaw).length > 0);

function onPointsFocus(student: Student, item: Item): void {
    const current = cell(student.enrollment_id, item.id);

    editingOrigin.value = { key: cellKey(student.enrollment_id, item.id), state: current.state, points: current.points };
}

/** Esc: a célula volta ao que tinha quando ganhou o foco; se isso for o que está guardado, deixa de ser uma alteração. */
function restoreEditingOrigin(student: Student, item: Item): void {
    const key = cellKey(student.enrollment_id, item.id);
    const origin = editingOrigin.value?.key === key ? editingOrigin.value : null;

    delete invalidRaw[key];

    if (origin !== null) {
        const current = cell(student.enrollment_id, item.id);
        current.state = origin.state as typeof current.state;
        current.points = origin.points;

        const saved = serverValue(key);
        const sameAsSaved = saved.state === current.state && (saved.points ?? null) === current.points;

        if (sameAsSaved) {
            dirty.delete(key);
        } else {
            dirty.add(key);
        }

        writeCurrentDraft();
    }

    editing.value = { key, raw: confirmedText(student, item) };
    commitPendingEdit();
}

function onPointsBlur(student: Student, item: Item): void {
    if (editing.value?.key === cellKey(student.enrollment_id, item.id)) {
        // Texto válido: passa a mostrar-se confirmado (com vírgula). Texto inválido continua
        // visível através de `invalidRaw`.
        editing.value = null;
    }

    commitPendingEdit();

    // Ao sair da célula o texto está confirmado: é a altura de a automática o levar.
    if (dirty.has(cellKey(student.enrollment_id, item.id))) {
        scheduleAutosave();
    }
}

/**
 * A question's own cotação is a hard ceiling — mirrors the server-side check
 * in RecordScores::guardAgainstScoresAboveMaximum(), so the teacher sees the
 * problem while typing instead of only after a rejected save.
 */
/**
 * Whether this question is a deduction: outside the denominator, worth nothing
 * on its own, and carrying a NEGATIVE mark that lowers the domain it belongs to.
 *
 * Derived from the item's own canonical properties, never from its name.
 */
function isDeduction(item: Item): boolean {
    return item.is_bonus && item.points_possible === 0;
}

/**
 * The lowest value the box will accept.
 *
 * Zero for an ordinary question. Unbounded below for a deduction, because
 * `min="0"` on the deduction column made the one value it exists to hold
 * impossible to type — and a teacher starting to write «-2» produced a
 * half-typed «-» that used to travel as an assessed cell with no number.
 */
function minimumFor(item: Item): number | undefined {
    return isDeduction(item) ? undefined : 0;
}

function isOverMax(student: Student, item: Item): boolean {
    const current = cell(student.enrollment_id, item.id);

    return current.state === 'assessed' && current.points !== null && current.points > item.points_possible;
}

const hasOverMaxCell = computed(() =>
    props.students.some((student) => props.items.some((item) => isOverMax(student, item))),
);

function onStateChange(student: Student, item: Item, state: string): void {
    const current = cell(student.enrollment_id, item.id);

    commitPendingEdit();

    const before = snapshotOf(current);

    // «Avaliado» is a claim about a number, so it cannot be chosen where there
    // is no number: an empty cell marked ✓ used to travel as `assessed` with a
    // null value, which is the pair the model refuses. It stays «por avaliar»
    // until somebody writes a mark in it.
    if (state === 'assessed' && ! Number.isFinite(current.points)) {
        current.state = 'pending';
        current.points = null;
        markDirty(student.enrollment_id, item.id);
        gridHistory.record(`estado de ${student.name}${cellSuffix(item)}`, [{ key: cellKey(student.enrollment_id, item.id), before, after: snapshotOf(current) }]);

        return;
    }

    current.state = state;

    // Only an assessed cell keeps a number — switching to absent clears it here
    // as well as on the server.
    if (state !== 'assessed') {
        current.points = null;
    }

    markDirty(student.enrollment_id, item.id);
    gridHistory.record(`estado de ${student.name}${cellSuffix(item)}`, [{ key: cellKey(student.enrollment_id, item.id), before, after: snapshotOf(current) }]);
}

/**
 * Navegação por teclado, estilo folha de cálculo.
 *
 * - Enter e ↓/↑ andam na mesma pergunta, para o aluno seguinte/anterior.
 * - → e ← andam na mesma linha, para a pergunta seguinte/anterior (as colunas de subtotal e total
 *   não têm célula e saltam-se). Para não lutar com a edição do texto, só mudam de célula quando o
 *   cursor já está no início (←) ou no fim (→) do texto, ou o campo está vazio; no resto do tempo
 *   movem o cursor, como nativo. Com o texto todo selecionado (o que acontece ao entrar na célula)
 *   as duas setas mudam de célula.
 * - Esc repõe o texto para o último valor confirmado e mantém o foco.
 * - Tab e Shift+Tab ficam com o navegador.
 * - Texto inválido prende o foco: nem as setas nem o Enter saem da célula até ser corrigido ou reposto.
 * - Nas extremidades nada acontece (não há salto para outra linha ou coluna).
 */
function onKeydown(event: KeyboardEvent, rowIndex: number, columnIndex: number, student: Student, item: Item): void {
    const input = event.target as HTMLInputElement;
    const key = cellKey(student.enrollment_id, item.id);

    if (event.key === 'Escape') {
        if (isReadOnly.value) {
            return;
        }

        event.preventDefault();
        restoreEditingOrigin(student, item);

        return;
    }

    // Alt+A abre o comentário do aluno desta linha e devolve-lhe o foco ao fechar. Só esta
    // combinação é tratada: nenhuma outra tecla da grelha muda.
    if (event.altKey && event.code === 'KeyA' && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
        const commentButton = commentButtons.get(student.enrollment_id);

        // Texto inválido prende o foco na célula (regra da grelha): o editor não abre por cima.
        // Só se previne o evento quando o editor abre de facto (comentário não editável: nada muda).
        if (commentButton && !(key in invalidRaw) && commentButton.openEditor(input)) {
            event.preventDefault();
        }

        return;
    }

    // Ctrl+↓ / Ctrl+↑ (⌘ no Mac): o aluno seguinte/anterior POR CORRIGIR nesta questão — salta as
    // células com nota e as desativadas. Só Ctrl (ou ⌘) puro: com Shift é das células de conteúdo
    // (Ctrl+Shift+↓) e com Alt é AltGr no Windows, que escreve caracteres.
    if ((event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        event.preventDefault();

        if (key in invalidRaw) {
            return; // Texto inválido prende o foco (regra da grelha).
        }

        const nextToCorrect = findCellToCorrect(rowIndex, columnIndex, event.key === 'ArrowDown' ? 1 : -1);

        if (nextToCorrect === null) {
            // Sem nomes: o anúncio pode estar a ser projetado.
            announceUndo('Não há mais alunos por corrigir nesta questão.');

            return;
        }

        editing.value = null;
        nextToCorrect.focus();
        nextToCorrect.select();
        nextToCorrect.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });

        return;
    }

    if (event.shiftKey || event.ctrlKey || event.altKey || event.metaKey) {
        return;
    }

    let rowStep = 0;
    let columnStep = 0;

    switch (event.key) {
        case 'Enter':
        case 'ArrowDown':
            rowStep = 1;
            break;
        case 'ArrowUp':
            rowStep = -1;
            break;
        case 'ArrowRight':
            columnStep = 1;
            break;
        case 'ArrowLeft':
            columnStep = -1;
            break;
        default:
            return;
    }

    if (columnStep !== 0) {
        const length = input.value.length;
        const atEdge = length === 0 || (columnStep < 0 ? input.selectionStart === 0 : input.selectionEnd === length);

        if (! atEdge) {
            return;
        }
    }

    if (key in invalidRaw) {
        // Fica onde está, com o estado inválido à vista.
        event.preventDefault();

        return;
    }

    const next = rowStep !== 0
        ? findEnabledCellVertically(rowIndex, columnIndex, rowStep)
        : findEnabledCell(rowIndex, columnIndex, columnStep);

    if (event.key === 'Enter') {
        // Confirmar é sair do modo de escrita, haja ou não célula abaixo.
        event.preventDefault();
        editing.value = null;
        commitPendingEdit();
    }

    if (next === null) {
        return;
    }

    event.preventDefault();
    editing.value = null;
    next.focus();
    next.select();
    next.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
}

type CommentButtonHandle = { openEditor: (returnFocusTo?: HTMLElement) => boolean };

/** O comentário sobre o aluno é editável nas mesmas condições em que o botão o é. */
function commentEditable(student: { enrollment_ulid?: string }): boolean {
    return Boolean(student.enrollment_ulid) && props.can_edit === true && !isCancelled.value;
}

const commentButtons = new Map<number, CommentButtonHandle>();

function setCommentButton(enrollmentId: number, component: unknown): void {
    if (component && typeof (component as CommentButtonHandle).openEditor === 'function') {
        commentButtons.set(enrollmentId, component as CommentButtonHandle);
    } else {
        commentButtons.delete(enrollmentId);
    }
}

/**
 * A célula editável seguinte/anterior na MESMA pergunta, a saltar as desativadas — um aluno ausente,
 * dispensado, «não aplicável» ou uma linha bloqueada já não interrompem o percurso por questão, como
 * já acontecia na horizontal (antes, Enter parava no aluno anterior e obrigava a ir ao rato).
 * Fora da tabela (nenhuma célula nessa linha) não há destino.
 */
function findEnabledCellVertically(row: number, column: number, rowStep: number): HTMLInputElement | null {
    for (let candidate = row + rowStep; ; candidate += rowStep) {
        const found = document.querySelector<HTMLInputElement>(`[data-cell="${candidate}-${column}"]`);

        if (found === null) {
            return null;
        }

        if (! found.disabled) {
            return found;
        }
    }
}

/** Uma célula vazia que não se pede a ninguém: linha não abrangida, ou o bónus de quem faltou a tudo. */
function owesNoMark(student: Student | undefined, item: Item | undefined): boolean {
    return student !== undefined && (isNotCovered(student) || (item?.is_bonus === true && isFullAbsence(student)));
}

/**
 * A célula seguinte/anterior da mesma pergunta que ainda está por corrigir: editável e vazia. Uma
 * célula com nota (mesmo zero) ou com estado já foi decidida e salta-se.
 */
function findCellToCorrect(row: number, column: number, rowStep: number): HTMLInputElement | null {
    for (let candidate = findEnabledCellVertically(row, column, rowStep); candidate !== null; ) {
        const [candidateRow, candidateColumn] = (candidate.getAttribute('data-cell') ?? '').split('-');

        if (candidate.value.trim() === '' && !owesNoMark(props.students[Number(candidateRow)], props.items[Number(candidateColumn)])) {
            return candidate;
        }

        candidate = findEnabledCellVertically(Number(candidateRow), column, rowStep);
    }

    return null;
}

/**
 * A célula editável vizinha. `columnStep` 0 é movimento vertical: a mesma pergunta, outra linha.
 * Horizontal: a pergunta seguinte/anterior pela ordem em que as colunas se desenham (não a de `items`),
 * a saltar as desativadas (estado «ausente», etc.).
 */
function findEnabledCell(row: number, column: number, columnStep: number): HTMLInputElement | null {
    const query = (r: number, c: number) => document.querySelector<HTMLInputElement>(`[data-cell="${r}-${c}"]`);

    if (columnStep === 0) {
        const found = query(row, column);

        return found && ! found.disabled ? found : null;
    }

    const order = columns.value.filter((entry) => entry.item !== null).map((entry) => entry.columnIndex);

    for (let position = order.indexOf(column) + columnStep; position >= 0 && position < order.length; position += columnStep) {
        const found = query(row, order[position]);

        if (found && ! found.disabled) {
            return found;
        }
    }

    return null;
}

/**
 * The total, or null when nothing has been marked.
 *
 * Returning 0 for a student with no marks would put the app's own rule on screen
 * backwards: an absent student, or one who joined after the test, would appear
 * to have scored nothing. No marks means no total — shown as "—".
 */
/** A soma simples das células lançadas (sem a regra do bónus); null sem nenhuma. */
function rawTotalFor(student: Student): number | null {
    let sum = 0;
    let assessed = 0;

    for (const item of props.items) {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        if (current?.state === 'assessed' && current.points !== null) {
            sum += current.points;
            assessed += 1;
        }
    }

    return assessed === 0 ? null : sum;
}

/**
 * Só há bónus lançado e o servidor não tem denominador (nenhuma questão normal classificada nem falta a
 * contar como zero): o bónus sozinho não faz um total.
 */
function onlyBonusWithoutDenominator(student: Student): boolean {
    const normalAssessed = props.items.some((item) => {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        return !item.is_bonus && current?.state === 'assessed' && current.points !== null;
    });

    return !normalAssessed && (props.points?.[String(student.enrollment_id)]?.possible ?? 0) <= 0;
}

/**
 * Ausência integral, dita pelo servidor: o total diz-o (com o 0 % quando as faltas contam como
 * zero) e um bónus lançado não faz dela uma prova realizada. Com células por guardar não se afirma.
 */
function isFullAbsence(student: Student): boolean {
    return props.points?.[String(student.enrollment_id)]?.absent === true && !studentIsDirty(student);
}

function absencePercent(student: Student): number | null {
    return exactPercentFor(props.points?.[String(student.enrollment_id)]);
}

/** O elemento não é deste aluno (datas ou não frequência, dito pelo servidor): sem total nem subtotais. */
function isNotCovered(student: Student): boolean {
    return props.points?.[String(student.enrollment_id)]?.applies === false;
}

/**
 * Porque é que o elemento não é deste aluno (NotApplicableReason, dito pelo servidor). Sem o motivo no
 * payload, deduz-se do que a página já sabe: a não frequência, a entrada posterior e, por exclusão, a saída.
 */
function notApplicableReasonOf(student: Student): string | null {
    const figure = props.points?.[String(student.enrollment_id)];

    if (figure?.applies !== false) {
        return null;
    }

    return figure.not_applicable_reason ?? (figure.not_attending ? 'not_attending' : student.joined_after_instrument ? 'late_entry' : 'left');
}

/**
 * Q1 (decisão pendente): um valor classificado numa linha a que o elemento não se aplica fica guardado
 * mas o motor não o conta. Até à decisão, a célula diz-o — o número não muda.
 */
function isNotCountedCell(student: Student, item: Item): boolean {
    const current = cells[cellKey(student.enrollment_id, item.id)];

    return isNotCovered(student) && current?.state === 'assessed' && current.points !== null;
}

function notCountedTitle(student: Student): string {
    const detail = notApplicableDetail(notApplicableReasonOf(student));

    return `Este valor não conta: o elemento não se aplica a este aluno nesta data${detail ? ` (${detail})` : ''}.`;
}

function totalFor(student: Student): number | null {
    let sum = 0;
    let assessed = 0;

    for (const item of props.items) {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        if (current?.state === 'assessed' && current.points !== null) {
            sum += current.points;
            assessed += 1;
        }
    }

    if (assessed === 0 || isNotCovered(student) || onlyBonusWithoutDenominator(student)) {
        return null;
    }

    // Motor v1.2: os pontos que contam são os lançados mais o ajuste que o SERVIDOR deu à regra do
    // bónus (margem por domínio, piso do desconto). A regra não se refaz aqui (desenho técnico, A15).
    const bonus = bonusFor(student);

    return bonus === null ? sum : sum + Number(bonus.adjustment);
}

/**
 * Os pontos como se mostram: sem ruído de vírgula flutuante (11.329999999 → 11,33) e sem zeros à direita.
 * As classificações têm até 4 casas na base; a soma nunca mostra mais do que isso.
 */
function formatPoints(value: number): string {
    return String(Number(value.toFixed(4))).replace('.', ',');
}

/**
 * A cotação máxima global: a declarada no teste ou, quando não há (uma ficha importada não a traz), a soma das
 * cotações das perguntas sem as de bónus — a mesma conta do máximo de cada grupo.
 */
const totalMax = computed<number | null>(() => {
    if (props.instrument.total_points) {
        return props.instrument.total_points;
    }

    const sum = props.items.filter((item) => !item.is_bonus).reduce((total, item) => total + (item.points_possible ?? 0), 0);

    return sum > 0 ? sum : null;
});

type Section = { index: number; label: string; items: Item[]; max: number };

/**
 * As secções do teste, na ordem do teste, cada uma com a sua cotação máxima (a soma das cotações das suas
 * perguntas, sem as de bónus — o mesmo critério do denominador da percentagem). Só existem quando o teste
 * tem mais do que um grupo: um teste simples continua a ser uma só fila de perguntas.
 */
const sections = computed<Section[]>(() => {
    const groups = props.groups ?? [];

    if (groups.length < 2) {
        return [];
    }

    return groups
        .map((group, index) => {
            const own = props.items.filter((item) => (item.group_index ?? 0) === index);

            return {
                index,
                label: group.label?.trim() || `Grupo ${index + 1}`,
                items: own,
                max: own.filter((item) => !item.is_bonus).reduce((sum, item) => sum + (item.points_possible ?? 0), 0),
            };
        })
        .filter((section) => section.items.length > 0);
});

type Column = { key: string; item: Item | null; columnIndex: number; section: Section | null };

/**
 * As colunas pela ordem em que se desenham: cada pergunta e, no fim das de cada grupo, o subtotal desse
 * grupo. `columnIndex` é a posição da pergunta em `items` (a navegação por teclado depende dela, não da coluna).
 */
const columns = computed<Column[]>(() => {
    if (sections.value.length === 0) {
        return props.items.map((item, columnIndex) => ({ key: `item-${item.id}`, item, columnIndex, section: null }));
    }

    const result: Column[] = [];

    for (const section of sections.value) {
        for (const item of section.items) {
            result.push({ key: `item-${item.id}`, item, columnIndex: props.items.indexOf(item), section: null });
        }

        result.push({ key: `subtotal-${section.index}`, item: null, columnIndex: -1, section });
    }

    return result;
});

/** Sobre que denominador foi a percentagem do grupo, quando não é a cotação do grupo. */
function subtotalNote(student: Student, section: Section): string | null {
    return denominatorNote(props.points?.[String(student.enrollment_id)]?.groups[String(section.index)], section.max);
}

/** O subtotal de um grupo: a soma das classificações já registadas nas suas perguntas; null se nenhuma. */
function subtotalFor(student: Student, section: Section): number | null {
    let sum = 0;
    let assessed = 0;

    for (const item of section.items) {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        if (current?.state === 'assessed' && current.points !== null) {
            sum += current.points;
            assessed += 1;
        }
    }

    return assessed === 0 || isNotCovered(student) ? null : sum;
}

/** Porque é que a linha não tem total. */
function noTotalTitle(student: Student): string {
    if (isNotCovered(student)) {
        return notApplicableTitle(notApplicableReasonOf(student));
    }

    return hasBonusMarks(student)
        ? 'Só há bónus lançado, sem questões normais classificadas: não há total.'
        : 'Sem classificações registadas — não é zero.';
}

/** Porque é que um grupo não tem subtotal. */
function noSubtotalTitle(student: Student): string {
    if (isNotCovered(student)) {
        return notApplicableTitle(notApplicableReasonOf(student));
    }

    return isFullAbsence(student) ? 'Ausência: sem subtotal neste grupo.' : 'Sem classificações neste grupo — não é zero.';
}

// ------------------------------------------------- menções indicativas e cores

const MENTION_TITLE =
    'Menção indicativa pela escala do perfil, calculada sobre os pontos desta secção; a classificação oficial está na coluna da direita.';

/**
 * «75,0 %» — 1 casa, vírgula decimal, CORTADA e nunca arredondada: a mesma regra da Pauta, das
 * Classificações e de Resultados (`truncatePercent`, o par de App\Support\Assessment\PercentageDisplay).
 * Arredondar dava 78,3 % aqui ao lado dos 78,2 % da Pauta para o mesmo aluno (N4 da revisão crítica).
 * Só para mostrar: a menção, a cor e as decisões usam sempre o valor exato.
 */
function formatPercent(value: number): string {
    return `${truncatePercent(value).replace('.', ',')} %`;
}

/** A menção da escala do perfil para uma percentagem exata; null sem bandas ou sem banda correspondente. */
function mentionFor(percentExact: number | null): string | null {
    return scaleBandFor(percentExact, props.scaleBands)?.label ?? null;
}

/**
 * Percentagem exata do aluno numa secção: subtotal sobre a cotação da secção, sem arredondar.
 *
 * Só quando a secção está COMPLETA (nenhuma pergunta por avaliar): um subtotal parcial — 7 em 16 com
 * duas perguntas ainda em branco — não é 43,8 % nem «Insuficiente», é uma soma a meio. Sem percentagem
 * não há menção, não há cor, e o aluno não entra na média da turma dessa secção.
 */
function subtotalPercentExact(student: Student, section: Section): number | null {
    const subtotal = subtotalFor(student, section);
    const complete = section.items.every((item) => {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        return current !== undefined && current.state !== 'pending';
    });

    // Com bónus ou desconto lançado na secção, o subtotal é só descritivo (a soma das células): o limite
    // do bónus é por domínio, não por grupo, e uma menção sobre 110 % do grupo não teria fundamento.
    if (subtotal === null || !complete || isFullAbsence(student) || sectionHasBonusMarks(student, section) || studentIsDirty(student)) {
        return null;
    }

    return exactPercentFor(props.points?.[String(student.enrollment_id)]?.groups[String(section.index)]);
}

/**
 * A percentagem do total por pontos: os pontos que contam sobre o denominador efetivo, ambos dados pelo
 * SERVIDOR (InstrumentPointsSummary — regra de faltas do perfil e regra do bónus já aplicadas), sem
 * arredondar, porque é com o valor exato que se decide a menção e a cor. null quando a correção do aluno
 * está parcial (ver subtotalPercentExact) e enquanto houver células por guardar: os valores do servidor
 * ainda são os da última gravação.
 */
function totalPercentExact(student: Student): number | null {
    // Numa ausência integral não há questões normais por avaliar: um bónus em branco não a torna parcial.
    if ((isPartial(student) && !isFullAbsence(student)) || studentIsDirty(student)) {
        return null;
    }

    return exactPercentFor(props.points?.[String(student.enrollment_id)]);
}

/**
 * A nota junto ao total: porque é que não há percentagem, ou sobre que denominador ela foi calculada
 * quando não é a cotação mostrada; null quando não há nada a explicar.
 */
function percentNote(student: Student): string | null {
    const figure = props.points?.[String(student.enrollment_id)];

    if (figure?.applies === false) {
        return 'não aplicável';
    }

    // Ausência integral, sem total, ou com o total já à espera da gravação (bónus): a célula já diz o estado.
    if (isFullAbsence(student) || totalFor(student) === null || totalAwaitsSave(student) || isPartial(student)) {
        return null;
    }

    // A base da percentagem, quando não é a cotação, diz-se colada à própria percentagem (percentBase).
    if (totalPercentExact(student) !== null) {
        return null;
    }

    return studentIsDirty(student) ? '— por guardar' : '— sem cotação avaliável';
}

/**
 * D-A2 (validação A): «20/100 · 40,0 %» lia-se como uma contradição — a percentagem é sobre os pontos
 * avaliados (50), não sobre a cotação (100). A base vai colada à percentagem: «40,0 % sobre 50 pts
 * avaliados». Nenhum número muda.
 */
function percentBase(student: Student): string | null {
    if (isFullAbsence(student) || totalFor(student) === null || totalAwaitsSave(student) || isPartial(student) || totalPercentExact(student) === null) {
        return null;
    }

    return denominatorNote(props.points?.[String(student.enrollment_id)], totalMax.value)?.replace(/^percentagem /, '') ?? null;
}

const subtotalMeans = computed(
    () =>
        new Map<number, number | null>(
            sections.value.map((section) => [
                section.index,
                meanOf(props.students.map((student) => subtotalPercentExact(student, section))),
            ]),
        ),
);

// D-6 (DEC-RESP-20261225-L): o 0 % de quem faltou a tudo conta na média da turma — também nesta média,
// que só serve de referência às cores do total (não é mostrada nem segue para lado nenhum). Com as faltas
// excluídas não há percentagem, e o aluno fica de fora, como no motor.
const totalMean = computed(() => meanOf(props.students.map((student) => totalPercentExact(student))));

/** Média exata da turma (só alunos com valor oficial) da média ponderada dos domínios («global») e de cada domínio. */
const officialMeans = computed(() => {
    const exactOf = (student: Student, key: string): number | null => {
        const official = officialFor(student);
        const cell = key === 'global' ? official?.weighted : official?.domains[key];

        return cell?.exact != null ? Number(cell.exact) : null;
    };
    const means: Record<string, number | null> = {};

    for (const key of ['global', ...props.official.domains.map((domain) => domain.key)]) {
        means[key] = meanOf(props.students.map((student) => exactOf(student, key)));
    }

    return means;
});

function subtotalTone(student: Student, section: Section): ResultTone | null {
    return resultTone(subtotalPercentExact(student, section), subtotalMeans.value.get(section.index) ?? null);
}

function totalTone(student: Student): ResultTone | null {
    return resultTone(totalPercentExact(student), totalMean.value);
}

function officialTone(cell: OfficialCell | null | undefined, key: string): ResultTone | null {
    return resultTone(cell?.exact != null ? Number(cell.exact) : null, officialMeans.value[key] ?? null);
}

/**
 * D6 — o vermelho nunca classifica um aluno. `resultToneClasses` (partilhado com outras páginas) pinta o
 * «negativo» de vermelho; na grelha o negativo fica em tom neutro e é dito por símbolo (▼) + texto
 * («Inferior a 49,5 %», no `title` e em `sr-only`). O vermelho fica para erros de validação e ações destrutivas.
 */
const gridToneClasses: Record<ResultTone, string> = {
    negative: 'text-foreground',
    above: resultToneClasses.above,
};

function toneClass(tone: ResultTone | null): string {
    return tone === null ? '' : gridToneClasses[tone];
}

/** O símbolo visível que acompanha o tom «negativo»: o desempenho nunca é dito só pela cor. */
function toneMark(tone: ResultTone | null): string {
    return tone === 'negative' ? ' ▼' : '';
}

// ------------------------------------------------- classificação oficial

/** O resultado oficial (ou provisório) deste aluno, tal como o motor o calculou — nunca recalculado no cliente. */
function officialFor(student: Student) {
    return props.official.students[String(student.enrollment_id)] ?? null;
}

// ------------------------------------------------- bónus (motor v1.2), lido do servidor

/** O bónus do aluno como o motor o explicou (BonusSummary); null sem bónus nem desconto. */
function bonusFor(student: Student): GridBonus | null {
    return officialFor(student)?.bonus ?? null;
}

/** Há pontos de bónus ou de desconto lançados nas células deste aluno. */
function hasBonusMarks(student: Student): boolean {
    return props.items.some((item) => {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        return item.is_bonus && current?.state === 'assessed' && current.points !== null && current.points !== 0;
    });
}

/**
 * Com bónus em jogo e células por guardar, o ajuste do servidor ainda é o da última gravação: o total
 * e a percentagem esperam pela gravação (segundos, com a automática) em vez de mostrar uma conta que
 * não é a do motor — por exemplo 103 % onde o resultado vai ser 100 %.
 */
function totalAwaitsSave(student: Student): boolean {
    return (hasBonusMarks(student) || bonusFor(student) !== null) && studentIsDirty(student);
}

/** A linha contextual do total: «Bónus atribuído: 4 · Aplicado: 2 (Q7: +2 · Q9: +2)», mais as razões. */
function bonusLine(student: Student): string | null {
    const bonus = bonusFor(student);

    if (bonus === null || totalAwaitsSave(student)) {
        return null;
    }

    const parts: string[] = [];
    const awardedApplied = awardedAppliedText(bonus.awarded, bonus.applied);

    if (awardedApplied !== null) {
        const items = bonusItemsText(student);
        parts.push(items === null ? awardedApplied : `${awardedApplied} (${items})`);
    }

    for (const state of bonus.states) {
        if (BONUS_STATE_TEXT[state]) {
            parts.push(BONUS_STATE_TEXT[state]);
        }
    }

    if (bonus.floored_at_zero) {
        parts.push('o desconto não leva o resultado abaixo de 0');
    }

    if (bonus.without_domain.length > 0) {
        parts.push(`sem domínio no perfil, sem efeito: ${bonus.without_domain.join(', ')}`);
    }

    return parts.length === 0 ? null : parts.join(' · ');
}

/** Há bónus ou desconto lançado nesta secção: o subtotal fica só descritivo. */
function sectionHasBonusMarks(student: Student, section: Section): boolean {
    return section.items.some((item) => {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        return item.is_bonus && current?.state === 'assessed' && current.points !== null && current.points !== 0;
    });
}

/** «Q7: +2 · Q9: +2» — o que cada questão de bónus atribuiu, sem ordem inventada nem repartição do aplicado. */
function bonusItemsText(student: Student): string | null {
    const bonus = bonusFor(student);

    if (bonus === null || bonus.items.length === 0) {
        return null;
    }

    return bonus.items.map((entry) => `${entry.item}: +${formatBonus(entry.awarded)}`).join(' · ');
}

/** Os pesos que a «Média ponderada dos domínios» usou (os do perfil, para os domínios deste elemento). */
const weightsUsed = computed(() => globalWeights(props.official.domains));
const weightsDescription = computed(() => describeGlobalWeights(weightsUsed.value));
const globalInfoOpen = ref(false);

/**
 * O valor oficial CORTADO, como na Pauta (N4): a uma casa a partir do exato; a duas, o `value_precise` que
 * o servidor já envia cortado (Bc::truncate) quando a primeira casa não chega.
 */
function officialCellDisplay(cell: OfficialCell): string {
    if (cell.value_precise !== null) {
        return `${truncatePercent(cell.value_precise, 2).replace('.', ',')} %`;
    }

    const raw = cell.exact ?? cell.value;

    return raw === null ? '—' : `${truncatePercent(raw).replace('.', ',')} %`;
}

/** «18/25» — os pontos do domínio tal como o motor os somou; null quando o servidor não os enviou. */
function officialPointsDisplay(cell: OfficialCell): string | null {
    if (cell.points_earned == null || cell.points_possible == null) {
        return null;
    }

    const format = (value: string) => String(Number(value)).replace('.', ',');

    return `${format(cell.points_earned)}/${format(cell.points_possible)}`;
}

function officialToneClass(cell: OfficialCell): string {
    if (cell.band === null) {
        return qualitativeToneClasses.neutral;
    }

    const tone = qualitativeToneFor(cell.band, props.scaleBands);

    // D6: a banda negativa não vai a vermelho na grelha; o rótulo da banda já a diz por texto.
    return qualitativeToneClasses[tone === 'red' ? 'neutral' : tone];
}

/**
 * O valor oficial só reflete o que está guardado: uma célula alterada mas
 * ainda não guardada (dirty) não mudou o cálculo do servidor, por isso o
 * aluno precisa de saber que aquele número ainda não é o de agora.
 */
function studentIsDirty(student: Student): boolean {
    return props.items.some((item) => dirty.has(cellKey(student.enrollment_id, item.id)));
}

/** Quantas perguntas do aluno ainda estão por corrigir (sem célula ou em «por avaliar»). */
function pendingCountFor(student: Student): number {
    return props.items.filter((item) => {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        return current === undefined || current.state === 'pending';
    }).length;
}

/** «41 pontos obtidos · 1 questão por corrigir» — um total parcial não se lê como classificação final. */
function partialTotalText(student: Student): string {
    const points = totalFor(student) ?? 0;
    const pending = pendingCountFor(student);
    const obtained = `${formatPoints(points)} ${points === 1 ? 'ponto obtido' : 'pontos obtidos'}`;

    if (onlyBonusMissing(student)) {
        return `${obtained} · falta só o bónus`;
    }

    return `${obtained} · ${pending} ${pending === 1 ? 'questão por corrigir' : 'questões por corrigir'}`;
}

/** Todas as questões obrigatórias decididas e algum bónus por preencher: não é uma correção em atraso. */
function onlyBonusMissing(student: Student): boolean {
    let bonusPending = false;

    for (const item of props.items) {
        const state = cell(student.enrollment_id, item.id).state;

        if (resolvingStates.value.has(state)) {
            continue;
        }

        if (!item.is_bonus || state !== 'pending') {
            return false;
        }

        bonusPending = true;
    }

    return bonusPending;
}

/** True while some cells are marked and others are still pending. */
function isPartial(student: Student): boolean {
    const marked = props.items.filter((item) => {
        const current = cells[cellKey(student.enrollment_id, item.id)];

        return current !== undefined && current.state !== 'pending';
    }).length;

    return marked > 0 && marked < props.items.length;
}

/**
 * Compact labels so the state selector stays narrow in a wide grid.
 *
 * `pending` is the exception and stays spelled out. A dash reads as «nothing
 * here», which is precisely the reading that let one unresolved student hide
 * among five corrected ones — and «por avaliar» is a decision still owed, not
 * an absence of one. It is also what ResultState::Pending already calls itself.
 */
const shortLabels: Record<string, string> = {
    pending: 'Por avaliar',
    assessed: '✓',
    absent: 'Aus',
    absent_justified: 'AusJ',
    exempt: 'Disp',
    not_applicable: 'N/A',
    annulled: 'Anul',
    under_review: 'Rev',
};

const dirtyCount = computed(() => dirty.size);
const saving = ref(false);

/**
 * ===================== GRAVAÇÃO AUTOMÁTICA (0.195.0) =====================
 *
 * Em 2026-11-07 um professor perdeu classificações que só existiam no
 * rascunho local («incompatível» depois de a estrutura mudar). O rascunho em
 * localStorage é uma rede frágil: um browser, um computador, uma assinatura
 * estrutural. A rede forte é o servidor: AUTOSAVE_DELAY_MS depois da última
 * alteração, as células alteradas vão pelo mesmo pedido que o «Guardar» (só
 * as sujas, com `lock_version`), com `autosave: true` para o servidor não
 * mostrar um toast a cada pausa.
 *
 * Ficam de fora, até a próxima: a célula que ainda está a ser escrita (o
 * texto só está confirmado ao sair dela) e as células acima da cotação (o
 * servidor recusaria o pedido inteiro). Sem ligação não há tentativa — o
 * rascunho local continua a proteger — e o primeiro erro do servidor pára a
 * gravação automática até à próxima alteração, para não insistir no mesmo
 * erro a cada três segundos. «Guardar» continua a existir como confirmação
 * explícita e cobre o que a automática deixou de fora.
 */
const AUTOSAVE_DELAY_MS = 3000;
let autosaveTimer: ReturnType<typeof setTimeout> | null = null;
/** Uma gravação pedida enquanto outra ia a caminho: repete-se quando a primeira acabar. */
let autosaveQueued = false;
const autosaveInFlight = ref(false);
const lastAutosavedAt = ref<Date | null>(null);
const saveError = ref<string | null>(null);
/** Depois de um erro do servidor a automática espera por uma alteração nova. */
const autosavePaused = ref(false);

const lastAutosavedLabel = computed(() => {
    if (lastAutosavedAt.value === null) {
        return null;
    }

    return new Intl.DateTimeFormat('pt-PT', { hour: 'numeric', minute: '2-digit', timeZone: 'Europe/Lisbon' }).format(lastAutosavedAt.value);
});

/**
 * O estado da gravação, dito ao lado do «Guardar» (D4). Cinco estados, inequívocos e
 * mutuamente exclusivos — nunca dois ao mesmo tempo:
 *  «A guardar…» · «Sem ligação.» · «Não foi possível guardar.» · «Alterações por guardar.» · «Guardado às HH:MM»
 * Sem alterações e sem nenhuma gravação nesta sessão não há estado a dizer (o «Guardar» desativado
 * diz o resto). O detalhe — o número de alterações, o motivo do erro — vai numa linha secundária
 * (`autosaveDetail`), nunca colado ao estado.
 */
type SaveStatusKind = 'saving' | 'offline' | 'error' | 'dirty' | 'saved';

const autosaveState = computed<{ kind: SaveStatusKind; label: string } | null>(() => {
    if (autosaveInFlight.value) {
        return { kind: 'saving', label: 'A guardar…' };
    }

    if (!isOnline.value) {
        return { kind: 'offline', label: 'Sem ligação.' };
    }

    if (saveError.value !== null) {
        return { kind: 'error', label: 'Não foi possível guardar.' };
    }

    if (dirtyCount.value > 0) {
        return { kind: 'dirty', label: 'Alterações por guardar.' };
    }

    return lastAutosavedLabel.value === null ? null : { kind: 'saved', label: `Guardado às ${lastAutosavedLabel.value}` };
});

const autosaveStatus = computed(() => autosaveState.value?.label ?? null);

/** Linha secundária: o motivo do erro, ou quantas alterações estão por guardar. */
const autosaveDetail = computed<string | null>(() => {
    const kind = autosaveState.value?.kind;

    if (kind === 'error') {
        return saveError.value;
    }

    if ((kind === 'dirty' || kind === 'offline') && dirtyCount.value > 0) {
        return dirtyCount.value === 1 ? '1 alteração' : `${dirtyCount.value} alterações`;
    }

    return null;
});

/**
 * Which states count as «dealt with», straight from the server.
 *
 * Not a list written again here: InstrumentCompleteness owns it, and a cell the
 * grid calls resolved while the completeness rule calls it pending is exactly
 * the disagreement that produces a green row and a refusal to close.
 */
const resolvingStates = computed(
    () => new Set(props.states.filter((state) => state.resolves).map((state) => state.value)),
);

/**
 * A student with at least one cell nobody has decided about.
 *
 * Someone who joined after the instrument was applied is left out: the
 * instrument never applied to them, they do not block the correction, and
 * marking their row «por avaliar» would be asking for a decision that is not
 * owed (§11.4).
 */
function isUnresolved(student: Student): boolean {
    // A row the teacher may not mark owes nothing: it cannot block the conclusion (E09).
    if (student.joined_after_instrument || isNotCovered(student) || isRowLocked(student)) {
        return false;
    }

    return props.items.some((item) => {
        const state = cell(student.enrollment_id, item.id).state;

        // Numa ausência integral um bónus em branco não fica por decidir (B2).
        return !resolvingStates.value.has(state) && !(item.is_bonus && state === 'pending' && isFullAbsence(student));
    });
}

function isPendingCell(student: Student, item: Item): boolean {
    // Numa linha não abrangida não se pede avaliação.
    return !isNotCovered(student) && cell(student.enrollment_id, item.id).state === 'pending';
}

/** A palavra do seletor de estado; numa linha não abrangida, uma célula por marcar não diz «Por avaliar». */
function cellStateLabel(student: Student, item: Item): string | undefined {
    const state = cell(student.enrollment_id, item.id).state;

    if (isNotCovered(student) && state === 'pending') {
        return '—';
    }

    return shortLabels[state] ?? props.states.find((option) => option.value === state)?.label;
}

/** «Guardar»: tudo o que está por guardar, como sempre. */
function save(): void {
    if (dirty.size === 0) {
        return;
    }

    // Carregar em «Guardar» tira o foco da tabela, e isso já pôs a automática a caminho:
    // o «Guardar» segue logo a seguir com o que ela não tiver levado.
    if (saving.value) {
        // De novo por save(): pode haver uma gravação da página à espera da sua vez.
        saveWaiters.push(save);

        return;
    }

    if (contentSaving()) {
        setTimeout(save, CONTENT_RETRY_MS);

        return;
    }

    submitCells([...dirty], false);
}

function keyIsOverMax(key: string): boolean {
    const [, itemId] = key.split(':').map(Number);
    const item = props.items.find((candidate) => candidate.id === itemId);
    const current = cells[key];

    return item !== undefined && current !== undefined && current.state === 'assessed' && current.points !== null && current.points > item.points_possible;
}

/** As células que a gravação automática pode levar agora. */
function autosaveKeys(): string[] {
    // Uma célula com texto inválido fica de fora: o valor em `cells` é o último válido, e
    // não é o que está escrito na caixa.
    return [...dirty].filter((key) => key !== editing.value?.key && !keyIsOverMax(key) && !(key in invalidRaw));
}

function scheduleAutosave(): void {
    if (autosaveTimer !== null) {
        clearTimeout(autosaveTimer);
    }

    autosaveTimer = setTimeout(runAutosave, AUTOSAVE_DELAY_MS);
}

function runAutosave(): void {
    autosaveTimer = null;

    if (isReadOnly.value || !isOnline.value || autosavePaused.value) {
        return;
    }

    // Um pedido do Inertia que não é assíncrono interrompe o que estiver a meio: com o
    // «Conteúdo» a gravar, as notas esperam por ele em vez de o cancelar.
    if (contentSaving()) {
        autosaveTimer = setTimeout(runAutosave, CONTENT_RETRY_MS);

        return;
    }

    if (saving.value) {
        autosaveQueued = true;

        return;
    }

    submitCells(autosaveKeys(), true);
}

/** As células que mudaram noutro sítio: o que aqui se escreveu e o que ficou, para nada se perder sem se ver. */
type Conflict = { key: string; text: string };

const staleNotice = ref<Conflict[]>([]);
const staleNoticeElement = ref<HTMLElement | null>(null);

/** Um conflito ainda não lido fica até a célula voltar a ser gravada; um novo leva o aviso à vista. */
function noteConflicts(saved: string[], found: Conflict[]): void {
    const replaced = new Set([...saved, ...found.map((conflict) => conflict.key)]);

    staleNotice.value = [...staleNotice.value.filter((conflict) => !replaced.has(conflict.key)), ...found];

    if (staleNotice.value.length === 0) {
        heldBack.value = null;
    }

    if (found.length > 0) {
        void nextTick(() => staleNoticeElement.value?.scrollIntoView?.({ block: 'nearest' }));
    }
}

function describeValue(state: string, points: number | null): string {
    return state === 'assessed' && points !== null ? formatScoreInput(points) : `«${props.states.find((option) => option.value === state)?.label ?? state}»`;
}

function describeConflict(stale: ScoreSaveResult['stale'][number], typed: CellValue | undefined): string {
    const student = props.students.find((entry) => entry.enrollment_id === stale.enrollment_id);
    const item = props.items.find((entry) => entry.id === stale.instrument_item_id);
    const written = typed === undefined ? '' : `escreveu ${describeValue(typed.state, typed.points)}; `;

    return `${student?.name ?? 'Aluno'} (${item?.code ?? ''}): ${written}está ${describeValue(stale.result_state, stale.points_earned)}.`;
}

function submitCells(keys: string[], auto: boolean): void {
    if (keys.length === 0 || saving.value || isAwayMidHistoryStep()) {
        return;
    }

    const payload = keys.map((key) => {
        const [enrollmentId, itemId] = key.split(':').map(Number);
        const current = cells[key];

        // The last guard before the wire, and the reason it exists: an
        // «assessed» cell without a finite number is the one pair the model
        // refuses, and every path that could produce it is a 500 rather than a
        // wrong mark. Whatever the cell believes about itself, a cell with no
        // number leaves here as «por avaliar».
        //
        // Number.isFinite and not a truthiness check, because 0 is a mark: a
        // written zero must survive as an assessed zero.
        const assessed = current.state === 'assessed' && Number.isFinite(current.points);

        return {
            enrollment_id: enrollmentId,
            instrument_item_id: itemId,
            result_state: assessed ? 'assessed' : current.state === 'assessed' ? 'pending' : current.state,
            points_earned: assessed ? current.points : null,
            state_reason: current.reason,
            lock_version: current.lock_version,
        };
    });

    // O que foi enviado, célula a célula: só se dá por guardada a célula que
    // ainda está igual quando a resposta chega. Uma célula corrigida enquanto
    // o pedido ia a caminho fica por guardar — a gravação automática torna
    // isso frequente, e antes perdia-se em silêncio.
    const sent = new Map(keys.map((key) => [key, { state: cells[key].state, points: cells[key].points, reason: cells[key].reason }]));

    // O que o servidor fica a ter se aceitar — o que se envia, não o que a célula julga ser.
    const written = new Map<string, CellSnapshot>(payload.map((entry) => [
        cellKey(entry.enrollment_id, entry.instrument_item_id),
        { state: entry.result_state, points: entry.points_earned, reason: entry.state_reason },
    ]));

    saving.value = true;
    autosaveInFlight.value = auto;
    saveError.value = null;
    staleOnLastSave = false;
    let cancelled = false;
    // A gravação da própria grelha nunca é interrogada pela guarda de saída.
    ownSubmit = true;

    try {
        router.post(`/instruments/${props.instrument.ulid}/scores`, { cells: payload, autosave: auto }, {
            preserveScroll: true,
            onSuccess: (page) => {
                const result = page.flash?.scoreSaveResult as ScoreSaveResult | undefined;

                if (!result) {
                    return;
                }

                // «Guardado às HH:MM» vale para qualquer gravação com sucesso, automática ou pelo «Guardar» (D4).
                lastAutosavedAt.value = new Date();
                leaveFlushFailed.value = false;

                const confirmed: string[] = [];

                for (const version of result.versions) {
                    const key = cellKey(version.enrollment_id, version.instrument_item_id);
                    const current = cell(version.enrollment_id, version.instrument_item_id);
                    const snapshot = sent.get(key);

                    current.lock_version = version.lock_version;

                    const stored = written.get(key);

                    if (stored !== undefined) {
                        serverByKey.set(key, stored);
                    }

                    if (snapshot !== undefined && snapshot.state === current.state && snapshot.points === current.points && snapshot.reason === current.reason) {
                        dirty.delete(key);
                        confirmed.push(key);
                    }
                }

                // Only conflicted cells are replaced with the authoritative server
                // value. Every other local cell is left untouched.
                for (const stale of result.stale) {
                    const key = cellKey(stale.enrollment_id, stale.instrument_item_id);

                    cells[key] = {
                        state: stale.result_state,
                        points: stale.points_earned,
                        reason: stale.state_reason,
                        lock_version: stale.lock_version,
                    };
                    serverByKey.set(key, { state: stale.result_state, points: stale.points_earned, reason: stale.state_reason });
                    dirty.delete(key);
                }

                // Uma célula alterada noutro sítio entretanto: o valor do servidor ganhou. À saída,
                // isso pergunta-se ao professor em vez de o deixar sair sem o ver (flushNow).
                staleOnLastSave = result.stale.length > 0;
                noteConflicts(confirmed, result.stale.map((stale) => ({
                    key: cellKey(stale.enrollment_id, stale.instrument_item_id),
                    text: describeConflict(stale, sent.get(cellKey(stale.enrollment_id, stale.instrument_item_id))),
                })));

                const settled = [
                    ...confirmed,
                    ...result.stale.map((stale) => cellKey(stale.enrollment_id, stale.instrument_item_id)),
                ];

                gridDraft.reconcileSaved(settled);
                forgetDraftCells(settled);

                // O que ficou por guardar passa a assentar no valor acabado de gravar.
                if (dirty.size > 0) {
                    writeCurrentDraft();
                }
            },
            onError: (errors) => {
                // O servidor recusou (correção fechada, nota acima da cotação, …):
                // a razão fica ao lado do botão, e a automática espera por uma
                // alteração nova em vez de repetir o mesmo pedido.
                saveError.value = Object.values(errors).join(' ') || 'o servidor recusou a gravação.';
                autosavePaused.value = auto;
            },
            onCancel: () => {
                cancelled = true;
            },
            onFinish: () => {
                saving.value = false;
                autosaveInFlight.value = false;

                // Quem esperava por esta gravação para sair (flushNow) decide agora.
                for (const waiter of saveWaiters.splice(0)) {
                    waiter();
                }

                // Interrompida por outro pedido (o «Conteúdo», um comentário): o que ficou por
                // guardar volta a ter a gravação automática marcada.
                if (autosaveQueued || (cancelled && !saving.value && dirty.size > 0)) {
                    autosaveQueued = false;
                    scheduleAutosave();
                }
            },
        });
    } finally {
        ownSubmit = false;
    }
}

/**
 * ===================== SAIR DA GRELHA SEM PERDER NOTAS (N1, 25/12/2026) =====================
 *
 * A gravação automática espera três segundos depois da última alteração. Quem saía antes
 * disso — ou com a célula ainda em edição — deixava as notas só no rascunho deste browser:
 * noutro computador desapareciam sem rasto. Agora a saída leva-as primeiro:
 *
 *  - NAVEGAR DENTRO DA APLICAÇÃO (visita GET do Inertia): a visita é suspensa, tudo o que está
 *    por guardar vai já para o servidor, e só depois a visita segue. Se a gravação falhar, ou
 *    não puder ser feita (sem ligação, nota acima da cotação, texto inválido, erro anterior
 *    por resolver), pergunta a guarda de sempre da aplicação («Tem alterações por guardar»),
 *    através de `useUnsavedSource` — a grelha diz-se «por guardar» exatamente nesses casos;
 *  - FECHAR OU RECARREGAR O SEPARADOR (`beforeunload`): a gravação parte de imediato e o
 *    browser pergunta se se quer mesmo sair, enquanto houver alguma coisa por guardar;
 *  - SAIR DA GRELHA COM O FOCO (clicar fora da tabela): a gravação parte já, sem esperar.
 *
 * As visitas que não são GET (os pedidos da própria página) e as recargas parciais passam
 * como antes. O rascunho local continua a existir como rede de segurança.
 */
let ownSubmit = false;
/** A visita retomada depois de gravar: passa sem ser interrogada outra vez. */
let leaving = false;
let stopLeaveGuard: (() => void) | null = null;
const saveWaiters: Array<() => void> = [];
/** A última gravação feita à saída não chegou ao servidor: até à próxima alteração, a guarda pergunta. */
const leaveFlushFailed = ref(false);

type LeavingVisit = {
    url: URL;
    method: string;
    data: unknown;
    replace?: boolean;
    preserveScroll?: unknown;
    preserveState?: unknown;
    only: string[];
    except?: string[];
    headers?: Record<string, string>;
    prefetch?: boolean;
};

let leaveTarget: Exit | null = null;
let leaveInProgress = false;
/** A última gravação encontrou células alteradas noutro sítio (stale). */
let staleOnLastSave = false;
const CONTENT_RETRY_MS = 150;
/** O tempo de o Inertia repor a página do histórico antes de se ver onde se ficou. */
const HISTORY_SETTLE_MS = 100;
let firstFocusTimer: ReturnType<typeof setTimeout> | null = null;
/** O endereço da grelha, lido ao abrir: num `popstate` o endereço já é o do destino. */
const gridPath = typeof window === 'undefined' ? '' : window.location.pathname;

/**
 * AS OUTRAS GRAVAÇÕES DA PÁGINA («Conteúdo», critérios de correção, comentário): um pedido do
 * Inertia interrompe o que estiver a meio, e uma gravação de notas interrompida no browser
 * voltava com o lock_version antigo — o valor mais recente perdia-se com um aviso falso de
 * conflito. Vão por isso uma de cada vez, e só quando as notas não estão a ser gravadas; as
 * notas, por sua vez, esperam por elas.
 */
type PageWrite = (done: () => void) => void;

const writeQueue: PageWrite[] = [];
const pendingWrites = ref(0);
let writeInFlight = false;

function queuePageWrite(write: PageWrite): void {
    writeQueue.push(write);
    pendingWrites.value++;
    sendNextWrite();
}

function sendNextWrite(): void {
    if (writeInFlight || writeQueue.length === 0) {
        return;
    }

    if (saving.value) {
        saveWaiters.push(sendNextWrite);

        return;
    }

    if (isAwayMidHistoryStep()) {
        setTimeout(sendNextWrite, CONTENT_RETRY_MS);

        return;
    }

    const write = writeQueue.shift() as PageWrite;

    writeInFlight = true;
    write(() => {
        writeInFlight = false;
        pendingWrites.value--;
        sendNextWrite();
    });
}

/** Há uma gravação da página (que não de notas) a caminho ou à espera. */
function contentSaving(): boolean {
    return pendingWrites.value > 0;
}

function afterPageWrites(action: () => void): void {
    if (contentSaving()) {
        setTimeout(() => afterPageWrites(action), CONTENT_RETRY_MS);

        return;
    }

    action();
}

/** A gravação à saída acabou e só ficou por resolver um conflito: o aviso diz tudo; não há nada «por guardar». */
function onlyConflictRemains(): boolean {
    return staleOnLastSave && dirty.size === 0 && saveError.value === null && Object.keys(invalidRaw).length === 0;
}

/** Os pedidos da grelha que ficam na própria grelha — concluir e cancelar o elemento não ficam. */
function isOwnGridRequest(url: URL): boolean {
    const base = `/instruments/${props.instrument.ulid}/`;

    return url.pathname.startsWith(base) && !['complete', 'cancel'].includes(url.pathname.slice(base.length));
}

/**
 * O QUE SE DIZ QUANDO UMA SAÍDA É TRAVADA: num computador partilhado, a sessão nunca pode
 * ficar aberta sem o professor saber.
 */
type ExitWords = { title: string; leave: string };
type Exit = { words: ExitWords; proceed: () => void };

const STAYED_WORDS: ExitWords = { title: 'Não saiu da grelha', leave: 'Sair mesmo assim' };

function exitWords(path: string): ExitWords {
    if (path === '/logout') {
        return { title: 'A sessão não terminou', leave: 'Terminar sessão mesmo assim' };
    }

    if (path === '/organizations/switch' || path.startsWith('/academic-years/contexto')) {
        return { title: 'A mudança não foi feita', leave: 'Mudar mesmo assim' };
    }

    if (path.endsWith('/complete')) {
        return { title: 'A correção não foi concluída', leave: 'Concluir mesmo assim' };
    }

    if (path.endsWith('/cancel')) {
        return { title: 'O elemento não foi anulado', leave: 'Anular mesmo assim' };
    }

    return STAYED_WORDS;
}

/** A saída que só um conflito travou: tem diálogo próprio, porque não há nada «por guardar». */
const blockedExit = ref<Exit | null>(null);
/** A mesma frase no aviso, para quem escolheu ficar. */
const heldBack = ref<string | null>(null);

function holdForConflict(exit: Exit): void {
    completeDialogOpen.value = false;
    cancelDialogOpen.value = false;
    workflowBusy.value = false;
    savingBeforeSend.value = false;
    heldBack.value = exit.words.title;
    blockedExit.value = exit;
}

function stayToReview(): void {
    blockedExit.value = null;
    void nextTick(() => staleNoticeElement.value?.scrollIntoView?.({ block: 'nearest' }));
}

function leaveAnyway(): void {
    const exit = blockedExit.value;

    blockedExit.value = null;
    heldBack.value = null;
    exit?.proceed();
}

function dismissConflicts(): void {
    staleNotice.value = [];
    heldBack.value = null;
}

/**
 * A guarda da aplicação só pergunta quando a grelha lhe diz «por guardar» — e a grelha
 * só o diz no instante em que é ela a pedir a pergunta. Assim a guarda nunca intercepta,
 * por conta própria, os pedidos da página (o «Conteúdo», um comentário): quem decide
 * quando sair custa notas é a grelha, e a guarda empresta o diálogo de sempre.
 */
let askingToLeave = false;
/** O nome que o diálogo mostra; numa saída que não é só mudar de página, diz também que não aconteceu. */
let guardLabel = 'Grelha de correção';
let askedExit: Exit | null = null;

function askBeforeLeaving(exit: Exit): void {
    askingToLeave = true;
    askedExit = exit;
    completeDialogOpen.value = false;
    workflowBusy.value = false;
    savingBeforeSend.value = false;
    guardLabel = exit.words === STAYED_WORDS ? 'Grelha de correção' : `Grelha de correção (${exit.words.title.charAt(0).toLowerCase()}${exit.words.title.slice(1)})`;

    try {
        unsavedGrid.request(exit.proceed);
    } finally {
        askingToLeave = false;
    }
}

function hasUnsavedWork(): boolean {
    return contentSaving() || (!isReadOnly.value && (dirty.size > 0 || saving.value || Object.keys(invalidRaw).length > 0));
}

/** O que está por guardar pode ir já, sem perguntar nada ao professor. */
function canFlushOnLeave(): boolean {
    return isOnline.value
        && !autosavePaused.value
        && !leaveFlushFailed.value
        && Object.keys(invalidRaw).length === 0
        && ![...dirty].some(keyIsOverMax);
}

/** A célula em edição deixa de o estar: o valor já está em `cells` desde que foi escrito. */
function settleEditing(): void {
    if (editing.value !== null) {
        editing.value = null;
    }

    commitPendingEdit();
}

/** Grava já tudo o que está por guardar; diz se ficou tudo no servidor. */
function flushNow(): Promise<boolean> {
    if (autosaveTimer !== null) {
        clearTimeout(autosaveTimer);
        autosaveTimer = null;
    }

    settleEditing();

    // Um conflito de uma gravação anterior já está no aviso: só conta o que surgir nesta saída.
    if (!saving.value) {
        staleOnLastSave = false;
    }

    return new Promise<boolean>((resolve) => {
        const attempt = (): void => {
            // Texto inválido numa caixa é trabalho por guardar, mesmo sem nada em `dirty`.
            if (Object.keys(invalidRaw).length > 0) {
                resolve(false);

                return;
            }

            if (saving.value) {
                saveWaiters.push(attempt);

                return;
            }

            if (contentSaving()) {
                setTimeout(attempt, CONTENT_RETRY_MS);

                return;
            }

            if (dirty.size === 0) {
                resolve(!staleOnLastSave);

                return;
            }

            if (!isOnline.value) {
                resolve(false);

                return;
            }

            saveWaiters.push(() => {
                const saved = dirty.size === 0 && saveError.value === null && !staleOnLastSave;

                afterPageWrites(() => resolve(saved));
            });
            submitCells([...dirty], true);

            if (!saving.value) {
                saveWaiters.pop();
                resolve(false);
            }
        };

        attempt();
    });
}

/** Um pedido da própria grelha, ou já decidido: a guarda de saída deixa-o passar. */
function passingTheGuard(send: () => void): void {
    leaving = true;

    try {
        send();
    } finally {
        leaving = false;
    }
}

function resumeVisit(visit: LeavingVisit): void {
    passingTheGuard(() => router.visit(visit.url.href, {
        method: visit.method as 'get',
        data: visit.data as Record<string, never>,
        replace: visit.replace,
        preserveScroll: visit.preserveScroll as boolean | undefined,
        preserveState: visit.preserveState as boolean | undefined,
        only: visit.only,
        except: visit.except,
        headers: visit.headers,
    }));
}

/** Grava o que está por guardar e só então sai; se não puder, diz porquê e pergunta. */
function saveThenLeave(exit: Exit): void {
    settleEditing();

    // Não pode ir sem perguntar (sem ligação, nota acima da cotação, texto inválido, erro anterior).
    if (!canFlushOnLeave()) {
        askBeforeLeaving(exit);

        return;
    }

    leaveTarget = exit;

    if (leaveInProgress) {
        return;
    }

    leaveInProgress = true;

    void flushNow().then((saved) => {
        leaveInProgress = false;

        const target = leaveTarget;

        leaveTarget = null;

        if (target === null) {
            return;
        }

        if (saved) {
            target.proceed();

            return;
        }

        // Conflito: o valor do servidor já substituiu o que foi escrito — o diálogo de
        // «alterações por guardar» prometeria o que já não há.
        if (onlyConflictRemains()) {
            holdForConflict(target);

            return;
        }

        // Não ficou no servidor: a guarda de sempre pergunta («Ficar», «Guardar e continuar», «Sair sem guardar»).
        leaveFlushFailed.value = true;
        askBeforeLeaving(target);
    });
}

function flushBeforeLeaving(event: CustomEvent): void {
    const visit = (event.detail as { visit?: LeavingVisit } | null)?.visit;

    if (ownSubmit || leaving || visit === undefined || event.defaultPrevented) {
        return;
    }

    // Um pré-carregamento não sai de lado nenhum; um pedido da própria grelha não é uma saída;
    // uma recarga parcial da mesma página não perde nada. Um POST que sai (terminar a sessão,
    // trocar de organização, concluir) é uma saída como as outras.
    const staysOnGrid = visit.method === 'get'
        ? visit.only.length > 0 && visit.url.pathname === window.location.pathname
        : isOwnGridRequest(visit.url);

    if (visit.prefetch === true || staysOnGrid || !hasUnsavedWork()) {
        return;
    }

    event.preventDefault();
    saveThenLeave({
        words: visit.method === 'get' ? STAYED_WORDS : exitWords(visit.url.pathname),
        proceed: () => resumeVisit(visit),
    });
}

/**
 * O «VOLTAR» E O «AVANÇAR» DO BROWSER (revisão de #500). O Inertia repõe a página do
 * histórico no `popstate`, sem o evento `before`: a grelha ouve-o primeiro (lib/popstateGate),
 * trava o passo e repõe o endereço, grava, e só então repete o passo. Se não puder gravar, ou
 * a gravação falhar, pergunta a guarda de sempre; «Sair sem guardar» repete o passo.
 */
let historyOwnPops = 0;
let historyAllowNext = false;
let historyInProgress = false;
/** Os passos a repetir depois de gravar: negativo = «voltar». */
let historyStep = -1;

/** A meio de um «voltar»/«avançar», com o browser ainda noutro endereço: daqui não se envia nada. */
function isAwayMidHistoryStep(): boolean {
    return historyInProgress && window.location.pathname !== gridPath;
}
/** A gravação só parte depois de o endereço estar reposto (ver flushBeforeHistoryStep). */
let afterHistoryRestore: (() => void) | null = null;
let historyRestoreFallback: ReturnType<typeof setTimeout> | null = null;
let previousHistoryIndex: number | null = null;
let stopHistoryGate: (() => void) | null = null;

type NavigationLike = EventTarget & { currentEntry?: { index?: number } | null };

function browserNavigation(): NavigationLike | null {
    return (window as unknown as { navigation?: NavigationLike }).navigation ?? null;
}

function rememberHistoryIndex(event: Event): void {
    const from = (event as Event & { from?: { index?: number } }).from;

    previousHistoryIndex = typeof from?.index === 'number' ? from.index : null;
}

/** Quantas entradas o browser andou: negativo = «voltar». Sem a Navigation API (WebKit), presume-se «voltar». */
function historyDelta(): number {
    const index = browserNavigation()?.currentEntry?.index;

    if (typeof index !== 'number' || previousHistoryIndex === null || index === previousHistoryIndex) {
        return -1;
    }

    return index - previousHistoryIndex;
}

function flushBeforeHistoryStep(): boolean {
    if (historyOwnPops > 0) {
        // A reposição do endereço pedida aqui: o Inertia nunca soube que se saiu.
        historyOwnPops--;
        runAfterHistoryRestore();

        return true;
    }

    if (historyAllowNext) {
        historyAllowNext = false;
        refreshIfStillOnGrid();

        return false;
    }

    if (leaving || !hasUnsavedWork()) {
        return false;
    }

    const delta = historyDelta();

    historyOwnPops++;
    window.history.go(-delta);

    if (!historyInProgress) {
        historyStep = delta;
    }

    if (historyInProgress) {
        return true;
    }

    historyInProgress = true;
    settleEditing();

    const replay = (): void => {
        historyAllowNext = true;
        window.history.go(historyStep);
    };
    let corrected = false;

    // A gravação NÃO parte já: o pedido do Inertia escreve no histórico (replaceState) e, a
    // meio da reposição do endereço, o Chromium abandona a reposição. Espera-se pelo
    // `popstate` da reposição (com uma rede, se ele nunca chegar).
    const restored = (): void => {
        // Sem a Navigation API o sentido é um palpite. Se não se voltou à grelha, foi «avançar»:
        // vai-se pelo outro lado ANTES de gravar — um pedido feito noutro endereço levaria o
        // servidor a responder com essa outra página.
        if (!corrected && browserNavigation() === null && window.location.pathname !== gridPath) {
            corrected = true;

            // Sem resposta ao primeiro passo (fim do histórico), falta só um; com resposta,
            // o palpite levou dois passos para longe.
            const answered = historyOwnPops === 0;

            if (answered) {
                historyOwnPops++;
            }

            historyStep = 1;
            afterHistoryRestore = restored;
            historyRestoreFallback = setTimeout(runAfterHistoryRestore, 1000);
            window.history.go(answered ? -2 : -1);

            return;
        }

        void (canFlushOnLeave() ? flushNow() : Promise.resolve(false)).then((saved) => {
            historyInProgress = false;

            if (saved) {
                replay();

                return;
            }

            if (onlyConflictRemains()) {
                holdForConflict({ words: STAYED_WORDS, proceed: replay });

                return;
            }

            leaveFlushFailed.value = true;
            askBeforeLeaving({ words: STAYED_WORDS, proceed: replay });
        });
    };
    afterHistoryRestore = restored;
    historyRestoreFallback = setTimeout(runAfterHistoryRestore, 1000);

    return true;
}

/**
 * Sem a Navigation API (Safari antigo) não se sabe se foi «voltar» ou «avançar», e repetir o
 * passo pode acabar na própria grelha, com os valores antigos que o histórico guardou. Se for
 * esse o caso, pede-se a grelha de novo ao servidor. Sobrevive de propósito à desmontagem: é o
 * próprio passo do histórico que troca a página.
 */
function refreshIfStillOnGrid(): void {
    if (browserNavigation() !== null) {
        return;
    }

    setTimeout(() => {
        if (window.location.pathname === gridPath) {
            router.visit(window.location.href, { replace: true, preserveScroll: true, preserveState: false });
        }
    }, HISTORY_SETTLE_MS);
}

function runAfterHistoryRestore(): void {
    if (historyRestoreFallback !== null) {
        clearTimeout(historyRestoreFallback);
        historyRestoreFallback = null;
    }

    const next = afterHistoryRestore;

    afterHistoryRestore = null;

    if (next !== null) {
        // Fora do `popstate`: o browser acaba a reposição antes de o pedido começar.
        setTimeout(next, 0);
    }
}

useUnsavedCheck(() => hasUnsavedWork());

function flushBeforeUnload(event: BeforeUnloadEvent): void {
    if (!hasUnsavedWork()) {
        return;
    }

    settleEditing();

    if (canFlushOnLeave() && !saving.value && dirty.size > 0) {
        if (autosaveTimer !== null) {
            clearTimeout(autosaveTimer);
            autosaveTimer = null;
        }

        submitCells([...dirty], true);
    }

    // Enquanto houver alguma coisa por guardar, o browser pergunta: quem fica não perde nada.
    event.preventDefault();
    event.returnValue = '';
}

/** O foco saiu da tabela (clicar num botão, num menu, fora da grelha): grava já, sem esperar. */
function flushOnGridFocusOut(event: FocusEvent): void {
    const next = event.relatedTarget;

    if (next instanceof Node && scrollContainer.value?.contains(next)) {
        return;
    }

    if (autosaveTimer !== null && dirty.size > 0) {
        clearTimeout(autosaveTimer);
        autosaveTimer = null;
        runAutosave();
    }
}

const unsavedGrid = useUnsavedSource({
    label: () => guardLabel,
    isDirty: () => askingToLeave,
    isSubmitting: () => false,
    // «Guardar e continuar» que acaba num conflito fecha o diálogo e não sai: diz-se porquê.
    save: () => flushNow().then((saved) => {
        if (!saved && onlyConflictRemains() && askedExit !== null) {
            holdForConflict(askedExit);
        }

        return saved;
    }),
    // «Sair sem guardar»: nada se apaga — o rascunho local continua neste browser.
    discard: () => {
        if (autosaveTimer !== null) {
            clearTimeout(autosaveTimer);
            autosaveTimer = null;
        }

        staleOnLastSave = false;
    },
});

/**
 * «Onde ponho a nota?» (N9). A primeira caixa editável da grelha é a do «Conteúdo», e a
 * primeira nota escrita ia parar lá. Ao abrir, o foco vai para a primeira célula de nota vazia
 * que se pode escrever (ou a primeira, com o conteúdo selecionado) — com rato ou trackpad; num ecrã tátil abrir o teclado sozinho seria pior.
 * Nunca rouba o foco a algo que o professor já tenha escolhido, nem o põe numa célula fora do
 * ecrã: o que se escrevesse às cegas iria parar à nota de outro aluno.
 */
function focusFirstScoreCell(): void {
    firstFocusTimer = null;

    if (isReadOnly.value || typeof window.matchMedia !== 'function' || !window.matchMedia('(pointer: fine)').matches) {
        return;
    }

    if (document.activeElement !== null && document.activeElement !== document.body) {
        return;
    }

    // A primeira célula VAZIA: numa já preenchida, o cursor no fim juntava o que se escreve ao
    // que lá estava («34» + «1» = «341»). E o conteúdo vai selecionado: escrever substitui.
    const editable = [...(scrollTable.value?.querySelectorAll<HTMLInputElement>('input[data-cell]:not([disabled]):not([readonly])') ?? [])];
    // Sem bónus, sem quem entrou depois do elemento e sem linhas que não devem nota.
    const owed = editable.filter((input) => {
        const [row, column] = (input.getAttribute('data-cell') ?? '').split('-').map(Number);
        const student = props.students[row];
        const item = props.items[column];

        return student !== undefined && item !== undefined && !item.is_bonus && !student.joined_after_instrument && !owesNoMark(student, item);
    });
    const target = owed.find((input) => input.value.trim() === '') ?? owed[0];

    if (target === undefined || !isOnScreen(target)) {
        return;
    }

    target.focus({ preventScroll: true });
    target.select();
}

/** A caixa vê-se por inteiro: dentro da janela e da área que rola, e sem nada por cima. */
function isOnScreen(input: HTMLInputElement): boolean {
    const box = input.getBoundingClientRect();

    if (box.top < 0 || box.left < 0 || box.bottom > window.innerHeight || box.right > window.innerWidth) {
        return false;
    }

    const area = scrollContainer.value?.getBoundingClientRect();

    if (area !== undefined && area.width > 0 && (box.left < area.left || box.right > area.right)) {
        return false;
    }

    return typeof document.elementFromPoint !== 'function'
        || document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2) === input;
}

const nonAssessedStates = computed(() => props.states.filter((state) => !state.carries_value));

/**
 * ===================== O ESTADO DE UM ALUNO NO INSTRUMENTO =====================
 *
 * A student who missed the test missed all seventeen questions of it, and
 * choosing «AusJ» seventeen times is not a thing anybody does twice. This is a
 * SHORTCUT and nothing more: it writes the same per-item states the teacher
 * would have chosen by hand, through the same save, into the same cells. The
 * item remains the only source of truth, and an exception on one question is
 * still made on that question (§5).
 *
 * Which states may be applied to a whole instrument is not a list kept here —
 * it is «every state that does not carry a value». A state that carries one
 * needs a number per question, and a bulk action has no number to give (§3).
 */
const MIXED = '__mixed__';

const rowStates = computed(() => nonAssessedStates.value);

/**
 * What the whole row is, in one word.
 *
 * `MIXED` when the questions disagree, and it is shown as «Vários» rather than
 * resolved to whichever state happens to be commonest: a row with eight marks
 * and nine absences is not an absent row, and saying so would invite the
 * teacher to flatten it by accident (§6).
 */
function rowStateOf(student: Student): string {
    if (props.items.length === 0) {
        return 'pending';
    }

    const first = cell(student.enrollment_id, props.items[0].id).state;

    return props.items.every(
        (item) => cell(student.enrollment_id, item.id).state === first,
    )
        ? first
        : MIXED;
}

/** How many of this student's questions currently hold a mark. */
function markedCount(student: Student): number {
    return props.items.filter((item) => {
        const current = cell(student.enrollment_id, item.id);

        return current.state === 'assessed' && current.points !== null;
    }).length;
}

const pendingBulk = ref<{ student: Student; state: string; marked: number } | null>(null);

function onRowStateChange(student: Student, state: string): void {
    if (state === MIXED) {
        return;
    }

    const marked = markedCount(student);

    // Applying a state to a question that holds a mark REMOVES the mark: only an
    // assessed cell may carry a number, here and in RecordScores alike. Doing
    // that to eight questions at once, silently, is not a shortcut — it is a
    // loss. So it is asked about, and only when there is something to lose (§8).
    if (marked > 0 && state !== 'pending') {
        pendingBulk.value = { student, state, marked };

        return;
    }

    applyRowState(student, state);
}

function applyRowState(student: Student, state: string): void {
    commitPendingEdit();

    // Uma só entrada de histórico para a linha toda: anula-se e refaz-se em conjunto.
    const changes: UndoChange<CellValue>[] = [];

    for (const item of props.items) {
        const current = cell(student.enrollment_id, item.id);
        const before = snapshotOf(current);

        // «Por avaliar» clears what was never a classification and leaves alone
        // what was. A question the teacher marked 14 stays marked 14 — clearing
        // a row is undoing an absence, not undoing the correction (§7).
        if (state === 'pending' && current.state === 'assessed') {
            continue;
        }

        if (current.state === state) {
            continue;
        }

        current.state = state;

        if (state !== 'assessed') {
            current.points = null;
        }

        markDirty(student.enrollment_id, item.id);
        changes.push({ key: cellKey(student.enrollment_id, item.id), before, after: snapshotOf(current) });
    }

    const stateLabel = props.states.find((option) => option.value === state)?.label ?? state;

    gridHistory.record(`«${stateLabel}» em toda a linha de ${student.name}`, changes);
}

function confirmBulk(): void {
    if (pendingBulk.value !== null) {
        applyRowState(pendingBulk.value.student, pendingBulk.value.state);
        pendingBulk.value = null;
    }
}

const isCancelled = computed(() => props.instrument.status === 'cancelled');

// A closed correction is consulted, not edited. Enforced in RecordScores as
// well — disabling inputs is presentation, never access control.
// Quem só consulta a turma (observador, turma arquivada) vê a grelha sem a poder alterar: o
// servidor devolve `can_edit` e recusa a gravação de qualquer forma (SchoolClassPolicy::assess).
const canEditGrid = computed(() => props.can_edit !== false);
const isReadOnly = computed(() => isCancelled.value || props.instrument.is_completed || !canEditGrid.value);

const NO_LONGER_ATTENDING_TITLE = 'Lançar avaliações a este aluno exige uma autorização excecional, na página da turma.';

/** Porque está a linha fechada: a frase do servidor diz qual dos casos se aplica. */
function lockTitle(student: Student): string {
    return student.score_lock_reason ?? NO_LONGER_ATTENDING_TITLE;
}

/**
 * O motivo do bloqueio por escrito, aberto com toque ou teclado: o `title` não existe em ecrãs táteis.
 * Fechado por omissão, para não alargar a coluna do nome.
 */
const openLockReasons = reactive<Record<number, boolean>>({});

/** Quem já não frequenta a turma só se consulta; o servidor recusa a escrita de qualquer forma. */
function isRowLocked(student: Student): boolean {
    return student.accepts_scores === false;
}

// ------------------------------------------------------- Anular / Refazer (E16)
//
// Histórico das classificações DESTA grelha (turma + elemento: é uma página só, e some com ela).
// Cada entrada guarda, por célula, o valor antes e depois; uma ação em bloco (estado numa linha
// inteira) é uma só entrada. Anular/refazer escrevem o valor pelo caminho normal — a célula fica
// por guardar e a gravação automática/«Guardar» leva-a ao servidor com o seu lock_version, que
// volta a validar tudo (correção fechada, antigo aluno, cotação). Nada se calcula aqui por fora:
// subtotais, totais e menções recalculam-se dos valores das células, como em qualquer edição.
//
// Concorrência: antes de aplicar compara-se o valor atual da célula com o esperado; se divergiu
// (outro separador, resposta do servidor), não se aplica e avisa-se.
//
// Atalhos (Ctrl/Cmd+Z, Ctrl/Cmd+Shift+Z, Ctrl+Y): nunca roubam o Ctrl+Z nativo a quem escreve texto.
// Só atuam sobre a grelha quando o foco NÃO está num campo de texto (botões, seletores, corpo da
// página) ou quando está numa caixa de nota SEM edição por confirmar (acabou de entrar nela, ou de
// confirmar com Enter). Com texto por confirmar na caixa, ou noutro campo (observações, conteúdo da
// pergunta, diálogos), o Ctrl+Z é do browser.
type CellValue = { state: string; points: number | null; reason: string | null };

const snapshotOf = (current: Cell): CellValue => ({ state: current.state, points: current.points, reason: current.reason });

function cellSuffix(item: Item): string {
    return props.items.length > 1 ? ` em ${item.code}` : '';
}

const gridHistory = useUndoHistory<CellValue>({
    read: (key) => snapshotOf(cells[key] ?? { state: 'pending', points: null, reason: null, lock_version: 0 }),
    apply: (key, value) => {
        const target = (cells[key] ??= { state: 'pending', points: null, reason: null, lock_version: 0 });

        target.state = value.state;
        target.points = value.points;
        target.reason = value.reason;
        delete invalidRaw[key];

        if (editing.value?.key === key) {
            editing.value = null;
        }

        markKeyDirty(key);
    },
    refuse: (changes) => {
        if (isReadOnly.value) {
            return 'A correção está em modo de consulta.';
        }

        const locked = changes.find((change) => {
            const student = props.students.find((entry) => entry.enrollment_id === Number(change.key.split(':')[0]));

            return student === undefined || isRowLocked(student);
        });

        return locked === undefined ? null : 'Esta linha não aceita classificações.';
    },
});

/** O que o professor escreve numa caixa só entra no histórico ao confirmar (sair da caixa ou Enter). */
let pendingEdit: { key: string; before: CellValue; label: string } | null = null;

function beginPendingEdit(key: string, student: Student, item: Item, current: Cell): void {
    if (pendingEdit?.key === key) {
        return;
    }

    commitPendingEdit();
    pendingEdit = { key, before: snapshotOf(current), label: `nota de ${student.name}${cellSuffix(item)}` };
}

function commitPendingEdit(): void {
    if (pendingEdit === null) {
        return;
    }

    const { key, before, label } = pendingEdit;

    pendingEdit = null;

    if (cells[key] !== undefined) {
        gridHistory.record(label, [{ key, before, after: snapshotOf(cells[key]) }]);
    }
}

const undoNotice = ref<string | null>(null);
let undoNoticeTimer: ReturnType<typeof setTimeout> | null = null;

function announceUndo(message: string): void {
    undoNotice.value = message;

    if (undoNoticeTimer !== null) {
        clearTimeout(undoNoticeTimer);
    }

    undoNoticeTimer = setTimeout(() => {
        undoNotice.value = null;
        undoNoticeTimer = null;
    }, 6000);
}

function stepHistory(direction: 'undo' | 'redo'): void {
    if (isReadOnly.value) {
        return;
    }

    commitPendingEdit();

    const outcome = direction === 'undo' ? gridHistory.undo() : gridHistory.redo();

    if (outcome.status === 'applied') {
        announceUndo(`${direction === 'undo' ? 'Anulado' : 'Refeito'}: ${outcome.label}.`);
    } else if (outcome.status === 'conflict') {
        announceUndo(`Esta classificação mudou entretanto — não foi ${direction === 'undo' ? 'anulada' : 'refeita'} (${outcome.label}).`);
    } else if (outcome.status === 'refused') {
        announceUndo(outcome.reason);
    }
}

function onUndoShortcut(event: KeyboardEvent): void {
    const action = undoShortcutFor(event);

    if (action === null || event.defaultPrevented || isReadOnly.value) {
        return;
    }

    const target = event.target;

    if (target instanceof HTMLElement && target.closest('[role="dialog"], [role="alertdialog"]') !== null) {
        return;
    }

    const isGridCell = target instanceof HTMLInputElement && target.hasAttribute('data-cell');

    if (isTextEditingTarget(target) && !(isGridCell && pendingEdit === null)) {
        return;
    }

    event.preventDefault();
    stepHistory(action);
}

onMounted(() => window.addEventListener('keydown', onUndoShortcut));

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onUndoShortcut);
    gridHistory.clear();

    if (undoNoticeTimer !== null) {
        clearTimeout(undoNoticeTimer);
    }
});

// Outro elemento na mesma instância da página: o histórico do anterior não vale aqui.
watch(() => props.instrument.ulid, () => gridHistory.clear());

// ------------------------------------------------------- «Conteúdo» de cada pergunta
//
// O que cada pergunta avalia («Texto narrativo», «Inferências»…), em instrument_items.label. É metadado
// pedagógico e não classificação: por isso pode registar-se com a correção concluída (a gravação é um PUT
// à parte, uma pergunta de cada vez, ao sair da célula) e só o elemento anulado fica de fora, onde a linha
// mostra o que já estava registado, sem inputs. Não entra em `cells`, subtotais, totais nem `dirty`.
//
// Numa importação do Intuitivo o rótulo é igual ao código («Item 1»): isso não é conteúdo, e a célula
// começa vazia; só um rótulo diferente do código conta como conteúdo registado.
function initialContent(item: Item): string {
    return item.label !== null && item.label !== item.code ? item.label : '';
}

const contentLabels = reactive<Record<number, string>>(Object.fromEntries(props.items.map((item) => [item.id, initialContent(item)])));
const contentSaved = reactive<Record<number, string>>({ ...contentLabels });
const contentBusy = reactive<Record<number, boolean>>({});
const contentError = ref<string | null>(null);

/** Um só PUT com várias perguntas; ao falhar, cada uma volta ao que estava gravado. */
function putContents(entries: Record<number, string>, onDone?: () => void): void {
    const ids = Object.keys(entries).map(Number);

    for (const id of ids) {
        contentBusy[id] = true;
    }

    contentError.value = null;

    queuePageWrite((done) => router.put(`/instruments/${props.instrument.ulid}/items/labels`, { labels: entries }, {
        preserveScroll: true,
        preserveState: true,
        only: [],
        onSuccess: () => {
            for (const id of ids) {
                contentSaved[id] = entries[id];
            }

            onDone?.();
        },
        onError: (errors) => {
            for (const id of ids) {
                contentLabels[id] = contentSaved[id] ?? '';
            }

            contentError.value = Object.values(errors)[0] ?? 'Não foi possível guardar o conteúdo.';
        },
        onFinish: () => {
            for (const id of ids) {
                contentBusy[id] = false;
            }

            done();
        },
    }));
}

function saveContent(item: Item): void {
    const value = (contentLabels[item.id] ?? '').trim();

    contentLabels[item.id] = value;

    if (value === (contentSaved[item.id] ?? '') || contentBusy[item.id]) {
        return;
    }

    putContents({ [item.id]: value });
}

// ------------------------------------------------------- «Aprendizagens» de cada pergunta
//
// As entradas da biblioteca pessoal que cada questão avalia, com identidade (nunca pelo texto do
// «Conteúdo»). Como o «Conteúdo», é metadado pedagógico: grava-se também com a correção concluída, não
// entra no cálculo e vai pela fila das outras gravações da página. Só existe com a funcionalidade ligada.
const learningLinks = reactive<Record<string, ItemLearningLink[]>>({ ...(props.learnings?.links ?? {}) });
const learningItem = ref<Item | null>(null);
const learningOpen = ref(false);
const learningBusy = ref(false);
const learningError = ref<string | null>(null);

/** Cada abertura do seletor tem um número: a resposta de uma gravação antiga não fecha o seguinte. */
let learningRequest = 0;

function openLearnings(item: Item): void {
    learningRequest++;
    learningItem.value = item;
    learningError.value = null;
    learningOpen.value = true;
}

function saveLearnings(payload: { entries: string[]; seenLinks: string[]; removeLinks: string[] }): void {
    const item = learningItem.value;
    const itemUlid = item?.ulid;

    if (!itemUlid) {
        return;
    }

    learningBusy.value = true;
    learningError.value = null;
    const request = learningRequest;
    queuePageWrite((done) => {
        void saveItemLearnings(props.instrument.ulid, itemUlid, payload.entries, payload.seenLinks, payload.removeLinks).then((result) => {
            learningBusy.value = false;

            if (!('error' in result)) {
                learningLinks[itemUlid] = result.links;
            }

            // Só o seletor que pediu a gravação reage a ela.
            if (request === learningRequest) {
                if ('error' in result) {
                    learningError.value = result.error;
                } else {
                    learningOpen.value = false;
                }
            }

            done();
        });
    });
}

// As perguntas por ordem de coluna (as de um grupo seguem-se às do anterior), só as que têm input.
const contentItems = computed<Item[]>(() => columns.value.flatMap((column) => (column.item ? [column.item] : [])));

const contentBulkQuestions = computed<BulkQuestion[]>(() =>
    contentItems.value.map((item) => ({
        id: item.id,
        code: item.code,
        groupIndex: item.group_index ?? 0,
        content: (contentLabels[item.id] ?? '').trim(),
    })),
);
const contentBulkGroups = computed(() => sections.value.map((section) => ({ index: section.index, label: section.label })));
const contentBulkOpen = ref(false);

function applyContentToMany(payload: { ids: number[]; content: string }): void {
    const entries: Record<number, string> = {};

    for (const id of payload.ids) {
        contentLabels[id] = payload.content;
        entries[id] = payload.content;
    }

    putContents(entries, () => {
        contentBulkOpen.value = false;
    });
}

/**
 * Ctrl+Shift+↓ numa célula de conteúdo copia-o para a pergunta seguinte, se esta estiver vazia (nunca
 * substitui o que lá está), grava as duas num só PUT e passa o foco à seguinte. Fora da grelha de notas:
 * os inputs de conteúdo não têm data-cell, e o atalho exige as três teclas, que a navegação ignora.
 */
function copyContentToNext(event: KeyboardEvent, item: Item): void {
    const position = contentItems.value.findIndex((candidate) => candidate.id === item.id);
    const next = contentItems.value[position + 1];
    const value = (contentLabels[item.id] ?? '').trim();

    event.preventDefault();

    if (!next) {
        return;
    }

    const nextInput = (event.target as HTMLElement).closest('tr')?.querySelector<HTMLInputElement>(`[data-content-item="${next.id}"]`);

    if (value !== '' && (contentLabels[next.id] ?? '').trim() === '' && !contentBusy[item.id] && !contentBusy[next.id]) {
        contentLabels[item.id] = value;
        contentLabels[next.id] = value;
        putContents({ [item.id]: value, [next.id]: value });
    }

    nextInput?.focus();
}

function leaveContentInput(event: Event): void {
    (event.target as HTMLInputElement).blur();
}

const cancelDialogOpen = ref(false);

/**
 * Concluir e anular: o que está por guardar vai primeiro, e o pedido parte depois com os seus
 * retornos (fechar o diálogo, mostrar os erros) — repetir a visita intercetada perdia-os.
 */
function afterSaving(path: string, send: () => void): void {
    // Ocupado desde a confirmação: enquanto as notas vão primeiro (rede lenta) os botões do
    // diálogo não podem prometer um «Cancelar» que já não cancela (#500, R3). Se a saída ficar
    // retida (holdForConflict, askBeforeLeaving), volta a ficar livre.
    workflowBusy.value = true;

    const proceed = (): void => {
        savingBeforeSend.value = false;
        passingTheGuard(send);
    };

    if (!hasUnsavedWork()) {
        proceed();

        return;
    }

    savingBeforeSend.value = true;
    saveThenLeave({ words: exitWords(path), proceed });
}
const cancelForm = useForm<{ reason: string }>({ reason: '' });

function openCancelDialog(): void {
    cancelForm.reset();
    cancelForm.clearErrors();
    cancelDialogOpen.value = true;
}

function submitCancel(): void {
    const path = `/instruments/${props.instrument.ulid}/cancel`;

    afterSaving(path, () => cancelForm.post(path, {
        preserveScroll: true,
        onSuccess: () => {
            cancelDialogOpen.value = false;
        },
        onFinish: () => {
            workflowBusy.value = false;
        },
    }));
}

// ------------------------------------------------- correction workflow

const completeDialogOpen = ref(false);
const reopenDialogOpen = ref(false);
const workflowBusy = ref(false);
/** As notas por gravar vão à frente do pedido confirmado: o diálogo diz-o. */
const savingBeforeSend = ref(false);

/**
 * Why «Concluir correção» is refused, in a sentence.
 *
 * This used to live only in the button's `title`. A `title` on a DISABLED
 * button is very nearly invisible: browsers suppress pointer events on disabled
 * form controls, so the native tooltip usually never appears — which left a grey
 * button, no explanation, and a teacher with no way to find out what was wrong.
 * It is rendered on the page now, and the `title` is kept only as a bonus.
 */
/**
 * Todos os alunos a quem o elemento se aplicaria estão bloqueados por já não frequentarem a turma. Não é o
 * caso de «não havia ninguém inscrito» (esse mantém a sua frase): aqui há alunos, e é o bloqueio que os fecha.
 */
const allStudentsLocked = computed(
    () =>
        // Pelo menos um aluno a quem o elemento se aplicaria (já estava inscrito na data e frequentava) está
        // bloqueado…
        props.students.some((student) => isRowLocked(student) && !student.joined_after_instrument && !isNotAttending(student)) &&
        // …e todos os outros ou estão bloqueados, ou entraram depois, ou não frequentavam nessa data.
        props.students.every((student) => isRowLocked(student) || student.joined_after_instrument || isNotAttending(student)),
);

/** Inscrito na data, mas sem frequentar a disciplina (dito pelo servidor). */
function isNotAttending(student: Student): boolean {
    return props.points?.[String(student.enrollment_id)]?.not_attending === true;
}

/** Porque é que o elemento não se aplica a ninguém: a inscrição posterior e a não frequência não são a mesma coisa. */
function nobodyCoveredReason(): string {
    const dated = `Esta avaliação está datada de ${appliedOnLabel.value}`;
    const notAttending = props.students.filter((student) => isNotAttending(student)).length;
    const fix = 'Corrija a data da avaliação em «Editar elemento de avaliação».';

    if (notAttending === 0) {
        // A MESMA data, escrita da MESMA maneira que no cabeçalho: a mesma página não pode escrever a
        // mesma data de duas formas diferentes.
        return `${dated} e nenhum aluno da turma estava inscrito nessa data, por isso não se aplica a ninguém. ${fix}`;
    }

    if (notAttending === props.students.length) {
        return `${dated} e nenhum aluno da turma frequentava a disciplina nessa data, por isso não se aplica a ninguém. Se a data estiver errada, corrija-a em «Editar elemento de avaliação».`;
    }

    // Mais do que uma causa: dizem-se as que há. Quem não entrou depois nem está sem frequentar, já tinha saído.
    const uncovered = props.students.filter((student) => isNotCovered(student) && !isNotAttending(student));
    const causes = [
        'não frequentavam a disciplina',
        ...(uncovered.some((student) => student.joined_after_instrument) ? ['ainda não estavam inscritos'] : []),
        ...(uncovered.some((student) => !student.joined_after_instrument) ? ['já tinham saído da turma'] : []),
    ];
    const listed = `${causes.slice(0, -1).join(', ')}${causes.length > 1 ? ' ou ' : ''}${causes[causes.length - 1]}`;

    return `${dated} e não se aplica a ninguém: nessa data, os alunos da turma ${listed}. Se a data estiver errada, corrija-a em «Editar elemento de avaliação».`;
}

const completeBlockedReason = computed<string | null>(() => {
    if (props.instrument.is_completed || isCancelled.value) {
        return null;
    }

    // Saving first, because completeness is about what is persisted — a cell
    // resolved on screen but not yet sent genuinely does not count yet.
    if (dirtyCount.value > 0) {
        return 'As alterações têm de ser guardadas antes de concluir a correção.';
    }

    if (props.instrument.can_complete) {
        return null;
    }

    // Nobody the instrument applies to, which is a different refusal entirely
    // and the one that used to read «Faltam resolver 0 resultados».
    //
    // An instrument is applicable to a student who was enrolled by the day it
    // was applied. Date it before the class existed — an August date on a year
    // that starts in September — and it applies to nobody, so there is nothing
    // to resolve and nothing to conclude. The count was telling the truth; it
    // was answering a question nobody had asked (§2).
    if (props.instrument.applicable_count === 0) {
        if (allStudentsLocked.value) {
            return 'Todos os alunos deste elemento de avaliação já saíram da turma, por isso as pontuações estão bloqueadas e não há nada a concluir.';
        }

        return nobodyCoveredReason();
    }

    const count = props.instrument.pending_count;

    // Never «faltam 0»: if the count is zero the refusal is not about counting,
    // and saying so would send the teacher looking for a row that is not there.
    if (count <= 0) {
        return 'Esta avaliação ainda não pode ser concluída. Verifique a data da avaliação e os alunos a que se aplica.';
    }

    return count === 1
        ? 'Falta resolver 1 resultado antes de concluir a correção.'
        : `Faltam resolver ${count} resultados antes de concluir a correção.`;
});

/** «Marta Tomás» · «Marta e Rui» · «A, B, C e mais 2». */
const pendingNamesText = computed<string | null>(() => {
    const names = props.instrument.pending_students;

    if (names.length === 0) {
        return null;
    }

    if (names.length === 1) {
        return names[0];
    }

    if (names.length <= 3) {
        return `${names.slice(0, -1).join(', ')} e ${names[names.length - 1]}`;
    }

    return `${names.slice(0, 3).join(', ')} e mais ${names.length - 3}`;
});

const applicableIsZero = computed(() => props.instrument.applicable_count === 0 && dirtyCount.value === 0);

const completeHint = computed(
    () =>
        completeBlockedReason.value ??
        (hasInvalidCell.value ? 'Há classificações inválidas.' : null) ??
        (props.instrument.completion?.state === 'bonus_only'
            ? 'Só falta decidir o bónus: concluir pede confirmação de que não foi atribuído.'
            : 'Declarar a correção concluída.'),
);

/** The other half of the same problem: a disabled Guardar that explains nothing. */
const saveHint = computed(() => {
    if (hasInvalidCell.value) {
        return 'Há classificações inválidas.';
    }

    if (hasOverMaxCell.value) {
        return 'Há notas acima da cotação máxima.';
    }

    if (dirtyCount.value === 0) {
        return 'Nada por guardar.';
    }

    return dirtyCount.value === 1 ? 'Guardar 1 alteração.' : `Guardar ${dirtyCount.value} alterações.`;
});

/**
 * O gesto «arrumar» (DESIGN.md §Movimento): fechar a correção não dispara
 * um toast — escreve-se, em serifa itálica, «Arrumado — guardado às H:MM»
 * ao lado do estado, a assentar com o easing único. É a página a ficar
 * visívelmente mais leve, não uma notificação por cima dela.
 */
const justCompleted = ref(false);

const completedAtLabel = computed(() => {
    if (props.instrument.completed_at === null) {
        return null;
    }

    return new Intl.DateTimeFormat('pt-PT', {
        hour: 'numeric',
        minute: '2-digit',
        timeZone: 'Europe/Lisbon',
    }).format(new Date(props.instrument.completed_at));
});

/** Só faltam bónus: a conclusão pede a confirmação de que esses alunos não receberam bónus. */
const bonusOnly = computed(() => props.instrument.completion?.state === 'bonus_only');


function isNoBonusCell(student: Student, item: Item): boolean {
    const current = cell(student.enrollment_id, item.id);

    return item.is_bonus && current.reason === BONUS_NOT_AWARDED && current.state === 'assessed' && current.points === 0;
}

const bonusDialogQuestion = computed(() => {
    const completion = props.instrument.completion;

    if (completion === undefined || completion.bonus_pending.length === 0) {
        return null;
    }

    const students = completion.bonus_pending_students;
    const subject = students === 1 ? 'Existe 1 aluno' : `Existem ${students} alunos`;
    const names = completion.bonus_pending.map((entry) => `«${entry.label ?? entry.code}»`);
    const itemsText =
        names.length === 1
            ? `no item de bónus ${names[0]}`
            : `nos itens de bónus ${names.slice(0, -1).join(', ')} e ${names[names.length - 1]}`;

    return `${subject} sem pontuação atribuída ${itemsText}. Pretende concluir a correção considerando que ${students === 1 ? 'este aluno não recebeu' : 'estes alunos não receberam'} bónus?`;
});

function bonusEntrySummary(entry: { students: number; cells: number }): string {
    const students = entry.students === 1 ? '1 aluno' : `${entry.students} alunos`;
    const cells = entry.cells === 1 ? '1 célula' : `${entry.cells} células`;

    return `${students} · ${cells} por preencher`;
}

/** «Voltar à correção»: fecha o diálogo e leva o foco à primeira célula de bónus por preencher. */
function backToCorrection(): void {
    completeDialogOpen.value = false;

    const pendingCodes = new Set((props.instrument.completion?.bonus_pending ?? []).map((entry) => entry.code));

    for (const [rowIndex, student] of props.students.entries()) {
        if (isRowLocked(student) || student.joined_after_instrument) {
            continue;
        }

        for (const [columnIndex, item] of props.items.entries()) {
            if (!item.is_bonus || (pendingCodes.size > 0 && !pendingCodes.has(item.code)) || !isPendingCell(student, item) || owesNoMark(student, item)) {
                continue;
            }

            // Depois de o diálogo devolver o foco ao botão que o abriu.
            window.setTimeout(() => document.querySelector<HTMLInputElement>(`[data-cell="${rowIndex}-${columnIndex}"]`)?.focus(), 50);

            return;
        }
    }
}

function completeCorrection(): void {
    const payload = bonusOnly.value
        ? { confirm_empty_bonus: true, bonus_fingerprint: props.instrument.completion?.bonus_fingerprint ?? null }
        : {};

    const path = `/instruments/${props.instrument.ulid}/complete`;

    afterSaving(path, () => router.post(path, payload, {
        preserveScroll: true,
        onStart: () => (workflowBusy.value = true),
        onSuccess: () => (justCompleted.value = true),
        onFinish: () => {
            workflowBusy.value = false;
            completeDialogOpen.value = false;
        },
    }));
}

function reopenCorrection(): void {
    router.post(`/instruments/${props.instrument.ulid}/reopen`, {}, {
        preserveScroll: true,
        onStart: () => (workflowBusy.value = true),
        onFinish: () => {
            workflowBusy.value = false;
            reopenDialogOpen.value = false;
        },
    });
}

function revertCancellation(): void {
    router.post(`/instruments/${props.instrument.ulid}/revert-cancellation`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="instrument.title" />

    <div class="space-y-4 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-start gap-3">
                    <Heading :title="instrument.title" :description="`${instrument.class_label} · ${instrument.period} · ${appliedOnLabel}`" />
                    <Badge class="mt-1" variant="secondary" :class="statusToneClasses(instrument.status)">{{ instrument.status_label }}</Badge>
                </div>
                <!-- A closed correction is consulted, not edited. -->
                <p v-if="instrument.is_completed && !isCancelled" class="text-sm text-muted-foreground">
                    Correção concluída — em modo de consulta.
                </p>
                <p
                    v-if="justCompleted && completedAtLabel"
                    class="ink-settle font-serif text-sm italic text-muted-foreground"
                >Arrumado — guardado às {{ completedAtLabel }}.</p>
                <Link
                    v-if="cameFromAssessments"
                    :href="`/assessments/${instrument.ulid}`"
                    class="text-sm text-muted-foreground hover:underline"
                >
                    ← Voltar a Grelhas de correção
                </Link>
                <Link
                    v-else-if="cameFromCalendar"
                    :href="`/calendar?month=${calendarMonth}`"
                    class="text-sm text-muted-foreground hover:underline"
                >
                    ← Voltar ao Calendário
                </Link>
                <Link v-else :href="`/classes/${instrument.class_ulid}`" class="text-sm text-muted-foreground hover:underline">
                    ← Voltar à turma
                </Link>
                <InstrumentTabs :ulid="instrument.ulid" active="grid" :cancelled="isCancelled" />
            </div>
            <div v-if="!isCancelled" class="flex flex-wrap items-center justify-end gap-3">
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <!--
                      A real anchor, not an Inertia Link: this returns a file,
                      and a client-side navigation would try to render it.
                    -->
                    <a
                        v-if="instrument.status !== 'draft'"
                        :href="`/instruments/${instrument.ulid}/grelha`"
                        class="text-sm text-muted-foreground hover:underline"
                    >
                        Descarregar grelha
                    </a>
                    <!-- A folha com as classificações atribuídas e os totais por
                         domínio — não a grelha em branco acima, que se preenche offline. -->
                    <a
                        v-if="instrument.status !== 'draft'"
                        :href="`/instruments/${instrument.ulid}/grelha/resultados`"
                        class="text-sm text-muted-foreground hover:underline"
                        data-testid="download-results"
                    >
                        Exportar resultados (Excel)
                    </a>
                    <Link v-if="canEditGrid" :href="`/instruments/${instrument.ulid}/edit`" class="text-sm text-muted-foreground hover:underline">
                        Editar elemento de avaliação
                    </Link>
                    <ShareInstrumentDialog
                        v-if="sharingSummary || accountSharingSummary"
                        :instrument-ulid="instrument.ulid"
                        :summary="sharingSummary"
                        :sharing="sharing"
                        :account-summary="accountSharingSummary"
                        :account-sharing="accountSharing"
                        :schedule="queuePageWrite"
                    />
                </div>
                <div v-if="canEditGrid" class="flex flex-wrap items-center justify-end gap-3 border-l border-border pl-3">
                    <DeleteInstrumentButton v-if="can_delete" :ulid="instrument.ulid" :title="instrument.title" />
                    <Button v-if="!instrument.is_completed" type="button" variant="ghost" size="sm" class="text-muted-foreground" @click="openCancelDialog">
                        Anular elemento de avaliação
                    </Button>

                    <template v-if="instrument.is_completed">
                        <Button type="button" variant="outline" size="sm" @click="reopenDialogOpen = true">
                            Reabrir correção
                        </Button>
                    </template>

                    <template v-else>
                        <!-- Desfazer / Refazer (E16): discretos, ao lado do estado da gravação. «Desfazer», e não
                             «Anular», para não se confundir com «Anular elemento de avaliação» na mesma barra (N6). -->
                        <div class="flex items-center gap-0.5" role="group" aria-label="Desfazer e refazer classificações">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="text-muted-foreground"
                                :disabled="!gridHistory.canUndo.value"
                                :title="gridHistory.undoLabel.value ? `Desfazer: ${gridHistory.undoLabel.value} (Ctrl+Z)` : 'Nada para desfazer (Ctrl+Z)'"
                                aria-keyshortcuts="Control+Z Meta+Z"
                                data-testid="grid-undo"
                                @click="stepHistory('undo')"
                            >
                                <Undo2 class="size-4" aria-hidden="true" /> Desfazer
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="text-muted-foreground"
                                :disabled="!gridHistory.canRedo.value"
                                :title="gridHistory.redoLabel.value ? `Refazer: ${gridHistory.redoLabel.value} (Ctrl+Y)` : 'Nada para refazer (Ctrl+Y)'"
                                aria-keyshortcuts="Control+Y Control+Shift+Z Meta+Shift+Z"
                                data-testid="grid-redo"
                                @click="stepHistory('redo')"
                            >
                                <Redo2 class="size-4" aria-hidden="true" /> Refazer
                            </Button>
                        </div>
                        <span class="max-w-64 truncate text-xs text-muted-foreground" role="status" aria-live="polite" data-testid="undo-notice">{{ undoNotice }}</span>
                        <!-- Um só estado de cada vez (D4); o detalhe — nº de alterações ou motivo do
                             erro — fica numa linha secundária, ligada ao estado por aria-describedby. -->
                        <span class="flex flex-col leading-tight">
                            <span
                                v-if="autosaveStatus"
                                class="text-sm"
                                :class="autosaveState?.kind === 'error' ? 'text-destructive' : autosaveState?.kind === 'dirty' ? 'text-amber-700 dark:text-amber-400' : 'text-muted-foreground'"
                                role="status"
                                aria-live="polite"
                                :aria-describedby="autosaveDetail ? 'autosave-detail' : undefined"
                                data-testid="autosave-status"
                            >
                                {{ autosaveStatus }}
                            </span>
                            <span
                                v-if="autosaveStatus && autosaveDetail"
                                id="autosave-detail"
                                class="text-xs"
                                :class="autosaveState?.kind === 'error' ? 'text-destructive' : 'text-muted-foreground'"
                                data-testid="autosave-detail"
                            >
                                {{ autosaveDetail }}
                            </span>
                        </span>
                        <span v-if="hasOverMaxCell" class="text-sm text-destructive">
                            Há notas acima da cotação máxima
                        </span>
                        <span v-if="hasInvalidCell" class="text-sm text-destructive">
                            Há classificações inválidas
                        </span>
                        <Button :disabled="dirtyCount === 0 || saving || hasOverMaxCell || hasInvalidCell" :title="saveHint" @click="save">
                            <Save class="size-4" /> Guardar
                        </Button>
                        <!-- Deliberately separate from Guardar: saving persists
                             work, completing declares it over. -->
                        <Button
                            type="button"
                            variant="secondary"
                            :disabled="!instrument.can_complete || dirtyCount > 0 || hasInvalidCell"
                            :title="completeHint"
                            @click="completeDialogOpen = true"
                        >
                            <CheckCircle2 class="size-4" /> Concluir correção
                        </Button>
                    </template>
                </div>
            </div>
        </div>

        <section class="space-y-2" aria-label="Proteção das alterações locais">
            <div
                v-if="staleNotice.length > 0"
                ref="staleNoticeElement"
                class="flex flex-wrap items-start justify-between gap-3 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950"
                role="alert"
                data-testid="stale-notice"
            >
                <div>
                    <p v-if="heldBack" class="font-semibold">{{ heldBack }}.</p>
                    <p><strong>Alterado noutro sítio entretanto: ficou o valor gravado aí.</strong> Para manter o seu, volte a escrevê-lo.</p>
                    <ul>
                        <li v-for="conflict in staleNotice" :key="conflict.key">{{ conflict.text }}</li>
                    </ul>
                </div>
                <Button type="button" variant="outline" @click="dismissConflicts">Fechar</Button>
            </div>
            <div
                v-if="recoverableDraft && !isReadOnly"
                class="flex flex-wrap items-center justify-between gap-3 rounded-md border px-4 py-3 text-sm"
                :class="draftStructureChanged ? 'border-amber-300 bg-amber-50 text-amber-950' : 'border-sky-300 bg-sky-50 text-sky-950'"
                role="status"
            >
                <p v-if="draftStructureChanged" class="min-w-0">
                    <strong>Encontrámos alterações não guardadas desta grelha, de uma versão anterior do elemento de avaliação.</strong>
                    {{ recoverableDraftCount }}
                    {{ recoverableDraftCount === 1 ? 'célula' : 'células' }}, de {{ recoverableDraftDate }}.
                    A estrutura das perguntas mudou entretanto: pode recuperá-las, mas confira os valores antes de guardar.
                    <span v-if="ignoredDraftCount > 0">
                        {{ ignoredDraftCount }}
                        {{ ignoredDraftCount === 1 ? 'célula pertence' : 'células pertencem' }}
                        a perguntas ou alunos que já não existem e {{ ignoredDraftCount === 1 ? 'será ignorada' : 'serão ignoradas' }}.
                    </span>
                </p>
                <p v-else>
                    <strong>Encontrámos alterações não guardadas desta grelha.</strong>
                    {{ recoverableDraftCount }}
                    {{ recoverableDraftCount === 1 ? 'célula' : 'células' }}, de {{ recoverableDraftDate }}.
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="safeDraftCount > 0" type="button" size="sm" @click="recoverDraft">
                        Recuperar {{ safeDraftCount }} {{ safeDraftCount === 1 ? 'alteração' : 'alterações' }}
                    </Button>
                    <Button type="button" variant="outline" size="sm" @click="discardDraft">Ignorar rascunho</Button>
                </div>
                <div v-if="differingDraftCells.length > 0" class="basis-full" data-testid="draft-differences">
                    <p>
                        <strong>Rascunho com {{ differingDraftCells.length }} {{ differingDraftCells.length === 1 ? 'valor diferente' : 'valores diferentes' }} do que está {{ differingDraftCells.every((entry) => entry.shown.startsWith('gravado')) ? 'gravado' : 'na grelha' }}.</strong>
                        {{ differingDraftCells.length === 1 ? 'Não é substituído' : 'Não são substituídos' }} sem escolha.
                        <Button type="button" variant="link" size="sm" :aria-expanded="showDraftDifferences" @click="draftDifferencesToggle = !showDraftDifferences">
                            {{ showDraftDifferences ? 'Ocultar' : 'Ver' }}
                        </Button>
                        <Button v-if="differingDraftCells.length > 1" type="button" variant="outline" size="sm" @click="keepAllCurrentValues">
                            Manter todos os atuais
                        </Button>
                    </p>
                    <ul v-if="showDraftDifferences" class="mt-1 max-h-64 space-y-2 overflow-y-auto">
                        <li v-for="difference in differingDraftCells" :key="difference.key" class="flex flex-wrap items-center gap-2">
                            <span>{{ difference.name }}: rascunho {{ difference.draft }}; {{ difference.shown }}.</span>
                            <Button type="button" variant="outline" size="sm" @click="useDraftValue(difference.key)">Usar o do rascunho</Button>
                            <Button type="button" variant="outline" size="sm" @click="keepCurrentValue(difference.key)">Manter o atual</Button>
                        </li>
                    </ul>
                </div>
            </div>

            <div
                v-if="expiredDraftCount > 0"
                class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-slate-300 bg-slate-50 px-4 py-2 text-sm text-slate-700"
                role="status"
                data-testid="draft-expired"
            >
                <p>
                    {{ expiredDraftCount === 1 ? 'Foi apagada 1 alteração não guardada' : `Foram apagadas ${expiredDraftCount} alterações não guardadas` }}
                    há mais de 30 dias neste browser. O que está gravado não mudou.
                </p>
                <Button type="button" variant="ghost" size="sm" @click="expiredDraftCount = 0">Fechar</Button>
            </div>

            <div
                v-if="incompatibleDraftExists"
                class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-slate-300 bg-slate-50 px-4 py-3 text-sm text-slate-900"
                role="status"
            >
                <p>Existe um rascunho de uma versão anterior desta grelha e não pode ser aplicado automaticamente.</p>
                <Button type="button" variant="outline" size="sm" @click="discardDraft">Descartar rascunho</Button>
            </div>

            <div
                v-if="!isOnline"
                class="flex items-center gap-2 rounded-md border border-rose-300 bg-rose-50 px-4 py-2 text-sm text-rose-900"
                role="status"
            >
                <WifiOff class="size-4 shrink-0" />
                <span>
                    Sem ligação<span v-if="dirtyCount"> · {{ dirtyCount }} {{ dirtyCount === 1 ? 'alteração protegida' : 'alterações protegidas' }} neste dispositivo</span>
                </span>
            </div>

            <div
                v-if="otherEditingTabs.size > 0"
                class="rounded-md border border-violet-300 bg-violet-50 px-4 py-2 text-sm text-violet-950"
                role="status"
            >
                Esta grelha está também a ser editada noutro separador.
            </div>
        </section>

        <!--
          Why the correction cannot be closed, on the page and by name.

          A count told the teacher that one of six rows was unresolved; finding
          which one was theirs to do. Naming them turns a refusal into an
          instruction. It never says «faltou» — an absence is an event the
          teacher records, and «por avaliar» is only the decision still owed.
        -->
        <div
            v-if="completeBlockedReason"
            class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"
            role="status"
        >
            <p class="font-medium">{{ completeBlockedReason }}</p>
            <p v-if="allStudentsLocked && applicableIsZero && enrollmentExceptions" class="mt-0.5" data-testid="all-locked-path">
                <template v-if="enrollmentExceptions.can_grant">
                    Indique a data de saída de cada aluno ou dê uma autorização excecional, em «Alunos que já não integram a turma».
                    <Link :href="enrollmentExceptions.url" class="font-medium underline" data-testid="all-locked-link">{{ enrollmentExceptions.url.endsWith('/enrollment-exceptions') ? 'Abrir «Autorizações excecionais»' : 'Abrir a página da turma' }}</Link>
                </template>
                <template v-else-if="enrollmentExceptions.granted_by_owner">
                    Nesta organização, a data de saída e as autorizações excecionais são dadas pelo responsável da organização: peça-lhe que as indique.
                </template>
                <template v-else>
                    A data de saída e as autorizações excecionais são indicadas por quem leciona a turma.
                </template>
            </p>
            <p v-if="pendingNamesText" class="mt-0.5">
                Por avaliar: <strong>{{ pendingNamesText }}</strong>.
            </p>
            <p v-if="pendingNamesText" class="mt-0.5 text-xs">
                Falta registar uma classificação ou escolher um estado no seletor da linha.
            </p>
        </div>

        <div v-if="isCancelled" class="flex items-center justify-between rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <span>Elemento de avaliação anulado — motivo: {{ instrument.cancellation_reason }}</span>
            <div v-if="canEditGrid" class="flex items-center gap-2">
                <DeleteInstrumentButton v-if="can_delete" :ulid="instrument.ulid" :title="instrument.title" />
                <Button type="button" variant="outline" size="sm" @click="revertCancellation">
                    Reverter anulação
                </Button>
            </div>
        </div>

        <!-- Só designações, recolhido por omissão; ausente quando a turma não tem adaptações. -->
        <AssessmentAdaptationsNotice v-if="assessmentAdaptations && !isCancelled" :adaptations="assessmentAdaptations" />
        <label v-if="hasAdaptationMarkers" class="flex min-h-11 w-fit items-center gap-2 text-sm print:hidden">
            <input
                type="checkbox"
                class="size-4"
                :checked="!adaptationMarkersHidden"
                data-testid="adaptation-markers-toggle"
                @change="setAdaptationMarkers(($event.target as HTMLInputElement).checked)"
            >
            Mostrar na grelha quem tem adaptações
        </label>

        <DomainAssignmentCallout
            v-if="domainAssignment"
            :post-url="`/instruments/${instrument.ulid}/domains`"
            :assignment="domainAssignment"
            :can-edit="!isCancelled && canEditGrid"
        />

        <InputError :message="contentError ?? undefined" />

        <EmptyState v-if="students.length === 0" title="Esta turma ainda não tem alunos inscritos." />

        <!-- Painel com altura máxima: rola nos dois eixos para o cabeçalho prender no topo (ver nota
             junto a `scrollContainer`). As barras nativas ficam visíveis — a vertical é o único
             sinal de que há mais alunos abaixo. -->
        <div
            v-else
            ref="scrollContainer"
            class="max-h-[75vh] overflow-auto rounded-lg border border-border"
            data-testid="grid-scroll"
            @scroll="syncScroll('container')"
            @focusout="flushOnGridFocusOut"
        >
            <table ref="scrollTable" class="w-full border-collapse text-sm">
                <!-- Cabeçalho preso ao topo do painel, tal como a coluna «Aluno» o está à esquerda: ao
                     passar de aluno em aluno, o n.º e a cotação de cada pergunta ficam sempre à vista.
                     Fundos OPACOS (`bg-muted`, nunca `bg-muted/50`) em tudo o que é sticky: o que
                     desliza por baixo não pode transparecer. -->
                <thead class="sticky top-0 z-20 bg-muted" data-testid="grid-head">
                    <!-- Com grupos, uma fila a nomeá-los (com a cotação de cada um) por cima das perguntas. -->
                    <tr v-if="sections.length > 0" class="bg-muted" data-testid="group-header-row">
                        <th rowspan="2" class="sticky left-0 z-10 bg-muted px-3 py-2 text-left font-medium">Aluno</th>
                        <th
                            v-for="section in sections"
                            :key="section.index"
                            :colspan="section.items.length + 1"
                            class="border-l border-border px-2 py-1.5 text-center font-medium"
                            data-testid="group-header"
                        >
                            <div>{{ section.label }}</div>
                            <div class="text-xs font-normal text-muted-foreground">{{ formatPoints(section.max) }} pts</div>
                        </th>
                        <th rowspan="2" class="border-l border-border px-3 py-2 text-right font-medium">
                            <div>Pontuação obtida</div>
                            <div class="text-xs font-normal text-muted-foreground">pontos / cotação</div>
                        </th>
                        <th rowspan="2" class="min-w-40 px-3 py-2 text-left font-medium">
                            <div>{{ official.label }}</div>
                        </th>
                    </tr>
                    <tr class="bg-muted">
                        <th v-if="sections.length === 0" class="sticky left-0 z-10 bg-muted px-3 py-2 text-left font-medium">Aluno</th>
                        <template v-for="column in columns" :key="column.key">
                            <th v-if="column.item" class="min-w-24 px-2 py-2 text-center font-medium">
                                <div>
                                    <CriterionNote
                                        :item-id="column.item.id"
                                        :code="column.item.code"
                                        :has-note="column.item.has_criterion_note === true && column.item.ulid !== undefined"
                                        :note-url="column.item.has_criterion_note && column.item.ulid ? itemNoteShow.url({ instrument: instrument.ulid, item: column.item.ulid }) : ''"
                                        :url="`/instruments/${instrument.ulid}/items/notes`"
                                        :schedule="queuePageWrite"
                                        :editable="can_edit === true && !isCancelled"
                                    />
                                </div>
                                <div class="text-xs font-normal text-muted-foreground">
                                    {{ column.item.points_possible }} pts<span v-if="column.item.is_bonus"> · bónus</span>
                                </div>
                                <div v-if="column.item.domains.length" class="text-xs font-normal text-muted-foreground">
                                    {{ column.item.domains.map((d) => `${d.name} ${d.percent}%${d.context_note ? ' (' + d.context_note + ')' : ''}`).join(' · ') }}
                                </div>
                            </th>
                            <th v-else-if="column.section" class="min-w-24 bg-muted/70 px-2 py-2 text-center font-medium" data-testid="subtotal-header">
                                <div>Subtotal</div>
                                <div class="text-xs font-normal text-muted-foreground">{{ formatPoints(column.section.max) }} pts</div>
                            </th>
                        </template>
                        <template v-if="sections.length === 0">
                        <th class="px-3 py-2 text-right font-medium">
                            <div>Pontuação obtida</div>
                            <div class="text-xs font-normal text-muted-foreground">pontos / cotação</div>
                        </th>
                        <th class="min-w-40 px-3 py-2 text-left font-medium">
                            <div>{{ official.label }}</div>
                        </th>
                        </template>
                    </tr>
                    <!-- «Conteúdo»: o que cada pergunta avalia; fora das células de classificação (sem data-cell). -->
                    <tr class="bg-muted" data-testid="content-row">
                        <th scope="row" class="sticky left-0 z-10 bg-muted px-3 py-1 text-left text-xs font-medium" title="O conteúdo ou a aprendizagem que cada questão avalia (facultativo). Aparece na «Análise por questão», em «Por conteúdo».">
                            Conteúdo
                            <button
                                v-if="!isCancelled && canEditGrid"
                                type="button"
                                class="mt-0.5 block text-left text-xs font-normal text-primary underline-offset-2 hover:underline"
                                data-testid="content-bulk-open"
                                @click="contentBulkOpen = true"
                            >
                                Aplicar a várias questões…
                            </button>
                        </th>
                        <template v-for="column in columns" :key="column.key">
                            <td v-if="column.item" class="px-1.5 py-1">
                                <input
                                    v-if="!isCancelled && canEditGrid"
                                    v-model="contentLabels[column.item.id]"
                                    type="text"
                                    maxlength="500"
                                    placeholder="Conteúdo ou aprendizagem…"
                                    :aria-label="`Conteúdo avaliado em ${column.item.code}`"
                                    :aria-busy="contentBusy[column.item.id] ? 'true' : undefined"
                                    :data-content-item="column.item.id"
                                    class="h-7 w-full min-w-28 rounded border border-input bg-transparent px-1.5 text-xs"
                                    data-testid="content-input"
                                    :list="contentSuggestions.length > 0 ? 'content-suggestions' : undefined"
                                    title="Ctrl+Shift+↓ copia este conteúdo para a pergunta seguinte, se estiver vazia"
                                    aria-keyshortcuts="Control+Shift+ArrowDown"
                                    @blur="saveContent(column.item)"
                                    @keydown.enter.prevent="leaveContentInput"
                                    @keydown.ctrl.shift.down="copyContentToNext($event, column.item)"
                                >
                                <span v-else class="block min-w-28 px-1.5 text-center text-xs text-muted-foreground" data-testid="content-text">
                                    {{ contentLabels[column.item.id] || '—' }}
                                </span>
                            </td>
                            <td v-else class="bg-muted/70" />
                        </template>
                        <td />
                        <td />
                    </tr>
                    <!-- «Aprendizagens»: o que cada pergunta avalia, escolhido da biblioteca pessoal (só com a funcionalidade ligada). -->
                    <tr v-if="learnings" class="bg-muted" data-testid="learning-row">
                        <th scope="row" class="sticky left-0 z-10 bg-muted px-3 py-1 text-left text-xs font-medium" title="As aprendizagens da sua biblioteca que cada questão avalia (facultativo). Não altera a classificação.">
                            Aprendizagens
                        </th>
                        <template v-for="column in columns" :key="`learning-${column.key}`">
                            <td v-if="column.item" class="px-1.5 py-1 align-top">
                                <div class="flex min-w-28 flex-col items-stretch gap-0.5">
                                    <span
                                        v-for="link in (learningLinks[column.item.ulid ?? ''] ?? []).slice(0, 2)"
                                        :key="link.ulid"
                                        class="block max-w-40 truncate rounded bg-background px-1.5 py-0.5 text-xs"
                                        :class="link.mine ? '' : 'text-muted-foreground italic'"
                                        :title="link.label"
                                        data-testid="learning-chip"
                                    >{{ link.label }}</span>
                                    <span
                                        v-if="(learningLinks[column.item.ulid ?? ''] ?? []).length > 2"
                                        class="px-1.5 text-xs text-muted-foreground"
                                        :title="(learningLinks[column.item.ulid ?? ''] ?? []).slice(2).map((link) => link.label).join('\n')"
                                    >+ {{ (learningLinks[column.item.ulid ?? ''] ?? []).length - 2 }}</span>
                                    <button
                                        v-if="!isCancelled && canEditGrid"
                                        type="button"
                                        class="min-h-11 rounded px-1.5 text-left text-xs text-primary underline-offset-2 hover:underline sm:min-h-7"
                                        :aria-label="`Aprendizagens avaliadas em ${column.item.code}`"
                                        data-testid="learning-open"
                                        @click="openLearnings(column.item)"
                                    >
                                        {{ (learningLinks[column.item.ulid ?? ''] ?? []).length === 0 ? 'Escolher…' : 'Alterar…' }}
                                    </button>
                                    <span v-else-if="(learningLinks[column.item.ulid ?? ''] ?? []).length === 0" class="px-1.5 text-center text-xs text-muted-foreground">—</span>
                                </div>
                            </td>
                            <td v-else class="bg-muted/70" />
                        </template>
                        <td />
                        <td />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    <tr v-for="(student, rowIndex) in students" :key="student.enrollment_id" class="group/row hover:bg-muted/20">
                        <td class="sticky left-0 z-10 bg-background px-2 py-0.5 whitespace-nowrap sm:px-3">
                            <div class="flex items-center gap-1.5">
                                <span class="text-muted-foreground">{{ student.class_number ?? '—' }}</span>
                                <!-- Hidden on narrow viewports only here: this column is
                                     sticky and competes directly with the question columns
                                     the teacher is typing into. The name never hides. -->
                                <StudentAvatar
                                    :photo-url="student.photo_url"
                                    :student-name="student.name"
                                    zoomable
                                    size="xs"
                                    class="hidden sm:inline-flex"
                                />
                                <span class="max-w-[7rem] truncate font-medium sm:max-w-none" :title="student.name">{{ student.name }}</span>
                                <AdaptationMarker
                                    v-if="!adaptationMarkersHidden && student.adaptations && student.adaptations.length > 0"
                                    :student-name="student.name"
                                    :adaptations="student.adaptations"
                                    :enrollment-ulid="student.enrollment_ulid"
                                    :exceptions="assessmentAdaptations?.exceptions"
                                />
                                <StudentCommentButton
                                    v-if="student.enrollment_ulid"
                                    :ref="(component) => setCommentButton(student.enrollment_id, component)"
                                    :url="`/instruments/${instrument.ulid}/students/${student.enrollment_ulid}/comment`"
                                    :schedule="queuePageWrite"
                                    :student-name="student.name"
                                    :comment="student.comment ?? null"
                                    :editable="can_edit === true && !isCancelled"
                                />
                                <!-- «Não aplicável» com o motivo (13.6): o mesmo texto que a célula e o total dizem. -->
                                <span
                                    v-if="isNotCovered(student)"
                                    class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] text-amber-900"
                                    :title="`${notApplicableTitle(notApplicableReasonOf(student))} Não é penalizado por ele.`"
                                    data-testid="not-applicable-badge"
                                >{{ notApplicableLabel(notApplicableReasonOf(student)) }}</span>
                                <!-- Findable at a glance in a class of thirty.
                                     «Por avaliar» is a decision still owed, and
                                     is never read as an absence. -->
                                <span
                                    v-else-if="!isReadOnly && !isRowLocked(student) && isUnresolved(student)"
                                    class="rounded border border-amber-300 px-1.5 py-0.5 text-xs text-amber-800 dark:border-amber-700 dark:text-amber-300"
                                    :title="onlyBonusMissing(student) ? 'As questões obrigatórias estão decididas; só falta o bónus.' : 'Ainda sem classificação nem estado — não é zero nem falta.'"
                                >{{ onlyBonusMissing(student) ? 'Falta o bónus' : 'Por avaliar' }}</span>

                                <!--
                                  Beside the name rather than in a column of its
                                  own: the table is already very wide, and a
                                  seventeenth column of chrome would push the
                                  questions further off screen (§9).
                                -->
                                <button
                                    v-if="isRowLocked(student)"
                                    type="button"
                                    class="inline-flex min-h-6 items-center gap-1 rounded border border-border bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground print:hidden"
                                    :title="lockTitle(student)"
                                    :aria-expanded="openLockReasons[student.enrollment_id] === true"
                                    :aria-controls="`lock-reason-${student.enrollment_id}`"
                                    :aria-label="`Saiu da turma: ${student.name}. Ver o motivo do bloqueio.`"
                                    data-testid="no-longer-attending"
                                    @click="openLockReasons[student.enrollment_id] = !openLockReasons[student.enrollment_id]"
                                >Saiu da turma<ChevronDown class="size-3 transition-transform" :class="openLockReasons[student.enrollment_id] ? 'rotate-180' : ''" aria-hidden="true" /></button>
                                <!-- A9: na impressão o botão some (é interativo); o selo fica, para a folha dizer o mesmo. -->
                                <span
                                    v-if="isRowLocked(student)"
                                    class="hidden rounded border border-border px-1.5 py-0.5 text-[10px] print:inline"
                                    data-testid="no-longer-attending-print"
                                >Saiu da turma</span>

                                <!-- Saiu, mas este elemento foi aplicado antes da saída: a linha
                                     edita-se, e o selo diz porque difere das outras. -->
                                <span
                                    v-else-if="student.status_label && student.left_on_label"
                                    class="rounded border border-border bg-muted/50 px-1.5 py-0.5 text-[10px] text-muted-foreground"
                                    data-testid="left-on-badge"
                                >Saiu a {{ student.left_on_label }}</span>

                                <select
                                    v-if="!isReadOnly && !isRowLocked(student) && items.length > 1"
                                    :value="rowStateOf(student)"
                                    class="ml-1 h-6 max-w-[4.5rem] cursor-pointer truncate rounded border border-input bg-transparent text-[11px] text-muted-foreground sm:max-w-none"
                                    :aria-label="`Estado de ${student.name} em toda a avaliação`"
                                    title="Aplica o mesmo estado a todas as perguntas deste aluno."
                                    @change="onRowStateChange(student, ($event.target as HTMLSelectElement).value)"
                                >
                                    <!-- Shown, never chosen: the row disagrees
                                         with itself and saying otherwise would
                                         invite flattening it by accident (§6). -->
                                    <option v-if="rowStateOf(student) === MIXED" :value="MIXED" disabled>
                                        Vários
                                    </option>
                                    <option v-if="rowStateOf(student) === 'assessed'" value="assessed" disabled>
                                        Classificado
                                    </option>
                                    <option value="pending">Por avaliar</option>
                                    <option
                                        v-for="state in rowStates.filter((s) => s.value !== 'pending')"
                                        :key="state.value"
                                        :value="state.value"
                                    >
                                        {{ state.label }}
                                    </option>
                                </select>
                            </div>
                            <!-- O motivo por escrito: o `title` do selo não aparece em ecrãs táteis. -->
                            <p
                                v-if="isRowLocked(student) && openLockReasons[student.enrollment_id]"
                                :id="`lock-reason-${student.enrollment_id}`"
                                class="mt-1 max-w-xs text-[11px] leading-snug whitespace-normal text-muted-foreground print:hidden"
                                data-testid="no-longer-attending-reason"
                            >{{ lockTitle(student) }}</p>
                        </td>

                        <template v-for="{ key, item, columnIndex, section } in columns" :key="key">
                        <td v-if="section" class="bg-muted/30 px-2 py-0.5 text-right font-semibold tabular-nums" data-testid="subtotal-cell">
                            <template v-if="subtotalFor(student, section) === null || isFullAbsence(student)">
                                <span class="text-muted-foreground" :title="noSubtotalTitle(student)">—</span>
                            </template>
                            <template v-else>
                                <span class="whitespace-nowrap">
                                    {{ formatPoints(subtotalFor(student, section)!) }}<span class="font-normal text-muted-foreground">/{{ formatPoints(section.max) }}</span>
                                    <span
                                        v-if="subtotalPercentExact(student, section) !== null"
                                        class="text-xs font-normal"
                                        :class="toneClass(subtotalTone(student, section))"
                                        :title="MENTION_TITLE"
                                        data-testid="subtotal-mention"
                                    > · {{ formatPercent(subtotalPercentExact(student, section)!) }}<template v-if="mentionFor(subtotalPercentExact(student, section))"> · {{ mentionFor(subtotalPercentExact(student, section)) }}</template>{{ toneMark(subtotalTone(student, section)) }}</span>
                                    <span v-if="subtotalTone(student, section)" class="sr-only">{{ resultToneTitle[subtotalTone(student, section)!] }}</span>
                                    <span
                                        v-if="sectionHasBonusMarks(student, section)"
                                        class="block text-xs font-normal text-muted-foreground"
                                        data-testid="subtotal-bonus-note"
                                    >com bónus: só a soma (o bónus conta por domínio)</span>
                                    <span
                                        v-if="subtotalPercentExact(student, section) !== null && subtotalNote(student, section)"
                                        class="block text-xs font-normal text-muted-foreground"
                                        data-testid="subtotal-percent-note"
                                    >{{ subtotalNote(student, section) }}</span>
                                </span>
                            </template>
                        </td>
                        <td v-else-if="item" class="px-1 py-0.5 text-center">
                            <div class="flex items-center justify-center gap-1">
                                <!--
                                  A caixa é de texto (`inputmode="decimal"`), não `type="number"`: o
                                  navegador recusa a vírgula num campo numérico e não expõe a posição
                                  do cursor, de que as setas ← → dependem. O valor segue alinhado à
                                  direita e com largura fixa (w-20: «10,25» cabe sem ficar cortado),
                                  para o último dígito não se deslocar consoante o valor.
                                -->
                                <input
                                    :data-cell="`${rowIndex}-${columnIndex}`"
                                    :aria-keyshortcuts="commentEditable(student) ? 'Alt+A' : undefined"
                                    type="text"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    :data-min="minimumFor(item)"
                                    :data-max="item.points_possible"
                                    :aria-invalid="isInvalidCell(student, item) ? 'true' : undefined"
                                    :aria-describedby="isNoBonusCell(student, item) ? `no-bonus-${student.enrollment_id}-${item.id}` : isNotCountedCell(student, item) ? `not-counted-${student.enrollment_id}-${item.id}` : undefined"
                                    :value="displayedText(student, item)"
                                    :readonly="isReadOnly || isRowLocked(student)"
                                    :disabled="isRowLocked(student) || (!isReadOnly && cell(student.enrollment_id, item.id).state !== 'assessed' && cell(student.enrollment_id, item.id).state !== 'pending')"
                                    :class="[
                                        'h-7 w-20 rounded border bg-transparent px-1.5 text-right font-normal tabular-nums focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                        isReadOnly || isRowLocked(student) ? 'cursor-default border-transparent opacity-100' : isInvalidCell(student, item) ? 'border-destructive' : 'border-input disabled:opacity-40',
                                    ]"
                                    :aria-label="`Nota de ${student.name}${items.length > 1 ? ' em ' + item.code : ''}`"
                                    :title="isRowLocked(student) ? lockTitle(student) : isInvalidCell(student, item) ? 'Valor inválido: só números, com vírgula ou ponto decimal.' : isOverMax(student, item) ? `Excede a cotação máxima (${item.points_possible} pts).` : undefined"
                                    @input="onPointsInput(student, item, ($event.target as HTMLInputElement).value)"
                                    @keydown="onKeydown($event, rowIndex, columnIndex, student, item)"
                                    @focus="onPointsFocus(student, item)"
                                    @blur="onPointsBlur(student, item)"
                                />
                                <!-- Sinal sempre visível, não só cor/hover: a regra da
                                     casa não deixa o vermelho tocar numa nota (por
                                     isso saiu do input), mas isto é um erro de
                                     sistema — validação, não juízo sobre o valor —
                                     e o `title` sozinho só aparecia ao pairar o rato. -->
                                <span
                                    v-if="isOverMax(student, item)"
                                    class="inline-flex items-center gap-0.5 text-xs font-medium text-destructive"
                                    :title="`Excede a cotação máxima (${item.points_possible} pts).`"
                                >
                                    <CircleAlert class="size-3.5" aria-hidden="true" />
                                    excede {{ item.points_possible }} pts
                                </span>
                                <span
                                    v-if="isNoBonusCell(student, item)"
                                    :id="`no-bonus-${student.enrollment_id}-${item.id}`"
                                    class="text-xs text-muted-foreground"
                                    title="0 pontos, sem bónus atribuído na conclusão da correção."
                                    data-testid="no-bonus-marker"
                                ><span aria-hidden="true">sem bónus</span><span class="sr-only">0 pontos, sem bónus atribuído na conclusão da correção.</span></span>
                                <span
                                    v-if="isNotCountedCell(student, item)"
                                    :id="`not-counted-${student.enrollment_id}-${item.id}`"
                                    class="text-[10px] whitespace-nowrap text-muted-foreground"
                                    :title="notCountedTitle(student)"
                                    data-testid="not-counted-marker"
                                ><span aria-hidden="true">não conta</span><span class="sr-only">{{ notCountedTitle(student) }}</span></span>
                                <div
                                    :class="[
                                        'relative inline-flex h-7 items-center rounded-md border bg-transparent text-xs focus-within:ring-2 focus-within:ring-ring focus-within:ring-offset-2',
                                        // Wider and dashed only while undecided: the word has to
                                        // fit, and a cell nobody has ruled on should not look settled.
                                        isPendingCell(student, item) && !isReadOnly
                                            ? 'w-24 border-dashed border-amber-400 text-amber-800 dark:text-amber-300'
                                            : 'w-14 border-input text-muted-foreground',
                                        isReadOnly ? 'cursor-default border-transparent' : 'cursor-pointer',
                                    ]"
                                >
                                    <span class="pointer-events-none flex-1 truncate pl-2 pr-5" aria-hidden="true">
                                        {{ cellStateLabel(student, item) }}
                                    </span>
                                    <select
                                        :value="cell(student.enrollment_id, item.id).state"
                                        :disabled="isReadOnly || isRowLocked(student)"
                                        class="absolute inset-0 h-full w-full cursor-pointer appearance-none rounded-md opacity-0 disabled:cursor-default"
                                        :aria-label="`Estado de ${student.name}${items.length > 1 ? ' em ' + item.code : ''}`"
                                        :title="isNotCovered(student) ? notApplicableTitle(notApplicableReasonOf(student)) : states.find((state) => state.value === cell(student.enrollment_id, item.id).state)?.label"
                                        @change="onStateChange(student, item, ($event.target as HTMLSelectElement).value)"
                                    >
                                        <option v-for="state in states" :key="state.value" :value="state.value">
                                            {{ state.value === 'assessed' ? `✓ ${state.label}` : state.label }}
                                        </option>
                                    </select>
                                    <ChevronDown class="pointer-events-none absolute right-1 size-3.5" aria-hidden="true" />
                                </div>
                            </div>
                        </td>
                        </template>

                        <td class="px-3 py-0.5 text-right font-semibold tabular-nums" data-testid="total-cell">
                            <template v-if="isFullAbsence(student)">
                                <span class="whitespace-nowrap" data-testid="total-absent">Faltou<span
                                        v-if="absencePercent(student) !== null"
                                        class="text-xs font-normal"
                                        :class="toneClass(totalTone(student)) || 'text-muted-foreground'"
                                        :title="MENTION_TITLE"
                                        data-testid="total-mention"
                                    > · {{ formatPercent(absencePercent(student)!) }}<template v-if="mentionFor(absencePercent(student))"> · {{ mentionFor(absencePercent(student)) }}</template>{{ toneMark(totalTone(student)) }}</span></span>
                                <span v-if="totalTone(student)" class="sr-only">{{ resultToneTitle[totalTone(student)!] }}</span>
                                <div v-if="bonusLine(student)" class="text-[11px] font-normal whitespace-nowrap text-muted-foreground" data-testid="bonus-summary">
                                    {{ bonusLine(student) }}
                                </div>
                            </template>
                            <template v-else-if="totalFor(student) === null">
                                <span
                                    class="text-muted-foreground"
                                    :title="noTotalTitle(student)"
                                >—</span>
                                <div v-if="bonusLine(student)" class="text-[11px] font-normal whitespace-nowrap text-muted-foreground" data-testid="bonus-summary">
                                    {{ bonusLine(student) }}
                                </div>
                            </template>
                            <template v-else-if="totalAwaitsSave(student)">
                                <span class="font-normal text-muted-foreground" data-testid="total-awaiting-save">
                                    {{ formatPoints(rawTotalFor(student)!) }} lançados · por guardar
                                </span>
                                <span class="sr-only">O total com a regra do bónus atualiza-se quando a alteração ficar guardada.</span>
                            </template>
                            <template v-else>
                                <span v-if="isPartial(student)" class="text-xs font-normal" :title="onlyBonusMissing(student) ? 'Só falta o bónus: o total ainda pode subir.' : 'Ainda há questões por corrigir: não é o total final.'" data-testid="total-partial">{{ partialTotalText(student) }}</span>
                                <template v-else>{{ formatPoints(totalFor(student)!) }}<span v-if="totalMax" class="font-normal text-muted-foreground">/{{ formatPoints(totalMax) }}</span></template>
                                <span
                                    v-if="totalPercentExact(student) !== null"
                                    class="text-xs font-normal"
                                    :class="toneClass(totalTone(student)) || 'text-muted-foreground'"
                                    :title="MENTION_TITLE"
                                    data-testid="total-mention"
                                > · {{ formatPercent(totalPercentExact(student)!) }}{{ percentBase(student) ? ` ${percentBase(student)}` : '' }}<template v-if="mentionFor(totalPercentExact(student))"> · {{ mentionFor(totalPercentExact(student)) }}</template>{{ toneMark(totalTone(student)) }}</span>
                                <span v-if="totalTone(student)" class="sr-only">{{ resultToneTitle[totalTone(student)!] }}</span>
                                <div v-if="bonusLine(student)" class="text-[11px] font-normal whitespace-nowrap text-muted-foreground" data-testid="bonus-summary">
                                    {{ bonusLine(student) }}
                                </div>
                            </template>
                            <span
                                v-if="percentNote(student)"
                                class="text-xs font-normal text-muted-foreground"
                                title="A percentagem é calculada pelo servidor a partir do que está guardado."
                                data-testid="total-percent-note"
                            > · {{ percentNote(student) }}</span>
                        </td>
<!-- Largura mínima e linhas sem quebra: com cinco domínios, uma coluna estreita partia cada linha
                             («Educação Literária 15,83/20 79,2 % Bom») em duas ou três e cada aluno passava a ocupar 300 px. -->
                        <td class="min-w-80 px-3 py-0.5 text-left">
                            <div class="flex flex-col gap-1">
                                <div v-for="domain in official.domains" :key="domain.key" class="flex items-center gap-1.5 whitespace-nowrap">
                                    <span class="w-40 shrink-0 text-xs leading-tight whitespace-normal text-muted-foreground" :title="domain.name">{{ domain.name }}</span>
                                    <template v-if="officialFor(student)?.domains[domain.key]">
                                        <span class="flex items-center gap-1.5 whitespace-nowrap">
                                            <span
                                                v-if="officialPointsDisplay(officialFor(student)!.domains[domain.key]!)"
                                                class="text-xs font-medium tabular-nums"
                                                :data-testid="`domain-points-${domain.key}`"
                                            >{{ officialPointsDisplay(officialFor(student)!.domains[domain.key]!) }}</span>
                                            <span
                                                class="text-xs tabular-nums"
                                                :class="toneClass(officialTone(officialFor(student)!.domains[domain.key], domain.key))"
                                                :title="officialTone(officialFor(student)!.domains[domain.key], domain.key) ? resultToneTitle[officialTone(officialFor(student)!.domains[domain.key], domain.key)!] : undefined"
                                                :data-testid="`official-value-${domain.key}`"
                                            >{{ officialCellDisplay(officialFor(student)!.domains[domain.key]!) }}{{ toneMark(officialTone(officialFor(student)!.domains[domain.key], domain.key)) }}</span>
                                            <span v-if="officialTone(officialFor(student)!.domains[domain.key], domain.key)" class="sr-only">{{ resultToneTitle[officialTone(officialFor(student)!.domains[domain.key], domain.key)!] }}</span>
                                        </span>
                                        <Badge
                                            v-if="officialFor(student)!.domains[domain.key]!.band"
                                            :class="officialToneClass(officialFor(student)!.domains[domain.key]!)"
                                            class="text-[10px]"
                                        >{{ officialFor(student)!.domains[domain.key]!.band!.label }}</Badge>
                                    </template>
                                    <span v-else class="text-xs text-muted-foreground">—</span>
                                </div>
                                <div class="flex flex-wrap items-center gap-1.5 border-t border-border/40 pt-1 text-xs whitespace-nowrap text-muted-foreground" data-testid="official-global">
                                    <span class="w-48 shrink-0">
                                        Média ponderada dos domínios
                                        <button
                                            v-if="weightsUsed.length > 0"
                                            type="button"
                                            class="ml-0.5 inline-flex align-middle text-muted-foreground hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                            :aria-expanded="globalInfoOpen"
                                            aria-controls="global-weights-info"
                                            aria-label="O que é a média ponderada dos domínios e que pesos usa"
                                            :title="`Indicador complementar: não é a classificação do elemento. Pesos usados: ${weightsDescription}.`"
                                            data-testid="global-info"
                                            @click="globalInfoOpen = !globalInfoOpen"
                                        >
                                            <Info class="size-3.5" aria-hidden="true" />
                                        </button>
                                    </span>
                                    <template v-if="officialFor(student)">
                                        <template v-if="officialFor(student)!.weighted.value !== null || officialFor(student)!.weighted.value_precise !== null">
                                            <span class="tabular-nums" :class="toneClass(officialTone(officialFor(student)!.weighted, 'global'))" :title="officialTone(officialFor(student)!.weighted, 'global') ? resultToneTitle[officialTone(officialFor(student)!.weighted, 'global')!] : undefined" data-testid="official-global-value">{{ withFullAbsence(officialFor(student)!.full_absence, officialCellDisplay(officialFor(student)!.weighted)) }}{{ toneMark(officialTone(officialFor(student)!.weighted, 'global')) }}</span>
                                            <span v-if="officialTone(officialFor(student)!.weighted, 'global')" class="sr-only">{{ resultToneTitle[officialTone(officialFor(student)!.weighted, 'global')!] }}</span>
                                        </template>
                                        <span v-else>{{ officialFor(student)!.weighted_status_label ?? officialFor(student)!.status_label }}</span>
                                    </template>
                                    <span v-else>—</span>
                                    <span
                                        v-if="studentIsDirty(student)"
                                        class="text-xs text-amber-600"
                                        title="Os valores oficiais só refletem o que está guardado."
                                    >guarde para recalcular</span>
                                </div>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div
            v-show="barVisible"
            ref="scrollBar"
            class="fixed bottom-0 z-20 h-4 overflow-x-auto overflow-y-hidden border-t border-border bg-background"
            :style="barStyle"
            data-testid="grid-scrollbar"
            aria-hidden="true"
            @scroll="syncScroll('bar')"
        >
            <div class="h-px" :style="{ width: `${scrollBarWidth}px` }" />
        </div>

        <p
            v-if="globalInfoOpen && weightsUsed.length > 0"
            id="global-weights-info"
            class="text-xs text-muted-foreground"
            data-testid="global-weights-info"
        >
            <strong class="font-medium text-foreground">Média ponderada dos domínios:</strong> indicador complementar deste
            elemento de avaliação, calculado pelo motor com os pesos dos domínios do perfil da turma. Não é a classificação
            do elemento, que é a pontuação obtida sobre a cotação, nem a classificação do período, e não substitui a leitura
            por domínio. Pesos usados: {{ weightsDescription }}. Os pesos aplicam-se proporcionalmente: um domínio sem
            resultado fica de fora e os restantes reajustam-se.
        </p>

        <p
            v-if="official.status === 'provisional'"
            class="text-xs text-muted-foreground"
        >
            Valores provisórios: a correção ainda não está concluída. Os resultados oficiais e as
            estatísticas ficam disponíveis no separador Resultados depois de concluir a correção.
        </p>

        <p v-if="!isReadOnly" class="text-xs text-muted-foreground">
            Setas: mover entre células (← → no início/fim do texto) · Enter: confirmar e descer · Ctrl+↓ / Ctrl+↑: próximo
            aluno por corrigir nesta questão · Esc: repor ·
            Ctrl+Z / Ctrl+Y: anular / refazer (fora de uma caixa em edição)
        </p>

        <p class="flex items-start gap-2 text-xs text-muted-foreground">
            <CircleAlert class="mt-0.5 size-3.5 shrink-0" />
            Uma célula vazia significa "por avaliar" — nunca zero. Para registar uma ausência ou
            dispensa, usa-se o seletor de estado ao lado da caixa. Um zero só é guardado se for
            introduzido como classificação.
        </p>

        <LearningPickerDialog
            v-if="learnings && learningItem"
            v-model:open="learningOpen"
            :question-code="learningItem.code"
            :content-hint="contentLabels[learningItem.id] ?? ''"
            :links="learningLinks[learningItem.ulid ?? ''] ?? []"
            :subject="learnings.subject"
            :grade-level="learnings.grade_level"
            :manage-url="learnings.manage_url"
            :busy="learningBusy"
            :error="learningError"
            @save="saveLearnings"
        />
        <datalist v-if="contentSuggestions.length > 0" id="content-suggestions" data-testid="content-suggestions">
            <option v-for="suggestion in contentSuggestions" :key="suggestion" :value="suggestion" />
        </datalist>

        <ContentBulkDialog
            v-model:open="contentBulkOpen"
            :questions="contentBulkQuestions"
            :groups="contentBulkGroups"
            :suggestions="contentSuggestions"
            :busy="Object.values(contentBusy).some(Boolean)"
            @apply="applyContentToMany"
        />

        <Dialog :open="blockedExit !== null" @update:open="(open: boolean) => open || stayToReview()">
            <DialogContent v-if="blockedExit" data-testid="blocked-exit-dialog">
                <DialogHeader>
                    <DialogTitle>{{ blockedExit.words.title }}</DialogTitle>
                    <DialogDescription>
                        Há notas alteradas noutro sítio entretanto: ficou o valor gravado aí, e o que aqui escreveu nessas células não foi gravado.
                    </DialogDescription>
                </DialogHeader>
                <ul class="space-y-1 text-sm">
                    <li v-for="conflict in staleNotice" :key="conflict.key">{{ conflict.text }}</li>
                </ul>
                <DialogFooter>
                    <Button type="button" variant="outline" data-testid="blocked-exit-leave" @click="leaveAnyway">{{ blockedExit.words.leave }}</Button>
                    <Button type="button" data-testid="blocked-exit-stay" @click="stayToReview">Ficar e rever</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <!-- Depois de confirmar, também o Esc, o clicar fora e o × ficam sem efeito. -->
        <Dialog :open="completeDialogOpen" @update:open="(open: boolean) => { if (!workflowBusy) completeDialogOpen = open }">
            <DialogContent v-if="bonusOnly" :show-close-button="!workflowBusy" data-testid="bonus-completion-dialog">
                <DialogHeader>
                    <DialogTitle>Concluir sem atribuir bónus?</DialogTitle>
                    <DialogDescription>{{ bonusDialogQuestion }}</DialogDescription>
                </DialogHeader>
                <ul class="space-y-1 text-sm" data-testid="bonus-pending-summary">
                    <li v-for="entry in instrument.completion?.bonus_pending ?? []" :key="entry.item_ulid" class="flex justify-between gap-4">
                        <span class="font-medium">{{ entry.label ?? entry.code }}</span>
                        <span class="text-muted-foreground tabular-nums">{{ bonusEntrySummary(entry) }}</span>
                    </li>
                </ul>
                <p class="text-xs text-muted-foreground">
                    Só recebem 0, marcadas como «sem bónus atribuído», as células de bónus vazias dos alunos a quem o
                    bónus se aplica: as de quem faltou a tudo ou não está abrangido por este elemento ficam vazias.
                    As restantes pontuações não mudam. Ao reabrir a correção, essas células voltam a ficar por preencher.
                </p>
                <p v-if="savingBeforeSend" role="status" class="text-sm text-muted-foreground" data-testid="saving-before-send">A guardar as notas…</p>
                <DialogFooter>
                    <Button type="button" variant="outline" :disabled="workflowBusy" @click="backToCorrection">
                        Voltar à correção
                    </Button>
                    <Button type="button" :disabled="workflowBusy" @click="completeCorrection">
                        Concluir sem atribuir bónus
                    </Button>
                </DialogFooter>
            </DialogContent>
            <DialogContent v-else :show-close-button="!workflowBusy">
                <DialogHeader>
                    <DialogTitle>Concluir a correção deste elemento de avaliação?</DialogTitle>
                    <DialogDescription>
                        Depois de concluída, a correção fica em modo de consulta. Para
                        voltar a alterá-la, será necessário reabrir a correção.
                    </DialogDescription>
                </DialogHeader>
                <p v-if="savingBeforeSend" role="status" class="text-sm text-muted-foreground" data-testid="saving-before-send">A guardar as notas…</p>
                <DialogFooter>
                    <Button type="button" variant="outline" :disabled="workflowBusy" @click="completeDialogOpen = false">
                        Cancelar
                    </Button>
                    <Button type="button" :disabled="workflowBusy" @click="completeCorrection">
                        Concluir correção
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <!--
          Asked only when there is something to lose. Applying a state to a
          question that holds a mark removes the mark — that is the model's rule
          and not this screen's — so doing it to eight questions at once without
          saying so would be a loss dressed as a shortcut (§8).
        -->
        <Dialog :open="pendingBulk !== null" @update:open="(open: boolean) => { if (!open) pendingBulk = null }">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Aplicar a toda a avaliação?</DialogTitle>
                    <DialogDescription v-if="pendingBulk">
                        {{ pendingBulk.student.name }} já tem
                        {{ pendingBulk.marked }}
                        {{ pendingBulk.marked === 1 ? 'classificação registada' : 'classificações registadas' }}.
                        Aplicar «{{ states.find((s) => s.value === pendingBulk!.state)?.label }}»
                        a todas as perguntas substitui
                        {{ pendingBulk.marked === 1 ? 'essa classificação' : 'essas classificações' }}.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="pendingBulk = null">
                        Cancelar
                    </Button>
                    <Button type="button" @click="confirmBulk">
                        Aplicar a todas
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="reopenDialogOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Reabrir a correção deste elemento de avaliação?</DialogTitle>
                    <DialogDescription data-testid="reopen-correction-description">
                        {{ REOPEN_CORRECTION_DESCRIPTION }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="reopenDialogOpen = false">
                        Cancelar
                    </Button>
                    <Button type="button" :disabled="workflowBusy" @click="reopenCorrection">
                        Reabrir correção
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="cancelDialogOpen" @update:open="(open: boolean) => { if (!workflowBusy) cancelDialogOpen = open }">
            <DialogContent :show-close-button="!workflowBusy">
                <form @submit.prevent="submitCancel">
                    <DialogHeader>
                        <DialogTitle>Anular elemento de avaliação</DialogTitle>
                        <DialogDescription>
                            O elemento de avaliação deixa de contar para o cálculo e fica só de leitura até a anulação ser revertida. As classificações lançadas não se apagam.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <label for="cancel-reason" class="text-sm font-medium">Motivo</label>
                            <textarea
                                id="cancel-reason"
                                v-model="cancelForm.reason"
                                rows="3"
                                class="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                            ></textarea>
                            <InputError :message="cancelForm.errors.reason" />
                        </div>
                    </div>
                    <p v-if="savingBeforeSend" role="status" class="text-sm text-muted-foreground" data-testid="saving-before-send">A guardar as notas…</p>
                    <DialogFooter>
                        <Button type="submit" variant="destructive" :disabled="cancelForm.processing || workflowBusy">Anular elemento de avaliação</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
