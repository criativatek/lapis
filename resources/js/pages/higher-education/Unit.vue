<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { FileSpreadsheet, Plus, Printer, Trash2 } from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import PrintableDocument from '@/components/documents/PrintableDocument.vue';
import EmptyState from '@/components/EmptyState.vue';
import GridLauncher from '@/components/higher-education/GridLauncher.vue';
import type { GridSummary } from '@/components/higher-education/GridLauncher.vue';
import StudentEditDialog from '@/components/higher-education/StudentEditDialog.vue';
import type { StudentCorrection } from '@/components/higher-education/StudentEditDialog.vue';
import StudentListImport from '@/components/higher-education/StudentListImport.vue';
import UnitEditDialog from '@/components/higher-education/UnitEditDialog.vue';
import type { UnitCorrection } from '@/components/higher-education/UnitEditDialog.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import TableShell from '@/components/TableShell.vue';
import SyntheticDataNotice from '@/components/teaching-levels/SyntheticDataNotice.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { conditionsLinkFor } from '@/composables/useHigherEducationConditionsLink';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import {
    EXAM_STATUS_LABELS,
    formatDecimal,
    hasAtMostTwoDecimals,
    isValidDecimal,
    newOperationId,
    sameDecimal,
    SEASON_LABELS,
    STATUS_LABELS,
    toInputText,
    toWire,
} from '@/lib/higherEducation';
import { useUnsavedCheck } from '@/lib/unsavedWork';

export type RegimeComponent = {
    ulid: string;
    label: string;
    weight: string;
    minimum_value: string | null;
    minimum_base: string;
    max_score: string;
    allows_portfolio: boolean;
};

export type Regime = {
    revision: number;
    global_minimum: string;
    improvement_max: string;
    exam_minimum: string;
    exam_max_score: string;
    portfolio_cap: string | null;
    criteria: string[];
    components: RegimeComponent[];
};

export type ScoreCell = {
    score: string | null;
    status: 'recorded' | 'absent' | 'alternative';
    portfolio_points: string | null;
};
export type ExamAttempt = {
    ulid: string;
    season: 'normal' | 'appeal' | 'special';
    taken_on: string | null;
    score: string | null;
    status: 'recorded' | 'absent';
};

export type StudentResult = {
    enrollment: string;
    name: string;
    number: string | null;
    components: {
        ulid: string;
        label: string;
        score: string | null;
        normalized: string | null;
        status: string | null;
        meets_minimum: boolean | null;
    }[];
    average: string | null;
    improvement: string | null;
    adjusted: string | null;
    periodic_state: 'approved' | 'open' | 'open_below_global' | 'exam_required';
    reasons: ('absent' | 'component_minimum' | 'global_minimum')[];
    periodic_final: number | null;
    exam_attempts: {
        ulid: string;
        season: string;
        score: string | null;
        normalized: string | null;
        status: string;
        meets: boolean;
        rounded: number | null;
    }[];
    exam_state:
        | 'not_needed'
        | 'not_applicable_yet'
        | 'pending'
        | 'approved'
        | 'not_approved'
        | 'teacher_decision';
    simulated_final: number | null;
    improvement_state:
        | 'not_offered'
        | 'awaiting_scores'
        | 'pending'
        | 'zero'
        | 'assigned'
        | 'not_applicable';
    improvement_applied: string | null;
    considered_attempt: string | null;
    exam_decision: {
        stale?: boolean;
        attempt: string | null;
        reason: string | null;
        by: string | null;
        at: string;
        revision: number;
        in_force: boolean;
    } | null;
    conclusion:
        | 'concluded'
        | 'provisional'
        | 'insufficient'
        | 'exam_pending'
        | 'not_approved';
};

export type HistoryEntry = {
    action: string;
    previous_status: string | null;
    previous_value: string | null;
    previous_portfolio_points: string | null;
    new_status: string | null;
    new_value: string | null;
    new_portfolio_points: string | null;
    max_score: string | null;
    justification: string | null;
    by: string | null;
    at: string;
    from_grid?: boolean;
};

export type Revisions = {
    regime: number | null;
    scores: Record<string, Record<string, number>>;
    improvements: Record<string, number>;
    exams: Record<string, number>;
};

export type Props = {
    unit: {
        ulid: string;
        name: string;
        code: string;
        label: string;
        year_label: string;
        institution_name: string | null;
    };
    regime: Regime | null;
    hasRecords: boolean;
    students: { enrollment: string; name: string; number: string | null }[];
    scores: Record<string, Record<string, ScoreCell>>;
    improvements: Record<string, { value: string; justification: string }>;
    exams: Record<string, ExamAttempt[]>;
    results: StudentResult[];
    revisions: Revisions;
    improvementClosing: {
        counts: Record<
            | 'assigned'
            | 'zero'
            | 'pending'
            | 'not_applicable'
            | 'awaiting_scores',
            number
        >;
        pending: string[];
        pending_below_threshold: number;
        fingerprint: string;
    } | null;
    history: {
        scores: Record<string, Record<string, HistoryEntry[]>>;
        improvements: Record<string, HistoryEntry[]>;
    };
    canEdit: boolean;
    /** Na conclusão restrita: não se acrescentam estudantes nem grelhas. */
    creationClosed?: boolean;
    corrections?: Record<string, StudentCorrection[]>;
    annulled?: {
        enrollment: string;
        name: string;
        number: string | null;
        at?: string | null;
        by?: string | null;
    }[];
    otherUnits?: { ulid: string; name: string }[];
    annulledExams?: Record<string, ExamAttempt[]>;
    unitHistory?: UnitCorrection[];
    grids?: GridSummary[];
};

const props = defineProps<Props>();

type Tab = 'estudantes' | 'regime' | 'classificacoes' | 'resultados';
const TABS: { key: Tab; label: string }[] = [
    { key: 'estudantes', label: 'Estudantes' },
    { key: 'regime', label: 'Regime de avaliação' },
    { key: 'classificacoes', label: 'Classificações' },
    { key: 'resultados', label: 'Resultados e pauta' },
];

function initialTab(): Tab {
    const requested =
        typeof window === 'undefined'
            ? null
            : new URLSearchParams(window.location.search).get('separador');
    const found = TABS.find((tab) => tab.key === requested);

    return found ? found.key : props.regime === null ? 'regime' : 'resultados';
}

const tab = ref<Tab>(initialTab());

function selectTab(next: Tab): void {
    tab.value = next;

    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href);
        url.searchParams.set('separador', next);
        window.history.replaceState(window.history.state, '', url);
    }
}

const base = computed(() => `/superior/unidades/${props.unit.ulid}`);

/*
 * Os pedidos desta página que ficam nesta página (juntar um estudante, guardar o regime, registar
 * um exame…) não perdem o que está escrito na grelha: os rascunhos continuam. Só esses passam sem
 * a pergunta da guarda de alterações por guardar. A marca vale enquanto o pedido é lançado.
 */
let stayingOnPage = false;

function stayOnPage(request: () => void): void {
    stayingOnPage = true;

    try {
        request();
    } finally {
        stayingOnPage = false;
    }
}

/* ------------------------------------------------------------------ Estudantes */

const studentForm = useForm({ name: '', number: '', resolution: '' });
/* O limite experimental de estudantes vem numa chave que não é um campo do formulário. */
const studentLimitError = computed(
    () => (studentForm.errors as Record<string, string | undefined>).limit,
);

/*
 * O servidor propõe a ficha existente (as regras da lista colada). As escolhas valem para o que está
 * escrito: se o nome ou o número mudarem, o aviso sai.
 */
const duplicate = computed(() => {
    const errors = studentForm.errors as Record<string, string | undefined>;

    return errors.duplicate
        ? {
              message: errors.duplicate,
              options: (errors.duplicate_options ?? '').split(','),
              enrollment: errors.duplicate_enrollment,
          }
        : null;
});

watch(
    () => [studentForm.name, studentForm.number],
    () => studentForm.clearErrors(),
);

function resolveDuplicate(resolution: 'same' | 'other'): void {
    studentForm.resolution = resolution;
    addStudent();
}

const editingStudent = ref<{
    enrollment: string;
    name: string;
    number: string | null;
} | null>(null);
const importOpen = ref(false);

const editingUnit = ref(false);

/* Uma tentativa registada por engano: anula-se (com confirmação) e pode repor-se. */
const annullingExam = ref<{ name: string; attempt: ExamAttempt } | null>(null);
const examStatusForm = useForm({ revision: null as number | null });

function changeExamStatus(
    attempt: ExamAttempt,
    action: 'anular' | 'repor',
): void {
    examStatusForm.revision = props.revisions.exams[attempt.ulid] ?? null;
    stayOnPage(() =>
        examStatusForm.post(`/superior/exames/${attempt.ulid}/${action}`, {
            preserveScroll: true,
            onSuccess: () => {
                annullingExam.value = null;
                // O botão usado desapareceu: o foco vai para o que o desfaz.
                const next = action === 'repor' ? 'annul-exam' : 'restore-exam';
                focusSoon(`[data-test="${next}-${attempt.ulid}"]`);
            },
            // Recusado: a página trouxe a tentativa como está agora, por isso o diálogo, aberto
            // sobre a anterior, fecha e a razão fica junto da lista.
            onError: () => {
                annullingExam.value = null;
                focusSoon('[data-test="exam-status-error"]');
            },
        }),
    );
}

// Um diálogo novo não herda a recusa do anterior.
watch(annullingExam, (opened) => {
    if (opened !== null) {
        examStatusForm.clearErrors();
    }
});

const examStatusError = computed(
    () => Object.values(examStatusForm.errors as Record<string, string>)[0],
);

/* Anular não é apagar: a inscrição volta, com tudo o que tinha. */
const restoreForm = useForm({});

const studentImport = ref<InstanceType<typeof StudentListImport> | null>(null);
const restoreErrorRegion = ref<HTMLElement | null>(null);

/* As tentativas pendentes cancelam-se ao sair da página. */
const focusTimers = new Set<ReturnType<typeof setTimeout>>();
let leftPage = false;

/*
 * O botão usado desaparece com a gravação, e o diálogo, ao fechar, ainda tenta devolver o foco a
 * quem o abriu: insiste-se até o foco chegar onde faz sentido.
 */
function focusSoon(selector: string, attempts = 20): void {
    // Fora da página já não há onde pôr o foco (e a resposta pode chegar depois de sair).
    if (leftPage) {
        return;
    }

    const timer = setTimeout(() => {
        focusTimers.delete(timer);
        const page = globalThis.document;

        if (leftPage || page === undefined) {
            return;
        }

        const target = page.querySelector<HTMLElement>(selector);
        target?.focus();

        if ((!target || page.activeElement !== target) && attempts > 0) {
            focusSoon(selector, attempts - 1);
        }
    }, 50);
    focusTimers.add(timer);
}

onBeforeUnmount(() => {
    leftPage = true;
    focusTimers.forEach((timer) => clearTimeout(timer));
    focusTimers.clear();
});

function restoreEnrollment(enrollment: string): void {
    // Lido agora: depois da resposta, o aviso de duplicado já não existe.
    const fromForm = duplicate.value?.enrollment === enrollment;

    stayOnPage(() =>
        restoreForm.post(`${base.value}/estudantes/${enrollment}/repor`, {
            preserveScroll: true,
            onSuccess: () => {
                if (fromForm) {
                    studentForm.reset();
                }

                // A lista colada fica como está (texto e decisões) e é lida outra vez.
                const restored = `[data-test="edit-student-${enrollment}"]`;
                const list = importOpen.value ? studentImport.value : null;

                if (list === null) {
                    focusSoon(restored);
                } else {
                    void list.refresh().then((refreshed) => {
                        if (!refreshed) {
                            focusSoon(restored);
                        }
                    });
                }
            },
            onError: () =>
                void nextTick(() => restoreErrorRegion.value?.focus()),
        }),
    );
}

const restoreError = computed(
    () => Object.values(restoreForm.errors as Record<string, string>)[0],
);

/** O que está lançado para um estudante, para a confirmação dizer o que fica guardado. */
function recordSummary(enrollment: string): string {
    const scores = Object.keys(props.scores[enrollment] ?? {}).length;
    const exams = (props.exams[enrollment] ?? []).length;
    const parts = [];

    if (scores > 0) {
        parts.push(
            scores === 1 ? '1 classificação' : `${scores} classificações`,
        );
    }

    if (props.improvements[enrollment]) {
        parts.push('acréscimo de melhoria');
    }

    if (exams > 0) {
        parts.push(exams === 1 ? '1 exame' : `${exams} exames`);
    }

    return parts.join(', ');
}

function onStudentsImported(): void {
    stayOnPage(() => router.reload());
}

function addStudent(): void {
    stayOnPage(() =>
        studentForm.post(`${base.value}/estudantes`, {
            preserveScroll: true,
            onSuccess: () => studentForm.reset(),
            onFinish: () => (studentForm.resolution = ''),
        }),
    );
}

/* ---------------------------------------------------------------------- Regime */

type ComponentDraft = {
    ulid: string | null;
    label: string;
    weight: string;
    minimum_value: string;
    minimum_base: string;
    max_score: string;
    allows_portfolio: boolean;
};

const regimeForm = useForm({
    global_minimum: toInputText(props.regime?.global_minimum),
    improvement_max: toInputText(props.regime?.improvement_max),
    exam_minimum: toInputText(props.regime?.exam_minimum),
    exam_max_score: toInputText(props.regime?.exam_max_score),
    portfolio_cap: toInputText(props.regime?.portfolio_cap),
    criteria: [...(props.regime?.criteria ?? [])],
    components: (props.regime?.components ?? []).map(
        (component): ComponentDraft => ({
            ulid: component.ulid,
            label: component.label,
            weight: toInputText(component.weight),
            minimum_value: toInputText(component.minimum_value),
            minimum_base: toInputText(component.minimum_base),
            max_score: toInputText(component.max_score),
            allows_portfolio: component.allows_portfolio,
        }),
    ),
});

const regimeErrors = computed(
    () => regimeForm.errors as Record<string, string | undefined>,
);
const page = usePage();
// Sem 2FA, o aviso do portão leva a Configurações › Segurança; senão, às condições.
const conditionsLink = computed(() =>
    conditionsLinkFor(
        page.props?.higherExperiment,
        Boolean(page.props?.impersonating),
    ),
);
/* Erros de pedidos que não passam pelo formulário (aplicar o modelo). */
const pageErrors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);

/*
 * O formulário nasce das props; quando o servidor devolve um regime novo (o modelo
 * acabado de aplicar, ou o regime acabado de guardar), passa a mostrar esse.
 */
watch(
    () => props.regime,
    (regime) => {
        regimeForm.global_minimum = toInputText(regime?.global_minimum);
        regimeForm.improvement_max = toInputText(regime?.improvement_max);
        regimeForm.exam_minimum = toInputText(regime?.exam_minimum);
        regimeForm.exam_max_score = toInputText(regime?.exam_max_score);
        regimeForm.portfolio_cap = toInputText(regime?.portfolio_cap);
        regimeForm.criteria = [...(regime?.criteria ?? [])];
        regimeForm.components = (regime?.components ?? []).map(
            (component): ComponentDraft => ({
                ulid: component.ulid,
                label: component.label,
                weight: toInputText(component.weight),
                minimum_value: toInputText(component.minimum_value),
                minimum_base: toInputText(component.minimum_base),
                max_score: toInputText(component.max_score),
                allows_portfolio: component.allows_portfolio,
            }),
        );
        regimeForm.defaults();
    },
);

const weightSum = computed(() => {
    const cents = regimeForm.components.reduce((sum, component) => {
        const text = component.weight.trim().replace(',', '.');

        return (
            sum + (isValidDecimal(text) ? Math.round(Number(text) * 100) : 0)
        );
    }, 0);

    return cents / 100;
});

const weightSumOk = computed(() => weightSum.value === 100);

function addComponent(): void {
    if (regimeForm.components.length >= 6) {
        return;
    }

    regimeForm.components.push({
        ulid: null,
        label: '',
        weight: '',
        minimum_value: '',
        minimum_base: '20',
        max_score: '20',
        allows_portfolio: false,
    });
}

function removeComponent(index: number): void {
    regimeForm.components.splice(index, 1);
}

function addCriterion(): void {
    if (regimeForm.criteria.length < 10) {
        regimeForm.criteria.push('');
    }
}

function saveRegime(): void {
    const finished = regimeFlight.start();

    stayOnPage(() => {
        regimeForm
            .transform((data) => ({
                ...data,
                revision: props.regime?.revision ?? null,
                global_minimum: toWire(data.global_minimum),
                improvement_max: toWire(data.improvement_max),
                exam_minimum: toWire(data.exam_minimum),
                exam_max_score: toWire(data.exam_max_score),
                portfolio_cap: toWire(data.portfolio_cap),
                criteria: data.criteria
                    .map((text) => text.trim())
                    .filter((text) => text !== ''),
                components: data.components.map((component) => ({
                    ...component,
                    ulid: component.ulid ?? undefined,
                    weight: toWire(component.weight),
                    minimum_value: toWire(component.minimum_value),
                    minimum_base: toWire(component.minimum_base),
                    max_score: toWire(component.max_score),
                })),
            }))
            .put(`${base.value}/regime`, {
                preserveScroll: true,
                onFinish: finished,
            });
    });
}

type TemplateKey = 'two_exams' | 'two_exams_minimums_improvement';

const TEMPLATE_LABELS: Record<TemplateKey, string> = {
    two_exams: 'Duas provas escritas',
    two_exams_minimums_improvement:
        'Duas provas com mínimos e acréscimo de melhoria',
};

function applyTemplate(template: TemplateKey = 'two_exams'): void {
    if (props.regime === null) {
        stayOnPage(() =>
            router.post(
                `${base.value}/regime/modelo`,
                { template },
                { preserveScroll: true },
            ),
        );

        return;
    }

    // Nunca em silêncio: o regime desta unidade é substituído pelo do modelo.
    if (
        window.confirm(
            `Esta unidade já tem um regime de avaliação. Substituí-lo pelo modelo «${TEMPLATE_LABELS[template]}»?`,
        )
    ) {
        const revision = props.regime.revision;
        stayOnPage(() =>
            router.post(
                `${base.value}/regime/modelo`,
                { template, replace: true, revision },
                { preserveScroll: true },
            ),
        );
    }
}

/* ------------------------------------------------------------- Classificações */

/*
 * Cada rascunho guarda a revisão sobre a qual foi escrito: é essa que segue para o
 * servidor. Se entretanto outra janela gravou, o servidor recusa e a célula entra em
 * conflito; só uma decisão explícita da docente («Substituir pelo meu valor») a grava
 * por cima, e mesmo essa volta a ser verificada no servidor.
 */
type CellDraft = {
    score: string;
    status: ScoreCell['status'];
    portfolio: string;
    revision: number | null;
};
type ImprovementDraft = {
    value: string;
    justification: string;
    revision: number | null;
};

function cellKey(enrollment: string, component: string): string {
    return `${enrollment}|${component}`;
}

const cells = reactive<Record<string, CellDraft>>({});
const improvementDrafts = reactive<Record<string, ImprovementDraft>>({});

function storedCell(enrollment: string, component: string): CellDraft {
    const stored = props.scores[enrollment]?.[component];

    return {
        score: toInputText(stored?.score),
        status: stored?.status ?? 'recorded',
        portfolio: toInputText(stored?.portfolio_points),
        revision: props.revisions.scores[enrollment]?.[component] ?? null,
    };
}

function storedImprovement(enrollment: string): ImprovementDraft {
    const improvement = props.improvements[enrollment];

    return {
        value: toInputText(improvement?.value),
        justification: improvement?.justification ?? '',
        revision: props.revisions.improvements[enrollment] ?? null,
    };
}

/*
 * Rascunhos da grelha: um por estudante e prova. Criam-se para o que ainda não tem
 * rascunho — o que a docente já escreveu e não guardou nunca é apagado — e voltam a
 * correr quando o servidor traz estudantes ou provas novos (a página não é recriada).
 * Uma célula sem alterações acompanha o servidor, incluindo a revisão.
 */
function ensureDrafts(): void {
    for (const student of props.students) {
        for (const component of props.regime?.components ?? []) {
            const key = cellKey(student.enrollment, component.ulid);

            if (
                !(key in cells) ||
                (!cellChanged(student.enrollment, component.ulid) &&
                    !(key in conflicts))
            ) {
                cells[key] = storedCell(student.enrollment, component.ulid);
            }
        }

        const improvementKey = improvementConflictKey(student.enrollment);

        if (
            !(student.enrollment in improvementDrafts) ||
            (!improvementChanged(student.enrollment) &&
                !(improvementKey in conflicts))
        ) {
            improvementDrafts[student.enrollment] = storedImprovement(
                student.enrollment,
            );
        }
    }
}

/* Uma célula está alterada quando difere do que o servidor tem: é só isso que se envia. */
function cellChanged(enrollment: string, component: string): boolean {
    const draft = cells[cellKey(enrollment, component)];

    if (!draft) {
        return false;
    }

    const stored = storedCell(enrollment, component);

    if (draft.status !== stored.status) {
        return true;
    }

    if (draft.status === 'absent') {
        return false;
    }

    return (
        !sameDecimal(draft.score, stored.score) ||
        !sameDecimal(draft.portfolio, stored.portfolio)
    );
}

function improvementChanged(enrollment: string): boolean {
    const draft = improvementDrafts[enrollment];

    if (!draft) {
        return false;
    }

    const stored = storedImprovement(enrollment);

    if (draft.value.trim() === '' && stored.value === '') {
        return false;
    }

    return (
        !sameDecimal(draft.value, stored.value) ||
        draft.justification.trim() !== stored.justification
    );
}

/* -------------------------------------------------------------------- Conflitos */

type Conflict = { message: string };
const conflicts = reactive<Record<string, Conflict>>({});

function improvementConflictKey(enrollment: string): string {
    return `${enrollment}|melhoria`;
}

function describeCellValue(
    status: string | null | undefined,
    value: string | null | undefined,
): string {
    if (status === 'absent') {
        return 'falta';
    }

    if (value === null || value === undefined || value === '') {
        return 'sem classificação';
    }

    return formatDecimal(value);
}

/* O que a docente precisa para decidir: o que está guardado (e desde quando, por quem) e o que escreveu. */
function conflictDetails(
    enrollment: string,
    component: string,
): { stored: string; mine: string; when: string | null } {
    const stored = props.scores[enrollment]?.[component];
    const draft = cells[cellKey(enrollment, component)];
    const last = cellHistory(enrollment, component)[0];

    return {
        stored: describeCellValue(stored?.status, stored?.score),
        mine: describeCellValue(draft?.status, draft?.score),
        when: last
            ? `${formatWhen(last.at)}${last.by ? `, por ${last.by}` : ''}`
            : null,
    };
}

function improvementConflictDetails(enrollment: string): {
    stored: string;
    mine: string;
    when: string | null;
} {
    const stored = props.improvements[enrollment];
    const draft = improvementDrafts[enrollment];
    const last = props.history.improvements[enrollment]?.[0];

    return {
        stored: stored ? formatDecimal(stored.value) : 'sem decisão',
        mine:
            draft && draft.value.trim() !== ''
                ? draft.value.trim()
                : 'sem decisão',
        when: last
            ? `${formatWhen(last.at)}${last.by ? `, por ${last.by}` : ''}`
            : null,
    };
}

function keepStoredScore(enrollment: string, component: string): void {
    const key = cellKey(enrollment, component);
    cells[key] = storedCell(enrollment, component);
    delete conflicts[key];
}

function keepStoredImprovement(enrollment: string): void {
    improvementDrafts[enrollment] = storedImprovement(enrollment);
    delete conflicts[improvementConflictKey(enrollment)];
}

/* A decisão inequívoca: grava o valor da docente sobre a revisão que agora viu. Se mudar outra vez, há novo conflito. */
function replaceWithMyScore(enrollment: string, component: string): void {
    const key = cellKey(enrollment, component);
    cells[key].revision =
        props.revisions.scores[enrollment]?.[component] ?? null;
    delete conflicts[key];
    saveGrades();
}

function replaceWithMyImprovement(enrollment: string): void {
    improvementDrafts[enrollment].revision =
        props.revisions.improvements[enrollment] ?? null;
    delete conflicts[improvementConflictKey(enrollment)];
    saveGrades();
}

ensureDrafts();
watch(
    () => [
        props.students,
        props.regime,
        props.scores,
        props.improvements,
        props.revisions,
    ],
    ensureDrafts,
);

const pendingChanges = computed(() => {
    let count = 0;

    for (const student of props.students) {
        for (const component of props.regime?.components ?? []) {
            count += cellChanged(student.enrollment, component.ulid) ? 1 : 0;
        }

        count += improvementChanged(student.enrollment) ? 1 : 0;
    }

    return count;
});

const conflictCount = computed(() => Object.keys(conflicts).length);

useUnsavedCheck(() => pendingChanges.value > 0);

/* Ninguém perde notas por fechar a página sem querer. */
function warnBeforeLeaving(event: BeforeUnloadEvent): void {
    if (pendingChanges.value > 0) {
        event.preventDefault();
    }
}

onMounted(() => window.addEventListener('beforeunload', warnBeforeLeaving));
onBeforeUnmount(() =>
    window.removeEventListener('beforeunload', warnBeforeLeaving),
);

type ScorePayload = {
    enrollment: string;
    component: string;
    score: string | null;
    status: string;
    portfolio_points: string | null;
    revision: number | null;
};
type ImprovementPayload = {
    enrollment: string;
    value: string | null;
    justification: string;
    revision: number | null;
};

const gradesForm = useForm({
    scores: [] as ScorePayload[],
    improvements: [] as ImprovementPayload[],
    operation: '',
});
const gradesProblem = ref<string | null>(null);
const gradesSaved = ref<string | null>(null);
/* Erros encontrados antes de enviar: ficam junto da célula, como os do servidor. */
const localErrors = reactive<Record<string, string>>({});

const gradeErrorBag = computed(
    () => gradesForm.errors as Record<string, string | undefined>,
);
const errorCount = computed(
    () =>
        Object.keys(localErrors).length +
        // `conditions` é o portão das condições, não um valor por corrigir.
        Object.keys(gradeErrorBag.value).filter(
            (key) => !key.startsWith('conflicts.') && key !== 'conditions',
        ).length,
);

function cellError(enrollment: string, component: string): string | undefined {
    return (
        localErrors[cellKey(enrollment, component)] ??
        gradeErrorBag.value[`scores.${enrollment}.${component}`]
    );
}

function cellInConflict(enrollment: string, component: string): boolean {
    return cellKey(enrollment, component) in conflicts;
}

function improvementError(enrollment: string): string | undefined {
    return (
        localErrors[improvementConflictKey(enrollment)] ??
        gradeErrorBag.value[`improvements.${enrollment}`]
    );
}

function improvementInConflict(enrollment: string): boolean {
    return improvementConflictKey(enrollment) in conflicts;
}

/*
 * Leva o teclado ao primeiro problema, pela ordem da grelha. A mensagem e a célula só existem no
 * separador «Classificações»: quem guardou a partir de outro (a guarda de saída) é levado até lá.
 */
function focusFirstProblem(): void {
    if (tab.value !== 'classificacoes') {
        selectTab('classificacoes');
    }

    for (const student of props.students) {
        for (const component of props.regime?.components ?? []) {
            if (
                cellError(student.enrollment, component.ulid) ||
                cellInConflict(student.enrollment, component.ulid)
            ) {
                focusCell(`s-${student.enrollment}-${component.ulid}`);

                return;
            }
        }

        if (
            improvementError(student.enrollment) ||
            improvementInConflict(student.enrollment)
        ) {
            focusCell(`i-${student.enrollment}`);

            return;
        }
    }
}

function focusCell(id: string): void {
    void nextTick(() => {
        const element = document.getElementById(id);
        element?.scrollIntoView?.({ block: 'center' });
        element?.focus();
    });
}

function cellHistory(enrollment: string, component: string): HistoryEntry[] {
    return props.history.scores[enrollment]?.[component] ?? [];
}

/* A nota que a falta tirou: o histórico guarda-a, e anular a falta pode repô-la. */
function scoreBeforeAbsence(
    enrollment: string,
    component: string,
): string | null {
    const entry = cellHistory(enrollment, component).find(
        (item) => item.action === 'marked_absent',
    );

    return entry?.previous_value ?? null;
}

function changeStatus(
    enrollment: string,
    component: string,
    next: ScoreCell['status'],
): void {
    const draft = cells[cellKey(enrollment, component)];

    if (!draft) {
        return;
    }

    if (next === 'absent' && draft.score.trim() !== '') {
        const confirmed = window.confirm(
            `Marcar falta? A nota ${draft.score.trim()} sai desta prova, mas fica no histórico e pode ser reposta.`,
        );

        if (!confirmed) {
            return;
        }

        draft.score = '';
        draft.portfolio = '';
    }

    if (
        draft.status === 'absent' &&
        next !== 'absent' &&
        draft.score.trim() === ''
    ) {
        const previous = scoreBeforeAbsence(enrollment, component);

        if (
            previous !== null &&
            window.confirm(
                `Repor a nota anterior (${formatDecimal(previous)})?`,
            )
        ) {
            draft.score = toInputText(previous);
        }
    }

    draft.status = next;
}

function formatWhen(at: string): string {
    return new Date(at).toLocaleString('pt-PT', {
        dateStyle: 'short',
        timeStyle: 'short',
    });
}

function historyLine(entry: HistoryEntry): string {
    const scale = entry.max_score
        ? ` (em ${formatDecimal(entry.max_score)})`
        : '';

    return `${formatWhen(entry.at)} · ${entry.by ?? '—'} · ${describeCellValue(entry.previous_status, entry.previous_value)} → ${describeCellValue(entry.new_status, entry.new_value)}${scale}${entry.from_grid ? ' · da grelha de correção' : ''}`;
}

/*
 * Uma gravação a caminho, do envio ao fim do pedido. Quem quer sair espera por ela: dizer «perde
 * o que escreveu» seria falso, e outro pedido interrompia-a.
 */
function trackFlight() {
    let flight: Promise<void> | null = null;

    return {
        current: (): Promise<void> | null => flight,
        start(): () => void {
            let resolve: () => void = () => {};
            flight = new Promise<void>((done) => (resolve = done));

            return () => {
                flight = null;
                resolve();
            };
        },
    };
}

const gradesFlight = trackFlight();
const regimeFlight = trackFlight();

/* Terminar sessão travado: diz-se que a sessão não terminou. */
function guardLabel(section: string): (exitPath: string | null) => string {
    return (exitPath) =>
        exitPath === '/logout' ? `${section} (a sessão não terminou)` : section;
}

/* `done` diz à guarda se ficou tudo gravado: só então deixa sair da página. */
function saveGrades(done?: (saved: boolean) => void): void {
    gradesProblem.value = null;
    gradesSaved.value = null;

    for (const key of Object.keys(localErrors)) {
        delete localErrors[key];
    }

    const scores: ScorePayload[] = [];
    const sentKeys: string[] = [];

    for (const student of props.students) {
        for (const component of props.regime?.components ?? []) {
            const key = cellKey(student.enrollment, component.ulid);

            // Um conflito por decidir nunca segue no «Guardar»: espera pela decisão da docente.
            if (
                !cellChanged(student.enrollment, component.ulid) ||
                key in conflicts
            ) {
                continue;
            }

            const cell = cells[key];
            const texts =
                cell.status === 'absent'
                    ? []
                    : [cell.score, cell.portfolio].filter(
                          (text) => text.trim() !== '',
                      );

            if (texts.some((text) => !isValidDecimal(text))) {
                localErrors[key] =
                    'Não é um número. Use algarismos, com vírgula ou ponto.';

                continue;
            }

            if (texts.some((text) => !hasAtMostTwoDecimals(text))) {
                localErrors[key] =
                    'Use no máximo duas casas decimais (por exemplo, 14,75).';

                continue;
            }

            sentKeys.push(key);
            scores.push({
                enrollment: student.enrollment,
                component: component.ulid,
                score: cell.status === 'absent' ? null : toWire(cell.score),
                status: cell.status,
                portfolio_points:
                    component.allows_portfolio && cell.status !== 'absent'
                        ? toWire(cell.portfolio)
                        : null,
                revision: cell.revision,
            });
        }
    }

    const improvements: ImprovementPayload[] = [];
    const sentImprovements: string[] = [];

    for (const student of props.students) {
        const key = improvementConflictKey(student.enrollment);

        if (!improvementChanged(student.enrollment) || key in conflicts) {
            continue;
        }

        const draft = improvementDrafts[student.enrollment];

        if (
            draft.value.trim() !== '' &&
            (!isValidDecimal(draft.value) || !hasAtMostTwoDecimals(draft.value))
        ) {
            localErrors[key] =
                'O acréscimo tem de ser um número com no máximo duas casas decimais.';

            continue;
        }

        if (draft.value.trim() !== '' && draft.justification.trim() === '') {
            localErrors[key] =
                'Indique a justificação do acréscimo de melhoria.';

            continue;
        }

        sentImprovements.push(student.enrollment);
        improvements.push({
            enrollment: student.enrollment,
            value: toWire(draft.value),
            justification: draft.justification.trim(),
            revision: draft.revision,
        });
    }

    if (Object.keys(localErrors).length > 0) {
        gradesProblem.value = `Nada foi gravado: ${Object.keys(localErrors).length === 1 ? 'há um valor a corrigir' : `há ${Object.keys(localErrors).length} valores a corrigir`}. O cursor foi levado ao primeiro.`;
        focusFirstProblem();
        done?.(false);

        return;
    }

    if (scores.length === 0 && improvements.length === 0) {
        gradesProblem.value =
            conflictCount.value > 0
                ? 'Decida primeiro os conflitos assinalados.'
                : 'Não há alterações por guardar.';

        if (conflictCount.value > 0) {
            focusFirstProblem();
        }

        done?.(false);

        return;
    }

    const operation = newOperationId();
    let saved = false;
    // O que seguiu, tal como seguiu: só o que não mudou entretanto passa a mostrar o servidor.
    const sentCells = Object.fromEntries(
        sentKeys.map((key) => [key, { ...cells[key] }]),
    );
    const sentDrafts = Object.fromEntries(
        sentImprovements.map((enrollment) => [
            enrollment,
            { ...improvementDrafts[enrollment] },
        ]),
    );
    const finished = gradesFlight.start();

    stayOnPage(() =>
        gradesForm
            .transform(() => ({ scores, improvements, operation }))
            .put(`${base.value}/classificacoes`, {
                preserveScroll: true,
                // O que foi gravado passa a mostrar o valor do servidor; o resto fica como estava.
                onSuccess: () => {
                    saved = true;

                    for (const key of sentKeys) {
                        const [enrollment, component] = key.split('|');
                        const stored = storedCell(enrollment, component);
                        const sent = sentCells[key];
                        const now = cells[key];

                        if (
                            now.score === sent.score &&
                            now.status === sent.status &&
                            now.portfolio === sent.portfolio
                        ) {
                            cells[key] = stored;
                        } else {
                            // Corrigida durante o pedido: fica por guardar, sobre a revisão nova.
                            now.revision = stored.revision;
                        }
                    }

                    for (const enrollment of sentImprovements) {
                        const stored = storedImprovement(enrollment);
                        const sent = sentDrafts[enrollment];
                        const now = improvementDrafts[enrollment];

                        if (
                            now.value === sent.value &&
                            now.justification === sent.justification
                        ) {
                            improvementDrafts[enrollment] = stored;
                        } else {
                            now.revision = stored.revision;
                        }
                    }

                    const total = sentKeys.length + sentImprovements.length;
                    gradesSaved.value = `Guardado: ${total} ${total === 1 ? 'alteração' : 'alterações'}.`;
                },
                // Num erro ou conflito nada foi gravado, e o que a docente escreveu continua na grelha.
                onError: (errors: Record<string, string>) => {
                    for (const [field, message] of Object.entries(errors)) {
                        const score = field.match(
                            /^conflicts\.scores\.([^.]+)\.([^.]+)$/,
                        );
                        const improvement = field.match(
                            /^conflicts\.improvements\.([^.]+)$/,
                        );

                        if (score) {
                            conflicts[cellKey(score[1], score[2])] = {
                                message,
                            };
                        } else if (improvement) {
                            conflicts[improvementConflictKey(improvement[1])] =
                                {
                                    message,
                                };
                        }
                    }

                    gradesProblem.value =
                        errors.conditions ??
                        (conflictCount.value > 0
                            ? 'Nada foi gravado: há valores alterados noutra janela. Decida cada conflito assinalado; as suas outras alterações continuam na grelha.'
                            : 'Nada foi gravado. Corrija os valores assinalados.');
                    focusFirstProblem();
                },
                // Um conflito por decidir fica de fora do envio: ainda há trabalho por gravar.
                onFinish: () => {
                    finished();
                    done?.(saved && pendingChanges.value === 0);
                },
            }),
    );
}

/*
 * Sair da página com notas, justificações ou o regime por guardar pergunta primeiro (menu,
 * ligações, «voltar» do browser). Fechar ou recarregar o separador é do `beforeunload`, acima.
 */
useUnsavedSource({
    label: guardLabel('Classificações'),
    isDirty: () => pendingChanges.value > 0,
    isSubmitting: () => stayingOnPage,
    inFlight: gradesFlight.current,
    save: () => new Promise<boolean>((resolve) => saveGrades(resolve)),
    discard: () => {
        for (const key of Object.keys(conflicts)) {
            delete conflicts[key];
        }

        for (const key of Object.keys(cells)) {
            delete cells[key];
        }

        for (const key of Object.keys(improvementDrafts)) {
            delete improvementDrafts[key];
        }

        ensureDrafts();
    },
});

useUnsavedSource({
    label: guardLabel('Regime de avaliação'),
    isDirty: () => props.canEdit && regimeForm.isDirty === true,
    isSubmitting: () => stayingOnPage,
    inFlight: regimeFlight.current,
    discard: () => regimeForm.reset(),
});

/* ------------------------------------------------------------ Grelha compacta */

/*
 * A grelha comporta-se como uma folha de cálculo: Enter (ou ↓) vai para o estudante
 * seguinte na mesma prova, Shift+Enter (ou ↑) para o anterior, Tab para o campo seguinte.
 * «F» numa nota marca falta (com confirmação se já houver nota); Delete numa falta anula-a.
 * Os campos secundários (estado, carteira, justificação, histórico, conflitos) ficam numa
 * linha de detalhe que se abre só quando é precisa — e abre-se sozinha num conflito.
 */
const expandedRows = reactive<Record<string, boolean>>({});

/* Ao entrar na grelha, a página sobe para a grelha ocupar o ecrã: mais estudantes à vista. */
function bringGridIntoView(event: FocusEvent): void {
    const scroller = event.currentTarget as HTMLElement | null;

    // Só ao entrar num campo para escrever. Num botão («⋯», «Histórico»), o foco chega no
    // premir do rato: a página subia antes do largar e o clique perdia-se (abria só à segunda).
    if (
        !(event.target instanceof HTMLInputElement) &&
        !(event.target instanceof HTMLTextAreaElement)
    ) {
        return;
    }

    if (!scroller || typeof window === 'undefined') {
        return;
    }

    const top = scroller.getBoundingClientRect().top;

    if (top > 96) {
        scroller.scrollIntoView?.({ block: 'start' });
    }
}
const gridSearch = ref('');
const gridSearchMessage = ref<string | null>(null);

function toggleRow(enrollment: string): void {
    expandedRows[enrollment] = !expandedRows[enrollment];
}

function rowHasProblem(enrollment: string): boolean {
    return (
        (props.regime?.components ?? []).some(
            (component) =>
                cellError(enrollment, component.ulid) !== undefined ||
                cellInConflict(enrollment, component.ulid),
        ) ||
        improvementError(enrollment) !== undefined ||
        improvementInConflict(enrollment)
    );
}

watch(
    () => Object.keys(conflicts).length + Object.keys(localErrors).length,
    () => {
        for (const student of props.students) {
            if (rowHasProblem(student.enrollment)) {
                expandedRows[student.enrollment] = true;
            }
        }
    },
);

function gridColumns(): number {
    return (
        (props.regime?.components.length ?? 0) +
        (Number(props.regime?.improvement_max ?? 0) > 0 ? 1 : 0)
    );
}

function focusGrid(row: number, column: number): boolean {
    const element = document.querySelector<HTMLInputElement>(
        `[data-grid-row="${row}"][data-grid-col="${column}"]`,
    );

    if (!element) {
        return false;
    }

    element.focus();
    element.select?.();
    element.scrollIntoView?.({ block: 'nearest' });

    return true;
}

function onGridKey(
    event: KeyboardEvent,
    row: number,
    column: number,
    enrollment: string,
    component: string | null,
): void {
    if (
        event.key === 'Enter' ||
        event.key === 'ArrowDown' ||
        event.key === 'ArrowUp'
    ) {
        event.preventDefault();
        const step =
            event.key === 'ArrowUp' || (event.key === 'Enter' && event.shiftKey)
                ? -1
                : 1;
        focusGrid(row + step, column);

        return;
    }

    if (component === null) {
        return;
    }

    const draft = cells[cellKey(enrollment, component)];

    if (
        (event.key === 'f' || event.key === 'F') &&
        !event.ctrlKey &&
        !event.metaKey &&
        draft?.status !== 'absent'
    ) {
        event.preventDefault();
        changeStatus(enrollment, component, 'absent');

        return;
    }

    if (
        (event.key === 'Delete' || event.key === 'Backspace') &&
        draft?.status === 'absent'
    ) {
        event.preventDefault();
        changeStatus(enrollment, component, 'recorded');
    }
}

function normalizeSearch(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

const gridMatches = computed(() => {
    const query = normalizeSearch(gridSearch.value);

    if (query === '') {
        return new Set<string>();
    }

    return new Set(
        props.students
            .filter((student) =>
                normalizeSearch(
                    `${student.name} ${student.number ?? ''}`,
                ).includes(query),
            )
            .map((student) => student.enrollment),
    );
});

/* Localizar: leva o cursor à primeira nota do primeiro estudante encontrado. */
function locateStudent(): void {
    const index = props.students.findIndex((student) =>
        gridMatches.value.has(student.enrollment),
    );

    if (index < 0) {
        gridSearchMessage.value =
            gridSearch.value.trim() === ''
                ? null
                : 'Nenhum estudante com esse nome ou número.';

        return;
    }

    gridSearchMessage.value = `${gridMatches.value.size} ${gridMatches.value.size === 1 ? 'estudante encontrado' : 'estudantes encontrados'}.`;
    focusGrid(index, 0);
}

function cellSummary(enrollment: string, component: string): string {
    const draft = cells[cellKey(enrollment, component)];

    if (!draft) {
        return '';
    }

    const parts: string[] = [];

    if (draft.status === 'alternative') {
        parts.push('alternativa');
    }

    if (draft.portfolio.trim() !== '') {
        parts.push(`carteira ${draft.portfolio.trim()}`);
    }

    return parts.join(' · ');
}

/* ------------------------------------------------------------ Exames (secção) */

type ExamFilter = 'relevant' | 'all';
const examFilter = ref<ExamFilter>('relevant');
const examSearch = ref('');

const resultsByEnrollment = computed(
    () => new Map(props.results.map((result) => [result.enrollment, result])),
);

/* Só os estudantes a quem o exame diz respeito: encaminhados para exame ou com tentativas registadas. */
function examRelevant(enrollment: string): boolean {
    const result = resultsByEnrollment.value.get(enrollment);

    return (
        (props.exams[enrollment] ?? []).length > 0 ||
        // Uma tentativa anulada tem de continuar à vista, para se poder repor.
        (props.annulledExams?.[enrollment] ?? []).length > 0 ||
        result?.periodic_state === 'exam_required'
    );
}

const examRows = computed(() => {
    const query = normalizeSearch(examSearch.value);

    return props.students.filter(
        (student) =>
            (examFilter.value === 'all' || examRelevant(student.enrollment)) &&
            (query === '' ||
                normalizeSearch(
                    `${student.name} ${student.number ?? ''}`,
                ).includes(query)),
    );
});

const examRelevantCount = computed(
    () =>
        props.students.filter((student) => examRelevant(student.enrollment))
            .length,
);

const problemSummary = computed(() => {
    const parts: string[] = [];

    if (errorCount.value > 0) {
        parts.push(
            `${errorCount.value} ${errorCount.value === 1 ? 'valor a corrigir' : 'valores a corrigir'}`,
        );
    }

    if (conflictCount.value > 0) {
        parts.push(
            `${conflictCount.value} ${conflictCount.value === 1 ? 'conflito por decidir' : 'conflitos por decidir'}`,
        );
    }

    return parts.join(' · ');
});

/* Um acréscimo escrito sem justificação abre o detalhe, onde a justificação se escreve. */
function openJustificationIfNeeded(enrollment: string): void {
    const draft = improvementDrafts[enrollment];

    if (
        draft &&
        draft.value.trim() !== '' &&
        draft.justification.trim() === ''
    ) {
        expandedRows[enrollment] = true;
    }
}

function examSituation(enrollment: string): string {
    const result = resultsByEnrollment.value.get(enrollment);

    return result ? periodicText(result) : '';
}

/* ---------------------------------------------------------------------- Exames */

const examOpen = ref(false);
const examEditing = ref<ExamAttempt | null>(null);
const examForm = useForm({
    enrollment: '',
    season: 'normal',
    taken_on: '',
    score: '',
    status: 'recorded',
});

function studentName(enrollment: string): string {
    return (
        props.students.find((student) => student.enrollment === enrollment)
            ?.name ?? ''
    );
}

function openExam(
    enrollment: string,
    attempt: ExamAttempt | null = null,
): void {
    examEditing.value = attempt;
    examForm.clearErrors();
    examForm.enrollment = enrollment;
    examForm.season = attempt?.season ?? 'normal';
    examForm.taken_on = attempt?.taken_on ?? '';
    examForm.score = toInputText(attempt?.score);
    examForm.status = attempt?.status ?? 'recorded';
    examOpen.value = true;
}

function saveExam(): void {
    if (examForm.score.trim() !== '' && !isValidDecimal(examForm.score)) {
        examForm.setError(
            'score',
            'A nota tem de ser um número, com vírgula ou ponto.',
        );

        return;
    }

    const options = {
        preserveScroll: true,
        onSuccess: () => (examOpen.value = false),
    };

    stayOnPage(() => {
        if (examEditing.value) {
            examForm
                .transform((data) => ({
                    taken_on: data.taken_on || null,
                    score: data.status === 'absent' ? null : toWire(data.score),
                    status: data.status,
                    revision:
                        props.revisions.exams[examEditing.value?.ulid ?? ''] ??
                        null,
                }))
                .put(`/superior/exames/${examEditing.value.ulid}`, options);
        } else {
            examForm
                .transform((data) => ({
                    ...data,
                    taken_on: data.taken_on || null,
                    score: data.status === 'absent' ? null : toWire(data.score),
                }))
                .post(`${base.value}/exames`, options);
        }
    });
}

/*
 * Dois avisos no diálogo, sem impedir nada: o que o regime em vigor não vai usar e o que já está
 * registado. Uma tentativa corrige-se ou anula-se, nunca se apaga.
 */
const examAlreadyApproved = computed(
    () =>
        resultsByEnrollment.value.get(examForm.enrollment)?.periodic_state ===
        'approved',
);

const examSameSeason = computed(() =>
    examEditing.value
        ? []
        : (props.exams[examForm.enrollment] ?? []).filter(
              (attempt) => attempt.season === examForm.season,
          ),
);

/* ------------------------------------------------------------------ Resultados */

const PERIODIC_LABELS: Record<StudentResult['periodic_state'], string> = {
    approved: 'Aprovado',
    open: 'Provas por lançar',
    open_below_global: 'Abaixo do limiar · melhoria por decidir',
    exam_required: 'Segue para exame',
};

const EXAM_LABELS: Record<StudentResult['exam_state'], string> = {
    not_needed: 'Não é necessário',
    not_applicable_yet: '—',
    pending: 'Por realizar',
    approved: 'Aprovado em exame',
    not_approved: 'Não aprovado em exame',
    teacher_decision: 'Tentativa a decidir pelo docente',
};

function periodicText(result: StudentResult): string {
    if (result.periodic_state === 'approved') {
        return result.improvement_state === 'pending'
            ? `Aprovado (${result.periodic_final ?? ''}) · melhoria por decidir`
            : `Aprovado — ${result.periodic_final ?? ''}`;
    }

    // T06: depois de decidida a melhoria, abaixo do limiar é «não aprovado» nesta via, nunca «por decidir».
    if (
        result.periodic_state === 'exam_required' &&
        result.reasons.includes('global_minimum')
    ) {
        return 'Não aprovado na avaliação contínua — segue para exame';
    }

    return PERIODIC_LABELS[result.periodic_state];
}

function reasonText(reason: StudentResult['reasons'][number]): string {
    if (reason === 'absent') {
        return 'falta a uma prova';
    }

    if (reason === 'component_minimum') {
        return 'prova abaixo do mínimo';
    }

    return `abaixo de ${formatDecimal(props.regime?.global_minimum)}`;
}

function improvementText(result: StudentResult): string {
    switch (result.improvement_state) {
        case 'not_offered':
            return '—';
        case 'awaiting_scores':
            return '—';
        case 'pending':
            return 'por decidir';
        case 'zero':
            return 'sem acréscimo';
        case 'not_applicable':
            return result.improvement === null
                ? 'não se aplica'
                : `não se aplica (registado ${formatDecimal(result.improvement)})`;
        default:
            return formatDecimal(result.improvement);
    }
}

/* O acréscimo aplicado só se mostra à parte quando difere do atribuído (teto de 20). */
function appliedDiffers(result: StudentResult): boolean {
    return (
        result.improvement_state === 'assigned' &&
        result.improvement_applied !== null &&
        !sameDecimal(result.improvement_applied, result.improvement)
    );
}

const CONCLUSION_LABELS: Record<StudentResult['conclusion'], string> = {
    concluded: 'Concluído',
    provisional: 'Provisório',
    insufficient: 'Informação insuficiente',
    exam_pending: 'Segue para exame',
    not_approved: 'Não aprovado',
};

function conclusionDetail(result: StudentResult): string | null {
    if (result.conclusion === 'provisional') {
        return result.exam_state === 'teacher_decision'
            ? 'falta decidir a tentativa de exame que conta'
            : 'falta decidir a melhoria';
    }

    if (result.conclusion === 'insufficient') {
        return 'há provas por lançar';
    }

    if (result.conclusion === 'not_approved') {
        const last = result.exam_attempts[result.exam_attempts.length - 1];

        return last
            ? `última tentativa: ${SEASON_LABELS[last.season] ?? last.season}`
            : null;
    }

    return null;
}

/* ------------------------------------------------ Concluir o registo de melhorias */

const concludeOpen = ref(false);
const concludeProcessing = ref(false);
const concludeError = ref<string | null>(null);

function openConclude(): void {
    concludeError.value = null;
    concludeOpen.value = true;
}

function confirmConclude(): void {
    if (!props.improvementClosing) {
        return;
    }

    concludeProcessing.value = true;
    const closing = props.improvementClosing;
    stayOnPage(() =>
        router.post(
            `${base.value}/melhorias/concluir`,
            {
                operation: newOperationId(),
                pending: closing.pending,
                fingerprint: closing.fingerprint,
            },
            {
                preserveScroll: true,
                onSuccess: () => (concludeOpen.value = false),
                onError: (errors: Record<string, string>) => {
                    concludeError.value =
                        errors.conclude ??
                        Object.values(errors)[0] ??
                        'Não foi possível concluir.';
                },
                onFinish: () => (concludeProcessing.value = false),
            },
        ),
    );
}

/* ---------------------------------------------- Tentativa de exame que conta (T12) */

const decisionOpen = ref(false);
const decisionResult = ref<StudentResult | null>(null);
const decisionForm = useForm({
    enrollment: '',
    attempt: '',
    reason: '',
    revision: null as number | null,
});

function openDecision(result: StudentResult): void {
    decisionResult.value = result;
    decisionForm.clearErrors();
    decisionForm.enrollment = result.enrollment;
    decisionForm.attempt = result.considered_attempt ?? '';
    decisionForm.reason = '';
    decisionForm.revision = result.exam_decision?.revision ?? null;
    decisionOpen.value = true;
}

function saveDecision(): void {
    stayOnPage(() =>
        decisionForm.post(`${base.value}/exames/decisao`, {
            preserveScroll: true,
            onSuccess: () => (decisionOpen.value = false),
        }),
    );
}

const decisionErrors = computed(
    () => decisionForm.errors as Record<string, string | undefined>,
);

/*
 * O QUE CADA FOLHA DA PAUTA LEVA. Com 30 estudantes são várias folhas, e uma folha solta tem
 * nomes e notas: cada uma diz a unidade, o aviso de que não é a pauta oficial, a página e a data
 * de impressão (caixas de margem do `@page`, via PrintableDocument; só o Chromium as desenha —
 * nos outros navegadores fica o cabeçalho da primeira folha).
 */
const PAUTA_NOTICE =
    'Documento de apoio à avaliação. Não substitui a pauta oficial da instituição.';
const pautaSheetHeader = computed(
    () =>
        `${props.unit.name} (${props.unit.code}) · ${props.unit.label} · ${props.unit.year_label}` +
        (props.unit.institution_name
            ? ` · ${props.unit.institution_name}`
            : ''),
);
const printedAt = ref(new Date());
const pautaSheetStamp = computed(
    () =>
        `Impresso em ${printedAt.value.toLocaleString('pt-PT', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        })}`,
);

/* Também com Ctrl+P: a data é a do momento em que se imprime, não a de quando a página abriu. */
function refreshPrintedAt(): void {
    printedAt.value = new Date();
}

onMounted(() => window.addEventListener('beforeprint', refreshPrintedAt));
onBeforeUnmount(() =>
    window.removeEventListener('beforeprint', refreshPrintedAt),
);

function printPage(): void {
    refreshPrintedAt();
    void nextTick(() => window.print());
}
</script>

<template>
    <Head :title="`${unit.name} — Ensino Superior`" />

    <div class="mx-auto w-full max-w-6xl space-y-4 p-4">
        <p class="print:hidden">
            <Link
                href="/superior"
                class="inline-flex min-h-11 items-center text-sm text-primary underline-offset-4 hover:underline"
                >← Ensino Superior</Link
            >
        </p>

        <SyntheticDataNotice />

        <PageHeader
            :title="unit.name"
            :description="`${unit.code} · ${unit.label} · ${unit.year_label}${unit.institution_name ? ' · ' + unit.institution_name : ''}`"
        />

        <div v-if="canEdit" class="-mt-2 print:hidden">
            <Button
                type="button"
                variant="link"
                class="min-h-11 px-0"
                data-test="edit-unit"
                @click="editingUnit = true"
                >Corrigir nome, código ou edição</Button
            >
        </div>
        <UnitEditDialog
            :base="base"
            :unit="unit"
            :open="editingUnit"
            :history="unitHistory ?? []"
            @close="editingUnit = false"
            @submit="stayOnPage"
        />
        <Dialog
            :open="annullingExam !== null"
            @update:open="!$event && (annullingExam = null)"
        >
            <DialogContent v-if="annullingExam">
                <DialogHeader>
                    <DialogTitle>Anular tentativa de exame</DialogTitle>
                    <DialogDescription>
                        {{ annullingExam.name }} ·
                        {{ SEASON_LABELS[annullingExam.attempt.season] }}:
                        {{
                            annullingExam.attempt.status === 'absent'
                                ? 'faltou'
                                : formatDecimal(annullingExam.attempt.score)
                        }}. Deixa de contar e sai da pauta. Fica guardada e pode
                        repô-la. Se tinha escolhido qual tentativa conta, essa
                        escolha fica suspensa enquanto estiver anulada.
                    </DialogDescription>
                </DialogHeader>
                <InputError :message="examStatusError" />
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        @click="annullingExam = null"
                        >Manter</Button
                    >
                    <Button
                        type="button"
                        variant="destructive"
                        class="min-h-11"
                        data-test="confirm-annul-exam"
                        :disabled="examStatusForm.processing"
                        @click="
                            changeExamStatus(annullingExam.attempt, 'anular')
                        "
                        >Anular tentativa</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <div
            class="flex flex-wrap gap-2 print:hidden"
            role="tablist"
            aria-label="Secções da unidade curricular"
        >
            <Button
                v-for="item in TABS"
                :id="`tab-${item.key}`"
                :key="item.key"
                role="tab"
                :aria-selected="tab === item.key"
                :aria-controls="`panel-${item.key}`"
                :variant="tab === item.key ? 'default' : 'outline'"
                size="sm"
                class="min-h-11"
                :data-test="`tab-${item.key}`"
                @click="selectTab(item.key)"
            >
                {{ item.label }}
            </Button>
        </div>

        <!-- Estudantes -->
        <section
            v-if="tab === 'estudantes'"
            id="panel-estudantes"
            role="tabpanel"
            aria-labelledby="tab-estudantes"
            class="space-y-4"
        >
            <EmptyState
                v-if="students.length === 0"
                title="Ainda não há estudantes nesta unidade curricular."
                description="Adicione o primeiro abaixo: basta o nome."
            />
            <TableShell v-else>
                <template #head>
                    <tr>
                        <th class="px-4 py-2.5 font-medium">Número</th>
                        <th class="px-4 py-2.5 font-medium">Nome</th>
                        <th v-if="canEdit" class="px-4 py-2.5">
                            <span class="sr-only">Ações</span>
                        </th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="student in students" :key="student.enrollment">
                        <td class="px-4 py-3 text-muted-foreground">
                            {{ student.number ?? '—' }}
                        </td>
                        <td class="px-4 py-3 font-medium">
                            {{ student.name }}
                        </td>
                        <td v-if="canEdit" class="px-4 py-1 text-right">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="min-h-11"
                                :aria-label="`Corrigir ${student.name}`"
                                :data-test="`edit-student-${student.enrollment}`"
                                @click="editingStudent = student"
                                >Corrigir</Button
                            >
                        </td>
                    </tr>
                </template>
            </TableShell>

            <section
                v-if="canEdit && !creationClosed"
                class="space-y-3 rounded-xl border border-border p-4"
                aria-labelledby="import-heading"
                data-test="student-import"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 id="import-heading" class="font-semibold">
                            Colar uma lista de estudantes
                        </h3>
                        <!-- Aberto o painel, a explicação é a dele (mais completa): não se repete. -->
                        <p
                            v-if="!importOpen"
                            class="text-sm text-muted-foreground"
                        >
                            Copie as colunas do Excel (nome e número) e cole-as
                            aqui. Vê tudo antes de inscrever.
                        </p>
                    </div>
                    <Button
                        v-if="!importOpen"
                        type="button"
                        class="min-h-11"
                        data-test="open-import"
                        @click="importOpen = true"
                        >Colar lista</Button
                    >
                </div>
                <StudentListImport
                    v-if="importOpen"
                    ref="studentImport"
                    :class-ulid="unit.ulid"
                    @imported="onStudentsImported"
                    @restore="restoreEnrollment"
                    @cancel="importOpen = false"
                />
            </section>

            <form
                v-if="canEdit && !creationClosed"
                class="grid gap-3 rounded-xl border border-border p-4 sm:grid-cols-[1fr_12rem_auto] sm:items-end"
                @submit.prevent="addStudent"
            >
                <div class="grid gap-2">
                    <Label for="student-name">Nome do estudante</Label>
                    <Input
                        id="student-name"
                        v-model="studentForm.name"
                        maxlength="120"
                        required
                    />
                    <InputError :message="studentForm.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="student-number">Número (opcional)</Label>
                    <Input
                        id="student-number"
                        v-model="studentForm.number"
                        maxlength="30"
                    />
                    <InputError :message="studentForm.errors.number" />
                </div>
                <Button
                    type="submit"
                    class="min-h-11"
                    :disabled="studentForm.processing"
                    ><Plus class="size-4" /> Adicionar estudante</Button
                >
                <p
                    v-if="studentLimitError"
                    role="alert"
                    class="text-sm text-destructive sm:col-span-3"
                    data-test="student-limit-error"
                >
                    {{ studentLimitError }}
                </p>
                <div
                    v-if="duplicate"
                    class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 sm:col-span-3"
                    role="alert"
                    data-test="student-duplicate"
                >
                    <p>{{ duplicate.message }}</p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="
                                duplicate.options.includes('restore') &&
                                duplicate.enrollment
                            "
                            type="button"
                            class="min-h-11"
                            data-test="duplicate-restore"
                            :disabled="restoreForm.processing"
                            @click="restoreEnrollment(duplicate.enrollment)"
                            >Repor essa inscrição</Button
                        >
                        <Button
                            v-if="duplicate.options.includes('same')"
                            type="button"
                            class="min-h-11"
                            data-test="duplicate-same"
                            :disabled="studentForm.processing"
                            @click="resolveDuplicate('same')"
                            >É a mesma pessoa: inscrever essa ficha</Button
                        >
                        <Button
                            v-if="duplicate.options.includes('other')"
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            data-test="duplicate-other"
                            :disabled="studentForm.processing"
                            @click="resolveDuplicate('other')"
                            >É outra pessoa: criar ficha nova</Button
                        >
                    </div>
                </div>
            </form>

            <div
                v-if="(annulled ?? []).length > 0"
                class="rounded-md border p-3 text-sm"
                data-test="annulled-enrollments"
            >
                <h3 class="font-medium">
                    Inscrições anuladas ({{ annulled?.length }})
                </h3>
                <p class="text-muted-foreground">
                    Não aparecem na pauta nem contam. Nada foi apagado.
                </p>
                <ul class="mt-2 divide-y">
                    <li
                        v-for="student in annulled"
                        :key="student.enrollment"
                        class="flex flex-wrap items-center justify-between gap-2 py-1"
                    >
                        <span>
                            {{ student.name }} ·
                            {{ student.number ?? 'sem número' }}
                            <span
                                v-if="student.at"
                                class="block text-xs text-muted-foreground"
                                >Anulada em {{ formatWhen(student.at)
                                }}<template v-if="student.by"
                                    >, por {{ student.by }}</template
                                ></span
                            >
                        </span>
                        <span class="flex gap-2">
                            <Button
                                v-if="canEdit"
                                type="button"
                                variant="ghost"
                                class="min-h-11"
                                :aria-label="`Corrigir ${student.name}`"
                                :data-test="`edit-annulled-${student.enrollment}`"
                                @click="editingStudent = student"
                                >Corrigir</Button
                            >
                            <Button
                                v-if="canEdit"
                                type="button"
                                variant="outline"
                                class="min-h-11"
                                :disabled="restoreForm.processing"
                                :aria-label="`Repor ${student.name}`"
                                :data-test="`restore-${student.enrollment}`"
                                @click="restoreEnrollment(student.enrollment)"
                                >Repor</Button
                            >
                        </span>
                    </li>
                </ul>
                <div
                    ref="restoreErrorRegion"
                    tabindex="-1"
                    data-test="restore-error"
                >
                    <InputError :message="restoreError" />
                </div>
            </div>

            <StudentEditDialog
                :base="base"
                :student="editingStudent"
                :history="
                    editingStudent
                        ? (corrections?.[editingStudent.enrollment] ?? [])
                        : []
                "
                :records="
                    editingStudent
                        ? recordSummary(editingStudent.enrollment)
                        : ''
                "
                :other-units="otherUnits ?? []"
                :annulled="
                    (annulled ?? []).some(
                        (item) =>
                            item.enrollment === editingStudent?.enrollment,
                    )
                "
                @close="editingStudent = null"
                @annulled="
                    focusSoon(`[data-test=&quot;restore-${$event}&quot;]`)
                "
                @submit="stayOnPage"
            />
        </section>

        <!-- Regime -->
        <section
            v-if="tab === 'regime'"
            id="panel-regime"
            role="tabpanel"
            aria-labelledby="tab-regime"
            class="space-y-4"
        >
            <div v-if="regime === null" class="space-y-3">
                <EmptyState
                    title="O regime de avaliação ainda não está definido."
                    description="O regime diz quantas provas há, quanto vale cada uma e a partir de que nota se cumpre o mínimo. Pode começar por um modelo e ajustá-lo depois."
                >
                    <template v-if="canEdit" #action>
                        <div class="flex flex-wrap justify-center gap-2">
                            <Button
                                class="min-h-11"
                                data-test="apply-template"
                                @click="applyTemplate('two_exams')"
                                >Usar o modelo «Duas provas escritas»</Button
                            >
                            <Button
                                variant="outline"
                                class="min-h-11"
                                data-test="apply-template-local"
                                @click="
                                    applyTemplate(
                                        'two_exams_minimums_improvement',
                                    )
                                "
                            >
                                Usar «Duas provas com mínimos e acréscimo de
                                melhoria»
                            </Button>
                        </div>
                    </template>
                </EmptyState>
                <InputError
                    :message="
                        pageErrors.template ??
                        pageErrors.regime ??
                        pageErrors.components
                    "
                    class="text-center"
                />
                <p class="text-center text-sm text-muted-foreground">
                    «Duas provas escritas»: duas provas de 50 %, aprovação a
                    partir de 9,5 e exame com mínimo de 9,5 — sem mínimos por
                    prova, sem carteira e sem acréscimo de melhoria. «Com
                    mínimos e acréscimo de melhoria»: além disso, mínimo de 8 em
                    20 em cada prova, carteira até 5 e acréscimo de melhoria até
                    1,5. Ajusta-se tudo depois.
                </p>
            </div>

            <form v-else class="space-y-5" @submit.prevent="saveRegime">
                <p
                    v-if="hasRecords"
                    class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                    data-test="records-warning"
                    role="note"
                >
                    Já há classificações registadas. Só pode alterar textos
                    (designações das provas e critérios): provas, pesos e
                    mínimos ficam bloqueados para não alterar resultados já
                    calculados.
                </p>

                <fieldset class="space-y-3">
                    <legend class="text-sm font-semibold">Provas</legend>
                    <div
                        v-for="(component, index) in regimeForm.components"
                        :key="component.ulid ?? `new-${index}`"
                        class="space-y-3 rounded-xl border border-border p-4"
                    >
                        <div class="grid gap-3 sm:grid-cols-[1fr_8rem]">
                            <div class="grid gap-2">
                                <Label :for="`c-label-${index}`"
                                    >Designação da prova</Label
                                >
                                <Input
                                    :id="`c-label-${index}`"
                                    v-model="component.label"
                                    maxlength="120"
                                    required
                                    :disabled="!canEdit"
                                />
                                <InputError
                                    :message="
                                        regimeErrors[
                                            `components.${index}.label`
                                        ]
                                    "
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`c-weight-${index}`"
                                    >Peso (%)</Label
                                >
                                <Input
                                    :id="`c-weight-${index}`"
                                    v-model="component.weight"
                                    inputmode="decimal"
                                    required
                                    :disabled="!canEdit || hasRecords"
                                />
                                <InputError
                                    :message="
                                        regimeErrors[
                                            `components.${index}.weight`
                                        ]
                                    "
                                />
                            </div>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="grid gap-2">
                                <Label :for="`c-min-${index}`"
                                    >Mínimo exigido (vazio = sem mínimo)</Label
                                >
                                <Input
                                    :id="`c-min-${index}`"
                                    v-model="component.minimum_value"
                                    inputmode="decimal"
                                    :disabled="!canEdit || hasRecords"
                                />
                                <InputError
                                    :message="
                                        regimeErrors[
                                            `components.${index}.minimum_value`
                                        ]
                                    "
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`c-base-${index}`"
                                    >em (escala do mínimo)</Label
                                >
                                <Input
                                    :id="`c-base-${index}`"
                                    v-model="component.minimum_base"
                                    inputmode="decimal"
                                    required
                                    :disabled="!canEdit || hasRecords"
                                />
                                <InputError
                                    :message="
                                        regimeErrors[
                                            `components.${index}.minimum_base`
                                        ]
                                    "
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label :for="`c-max-${index}`"
                                    >Cotação máxima da prova</Label
                                >
                                <Input
                                    :id="`c-max-${index}`"
                                    v-model="component.max_score"
                                    inputmode="decimal"
                                    required
                                    :disabled="!canEdit || hasRecords"
                                />
                                <InputError
                                    :message="
                                        regimeErrors[
                                            `components.${index}.max_score`
                                        ]
                                    "
                                />
                            </div>
                        </div>
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <label
                                class="inline-flex min-h-11 items-center gap-2 text-sm"
                            >
                                <input
                                    v-model="component.allows_portfolio"
                                    type="checkbox"
                                    class="size-4"
                                    :disabled="!canEdit || hasRecords"
                                />
                                Admite pontos de carteira
                            </label>
                            <Button
                                v-if="
                                    canEdit &&
                                    !hasRecords &&
                                    regimeForm.components.length > 1
                                "
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="min-h-11"
                                :aria-label="`Remover a prova ${component.label || index + 1}`"
                                @click="removeComponent(index)"
                            >
                                <Trash2 class="size-4" /> Remover
                            </Button>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <Button
                            v-if="
                                canEdit &&
                                !hasRecords &&
                                regimeForm.components.length < 6
                            "
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            @click="addComponent"
                        >
                            <Plus class="size-4" /> Adicionar prova
                        </Button>
                        <p
                            class="text-sm"
                            :class="
                                weightSumOk
                                    ? 'text-muted-foreground'
                                    : 'font-medium text-destructive'
                            "
                            data-test="weight-sum"
                            aria-live="polite"
                        >
                            Soma dos pesos:
                            {{ formatDecimal(weightSum.toFixed(2)) }} %
                            <template v-if="!weightSumOk"
                                >— tem de ser 100 %</template
                            >
                        </p>
                    </div>
                    <InputError :message="regimeForm.errors.components" />
                </fieldset>

                <fieldset class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <legend class="mb-2 text-sm font-semibold">
                        Mínimos e limites
                    </legend>
                    <div class="grid gap-2">
                        <Label for="r-global"
                            >Média mínima para aprovar (valores)</Label
                        >
                        <Input
                            id="r-global"
                            v-model="regimeForm.global_minimum"
                            inputmode="decimal"
                            required
                            :disabled="!canEdit || hasRecords"
                        />
                        <InputError
                            :message="regimeForm.errors.global_minimum"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="r-improvement"
                            >Melhoria máxima (valores)</Label
                        >
                        <Input
                            id="r-improvement"
                            v-model="regimeForm.improvement_max"
                            inputmode="decimal"
                            required
                            :disabled="!canEdit || hasRecords"
                        />
                        <InputError
                            :message="regimeForm.errors.improvement_max"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="r-portfolio"
                            >Máximo da carteira (valores, vazio = sem)</Label
                        >
                        <Input
                            id="r-portfolio"
                            v-model="regimeForm.portfolio_cap"
                            inputmode="decimal"
                            :disabled="!canEdit || hasRecords"
                        />
                        <InputError
                            :message="regimeForm.errors.portfolio_cap"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="r-exam-min"
                            >Nota mínima no exame (em 20)</Label
                        >
                        <Input
                            id="r-exam-min"
                            v-model="regimeForm.exam_minimum"
                            inputmode="decimal"
                            required
                            :disabled="!canEdit || hasRecords"
                        />
                        <InputError :message="regimeForm.errors.exam_minimum" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="r-exam-max">Cotação máxima do exame</Label>
                        <Input
                            id="r-exam-max"
                            v-model="regimeForm.exam_max_score"
                            inputmode="decimal"
                            required
                            :disabled="!canEdit || hasRecords"
                        />
                        <InputError
                            :message="regimeForm.errors.exam_max_score"
                        />
                    </div>
                </fieldset>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-semibold">
                        Critérios pedagógicos
                    </legend>
                    <p class="text-xs text-muted-foreground">
                        Sem ponderação — servem para o feedback aos estudantes.
                    </p>
                    <div
                        v-for="(_, index) in regimeForm.criteria"
                        :key="index"
                        class="flex items-start gap-2"
                    >
                        <div class="grid flex-1 gap-1">
                            <Label :for="`criterion-${index}`" class="sr-only"
                                >Critério {{ index + 1 }}</Label
                            >
                            <Input
                                :id="`criterion-${index}`"
                                v-model="regimeForm.criteria[index]"
                                maxlength="200"
                                :disabled="!canEdit"
                            />
                            <InputError
                                :message="regimeErrors[`criteria.${index}`]"
                            />
                        </div>
                        <Button
                            v-if="canEdit"
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="size-11"
                            :aria-label="`Remover o critério ${index + 1}`"
                            @click="regimeForm.criteria.splice(index, 1)"
                        >
                            <Trash2 class="size-4" />
                        </Button>
                    </div>
                    <Button
                        v-if="canEdit && regimeForm.criteria.length < 10"
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        @click="addCriterion"
                        ><Plus class="size-4" /> Adicionar critério</Button
                    >
                </fieldset>

                <div v-if="canEdit" class="space-y-2">
                    <InputError
                        :message="regimeErrors.regime"
                        data-test="regime-conflict"
                    />
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="regimeForm.processing"
                        >Guardar regime</Button
                    >
                </div>
            </form>
        </section>

        <!-- Classificações -->
        <section
            v-if="tab === 'classificacoes'"
            id="panel-classificacoes"
            role="tabpanel"
            aria-labelledby="tab-classificacoes"
            class="space-y-6"
        >
            <GridLauncher
                v-if="regime !== null"
                :unit="unit.ulid"
                :components="regime.components"
                :grids="grids ?? []"
                :can-edit="canEdit"
                :creation-closed="creationClosed"
            />
            <EmptyState
                v-if="regime === null"
                title="Defina primeiro o regime de avaliação."
                description="Sem provas definidas não há onde lançar notas."
            >
                <template #action
                    ><Button class="min-h-11" @click="selectTab('regime')"
                        >Ir para o regime</Button
                    ></template
                >
            </EmptyState>
            <EmptyState
                v-else-if="students.length === 0"
                title="Ainda não há estudantes."
                description="Adicione os estudantes no separador «Estudantes»."
            >
                <template #action
                    ><Button class="min-h-11" @click="selectTab('estudantes')"
                        >Ir para os estudantes</Button
                    ></template
                >
            </EmptyState>

            <template v-else>
                <form
                    class="space-y-2"
                    data-test="grades-form"
                    @submit.prevent="saveGrades()"
                >
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div class="flex items-end gap-2">
                            <div class="grid gap-1">
                                <Label for="grid-search" class="text-xs"
                                    >Localizar estudante</Label
                                >
                                <Input
                                    id="grid-search"
                                    v-model="gridSearch"
                                    class="h-9 w-56"
                                    placeholder="Nome ou número"
                                    data-test="grid-search"
                                    @keydown.enter.prevent="locateStudent"
                                />
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                class="h-9"
                                @click="locateStudent"
                                >Ir</Button
                            >
                            <p
                                v-if="gridSearchMessage"
                                class="text-xs text-muted-foreground"
                                aria-live="polite"
                            >
                                {{ gridSearchMessage }}
                            </p>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Enter: estudante seguinte · Shift+Enter: anterior ·
                            Tab: campo seguinte ·
                            <kbd class="rounded border px-1">F</kbd>: falta ·
                            <kbd class="rounded border px-1">Delete</kbd> numa
                            falta: anular · vazio = por lançar, nunca zero
                        </p>
                    </div>

                    <div
                        class="max-h-[calc(100vh-9rem)] min-h-64 scroll-mt-20 overflow-auto rounded-xl border border-border"
                        data-test="grades-scroller"
                        @focusin="bringGridIntoView"
                    >
                        <table
                            class="w-full border-separate border-spacing-0 text-sm"
                        >
                            <thead class="text-left text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        class="sticky top-0 left-0 z-30 min-w-48 border-b border-border bg-muted px-2 py-1.5 font-medium"
                                    >
                                        Estudante
                                    </th>
                                    <th
                                        v-for="component in regime.components"
                                        :key="component.ulid"
                                        scope="col"
                                        class="sticky top-0 z-20 border-b border-border bg-muted px-2 py-1.5 font-medium"
                                    >
                                        {{ component.label }}
                                        <span class="text-xs font-normal"
                                            >/{{
                                                formatDecimal(
                                                    component.max_score,
                                                )
                                            }}</span
                                        >
                                    </th>
                                    <th
                                        v-if="
                                            Number(regime.improvement_max) > 0
                                        "
                                        scope="col"
                                        class="sticky top-0 z-20 border-b border-border bg-muted px-2 py-1.5 font-medium"
                                    >
                                        Acréscimo
                                        <span class="text-xs font-normal"
                                            >≤{{
                                                formatDecimal(
                                                    regime.improvement_max,
                                                )
                                            }}</span
                                        >
                                    </th>
                                    <th
                                        scope="col"
                                        class="sticky top-0 z-20 border-b border-border bg-muted px-2 py-1.5"
                                    >
                                        <span class="sr-only">Detalhes</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <template
                                    v-for="(student, rowIndex) in students"
                                    :key="student.enrollment"
                                >
                                    <tr
                                        :class="{
                                            'bg-primary/10': gridMatches.has(
                                                student.enrollment,
                                            ),
                                        }"
                                        :data-test="`grid-row-${student.enrollment}`"
                                    >
                                        <th
                                            scope="row"
                                            class="sticky left-0 z-10 max-w-56 truncate border-b border-border bg-background px-2 py-0.5 text-left font-medium"
                                            :class="{
                                                'bg-primary/10':
                                                    gridMatches.has(
                                                        student.enrollment,
                                                    ),
                                            }"
                                            :title="`${student.name}${student.number ? ' · ' + student.number : ''}`"
                                        >
                                            {{ student.name
                                            }}<span
                                                v-if="student.number"
                                                class="ml-1 text-xs font-normal text-muted-foreground"
                                                >{{ student.number }}</span
                                            >
                                        </th>
                                        <td
                                            v-for="(
                                                component, columnIndex
                                            ) in regime.components"
                                            :key="component.ulid"
                                            class="border-b border-border px-1 py-px"
                                            :class="{
                                                'bg-destructive/10':
                                                    cellInConflict(
                                                        student.enrollment,
                                                        component.ulid,
                                                    ) ||
                                                    cellError(
                                                        student.enrollment,
                                                        component.ulid,
                                                    ),
                                                'bg-amber-50 dark:bg-amber-950/30':
                                                    !cellError(
                                                        student.enrollment,
                                                        component.ulid,
                                                    ) &&
                                                    !cellInConflict(
                                                        student.enrollment,
                                                        component.ulid,
                                                    ) &&
                                                    cellChanged(
                                                        student.enrollment,
                                                        component.ulid,
                                                    ),
                                            }"
                                            :data-test="`cell-${student.enrollment}-${component.ulid}`"
                                        >
                                            <template
                                                v-if="
                                                    cells[
                                                        cellKey(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    ]
                                                "
                                            >
                                                <label
                                                    :for="`s-${student.enrollment}-${component.ulid}`"
                                                    class="sr-only"
                                                    >Nota de
                                                    {{ student.name }} em
                                                    {{ component.label }}</label
                                                >
                                                <input
                                                    v-if="
                                                        cells[
                                                            cellKey(
                                                                student.enrollment,
                                                                component.ulid,
                                                            )
                                                        ].status !== 'absent'
                                                    "
                                                    :id="`s-${student.enrollment}-${component.ulid}`"
                                                    v-model="
                                                        cells[
                                                            cellKey(
                                                                student.enrollment,
                                                                component.ulid,
                                                            )
                                                        ].score
                                                    "
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                    class="h-7 w-20 rounded-md border border-input bg-background px-2 text-right tabular-nums focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none aria-[invalid=true]:border-destructive"
                                                    :data-grid-row="rowIndex"
                                                    :data-grid-col="columnIndex"
                                                    :disabled="!canEdit"
                                                    :aria-invalid="
                                                        cellError(
                                                            student.enrollment,
                                                            component.ulid,
                                                        ) ||
                                                        cellInConflict(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                            ? 'true'
                                                            : undefined
                                                    "
                                                    :aria-describedby="
                                                        cellError(
                                                            student.enrollment,
                                                            component.ulid,
                                                        ) ||
                                                        cellInConflict(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                            ? `e-${student.enrollment}-${component.ulid}`
                                                            : undefined
                                                    "
                                                    @keydown="
                                                        onGridKey(
                                                            $event,
                                                            rowIndex,
                                                            columnIndex,
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    "
                                                />
                                                <input
                                                    v-else
                                                    :id="`s-${student.enrollment}-${component.ulid}`"
                                                    value="Falta"
                                                    readonly
                                                    class="h-7 w-20 rounded-md border border-input bg-muted px-2 text-center text-xs font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                    :data-grid-row="rowIndex"
                                                    :data-grid-col="columnIndex"
                                                    @keydown="
                                                        onGridKey(
                                                            $event,
                                                            rowIndex,
                                                            columnIndex,
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    "
                                                />
                                                <span
                                                    v-if="
                                                        cellSummary(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    "
                                                    class="ml-1 text-[11px] text-muted-foreground"
                                                    >{{
                                                        cellSummary(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    }}</span
                                                >
                                                <p
                                                    v-if="
                                                        cellError(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    "
                                                    :id="`e-${student.enrollment}-${component.ulid}`"
                                                    class="text-[11px] leading-tight text-destructive"
                                                    role="alert"
                                                >
                                                    {{
                                                        cellError(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    }}
                                                </p>
                                                <p
                                                    v-else-if="
                                                        cellInConflict(
                                                            student.enrollment,
                                                            component.ulid,
                                                        )
                                                    "
                                                    :id="`e-${student.enrollment}-${component.ulid}`"
                                                    class="text-[11px] leading-tight text-destructive"
                                                    role="alert"
                                                >
                                                    Alterado noutra janela —
                                                    decida no detalhe.
                                                </p>
                                            </template>
                                        </td>
                                        <td
                                            v-if="
                                                Number(regime.improvement_max) >
                                                0
                                            "
                                            class="border-b border-border px-1 py-px"
                                            :class="{
                                                'bg-destructive/10':
                                                    improvementError(
                                                        student.enrollment,
                                                    ) ||
                                                    improvementInConflict(
                                                        student.enrollment,
                                                    ),
                                                'bg-amber-50 dark:bg-amber-950/30':
                                                    !improvementError(
                                                        student.enrollment,
                                                    ) &&
                                                    improvementChanged(
                                                        student.enrollment,
                                                    ),
                                            }"
                                        >
                                            <template
                                                v-if="
                                                    improvementDrafts[
                                                        student.enrollment
                                                    ]
                                                "
                                            >
                                                <label
                                                    :for="`i-${student.enrollment}`"
                                                    class="sr-only"
                                                    >Acréscimo de melhoria de
                                                    {{ student.name }}</label
                                                >
                                                <input
                                                    :id="`i-${student.enrollment}`"
                                                    v-model="
                                                        improvementDrafts[
                                                            student.enrollment
                                                        ].value
                                                    "
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                    placeholder="—"
                                                    class="h-7 w-16 rounded-md border border-input bg-background px-2 text-right tabular-nums focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                    :data-grid-row="rowIndex"
                                                    :data-grid-col="
                                                        regime.components.length
                                                    "
                                                    :disabled="!canEdit"
                                                    :aria-invalid="
                                                        improvementError(
                                                            student.enrollment,
                                                        )
                                                            ? 'true'
                                                            : undefined
                                                    "
                                                    @keydown="
                                                        onGridKey(
                                                            $event,
                                                            rowIndex,
                                                            regime.components
                                                                .length,
                                                            student.enrollment,
                                                            null,
                                                        )
                                                    "
                                                    @input="
                                                        openJustificationIfNeeded(
                                                            student.enrollment,
                                                        )
                                                    "
                                                />
                                                <p
                                                    v-if="
                                                        improvementError(
                                                            student.enrollment,
                                                        )
                                                    "
                                                    class="text-[11px] leading-tight text-destructive"
                                                    role="alert"
                                                >
                                                    {{
                                                        improvementError(
                                                            student.enrollment,
                                                        )
                                                    }}
                                                </p>
                                            </template>
                                        </td>
                                        <td
                                            class="border-b border-border px-1 py-px text-right"
                                        >
                                            <button
                                                type="button"
                                                class="inline-flex h-7 min-w-8 items-center justify-center rounded-md px-1 text-muted-foreground hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                :aria-expanded="
                                                    expandedRows[
                                                        student.enrollment
                                                    ]
                                                        ? 'true'
                                                        : 'false'
                                                "
                                                :aria-controls="`details-${student.enrollment}`"
                                                :aria-label="`Detalhes de ${student.name}: estado, carteira, justificação e histórico`"
                                                :data-test="`details-toggle-${student.enrollment}`"
                                                @click="
                                                    toggleRow(
                                                        student.enrollment,
                                                    )
                                                "
                                            >
                                                {{
                                                    expandedRows[
                                                        student.enrollment
                                                    ]
                                                        ? '▴'
                                                        : '⋯'
                                                }}
                                            </button>
                                        </td>
                                    </tr>
                                    <tr
                                        v-if="expandedRows[student.enrollment]"
                                        :id="`details-${student.enrollment}`"
                                        class="bg-muted/30"
                                    >
                                        <td
                                            :colspan="gridColumns() + 2"
                                            class="border-b border-border px-3 py-2"
                                        >
                                            <div
                                                class="grid gap-3 md:grid-cols-2 xl:grid-cols-3"
                                            >
                                                <div
                                                    v-for="component in regime.components"
                                                    :key="component.ulid"
                                                    class="space-y-1.5 text-xs"
                                                >
                                                    <p class="font-medium">
                                                        {{ component.label }}
                                                    </p>
                                                    <div
                                                        class="flex flex-wrap items-center gap-2"
                                                    >
                                                        <label
                                                            :for="`st-${student.enrollment}-${component.ulid}`"
                                                            class="text-muted-foreground"
                                                            >Estado</label
                                                        >
                                                        <NativeSelect
                                                            :id="`st-${student.enrollment}-${component.ulid}`"
                                                            :model-value="
                                                                cells[
                                                                    cellKey(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    )
                                                                ].status
                                                            "
                                                            :disabled="!canEdit"
                                                            @update:model-value="
                                                                (value) =>
                                                                    changeStatus(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                        value as ScoreCell['status'],
                                                                    )
                                                            "
                                                        >
                                                            <option
                                                                v-for="(
                                                                    label, value
                                                                ) in STATUS_LABELS"
                                                                :key="value"
                                                                :value="value"
                                                            >
                                                                {{ label }}
                                                            </option>
                                                        </NativeSelect>
                                                        <template
                                                            v-if="
                                                                component.allows_portfolio &&
                                                                cells[
                                                                    cellKey(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    )
                                                                ].status !==
                                                                    'absent'
                                                            "
                                                        >
                                                            <label
                                                                :for="`p-${student.enrollment}-${component.ulid}`"
                                                                class="text-muted-foreground"
                                                                >Carteira</label
                                                            >
                                                            <input
                                                                :id="`p-${student.enrollment}-${component.ulid}`"
                                                                v-model="
                                                                    cells[
                                                                        cellKey(
                                                                            student.enrollment,
                                                                            component.ulid,
                                                                        )
                                                                    ].portfolio
                                                                "
                                                                inputmode="decimal"
                                                                class="h-8 w-16 rounded-md border border-input bg-background px-2 text-right"
                                                                :disabled="
                                                                    !canEdit
                                                                "
                                                            />
                                                        </template>
                                                    </div>
                                                    <div
                                                        v-if="
                                                            cellInConflict(
                                                                student.enrollment,
                                                                component.ulid,
                                                            )
                                                        "
                                                        class="space-y-2 rounded-md border border-destructive/40 bg-background p-2"
                                                        role="alert"
                                                        :data-test="`conflict-${student.enrollment}-${component.ulid}`"
                                                    >
                                                        <p
                                                            class="font-medium text-destructive"
                                                        >
                                                            Alterado noutra
                                                            janela depois de
                                                            abrir esta página.
                                                        </p>
                                                        <dl
                                                            class="grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5"
                                                        >
                                                            <dt
                                                                class="text-muted-foreground"
                                                            >
                                                                Guardado agora
                                                            </dt>
                                                            <dd
                                                                class="font-medium"
                                                            >
                                                                {{
                                                                    conflictDetails(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    ).stored
                                                                }}
                                                                <span
                                                                    v-if="
                                                                        conflictDetails(
                                                                            student.enrollment,
                                                                            component.ulid,
                                                                        ).when
                                                                    "
                                                                    class="font-normal text-muted-foreground"
                                                                    >({{
                                                                        conflictDetails(
                                                                            student.enrollment,
                                                                            component.ulid,
                                                                        ).when
                                                                    }})</span
                                                                >
                                                            </dd>
                                                            <dt
                                                                class="text-muted-foreground"
                                                            >
                                                                O seu valor
                                                            </dt>
                                                            <dd
                                                                class="font-medium"
                                                            >
                                                                {{
                                                                    conflictDetails(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    ).mine
                                                                }}
                                                            </dd>
                                                        </dl>
                                                        <div
                                                            class="flex flex-wrap gap-2"
                                                        >
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                class="min-h-9"
                                                                :data-test="`keep-stored-${student.enrollment}-${component.ulid}`"
                                                                @click="
                                                                    keepStoredScore(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    )
                                                                "
                                                            >
                                                                Manter o valor
                                                                guardado ({{
                                                                    conflictDetails(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    ).stored
                                                                }})
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                variant="destructive"
                                                                size="sm"
                                                                class="min-h-9"
                                                                :disabled="
                                                                    gradesForm.processing
                                                                "
                                                                :data-test="`replace-mine-${student.enrollment}-${component.ulid}`"
                                                                @click="
                                                                    replaceWithMyScore(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    )
                                                                "
                                                            >
                                                                Substituir pelo
                                                                meu valor ({{
                                                                    conflictDetails(
                                                                        student.enrollment,
                                                                        component.ulid,
                                                                    ).mine
                                                                }})
                                                            </Button>
                                                        </div>
                                                    </div>
                                                    <details
                                                        v-if="
                                                            cellHistory(
                                                                student.enrollment,
                                                                component.ulid,
                                                            ).length > 0
                                                        "
                                                        class="text-muted-foreground"
                                                    >
                                                        <summary
                                                            class="cursor-pointer"
                                                        >
                                                            Histórico ({{
                                                                cellHistory(
                                                                    student.enrollment,
                                                                    component.ulid,
                                                                ).length
                                                            }})
                                                        </summary>
                                                        <ol
                                                            class="mt-1 space-y-0.5"
                                                            :data-test="`history-${student.enrollment}-${component.ulid}`"
                                                        >
                                                            <li
                                                                v-for="(
                                                                    entry, index
                                                                ) in cellHistory(
                                                                    student.enrollment,
                                                                    component.ulid,
                                                                )"
                                                                :key="index"
                                                            >
                                                                {{
                                                                    historyLine(
                                                                        entry,
                                                                    )
                                                                }}
                                                            </li>
                                                        </ol>
                                                    </details>
                                                </div>
                                                <div
                                                    v-if="
                                                        Number(
                                                            regime.improvement_max,
                                                        ) > 0 &&
                                                        improvementDrafts[
                                                            student.enrollment
                                                        ]
                                                    "
                                                    class="space-y-1.5 text-xs"
                                                >
                                                    <p class="font-medium">
                                                        Acréscimo de melhoria
                                                    </p>
                                                    <label
                                                        :for="`ij-${student.enrollment}`"
                                                        class="text-muted-foreground"
                                                        >Justificação
                                                        (obrigatória com
                                                        valor)</label
                                                    >
                                                    <Input
                                                        :id="`ij-${student.enrollment}`"
                                                        v-model="
                                                            improvementDrafts[
                                                                student
                                                                    .enrollment
                                                            ].justification
                                                        "
                                                        class="h-8"
                                                        :disabled="!canEdit"
                                                    />
                                                    <div
                                                        v-if="
                                                            improvementInConflict(
                                                                student.enrollment,
                                                            )
                                                        "
                                                        class="space-y-2 rounded-md border border-destructive/40 bg-background p-2"
                                                        role="alert"
                                                    >
                                                        <p
                                                            class="font-medium text-destructive"
                                                        >
                                                            Alterado noutra
                                                            janela depois de
                                                            abrir esta página.
                                                        </p>
                                                        <dl
                                                            class="grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5"
                                                        >
                                                            <dt
                                                                class="text-muted-foreground"
                                                            >
                                                                Guardado agora
                                                            </dt>
                                                            <dd
                                                                class="font-medium"
                                                            >
                                                                {{
                                                                    improvementConflictDetails(
                                                                        student.enrollment,
                                                                    ).stored
                                                                }}
                                                            </dd>
                                                            <dt
                                                                class="text-muted-foreground"
                                                            >
                                                                O seu valor
                                                            </dt>
                                                            <dd
                                                                class="font-medium"
                                                            >
                                                                {{
                                                                    improvementConflictDetails(
                                                                        student.enrollment,
                                                                    ).mine
                                                                }}
                                                            </dd>
                                                        </dl>
                                                        <div
                                                            class="flex flex-wrap gap-2"
                                                        >
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                class="min-h-9"
                                                                @click="
                                                                    keepStoredImprovement(
                                                                        student.enrollment,
                                                                    )
                                                                "
                                                                >Manter o valor
                                                                guardado</Button
                                                            >
                                                            <Button
                                                                type="button"
                                                                variant="destructive"
                                                                size="sm"
                                                                class="min-h-9"
                                                                :disabled="
                                                                    gradesForm.processing
                                                                "
                                                                @click="
                                                                    replaceWithMyImprovement(
                                                                        student.enrollment,
                                                                    )
                                                                "
                                                            >
                                                                Substituir pelo
                                                                meu valor
                                                            </Button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <div
                        class="sticky bottom-0 z-30 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border bg-background/95 px-3 py-2 backdrop-blur"
                    >
                        <div class="text-sm">
                            <p
                                v-if="gradesProblem"
                                role="alert"
                                class="text-destructive"
                                data-test="grades-problem"
                            >
                                {{ gradesProblem }}
                                <!-- Noutro separador, para as notas por guardar ficarem onde estão. -->
                                <a
                                    v-if="
                                        conditionsLink &&
                                        gradesProblem ===
                                            gradeErrorBag.conditions
                                    "
                                    :href="conditionsLink.href"
                                    target="_blank"
                                    rel="noopener"
                                    class="font-medium underline"
                                    data-test="grades-conditions-link"
                                    >{{ conditionsLink.label }}</a
                                >
                            </p>
                            <p
                                v-if="errorCount + conflictCount > 0"
                                class="text-destructive"
                                data-test="grades-summary"
                            >
                                {{ problemSummary }}
                                <Button
                                    type="button"
                                    variant="link"
                                    class="h-auto p-0 align-baseline"
                                    @click="focusFirstProblem"
                                    >Ir para o primeiro</Button
                                >
                            </p>
                            <p
                                class="text-muted-foreground"
                                aria-live="polite"
                                data-test="grades-status"
                            >
                                <template
                                    v-if="gradesSaved && pendingChanges === 0"
                                    >{{ gradesSaved }}</template
                                >
                                <template v-else-if="pendingChanges > 0"
                                    >{{ pendingChanges }}
                                    {{
                                        pendingChanges === 1
                                            ? 'alteração por guardar'
                                            : 'alterações por guardar'
                                    }}.</template
                                >
                                <template v-else
                                    >Sem alterações por guardar.</template
                                >
                            </p>
                        </div>
                        <Button
                            v-if="canEdit"
                            type="submit"
                            class="min-h-11"
                            :disabled="gradesForm.processing"
                            >Guardar<template v-if="pendingChanges > 0">
                                ({{ pendingChanges }})</template
                            ></Button
                        >
                    </div>
                </form>

                <section
                    class="space-y-3"
                    aria-labelledby="exams-heading"
                    data-test="exams-section"
                >
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <h3
                                id="exams-heading"
                                class="text-base font-semibold"
                            >
                                Exames
                            </h3>
                            <p class="text-sm text-muted-foreground">
                                Cada tentativa fica registada; corrige-se ou
                                anula-se, não se apaga.
                            </p>
                            <div tabindex="-1" data-test="exam-status-error">
                                <InputError :message="examStatusError" />
                            </div>
                        </div>
                        <div class="flex flex-wrap items-end gap-2">
                            <div class="grid gap-1">
                                <Label for="exam-filter" class="text-xs"
                                    >Mostrar</Label
                                >
                                <NativeSelect
                                    id="exam-filter"
                                    v-model="examFilter"
                                    data-test="exam-filter"
                                >
                                    <option value="relevant">
                                        Encaminhados para exame ou com
                                        tentativas ({{ examRelevantCount }})
                                    </option>
                                    <option value="all">
                                        Todos os estudantes ({{
                                            students.length
                                        }})
                                    </option>
                                </NativeSelect>
                            </div>
                            <div class="grid gap-1">
                                <Label for="exam-search" class="text-xs"
                                    >Localizar</Label
                                >
                                <Input
                                    id="exam-search"
                                    v-model="examSearch"
                                    class="h-9 w-48"
                                    placeholder="Nome ou número"
                                />
                            </div>
                        </div>
                    </div>
                    <p
                        v-if="examRows.length === 0"
                        class="rounded-xl border border-dashed p-3 text-sm text-muted-foreground"
                        data-test="exams-empty"
                    >
                        {{
                            examFilter === 'relevant'
                                ? 'Nenhum estudante segue para exame nem tem tentativas registadas.'
                                : 'Nenhum estudante encontrado.'
                        }}
                    </p>
                    <TableShell v-else>
                        <template #head>
                            <tr>
                                <th scope="col" class="px-2 py-1.5 font-medium">
                                    Estudante
                                </th>
                                <th scope="col" class="px-2 py-1.5 font-medium">
                                    Avaliação contínua
                                </th>
                                <th scope="col" class="px-2 py-1.5 font-medium">
                                    Tentativas
                                </th>
                                <th scope="col" class="px-2 py-1.5">
                                    <span class="sr-only">Ações</span>
                                </th>
                            </tr>
                        </template>
                        <template #body>
                            <tr
                                v-for="student in examRows"
                                :key="student.enrollment"
                                :data-test="`exam-row-${student.enrollment}`"
                            >
                                <th
                                    scope="row"
                                    class="px-2 py-1 text-left font-medium"
                                >
                                    {{ student.name
                                    }}<span
                                        v-if="student.number"
                                        class="ml-1 text-xs font-normal text-muted-foreground"
                                        >{{ student.number }}</span
                                    >
                                </th>
                                <td class="px-2 py-1 text-xs">
                                    {{ examSituation(student.enrollment) }}
                                </td>
                                <td class="px-2 py-1 text-xs">
                                    <span
                                        v-if="
                                            (exams[student.enrollment] ?? [])
                                                .length === 0 &&
                                            !annulledExams?.[student.enrollment]
                                        "
                                        class="text-muted-foreground"
                                        >Sem tentativas</span
                                    >
                                    <span
                                        v-for="attempt in exams[
                                            student.enrollment
                                        ] ?? []"
                                        :key="attempt.ulid"
                                        class="mr-3 inline-flex items-center gap-1"
                                    >
                                        {{ SEASON_LABELS[attempt.season] }}:
                                        {{
                                            attempt.status === 'absent'
                                                ? 'faltou'
                                                : formatDecimal(attempt.score)
                                        }}
                                        <Button
                                            v-if="canEdit"
                                            type="button"
                                            variant="link"
                                            class="h-auto min-h-11 min-w-11 px-1 py-0 text-xs sm:min-h-6 sm:min-w-6"
                                            :aria-label="`Corrigir a tentativa de ${student.name}`"
                                            @click="
                                                openExam(
                                                    student.enrollment,
                                                    attempt,
                                                )
                                            "
                                            >corrigir</Button
                                        >
                                        <Button
                                            v-if="canEdit"
                                            type="button"
                                            variant="link"
                                            class="h-auto min-h-11 min-w-11 px-1 py-0 text-xs text-destructive sm:min-h-6 sm:min-w-6"
                                            :aria-label="`Anular a tentativa de ${student.name}`"
                                            :data-test="`annul-exam-${attempt.ulid}`"
                                            @click="
                                                annullingExam = {
                                                    name: student.name,
                                                    attempt,
                                                }
                                            "
                                            >anular</Button
                                        >
                                    </span>
                                    <span
                                        v-for="attempt in annulledExams?.[
                                            student.enrollment
                                        ] ?? []"
                                        :key="attempt.ulid"
                                        class="mr-3 inline-flex items-center gap-1 text-muted-foreground"
                                    >
                                        <s
                                            >{{
                                                SEASON_LABELS[attempt.season]
                                            }}:
                                            {{
                                                attempt.score === null
                                                    ? 'faltou'
                                                    : formatDecimal(
                                                          attempt.score,
                                                      )
                                            }}</s
                                        >
                                        (anulada)
                                        <Button
                                            v-if="canEdit"
                                            type="button"
                                            variant="link"
                                            class="h-auto min-h-11 min-w-11 px-1 py-0 text-xs sm:min-h-6 sm:min-w-6"
                                            :aria-label="`Repor a tentativa anulada de ${student.name}`"
                                            :data-test="`restore-exam-${attempt.ulid}`"
                                            :disabled="
                                                examStatusForm.processing
                                            "
                                            @click="
                                                changeExamStatus(
                                                    attempt,
                                                    'repor',
                                                )
                                            "
                                            >repor</Button
                                        >
                                    </span>
                                </td>
                                <td class="px-2 py-1 text-right">
                                    <Button
                                        v-if="canEdit"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        class="min-h-9"
                                        :aria-label="`Registar tentativa de exame de ${student.name}`"
                                        @click="openExam(student.enrollment)"
                                    >
                                        <Plus class="size-4" /> Tentativa
                                    </Button>
                                </td>
                            </tr>
                        </template>
                    </TableShell>
                </section>
            </template>
        </section>

        <!-- Resultados -->
        <PrintableDocument
            v-if="tab === 'resultados'"
            id="panel-resultados"
            role="tabpanel"
            aria-labelledby="tab-resultados"
            orientation="landscape"
            compact
            page-numbers
            :header="pautaSheetHeader"
            :footer="PAUTA_NOTICE"
            :stamp="pautaSheetStamp"
            class="he-pauta-print space-y-4"
        >
            <!-- No papel a página não tem cabeçalho: a unidade identifica-se aqui. -->
            <div class="hidden print:block" data-test="pauta-paper-header">
                <h1 class="text-base font-semibold">{{ unit.name }}</h1>
                <p class="text-sm">
                    {{ unit.code }} · {{ unit.label }} · {{ unit.year_label
                    }}{{
                        unit.institution_name
                            ? ' · ' + unit.institution_name
                            : ''
                    }}
                </p>
            </div>
            <div
                class="rounded-lg border border-primary/40 bg-primary/5 p-3 text-sm"
                role="note"
                data-test="simulation-banner"
            >
                <p class="font-semibold">
                    Pauta de avaliação — Ensino Superior
                </p>
                <p data-test="pauta-notice">{{ PAUTA_NOTICE }}</p>
            </div>

            <EmptyState
                v-if="regime === null"
                title="Ainda não há resultados."
                description="Defina o regime de avaliação para começar."
            >
                <template #action
                    ><Button class="min-h-11" @click="selectTab('regime')"
                        >Ir para o regime</Button
                    ></template
                >
            </EmptyState>
            <EmptyState
                v-else-if="results.length === 0"
                title="Ainda não há estudantes."
                description="Adicione os estudantes no separador «Estudantes»."
            />

            <template v-else>
                <section
                    v-if="
                        improvementClosing && Number(regime.improvement_max) > 0
                    "
                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm print:hidden"
                    aria-labelledby="closing-heading"
                    data-test="improvement-closing"
                >
                    <div>
                        <h3 id="closing-heading" class="font-semibold">
                            Acréscimo de melhoria
                        </h3>
                        <p class="text-muted-foreground">
                            {{ improvementClosing.counts.assigned }} com
                            acréscimo · {{ improvementClosing.counts.zero }} sem
                            acréscimo (decidido) ·
                            <strong class="text-foreground"
                                >{{ improvementClosing.counts.pending }} por
                                decidir</strong
                            >
                            · {{ improvementClosing.counts.not_applicable }} não
                            se aplica ·
                            {{ improvementClosing.counts.awaiting_scores }} com
                            provas por lançar
                        </p>
                    </div>
                    <Button
                        v-if="canEdit && improvementClosing.counts.pending > 0"
                        variant="outline"
                        class="min-h-11"
                        data-test="open-conclude"
                        @click="openConclude"
                    >
                        Concluir o registo de melhorias
                    </Button>
                </section>

                <div class="flex justify-end gap-2 print:hidden">
                    <Button as-child variant="outline" class="min-h-11">
                        <a
                            :href="`${base}/exportar`"
                            data-test="export-excel"
                            download
                        >
                            <FileSpreadsheet class="size-4" /> Exportar Excel
                        </a>
                    </Button>
                    <Button
                        variant="outline"
                        class="min-h-11"
                        data-test="print"
                        @click="printPage"
                        ><Printer class="size-4" /> Imprimir</Button
                    >
                </div>
                <TableShell>
                    <template #head>
                        <tr>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                Estudante
                            </th>
                            <th
                                v-for="component in regime.components"
                                :key="component.ulid"
                                scope="col"
                                class="px-3 py-2.5 font-medium"
                            >
                                {{ component.label }}
                            </th>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                M
                            </th>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                Acréscimo de melhoria
                            </th>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                R
                            </th>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                Avaliação contínua
                            </th>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                Exame
                            </th>
                            <th scope="col" class="px-3 py-2.5 font-medium">
                                Resultado
                            </th>
                        </tr>
                    </template>
                    <template #body>
                        <tr
                            v-for="result in results"
                            :key="result.enrollment"
                            class="align-top"
                            :data-test="`result-${result.enrollment}`"
                        >
                            <th
                                scope="row"
                                class="sticky left-0 z-10 bg-background px-2 py-1.5 text-left font-medium whitespace-nowrap"
                            >
                                {{ result.name
                                }}<span
                                    v-if="result.number"
                                    class="ml-1 text-xs font-normal text-muted-foreground"
                                    >{{ result.number }}</span
                                >
                            </th>
                            <td
                                v-for="component in result.components"
                                :key="component.ulid"
                                class="px-2 py-1.5"
                            >
                                <template v-if="component.status === 'absent'"
                                    >Falta</template
                                >
                                <template v-else>{{
                                    formatDecimal(component.score)
                                }}</template>
                                <template
                                    v-if="component.meets_minimum === true"
                                >
                                    <span aria-hidden="true">✓</span
                                    ><span class="sr-only"
                                        >(cumpre o mínimo)</span
                                    ></template
                                >
                                <template
                                    v-else-if="
                                        component.meets_minimum === false
                                    "
                                >
                                    <span
                                        aria-hidden="true"
                                        class="text-destructive"
                                        >✗</span
                                    ><span class="sr-only"
                                        >(não cumpre o mínimo)</span
                                    ></template
                                >
                            </td>
                            <td class="px-2 py-1.5">
                                {{ formatDecimal(result.average) }}
                            </td>
                            <td
                                class="px-2 py-1.5"
                                :data-test="`improvement-${result.enrollment}`"
                            >
                                <span
                                    :class="{
                                        'font-medium text-amber-800 dark:text-amber-200':
                                            result.improvement_state ===
                                            'pending',
                                    }"
                                    >{{ improvementText(result) }}</span
                                >
                                <span
                                    v-if="appliedDiffers(result)"
                                    class="block text-xs text-muted-foreground"
                                    >aplicado
                                    {{
                                        formatDecimal(
                                            result.improvement_applied,
                                        )
                                    }}
                                    (teto de 20)</span
                                >
                            </td>
                            <td class="px-2 py-1.5">
                                {{ formatDecimal(result.adjusted) }}
                            </td>
                            <td class="min-w-40 px-2 py-1.5">
                                {{ periodicText(result) }}
                                <span
                                    v-if="
                                        result.periodic_state ===
                                            'exam_required' &&
                                        result.reasons.length > 0 &&
                                        !result.reasons.includes(
                                            'global_minimum',
                                        )
                                    "
                                    class="block text-xs text-muted-foreground"
                                >
                                    ({{
                                        result.reasons
                                            .map(reasonText)
                                            .join('; ')
                                    }})
                                </span>
                            </td>
                            <td class="min-w-44 px-2 py-1.5">
                                <ul
                                    v-if="result.exam_attempts.length > 0"
                                    class="text-xs"
                                >
                                    <li
                                        v-for="attempt in result.exam_attempts"
                                        :key="attempt.ulid"
                                    >
                                        {{
                                            SEASON_LABELS[attempt.season] ??
                                            attempt.season
                                        }}:
                                        {{
                                            attempt.status === 'absent'
                                                ? 'faltou'
                                                : formatDecimal(
                                                      attempt.normalized,
                                                  )
                                        }}
                                        <template
                                            v-if="attempt.status !== 'absent'"
                                            ><span aria-hidden="true">{{
                                                attempt.meets ? ' ✓' : ' ✗'
                                            }}</span
                                            ><span class="sr-only">{{
                                                attempt.meets
                                                    ? '(cumpre o mínimo)'
                                                    : '(não cumpre o mínimo)'
                                            }}</span></template
                                        >
                                        <strong
                                            v-if="
                                                attempt.ulid ===
                                                result.considered_attempt
                                            "
                                        >
                                            · considerada</strong
                                        >
                                    </li>
                                </ul>
                                <span class="block">{{
                                    EXAM_LABELS[result.exam_state]
                                }}</span>
                                <span
                                    v-if="result.exam_decision?.stale"
                                    class="block text-xs font-medium text-amber-800 dark:text-amber-200"
                                    data-test="stale-decision"
                                >
                                    A decisão anterior sobre a tentativa já não
                                    se aplica: as tentativas mudaram depois
                                    dela. Decida de novo.
                                </span>
                                <span
                                    v-if="
                                        result.considered_attempt &&
                                        result.exam_decision
                                    "
                                    class="block text-xs text-muted-foreground"
                                >
                                    Decisão do docente: «{{
                                        result.exam_decision.reason
                                    }}»<template v-if="result.exam_decision.by">
                                        — {{ result.exam_decision.by }},
                                        {{
                                            formatWhen(result.exam_decision.at)
                                        }}</template
                                    >
                                </span>
                                <Button
                                    v-if="
                                        canEdit &&
                                        (result.exam_state ===
                                            'teacher_decision' ||
                                            result.considered_attempt)
                                    "
                                    variant="outline"
                                    size="sm"
                                    class="mt-1 min-h-9 print:hidden"
                                    :data-test="`decide-${result.enrollment}`"
                                    @click="openDecision(result)"
                                >
                                    {{
                                        result.considered_attempt
                                            ? 'Rever a tentativa considerada'
                                            : 'Decidir a tentativa que conta'
                                    }}
                                </Button>
                            </td>
                            <td
                                class="min-w-32 px-2 py-1.5"
                                :data-test="`conclusion-${result.enrollment}`"
                            >
                                <span class="block text-base font-semibold">{{
                                    result.simulated_final ?? '—'
                                }}</span>
                                <span
                                    class="inline-block rounded px-1.5 py-0.5 text-xs font-medium"
                                    :class="{
                                        'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100':
                                            result.conclusion === 'concluded',
                                        'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-100':
                                            result.conclusion === 'provisional',
                                        'bg-muted text-muted-foreground':
                                            result.conclusion ===
                                                'insufficient' ||
                                            result.conclusion ===
                                                'exam_pending',
                                        'bg-destructive/10 text-destructive':
                                            result.conclusion ===
                                            'not_approved',
                                    }"
                                    >{{
                                        CONCLUSION_LABELS[result.conclusion]
                                    }}</span
                                >
                                <span
                                    v-if="conclusionDetail(result)"
                                    class="block text-xs text-muted-foreground"
                                    >{{ conclusionDetail(result) }}</span
                                >
                            </td>
                        </tr>
                    </template>
                </TableShell>
                <p class="text-xs text-muted-foreground">
                    M = média ponderada das provas; R = M mais o acréscimo de
                    melhoria (máx. 20), antes do arredondamento. Os valores
                    nunca se arredondam para cima antes do fim: 9,495 fica
                    abaixo de 9,5. Só o resultado final arredonda às unidades
                    (9,5 passa a 10). «Provisório»: ainda pode mudar por uma
                    decisão pendente do docente.
                </p>
                <p
                    v-if="(grids ?? []).length > 0"
                    class="text-xs text-muted-foreground"
                >
                    Uma nota vinda de uma grelha guarda a fração exata (pontos
                    obtidos sobre a cotação aplicável): aparece a duas casas,
                    sem arredondar para cima, e é a fração que entra na média.
                </p>
            </template>

            <Dialog v-model:open="concludeOpen">
                <DialogContent
                    v-if="improvementClosing"
                    data-test="conclude-dialog"
                >
                    <DialogHeader>
                        <DialogTitle
                            >Concluir o registo de melhorias</DialogTitle
                        >
                        <DialogDescription
                            >Confirme antes de registar. Nada muda nos
                            estudantes que já têm decisão.</DialogDescription
                        >
                    </DialogHeader>
                    <dl
                        class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-sm"
                    >
                        <dt>Com acréscimo atribuído</dt>
                        <dd class="text-right font-medium">
                            {{ improvementClosing.counts.assigned }}
                        </dd>
                        <dt>Com decisão expressa de zero</dt>
                        <dd class="text-right font-medium">
                            {{ improvementClosing.counts.zero }}
                        </dd>
                        <dt>Sem decisão e elegíveis</dt>
                        <dd class="text-right font-semibold">
                            {{ improvementClosing.counts.pending }}
                        </dd>
                        <dt>A quem a melhoria não se aplica</dt>
                        <dd class="text-right font-medium">
                            {{ improvementClosing.counts.not_applicable }}
                        </dd>
                        <dt>Com provas por lançar (não são tocados)</dt>
                        <dd class="text-right font-medium">
                            {{ improvementClosing.counts.awaiting_scores }}
                        </dd>
                    </dl>
                    <p class="text-sm">
                        <strong>Consequência:</strong> fica registado «sem
                        acréscimo» (0) para os
                        {{ improvementClosing.counts.pending }} estudantes
                        elegíveis sem decisão, com o seu nome, a data e a hora.
                        Os seus resultados deixam de ser provisórios; os que
                        estão abaixo do limiar seguem para exame. Pode depois
                        corrigir cada um individualmente; a alteração fica no
                        histórico.
                        <template
                            v-if="
                                improvementClosing.pending_below_threshold > 0
                            "
                            ><strong
                                >{{
                                    improvementClosing.pending_below_threshold
                                }}
                                {{
                                    improvementClosing.pending_below_threshold ===
                                    1
                                        ? 'estudante fica'
                                        : 'estudantes ficam'
                                }}
                                abaixo do limiar</strong
                            >
                            sem acréscimo e
                            {{
                                improvementClosing.pending_below_threshold === 1
                                    ? 'segue'
                                    : 'seguem'
                            }}
                            para exame.</template
                        >
                        Se alguma classificação, falta, melhoria ou tentativa
                        mudar entretanto, a confirmação é recusada e os números
                        voltam a ser apresentados.
                    </p>
                    <p
                        v-if="concludeError"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ concludeError }}
                    </p>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            class="min-h-11"
                            @click="concludeOpen = false"
                            >Cancelar</Button
                        >
                        <Button
                            class="min-h-11"
                            :disabled="concludeProcessing"
                            data-test="confirm-conclude"
                            @click="confirmConclude"
                        >
                            Registar «sem acréscimo» para
                            {{ improvementClosing.counts.pending }}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog v-model:open="decisionOpen">
                <DialogContent v-if="decisionResult">
                    <DialogHeader>
                        <DialogTitle
                            >Tentativa de exame que conta —
                            {{ decisionResult.name }}</DialogTitle
                        >
                        <DialogDescription
                            >As regras desta unidade não determinam qual das
                            tentativas aprovadas conta. A decisão e o motivo
                            ficam registados.</DialogDescription
                        >
                    </DialogHeader>
                    <form class="space-y-3" @submit.prevent="saveDecision">
                        <fieldset class="space-y-2">
                            <legend class="text-sm font-medium">
                                Tentativas aprovadas
                            </legend>
                            <label
                                v-for="attempt in decisionResult.exam_attempts.filter(
                                    (item) => item.rounded !== null,
                                )"
                                :key="attempt.ulid"
                                class="flex min-h-11 items-center gap-2 text-sm"
                            >
                                <input
                                    v-model="decisionForm.attempt"
                                    type="radio"
                                    name="attempt"
                                    :value="attempt.ulid"
                                    class="size-4"
                                />
                                {{
                                    SEASON_LABELS[attempt.season] ??
                                    attempt.season
                                }}: {{ formatDecimal(attempt.normalized) }} →
                                {{ attempt.rounded }}
                            </label>
                            <InputError :message="decisionErrors.attempt" />
                        </fieldset>
                        <div class="grid gap-2">
                            <Label for="decision-reason">Motivo</Label>
                            <textarea
                                id="decision-reason"
                                v-model="decisionForm.reason"
                                rows="3"
                                class="rounded-md border bg-background p-2 text-sm"
                                required
                            />
                            <InputError :message="decisionErrors.reason" />
                            <InputError
                                :message="
                                    decisionErrors['conflicts.exam_decision']
                                "
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                class="min-h-11"
                                @click="decisionOpen = false"
                                >Cancelar</Button
                            >
                            <Button
                                type="submit"
                                class="min-h-11"
                                :disabled="
                                    decisionForm.processing ||
                                    decisionForm.attempt === ''
                                "
                                >Registar a decisão</Button
                            >
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </PrintableDocument>

        <Dialog v-model:open="examOpen">
            <DialogContent>
                <form @submit.prevent="saveExam">
                    <DialogHeader>
                        <DialogTitle>{{
                            examEditing
                                ? 'Corrigir tentativa de exame'
                                : 'Registar tentativa de exame'
                        }}</DialogTitle>
                        <DialogDescription>{{
                            studentName(examForm.enrollment)
                        }}</DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div v-if="!examEditing" class="grid gap-2">
                            <Label for="exam-season">Época</Label>
                            <NativeSelect
                                id="exam-season"
                                v-model="examForm.season"
                            >
                                <option
                                    v-for="(label, value) in SEASON_LABELS"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </NativeSelect>
                            <InputError :message="examForm.errors.season" />
                        </div>
                        <p
                            v-if="examSameSeason.length > 0"
                            class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
                            role="status"
                            data-test="exam-same-season"
                        >
                            Já há uma tentativa nesta época ({{
                                examSameSeason
                                    .map((attempt) =>
                                        attempt.status === 'absent'
                                            ? 'faltou'
                                            : formatDecimal(attempt.score),
                                    )
                                    .join('; ')
                            }}). Para mudar essa nota, use «corrigir»: guardar
                            aqui cria outra tentativa (um engano pode ser
                            anulado depois).
                        </p>
                        <p
                            v-if="!examEditing && examAlreadyApproved"
                            class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
                            role="status"
                            data-test="exam-already-approved"
                        >
                            Já tem aprovação na avaliação contínua: a tentativa
                            fica registada, mas não altera o resultado.
                        </p>
                        <div class="grid gap-2">
                            <Label for="exam-date">Data (opcional)</Label>
                            <Input
                                id="exam-date"
                                v-model="examForm.taken_on"
                                type="date"
                            />
                            <InputError :message="examForm.errors.taken_on" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="exam-status">Estado</Label>
                            <NativeSelect
                                id="exam-status"
                                v-model="examForm.status"
                            >
                                <option
                                    v-for="(label, value) in EXAM_STATUS_LABELS"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </NativeSelect>
                            <InputError :message="examForm.errors.status" />
                        </div>
                        <div
                            v-if="examForm.status !== 'absent'"
                            class="grid gap-2"
                        >
                            <Label for="exam-score"
                                >Nota (em
                                {{
                                    formatDecimal(regime?.exam_max_score)
                                }})</Label
                            >
                            <Input
                                id="exam-score"
                                v-model="examForm.score"
                                inputmode="decimal"
                            />
                            <InputError :message="examForm.errors.score" />
                        </div>
                        <InputError :message="examForm.errors.enrollment" />
                        <InputError
                            :message="
                                (
                                    examForm.errors as Record<
                                        string,
                                        string | undefined
                                    >
                                )['conflicts.exam']
                            "
                        />
                    </div>
                    <DialogFooter>
                        <Button type="submit" :disabled="examForm.processing"
                            >Guardar</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>

<style>
/* A PAUTA NO PAPEL. O PrintableDocument isola a folha (sem menu nem cabeçalho da aplicação) e
   põe-na em A4 paisagem; aqui fica o que é próprio desta tabela. No ecrã ela rola de lado dentro
   da moldura; o papel não rola, e o que não cabe perde-se — justamente a coluna «Resultado».
   Por isso a moldura deixa de cortar, as larguras mínimas do ecrã caem e o texto pode quebrar. */
@media print {
    .he-pauta-print .overflow-x-auto {
        overflow: visible !important;
        border: 0 !important;
    }
    .he-pauta-print table {
        width: 100% !important;
        font-size: 8.5pt;
    }
    .he-pauta-print th,
    .he-pauta-print td {
        position: static !important;
        min-width: 0 !important;
        white-space: normal !important;
        padding: 2pt 3pt !important;
    }
}
</style>
