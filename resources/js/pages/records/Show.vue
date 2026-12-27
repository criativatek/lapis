<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Check, Pencil, RefreshCw, Sparkles, Trash2, X } from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import AiTextPrivacyNotice from '@/components/ai/AiTextPrivacyNotice.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import NamesVisibilityToggle from '@/components/NamesVisibilityToggle.vue';
import RecordCommunicationDialog from '@/components/records/RecordCommunicationDialog.vue';
import { warningFactUrl } from '@/components/records/warningFacts';
import WarningFactsDialog from '@/components/records/WarningFactsDialog.vue';
import { Spinner } from '@/components/ui/spinner';
import { isPending, queueWrite } from '@/composables/teacherWrites';
import { useAiTextPrivacyGuard } from '@/composables/useAiTextPrivacyGuard';
import { useClassAccess } from '@/composables/useClassAccess';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { todayInTimeZone } from '@/lib/appDate';
import { newSubmissionKey } from '@/lib/submissionKey';
import HomeworkGrid from './HomeworkGrid.vue';

type IncidentRewriteSuggestion = {
    current: string;
    text: string | null;
    provider: string;
    model: string;
    pseudonymised: boolean;
    message: string | null;
};

type EvidenceRecordRow = {
    ulid: string;
    /** Criado por quem vê, há menos de 15 minutos: pode desfazer-se sem confirmação. */
    can_undo?: boolean;
    kind: string;
    kind_label: string;
    enrollment_id: number | null;
    domain_id: number | null;
    disciplinary_severity: string | null;
    disciplinary_severity_label: string | null;
    homework_status: string | null;
    participation_level: string | null;
    activity_evaluation: string | null;
    activity_include_in_report: boolean | null;
    /** Fase 1 — o motivo do equipamento indisponível, as chaves das frases rápidas, os materiais (com o rótulo guardado) e a aula. */
    unavailability_reason?: string | null;
    unavailability_reason_label?: string | null;
    quick_phrases?: string[];
    materials?: RecordMaterial[];
    lesson_id?: number | null;
    detail_label: string | null;
    description: string;
    student: string | null;
    domain: string | null;
    occurred_at: string;
    /** Advertência (G2): um facto que a pode motivar (atraso, falta de material, TPC não/parcialmente realizado, observação comportamental). */
    warning_eligible?: boolean;
    /** Num facto, a advertência que motivou; numa advertência, os factos que a motivaram (vazio: autónoma). */
    consequence?: RecordConsequence | null;
};

type RecordConsequence =
    | { role: 'fact'; warning_ulid: string }
    | { role: 'warning'; facts: { ulid: string; kind: string; kind_label: string; occurred_at: string }[] };

/** Fase 1 — um material da situação (catálogo do sistema ou acrescentado pelo professor). */
type RecordMaterial = { key: string; label: string };
type CatalogueMaterial = RecordMaterial & { custom: boolean };
/** Fase 1 — as frases rápidas de um tipo, por grupo (um grupo sem título é a lista simples). */
type QuickPhraseGroup = { key: string; label: string | null; phrases: { key: string; text: string }[] };

/** `description_optional`: o tipo já diz o que aconteceu (Q2) — escrever é só para acrescentar. */
type Kind = { value: string; label: string; group: string; group_label: string; description_optional?: boolean; warning_eligible?: boolean; offered?: boolean };

const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    enrollments: { id: number; name: string }[];
    /** Ids of the students who are in the class today. */
    activeEnrollmentIds: number[];
    domains: { id: number; name: string }[];
    kinds: Kind[];
    /** No TPC, só estas situações podem motivar uma advertência (não realizado, parcialmente realizado). */
    warningHomeworkStatuses?: string[];
    severities: { value: string; label: string }[];
    /** Fase 1 — o catálogo efetivo do professor, as frases rápidas por tipo e os motivos do equipamento indisponível. */
    materials?: CatalogueMaterial[];
    quickPhrases?: Record<string, QuickPhraseGroup[]>;
    unavailabilityReasons?: { value: string; label: string }[];
    /**
     * Fase 1 (esquema 57), passo B: oferecer os valores novos. Desligada (passo A), o que já está
     * gravado lê-se e corrige-se, mas nada de novo se oferece — o servidor recusa o mesmo.
     */
    phaseOneEnabled?: boolean;
    /** The latest records of the class — the consultation (/records) searches the rest. */
    records: EvidenceRecordRow[];
    /** A record opened from the consultation («Abrir»), loaded into the form. */
    editingRecord?: EvidenceRecordRow | null;
    /** The record named in the URL no longer exists (deleted meanwhile). */
    editingRecordMissing?: boolean;
    /** Where «Voltar à consulta» goes — filters, page and open case intact. */
    backUrl?: string | null;
    /** Q6: a aula de onde o professor veio (só a data e um rótulo). */
    lessonContext?: { id?: number; ulid: string; date: string; label: string } | null;
    /** O que o servidor diz que `backUrl` é: «Voltar à consulta» ou «Voltar ao aluno». */
    backLabel?: string | null;
    consultation: { year: string; class: string };
    /** Set when the class's year has no assessment periods configured. */
    periodsNotice?: string | null;
    /** The application's time zone (`app.timezone`) — what «today» means here. */
    appTimezone?: string;
    /** «Aperfeiçoar redação» on the ocorrência disciplinar (SUP-U8FMAE). */
    ai: { available: boolean; reason: string | null };
    incidentRewrite?: IncidentRewriteSuggestion | null;
    incidentRewriteError?: { message: string } | null;
}>();

// Registar é escrever na turma: não se oferece a quem só a consulta (observador, turma arquivada).
const { canWriteRecords } = useClassAccess();

// Fixed lists for the type-specific fields — mirror the backend enums
// (HomeworkStatus/ParticipationLevel/ActivityEvaluation), never fetched:
// they never change independently of a code deploy.
const HOMEWORK_STATUSES = [
    { value: 'done', label: 'Realizado' },
    { value: 'partially_done', label: 'Parcialmente realizado' },
    { value: 'not_done', label: 'Não realizado' },
    { value: 'not_applicable', label: 'Não aplicável' },
];
const PARTICIPATION_LEVELS = [
    { value: 'positive', label: 'Positiva' },
    { value: 'adequate', label: 'Adequada' },
    { value: 'reduced', label: 'Reduzida' },
];
const ACTIVITY_EVALUATIONS = [
    { value: 'very_positive', label: 'Muito positiva' },
    { value: 'positive', label: 'Positiva' },
    { value: 'satisfactory', label: 'Satisfatória' },
    { value: 'not_very_positive', label: 'Pouco positiva' },
];

type KindMeta = { descriptionLabel: string; descriptionHint: string; descriptionPlaceholder: string };

// One place per type: the description's label, hint and placeholder. Keeps
// the per-type wording out of the template so a type never needs its own
// v-if just to change a sentence.
const KIND_META: Record<string, KindMeta> = {
    homework: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Não realizou os exercícios solicitados.' },
    participation: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Participou espontaneamente na análise do texto.' },
    progress: { descriptionLabel: 'Descrição', descriptionHint: 'Registe a evolução observada.', descriptionPlaceholder: 'Ex.: Demonstrou maior autonomia na produção escrita.' },
    difficulty: { descriptionLabel: 'Descrição', descriptionHint: 'Identifique de forma breve a dificuldade observada.', descriptionPlaceholder: 'Ex.: Revela dificuldade na organização das ideias.' },
    incident: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Descreva brevemente o que ocorreu.' },
    positive_behaviour: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Ajudou espontaneamente um colega durante a atividade.' },
    support: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Apoio individual na organização do texto.' },
    contact: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Contacto com o encarregado de educação sobre a participação do aluno.' },
    activity: { descriptionLabel: 'Descrição da atividade', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Visionamento da peça Leandro, Rei da Helíria.' },
    note: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Nota relevante para acompanhamento posterior.' },
    lateness: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Chegou atrasado ao início da aula.' },
    missing_material: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: Não trouxe o manual nem o caderno.' },
    behaviour_observation: { descriptionLabel: 'Descrição', descriptionHint: 'Descreva o que observou, sem juízos sobre o aluno.', descriptionPlaceholder: 'Escolha uma ou mais frases acima, ou escreva.' },
    engagement: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Escolha uma ou mais frases acima, ou escreva.' },
    equipment_unavailable: { descriptionLabel: 'Descrição', descriptionHint: 'Registe apenas a informação essencial.', descriptionPlaceholder: 'Ex.: O computador não ligou no início da aula.' },
};

function metaFor(kind: string): KindMeta {
    return KIND_META[kind] ?? KIND_META.note;
}

// Groups the flat `kinds` list by group_label, preserving arrival order
// (the backend already sends them in EvidenceKind::cases() order) — feeds
// the <optgroup> in both the type selector and the type filter.
// Fase 1, passo A: só se oferecem os tipos que o servidor diz (`offered`); o tipo do registo
// aberto para corrigir aparece sempre.
const phaseOne = computed(() => props.phaseOneEnabled === true);

const kindGroups = computed(() => {
    const groups: { label: string; kinds: Kind[] }[] = [];

    for (const kind of props.kinds.filter((candidate) => candidate.offered !== false || candidate.value === form.kind)) {
        let group = groups.find((candidate) => candidate.label === kind.group_label);

        if (!group) {
            group = { label: kind.group_label, kinds: [] };
            groups.push(group);
        }

        group.kinds.push(kind);
    }

    return groups;
});

// Today in the APPLICATION's time zone (Europe/Lisbon), in the yyyy-mm-dd
// shape a date input expects — never the UTC day, which in Lisbon summer time
// is still yesterday between 00:00 and 01:00.
const today = todayInTimeZone(props.appTimezone ?? 'Europe/Lisbon');

type ConflictChoice = 'update' | 'new' | 'missing';

type FormData = {
    kind: string;
    disciplinary_severity: string | null;
    homework_status: string | null;
    participation_level: string | null;
    activity_evaluation: string | null;
    activity_include_in_report: boolean | null;
    description: string;
    occurred_at: string;
    enrollment_id: number | null;
    enrollment_ids: number[];
    domain_id: number | null;
    /** Fase 1 — as chaves das frases rápidas escolhidas, pela ordem em que foram escolhidas. */
    quick_phrases: string[];
    /** Fase 1 — as chaves dos materiais da situação (falta de material, equipamento indisponível). */
    materials: string[];
    unavailability_reason: string | null;
    /** Fase 1 — a aula de onde o registo parte (lessonContext); numa edição, a que o registo já tinha. */
    lesson_id: number | null;
    /** «Aplicar advertência (G2)» — desmarcada por omissão; nunca aplicada automaticamente. */
    apply_warning: boolean;
    submission_key: string;
    conflict_resolution: ConflictChoice | null;
    submission_expected: string | null;
    recreate_removed: boolean;
};

const DEFAULT_KIND = 'note';

const blankRecord = (): FormData => ({
    kind: DEFAULT_KIND,
    disciplinary_severity: null,
    homework_status: null,
    participation_level: null,
    activity_evaluation: null,
    activity_include_in_report: null,
    description: '',
    // Q6: vindo de uma aula já dada, a data é a da aula; nunca uma data futura.
    occurred_at: props.lessonContext && props.lessonContext.date <= today ? props.lessonContext.date : today,
    enrollment_id: null,
    enrollment_ids: [],
    domain_id: null,
    quick_phrases: [],
    materials: [],
    unavailability_reason: null,
    lesson_id: props.lessonContext?.id ?? null,
    apply_warning: false,
    submission_key: newSubmissionKey(),
    conflict_resolution: null,
    submission_expected: null,
    recreate_removed: false,
});

const form = useForm<FormData>(blankRecord());

/**
 * UM FORMULÁRIO EM BRANCO É SEMPRE EM BRANCO.
 *
 * Depois de cada gravação o `useForm` passa a ter por omissão o que lá estava escrito; um
 * `reset()` trazia de volta o texto de um aluno para um «Novo registo» de outro (ou da turma
 * inteira). Antes de repor, voltam-se a dizer os valores de partida.
 */
function resetToBlank(...fields: (keyof FormData)[]): void {
    form.defaults?.(blankRecord());
    form.reset(...fields);
}

// Creating (never editing — one existing record always targets at most one
// student) can target the whole class or one/many specific students at
// once. A grid beats a dropdown once a class has more than a handful of
// names (§ pedido do professor) — "Selecionar todos" is a shortcut into the
// grid, not a third state: the teacher can still deselect a few afterwards.
type CreateTargetMode = 'whole_class' | 'students';
const createTargetMode = ref<CreateTargetMode>('whole_class');

/**
 * WHO A NEW RECORD MAY NAME: the class as it stands.
 *
 * enrollments still holds everyone who was ever on this roll, because the
 * filter below and the edit form both need them — a record made in November
 * belongs to November's students, and neither finding it nor correcting it may
 * depend on them still being here.
 */
const selectableEnrollments = computed(
    () => props.enrollments.filter((enrollment) => props.activeEnrollmentIds.includes(enrollment.id)),
);

function selectAllEnrollments(): void {
    form.enrollment_ids = selectableEnrollments.value.map((enrollment) => enrollment.id);
}

function clearSelectedEnrollments(): void {
    form.enrollment_ids = [];
}

// Blocks the confusing case of "Alunos" mode with nothing checked silently
// being saved as a whole-class record (the backend treats an empty list
// exactly as "turma inteira" — correct for the toggle default, wrong here).
/** Q2: o servidor diz, por tipo, quando a descrição é facultativa — a regra vive num só sítio. */
const descriptionOptional = computed(
    () =>
        props.kinds.find((kind) => kind.value === form.kind)?.description_optional === true ||
        // Fase 1: no progresso e na dificuldade, uma frase rápida escolhida já diz o quê (o servidor diz o mesmo).
        ((form.kind === 'progress' || form.kind === 'difficulty') && form.quick_phrases.length > 0),
);

const selectedKindLabel = computed(() => props.kinds.find((kind) => kind.value === form.kind)?.label ?? form.kind);

// ------------------------------------------------------- Fase 1: frases rápidas
//
// Registar sem teclado: as frases do tipo aparecem logo, como botões que se
// ligam e desligam. A descrição acompanha-as enquanto o professor não lhe
// mexer; depois de a editar, uma frase nova é ACRESCENTADA ao fim (nunca
// substitui o que escreveu) e «Repor frases» volta ao texto das frases.

const PHRASES_VISIBLE_PER_GROUP = 4;
/** O servidor aceita no máximo dez (o texto composto cabe sempre nos 1000 carateres). */
const MAX_QUICK_PHRASES = 10;

// Passo A: só as frases que o registo já tem (para se poderem retirar), nunca uma nova.
const phraseGroups = computed<QuickPhraseGroup[]>(() =>
    (props.quickPhrases?.[form.kind] ?? [])
        .map((group) => (phaseOne.value ? group : { ...group, phrases: group.phrases.filter((phrase) => form.quick_phrases.includes(phrase.key)) }))
        .filter((group) => group.phrases.length > 0),
);
const hasQuickPhrases = computed(() => phraseGroups.value.length > 0);

// A gravidade que o registo aberto já tem lê-se com o SEU rótulo (um G2 histórico continua
// «Advertência / Falta de material (G2)»): é o que fica gravado se a gravidade não mudar.
const editingRow = computed<EvidenceRecordRow | null>(() => {
    if (editingUlid.value === null) {
        return null;
    }

    return props.records.find((record) => record.ulid === editingUlid.value) ?? (props.editingRecord?.ulid === editingUlid.value ? props.editingRecord : null);
});

const severityOptions = computed(() =>
    props.severities.map((severity) =>
        editingRow.value?.kind === 'incident' && editingRow.value.disciplinary_severity === severity.value && editingRow.value.disciplinary_severity_label
            ? { ...severity, label: editingRow.value.disciplinary_severity_label }
            : severity,
    ),
);

// Passo A: «Não aplicável» só num TPC que já o era.
const homeworkStatuses = computed(() =>
    HOMEWORK_STATUSES.filter((status) => status.value !== 'not_applicable' || phaseOne.value || form.homework_status === 'not_applicable'),
);

const phraseTexts = computed(() => {
    const texts = new Map<string, string>();

    for (const groups of Object.values(props.quickPhrases ?? {})) {
        for (const group of groups) {
            for (const phrase of group.phrases) {
                texts.set(phrase.key, phrase.text);
            }
        }
    }

    return texts;
});

function composePhrases(keys: string[]): string {
    return keys
        .map((key) => phraseTexts.value.get(key))
        .filter((text): text is string => typeof text === 'string')
        .join(' ');
}

const composedPhrases = computed(() => composePhrases(form.quick_phrases));

/** O professor escreveu por cima: a descrição já não é só o texto das frases. */
const descriptionEdited = computed(() => form.description.trim() !== '' && form.description !== composedPhrases.value);

const expandedPhraseGroups = ref<string[]>([]);

function groupExpanded(group: QuickPhraseGroup): boolean {
    // Uma frase escolhida nunca fica escondida atrás de «Mais».
    return (
        expandedPhraseGroups.value.includes(`${form.kind}:${group.key}`) ||
        group.phrases.slice(PHRASES_VISIBLE_PER_GROUP).some((phrase) => form.quick_phrases.includes(phrase.key))
    );
}

function visiblePhrases(group: QuickPhraseGroup): QuickPhraseGroup['phrases'] {
    return groupExpanded(group) ? group.phrases : group.phrases.slice(0, PHRASES_VISIBLE_PER_GROUP);
}

function expandPhraseGroup(group: QuickPhraseGroup): void {
    expandedPhraseGroups.value = [...expandedPhraseGroups.value, `${form.kind}:${group.key}`];

    // «Mais» desaparece: o foco passa para a primeira frase que acabou de aparecer, nunca para o fundo da página.
    const firstRevealed = group.phrases[PHRASES_VISIBLE_PER_GROUP];

    if (firstRevealed !== undefined) {
        void nextTick(() => formElement.value?.querySelector<HTMLElement>(`[data-phrase="${firstRevealed.key}"]`)?.focus());
    }
}

function togglePhrase(key: string): void {
    const following = !descriptionEdited.value;
    const text = phraseTexts.value.get(key) ?? '';
    const selected = form.quick_phrases.includes(key);

    if (!selected && form.quick_phrases.length >= MAX_QUICK_PHRASES) {
        return;
    }

    form.quick_phrases = selected ? form.quick_phrases.filter((candidate) => candidate !== key) : [...form.quick_phrases, key];

    if (following) {
        form.description = composedPhrases.value;
    } else if (!selected) {
        // Editada: acrescenta, nunca substitui.
        form.description = `${form.description.trimEnd()} ${text}`.trim();
    } else if (text !== '' && form.description.includes(text)) {
        // Editada e a frase desligada está lá tal e qual: sai só essa frase; o resto fica.
        form.description = form.description.replace(text, '').replace(/\s{2,}/g, ' ').trim();
    }

    dismissSavedNotice();
}

function restorePhrases(): void {
    form.description = composedPhrases.value;
}

// ------------------------------------------------------- Fase 1: materiais

const materialOptions = computed<RecordMaterial[]>(() => {
    // Passo A: só os materiais que o registo já tem, nunca um novo.
    const options: RecordMaterial[] = (props.materials ?? [])
        .filter((material) => phaseOne.value || form.materials.includes(material.key))
        .map((material) => ({ key: material.key, label: material.label }));

    // Um registo antigo pode ter um material que entretanto se ocultou: continua visível para se corrigir.
    for (const key of form.materials) {
        if (!options.some((option) => option.key === key)) {
            const saved = editingMaterialLabels.value.get(key);

            if (saved !== undefined) {
                options.push({ key, label: saved });
            }
        }
    }

    return options;
});

const editingMaterialLabels = ref(new Map<string, string>());

const carriesMaterials = computed(() => form.kind === 'missing_material' || form.kind === 'equipment_unavailable');
const isEquipmentUnavailable = computed(() => form.kind === 'equipment_unavailable');

function toggleMaterial(key: string): void {
    form.materials = form.materials.includes(key) ? form.materials.filter((candidate) => candidate !== key) : [...form.materials, key];
    dismissSavedNotice();
}

/** O equipamento indisponível precisa de um motivo e de pelo menos um equipamento (o servidor exige o mesmo). */
const equipmentComplete = computed(() => !isEquipmentUnavailable.value || (form.unavailability_reason !== null && form.materials.length > 0));

const canSubmitCreate = computed(() => (createTargetMode.value === 'whole_class' || form.enrollment_ids.length > 0) && equipmentComplete.value);

// ------------------------------------------------------- Advertência (G2)
//
// A advertência é a CONSEQUÊNCIA que o professor decide, nunca o facto: a caixa
// aparece nos factos que a podem motivar (o servidor diz quais, `warning_eligible`;
// no TPC, só nas situações de `warningHomeworkStatuses`), desmarcada, e volta a
// desmarcar-se sempre que muda o tipo, os alunos ou depois de guardar. O
// equipamento indisponível mostra-a desativada, com o motivo. Só ao criar.

const warningKindEligible = computed(() => {
    if (props.kinds.find((kind) => kind.value === form.kind)?.warning_eligible !== true) {
        return false;
    }

    return form.kind !== 'homework' || (form.homework_status !== null && (props.warningHomeworkStatuses ?? []).includes(form.homework_status));
});

const warningOffered = computed(
    () => phaseOne.value && editingUlid.value === null && !isHomeworkGrid.value && (warningKindEligible.value || isEquipmentUnavailable.value),
);

const warningDisabledReason = computed<string | null>(() => {
    if (isEquipmentUnavailable.value) {
        return 'Não imputável ao aluno.';
    }

    if (createTargetMode.value === 'whole_class') {
        return 'Aplica-se a um aluno: escolha «Alunos» e selecione pelo menos um.';
    }

    if (form.enrollment_ids.length === 0) {
        return 'Selecione pelo menos um aluno.';
    }

    return null;
});

const canApplyWarning = computed(() => warningOffered.value && warningKindEligible.value && warningDisabledReason.value === null);

watch([() => form.kind, () => [...form.enrollment_ids], createTargetMode, () => form.homework_status], () => {
    form.apply_warning = false;
});

// Mudar de tipo nunca leva as frases, os materiais ou o motivo do tipo anterior.
// Um registo aberto para editar já chega coerente com o seu tipo, por isso nada se perde.
watch(
    () => form.kind,
    (kind) => {
        const allowed = new Set((props.quickPhrases?.[kind] ?? []).flatMap((group) => group.phrases.map((phrase) => phrase.key)));
        const kept = form.quick_phrases.filter((key) => allowed.has(key));

        if (kept.length !== form.quick_phrases.length) {
            const following = !descriptionEdited.value;
            form.quick_phrases = kept;

            if (following) {
                form.description = composedPhrases.value;
            }
        }

        if (kind !== 'missing_material' && kind !== 'equipment_unavailable' && form.materials.length > 0) {
            form.materials = [];
        }

        if (kind !== 'equipment_unavailable') {
            form.unavailability_reason = null;
        }
    },
);

// Q9: ao escolher Atividade, fica incluída nos relatórios; o professor só age para a excluir.
watch(
    () => form.kind,
    (kind) => {
        if (kind === 'activity' && form.activity_include_in_report === null) {
            form.activity_include_in_report = true;
        }
    },
);

const editingUlid = ref<string | null>(null);
const isHomeworkGrid = computed(() => editingUlid.value === null && form.kind === 'homework');

// The embedded grid keeps its own «por guardar» changes: changing the type or
// the day under it goes through its guard, like leaving the page does.
const homeworkGrid = ref<InstanceType<typeof HomeworkGrid> | null>(null);

function throughGrid(event: Event, apply: (value: string) => void, current: () => string): void {
    const target = event.target as HTMLInputElement | HTMLSelectElement;
    const value = target.value;

    if (!isHomeworkGrid.value || homeworkGrid.value === null) {
        apply(value);

        return;
    }

    target.value = current();
    homeworkGrid.value.request(() => apply(value));
}

// Sair com um registo a meio pergunta; o que se compôs não desaparece em silêncio.
// Numa edição compara-se com o registo tal como foi aberto.
const editBaseline = ref('');

const unsavedRecord = useUnsavedForm(form, {
    label: 'Registo',
    // Gravar a grelha de TPC, desfazer ou eliminar um registo não leva o que se está a compor.
    pageWritesPass: true,
    isDirty: () => (editingUlid.value ? editSnapshot() !== editBaseline.value : createFormHasContent.value),
    discard: () => cancelEdit(),
});

function editSnapshot(): string {
    return JSON.stringify([
        form.kind,
        form.description,
        form.occurred_at,
        form.enrollment_id,
        form.domain_id,
        form.disciplinary_severity,
        form.homework_status,
        form.participation_level,
        form.activity_evaluation,
        form.activity_include_in_report,
        form.quick_phrases,
        form.materials,
        form.unavailability_reason,
    ]);
}

// Abrir outro registo não deita fora, sem perguntar, o que está escrito.
// Enquanto um registo grava, o formulário é dele: não se abre outro por cima.
function edit(record: EvidenceRecordRow): void {
    if (form.processing) {
        return;
    }

    unsavedRecord.request(() => openRecord(record));
}

function openRecord(record: EvidenceRecordRow): void {
    savedIndividualUlid.value = null;
    editingUlid.value = record.ulid;
    incidentRewriteSuggestion.value = null;
    incidentRewriteErrorMessage.value = null;
    form.clearErrors();
    form.kind = record.kind;
    form.description = record.description;
    form.occurred_at = record.occurred_at.slice(0, 10);
    form.enrollment_id = record.enrollment_id;
    form.domain_id = record.domain_id;
    form.disciplinary_severity = record.disciplinary_severity;
    form.homework_status = record.homework_status;
    form.participation_level = record.participation_level;
    form.activity_evaluation = record.activity_evaluation;
    form.activity_include_in_report = record.activity_include_in_report;
    form.quick_phrases = [...(record.quick_phrases ?? [])];
    form.materials = (record.materials ?? []).map((material) => material.key);
    editingMaterialLabels.value = new Map((record.materials ?? []).map((material) => [material.key, material.label]));
    form.unavailability_reason = record.unavailability_reason ?? null;
    // A aula do registo, tal como está: editar nunca muda a associação.
    form.lesson_id = record.lesson_id ?? null;
    // Ao corrigir um registo não se aplica advertência nenhuma.
    form.apply_warning = false;
    editBaseline.value = editSnapshot();
}

function cancelEdit(): void {
    editingUlid.value = null;
    resetToBlank();
    // Explícito, sem depender do que o reset() repõe: uma composição nova é outra submissão.
    form.submission_key = newSubmissionKey();
    form.clearErrors();
    createTargetMode.value = 'whole_class';
    incidentRewriteSuggestion.value = null;
    incidentRewriteErrorMessage.value = null;
}

/**
 * COMPOR UM REGISTO E CONFIRMÁ-LO SÃO DUAS FASES, E O ECRÃ TEM DE AS DISTINGUIR.
 *
 * O formulário está sempre aberto, e o botão dizia «Adicionar registo» — que é
 * o nome do que o professor QUER fazer, não do que o botão FAZ. Quem lia
 * «Adicionar registo» carregava à espera de abrir um registo novo, e submetia
 * um formulário vazio (SUP-B7K823). O cartão passa a dizer em que fase se
 * está, e o botão passa a dizer o que confirma — «Guardar registo», a par do
 * «Guardar alterações» que a edição já usava.
 */
const formTitle = computed(() => (editingUlid.value ? 'A editar registo' : 'Novo registo'));

/**
 * Há alguma coisa escrita para deitar fora? A descrição e os alunos escolhidos
 * são o que o professor compôs; o tipo e a data nascem preenchidos e não
 * contam como trabalho seu.
 */
const createFormHasContent = computed(
    () => form.description.trim() !== '' || form.enrollment_ids.length > 0 || form.quick_phrases.length > 0 || form.materials.length > 0 || form.unavailability_reason !== null,
);

/** Limpar o que se compôs sem sair do modo de criação. */
function clearCreateForm(): void {
    savedIndividualUlid.value = null;
    resetToBlank();
    form.submission_key = newSubmissionKey();
    form.clearErrors();
    createTargetMode.value = 'whole_class';
    incidentRewriteSuggestion.value = null;
    incidentRewriteErrorMessage.value = null;
}

function submit(): void {
    if (editingUlid.value) {
        if (!equipmentComplete.value) {
            return;
        }

        const sentUlid = editingUlid.value;

        form.put(`/records/${sentUlid}`, {
            preserveScroll: true,
            onSuccess: () => {
                // Entretanto pode já estar outro registo aberto.
                if (editingUlid.value !== sentUlid) {
                    return;
                }

                editingUlid.value = null;
                resetToBlank();
                form.submission_key = newSubmissionKey();
                incidentRewriteSuggestion.value = null;
                incidentRewriteErrorMessage.value = null;
            },
        });

        return;
    }

    if (!canSubmitCreate.value) {
        return;
    }

    // Fase 1: um registo novo vindo de uma aula fica associado a ela.
    form.lesson_id = props.lessonContext?.id ?? null;

    form.enrollment_ids = createTargetMode.value === 'whole_class' ? [] : form.enrollment_ids;
    // Só vai marcada quando a caixa está à vista e ativa — nunca por herança de outro tipo.
    form.apply_warning = canApplyWarning.value && form.apply_warning;

    form.post(`/classes/${props.schoolClass.ulid}/records`, {
        preserveScroll: true,
        // A escolha vale para este envio só.
        onFinish: () => {
            form.conflict_resolution = null;
            form.submission_expected = null;
            form.recreate_removed = false;
        },
        onSuccess: () => {
            resetToBlank(
                'description',
                'enrollment_id',
                'enrollment_ids',
                'domain_id',
                'disciplinary_severity',
                'homework_status',
                'participation_level',
                'activity_evaluation',
                'quick_phrases',
                'materials',
                'unavailability_reason',
                'apply_warning',
            );
            form.apply_warning = false;
            // Guardou: a próxima composição é outra submissão.
            form.submission_key = newSubmissionKey();
            createTargetMode.value = 'whole_class';
            incidentRewriteSuggestion.value = null;
            incidentRewriteErrorMessage.value = null;
        },
    });
}

/**
 * Uma tentativa anterior gravou e a resposta perdeu-se: o professor diz o que fazer. A chave
 * NÃO muda — é o servidor que resolve, aluno a aluno, e nunca volta a criar um registo igual
 * que já exista. Vai com a versão do que foi mostrado.
 */
const submissionErrors = computed(() => form.errors as Partial<Record<string, string>>);
const conflictOptions = computed(() => (submissionErrors.value.submission_conflict_options ?? '').split('|'));

const conflictEffects = computed(() => (submissionErrors.value.submission_conflict_effects ?? '').split('\n').filter(Boolean));

// Recriar um registo que o professor eliminou é uma decisão do responsável ainda por tomar:
// o servidor já a aceita; o botão fica desligado até lá.
const OFFER_RECREATE_REMOVED: boolean = false;

function resolveConflict(choice: ConflictChoice, recreate = false): void {
    if (!canSubmitCreate.value) {
        return;
    }

    form.conflict_resolution = choice;
    form.submission_expected = submissionErrors.value.submission_version ?? null;
    form.recreate_removed = recreate;
    submit();
}

/** Desfazer um registo acabado de criar, dentro do prazo, mesmo depois de o aviso desaparecer. */
function undo(record: EvidenceRecordRow): void {
    void queueWrite((track) =>
        router.post(`/classes/${props.schoolClass.ulid}/records/desfazer`, { records: [record.ulid] }, track({ preserveScroll: true })),
        { key: `record:${record.ulid}` },
    );
}

function remove(record: EvidenceRecordRow): void {
    if (confirm('Eliminar este registo?')) {
        void queueWrite((track) => router.delete(`/records/${record.ulid}`, track({ preserveScroll: true })), { key: `record:${record.ulid}` });
    }
}

function refreshRecords(): void {
    router.reload({ only: ['records'] });
}

// ------------------------------------------------------- advertência ↔ factos (lista)

const warningLinking = ref<{ ulid: string; student: string | null; trigger: HTMLElement | null } | null>(null);

function openWarningLinking(record: EvidenceRecordRow, event: Event): void {
    warningLinking.value = { ulid: record.ulid, student: record.student, trigger: event.currentTarget instanceof HTMLElement ? event.currentTarget : null };
}

function warningFactsOf(record: EvidenceRecordRow): { ulid: string; kind: string; kind_label: string; occurred_at: string }[] {
    return record.consequence?.role === 'warning' ? record.consequence.facts : [];
}

function warningOf(record: EvidenceRecordRow): string | null {
    return record.consequence?.role === 'fact' ? record.consequence.warning_ulid : null;
}

function shortDate(iso: string): string {
    return new Date(iso).toLocaleDateString('pt-PT', { day: 'numeric', month: 'short' });
}

/** «Motivada por: 3 registos — Falta de material (9/12, 14/12, 18/12)», por tipo, pela ordem das datas. */
function motivatedBy(record: EvidenceRecordRow): string {
    const facts = warningFactsOf(record);
    const groups: { label: string; dates: string[] }[] = [];

    for (const fact of facts) {
        let group = groups.find((candidate) => candidate.label === fact.kind_label);

        if (!group) {
            group = { label: fact.kind_label, dates: [] };
            groups.push(group);
        }

        group.dates.push(shortDate(fact.occurred_at));
    }

    return `${facts.length} ${facts.length === 1 ? 'registo' : 'registos'} — ${groups.map((group) => `${group.label} (${group.dates.join(', ')})`).join('; ')}`;
}

function isListed(ulid: string): boolean {
    return props.records.some((record) => record.ulid === ulid);
}

function showRecord(ulid: string): void {
    const element = document.getElementById(`record-${ulid}`);
    element?.scrollIntoView?.({ block: 'center' });
    element?.focus();
}

function unlinkWarningFact(warningUlid: string, factUlid: string): void {
    if (confirm('Retirar este registo da advertência? Os dois registos mantêm-se.')) {
        void queueWrite((track) =>
            router.delete(warningFactUrl(warningUlid, factUlid), track({ preserveScroll: true, preserveState: true })),
        );
    }
}

const formElement = ref<HTMLFormElement | null>(null);

// O modo repetido (o mesmo tipo, registo após registo) acaba quando muda a
// aula: chegar a esta turma a partir de outra aula volta ao tipo por omissão.
// (Uma nova visita remonta normalmente a página; isto cobre a que a preserva.)
watch(
    () => props.lessonContext?.ulid ?? null,
    (now, before) => {
        if (now === before || editingUlid.value !== null) {
            return;
        }

        form.kind = DEFAULT_KIND;
        form.lesson_id = props.lessonContext?.id ?? null;
        form.occurred_at = props.lessonContext && props.lessonContext.date <= today ? props.lessonContext.date : today;
    },
);

// «Abrir» in the consultation lands here with the record already in the form.
onMounted(() => {
    if (props.editingRecord) {
        edit(props.editingRecord);
        void nextTick(() => formElement.value?.scrollIntoView?.({ block: 'start' }));
    }
});

const consultationHref = computed(() => {
    const query = new URLSearchParams({ tab: 'search', year: props.consultation.year, class: props.consultation.class, searched: '1' });

    return `/records?${query.toString()}`;
});

const registerHomeworkHref = computed(() => `/records?${new URLSearchParams({ tab: 'tpc', year: props.consultation.year, class: props.consultation.class }).toString()}`);
const panoramaHref = computed(() => `/records?${new URLSearchParams({ tab: 'panorama', year: props.consultation.year, class: props.consultation.class }).toString()}`);

function when(iso: string): string {
    return new Date(iso).toLocaleDateString('pt-PT', { day: '2-digit', month: 'short', year: 'numeric' });
}

const hasRecords = computed(() => props.records.length > 0);

// ------------------------------------------------------- nomes ocultos (D-7)
//
// A lista pode estar projetada na aula: o nome do aluno fica oculto por omissão
// e só aparece quando o professor carrega em «Mostrar nomes». O estado vive só
// nesta página — recarregar ou voltar a ela repõe os nomes ocultos.
// Os registos da turma inteira não nomeiam ninguém e dizem-se sempre como tal.

const namesRevealed = ref(false);
const hasNamedRecords = computed(() => props.records.some((record) => record.student !== null));

/** O que a linha mostra no lugar do aluno. */
function recordSubject(record: EvidenceRecordRow): string {
    if (record.student === null) {
        return 'Turma inteira';
    }

    return namesRevealed.value ? record.student : 'Aluno';
}

/** O mesmo, a meio de uma frase (nomes acessíveis dos botões). */
function recordSubjectInSentence(record: EvidenceRecordRow): string {
    if (record.student === null) {
        return 'turma inteira';
    }

    return namesRevealed.value ? record.student : 'um aluno';
}

// ------------------------------------------------------- preparar comunicação
//
// Um rascunho para copiar (RecordCommunicationDialog) — nunca guardado nem
// enviado. Abre-se a partir de cada registo de um aluno e, logo depois de
// guardar UM registo de UM aluno, pela linha discreta debaixo do formulário.

const communication = ref<{ ulid: string; student: string | null; trigger: HTMLElement | null } | null>(null);

/** O registo individual acabado de guardar — some com uma nova composição ou navegação. */
const savedIndividualUlid = ref<string | null>(null);

function openCommunication(ulid: string, student: string | null, event: Event): void {
    communication.value = { ulid, student, trigger: event.currentTarget instanceof HTMLElement ? event.currentTarget : null };
}

function dismissSavedNotice(): void {
    savedIndividualUlid.value = null;
}

// Numa caixa de seleção ou numa lista o `input` chega antes do `change`, que é o que o `v-model`
// ouve: redesenhar aí a página repunha o valor antigo. O aviso sai no `change`.
function dismissSavedNoticeOnTyping(event: Event): void {
    const target = event.target;
    const choice = target instanceof HTMLSelectElement || (target instanceof HTMLInputElement && (target.type === 'checkbox' || target.type === 'radio'));

    if (!choice) {
        dismissSavedNotice();
    }
}

const stopListeningStart = router.on('start', () => {
    savedIndividualUlid.value = null;
});

const stopListeningFlash = router.on('flash', (event) => {
    const created = (event as CustomEvent).detail?.flash?.record_created as { ulid?: string; individual?: boolean } | undefined;

    if (created?.individual === true && typeof created.ulid === 'string') {
        savedIndividualUlid.value = created.ulid;
    }
});

onUnmounted(() => {
    stopListeningStart();
    stopListeningFlash();
});

// ------------------------------------------------------- aperfeiçoar redação
//
// Only on the disciplinary occurrence description (§ pedido SUP-U8FMAE), and
// only while it is still a draft: there is no `EvidenceRecord` yet for the
// endpoint to touch, so a suggestion here can only ever replace text inside
// this still-open form — never write anything by itself (§3.3 do CLAUDE.md).

const incidentRewriteSuggestion = ref<IncidentRewriteSuggestion | null>(props.incidentRewrite ?? null);
const incidentRewriteErrorMessage = ref<string | null>(props.incidentRewriteError?.message ?? null);
const isRewritingIncident = ref(false);

watch(
    () => props.incidentRewrite,
    (value) => {
        incidentRewriteSuggestion.value = value ?? null;
    },
);

watch(
    () => props.incidentRewriteError,
    (value) => {
        incidentRewriteErrorMessage.value = value?.message ?? null;
    },
);

const canRewriteIncidentDescription = computed(
    () => form.kind === 'incident' && form.description.trim() !== '',
);

const incidentAiUnavailableText: Record<string, string> = {
    plan: 'O apoio à redação faz parte dos planos Pro e Institucional.',
    provider: 'O apoio à redação não está configurado nesta instalação.',
};

// The same «detectar → avisar → confirmar» every other screen that sends
// free text to the engine uses. It looks for shapes (an email, a telephone
// number) in the browser; names and special-category wording are checked on
// the server, which refuses the request and says so beside the button.
const incidentPrivacy = useAiTextPrivacyGuard();

function requestIncidentRewrite(): void {
    incidentRewriteSuggestion.value = null;
    incidentRewriteErrorMessage.value = null;

    incidentPrivacy.run(form.description, sendIncidentRewrite);
}

function sendIncidentRewrite(): void {
    isRewritingIncident.value = true;

    // Fora da fila de gravações: não grava nada e não pode atrasar quem grava.
    router.post(
        `/classes/${props.schoolClass.ulid}/records/aperfeicoar-descricao`,
        { kind: form.kind, description: form.description },
        {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => {
                incidentRewriteErrorMessage.value = String(
                    errors.description ?? Object.values(errors)[0] ?? 'Não foi possível aperfeiçoar a descrição.',
                );
            },
            onFinish: () => {
                isRewritingIncident.value = false;
            },
        },
    );
}

function acceptIncidentSuggestion(text: string): void {
    form.description = text;
    incidentRewriteSuggestion.value = null;
}

function dismissIncidentSuggestion(): void {
    incidentRewriteSuggestion.value = null;
}

// A suggestion about one kind's draft has nothing to say about another —
// switching the type away from "incident" drops it rather than leaving it to
// be pasted somewhere it never applied.
watch(
    () => form.kind,
    (kind) => {
        if (kind !== 'incident') {
            incidentRewriteSuggestion.value = null;
            incidentRewriteErrorMessage.value = null;
        }
    },
);
</script>

<template>
    <Head :title="`Registos — ${schoolClass.label}`" />

    <div class="mx-auto w-full max-w-3xl space-y-5 p-4">
        <div>
            <Heading :title="`Registos — ${schoolClass.label}`" :description="schoolClass.subject" />
            <div class="flex flex-wrap gap-x-4">
                <Link v-if="backUrl" :href="backUrl" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline" data-test="back-link">← {{ backLabel ?? 'Voltar à consulta' }}</Link>
                <Link :href="`/classes/${schoolClass.ulid}`" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline" data-test="back-to-class">← Voltar à turma</Link>
                <Link v-if="!backUrl" href="/records" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline" data-test="back-to-list">Registos</Link>
            </div>
            <div class="flex flex-wrap gap-x-4">
                <Link v-if="canWriteRecords" :href="registerHomeworkHref" class="inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline" data-test="register-homework-link">Registar TPC da turma</Link>
                <Link :href="panoramaHref" class="inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline" data-test="panorama-link">Panorama da turma</Link>
            </div>
        </div>

        <p class="text-xs text-muted-foreground">Os registos não alteram automaticamente a classificação do aluno.</p>

        <p v-if="editingRecordMissing" class="rounded-lg border border-border bg-muted/30 px-3 py-2 text-sm text-muted-foreground" role="note" data-test="editing-missing">
            O registo que abriu já não existe — foi eliminado entretanto.
        </p>

        <p v-if="periodsNotice" class="rounded-lg border border-border bg-muted/30 px-3 py-2 text-sm text-muted-foreground" role="note">
            {{ periodsNotice }}
        </p>

        <form v-if="canWriteRecords" ref="formElement" class="scroll-mt-4 rounded-lg border border-border p-4" @submit.prevent="submit" @input="dismissSavedNoticeOnTyping" @change="dismissSavedNotice">
            <!-- Enquanto grava, nada se mexe: o que foi enviado e o que está no ecrã são o mesmo. -->
            <fieldset :disabled="form.processing" class="min-w-0 space-y-3">
            <p v-if="lessonContext" class="text-xs text-muted-foreground" data-test="lesson-context">A partir da {{ lessonContext.label }}. {{ lessonContext.date <= today ? 'A data do registo é a da aula.' : 'A aula ainda não aconteceu: o registo fica com a data de hoje.' }}</p>
            <!-- Em que fase se está. Sem isto o cartão é só campos, e o botão
            no fundo tinha de carregar sozinho a diferença entre compor e
            confirmar — que era exactamente o que falhava (SUP-B7K823). -->
            <h2 class="text-sm font-semibold">{{ formTitle }}</h2>
            <div class="grid gap-3" :class="isHomeworkGrid ? 'sm:grid-cols-2' : 'sm:grid-cols-3'">
                <label class="text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Tipo</span>
                    <select
                        :value="form.kind"
                        class="w-full rounded-md border border-border bg-background px-2 py-1.5"
                        @change="throughGrid($event, (value) => (form.kind = value), () => form.kind)"
                    >
                        <optgroup v-for="group in kindGroups" :key="group.label" :label="group.label">
                            <option v-for="kind in group.kinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
                        </optgroup>
                    </select>
                    <p class="mt-1 text-xs text-muted-foreground">Escolha a opção que melhor descreve a situação observada.</p>
                </label>
                <label class="text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Data</span>
                    <input
                        :value="form.occurred_at"
                        type="date"
                        :max="today"
                        class="w-full rounded-md border border-border bg-background px-2 py-1.5"
                        @change="throughGrid($event, (value) => (form.occurred_at = value), () => form.occurred_at)"
                    />
                    <span v-if="form.errors.occurred_at" class="mt-1 block text-xs text-red-600">{{ form.errors.occurred_at }}</span>
                </label>
                <!-- Uma etiqueta só envolve o seletor da edição. Na criação há botões e caixas de
                     escolha, e uma <label> à volta deles fazia de um toque no texto de ajuda um
                     «Turma inteira», apagando a escolha de alunos sem aviso. -->
                <component
                    :is="editingUlid ? 'label' : 'div'"
                    v-if="!isHomeworkGrid"
                    class="text-sm"
                    :role="editingUlid ? undefined : 'group'"
                    :aria-labelledby="editingUlid ? undefined : 'record-target-label'"
                    data-test="record-target"
                >
                    <span id="record-target-label" class="mb-1 block text-xs text-muted-foreground">Aluno</span>

                    <!-- Editing always targets the one student (or none) the
                    record already has — no grid, same select as before. -->
                    <!-- D-7: com os nomes ocultos, o aluno do registo não se mostra (nem a lista
                    de nomes do seletor); o `enrollment_id` fica como está e grava-se igual.
                    O mesmo «Mostrar nomes» da lista revela-o. -->
                    <div v-if="editingUlid && !namesRevealed" class="flex flex-wrap items-center gap-x-3 gap-y-1" data-test="editing-student-hidden">
                        <span class="inline-flex min-h-9 items-center rounded-md border border-border bg-muted/30 px-2 py-1.5 text-muted-foreground">
                            {{ form.enrollment_id === null ? 'Turma inteira' : 'Aluno (oculto)' }}
                        </span>
                        <NamesVisibilityToggle v-model="namesRevealed" />
                    </div>
                    <select v-else-if="editingUlid" v-model="form.enrollment_id" class="w-full rounded-md border border-border bg-background px-2 py-1.5" data-test="editing-student-select">
                        <option :value="null">Turma inteira</option>
                        <option v-for="enrollment in enrollments" :key="enrollment.id" :value="enrollment.id">{{ enrollment.name }}</option>
                    </select>

                    <template v-else>
                        <div class="flex gap-2">
                            <button
                                type="button"
                                class="min-h-11 rounded-md px-3 text-xs"
                                :class="createTargetMode === 'whole_class' ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:bg-muted/40'"
                                :aria-pressed="createTargetMode === 'whole_class'"
                                @click="createTargetMode = 'whole_class'"
                            >
                                Turma inteira
                            </button>
                            <button
                                type="button"
                                class="min-h-11 rounded-md px-3 text-xs"
                                :class="createTargetMode === 'students' ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:bg-muted/40'"
                                :aria-pressed="createTargetMode === 'students'"
                                @click="createTargetMode = 'students'"
                            >
                                Alunos
                            </button>
                        </div>

                        <div v-if="createTargetMode === 'students'" class="mt-1 rounded-md border border-border p-2">
                            <div class="mb-1 flex items-center justify-between text-xs">
                                <button type="button" class="text-primary hover:underline" @click="selectAllEnrollments">Selecionar todos</button>
                                <button type="button" class="text-muted-foreground hover:underline" @click="clearSelectedEnrollments">Limpar seleção</button>
                            </div>
                            <div class="max-h-48 space-y-1 overflow-y-auto">
                                <label v-for="enrollment in selectableEnrollments" :key="enrollment.id" class="flex items-center gap-2 text-sm">
                                    <input v-model="form.enrollment_ids" type="checkbox" :value="enrollment.id" class="rounded border-border" />
                                    {{ enrollment.name }}
                                </label>
                            </div>
                            <p v-if="form.enrollment_ids.length === 0" class="mt-1 text-xs text-muted-foreground">Selecione pelo menos um aluno.</p>
                        </div>
                    </template>

                    <p class="mt-1 text-xs text-muted-foreground">Selecione um ou mais alunos, ou registe para toda a turma.</p>
                    <p v-if="form.errors.enrollment_ids" class="mt-1 text-xs text-red-600">{{ form.errors.enrollment_ids }}</p>
                </component>
            </div>

            <HomeworkGrid
                v-if="isHomeworkGrid"
                ref="homeworkGrid"
                :class-ulid="schoolClass.ulid"
                :occurred-at="form.occurred_at"
                :allow-not-applicable="phaseOne"
                @saved="refreshRecords"
            />

            <label v-if="form.kind === 'homework' && editingUlid" class="block text-sm">
                <span class="mb-1 block text-xs text-muted-foreground">Situação</span>
                <select v-model="form.homework_status" class="w-full rounded-md border border-border bg-background px-2 py-1.5">
                    <option :value="null" disabled>Escolher…</option>
                    <option v-for="status in homeworkStatuses" :key="status.value" :value="status.value">{{ status.label }}</option>
                </select>
                <p class="mt-1 text-xs text-muted-foreground">Indique apenas o grau de realização do trabalho solicitado.</p>
                <p v-if="form.errors.homework_status" class="mt-1 text-xs text-red-600">{{ form.errors.homework_status }}</p>
            </label>

            <label v-if="form.kind === 'participation'" class="block text-sm">
                <span class="mb-1 block text-xs text-muted-foreground">Participação observada</span>
                <select v-model="form.participation_level" class="w-full rounded-md border border-border bg-background px-2 py-1.5">
                    <option :value="null" disabled>Escolher…</option>
                    <option v-for="level in PARTICIPATION_LEVELS" :key="level.value" :value="level.value">{{ level.label }}</option>
                </select>
                <p class="mt-1 text-xs text-muted-foreground">Considere a participação nas atividades de aprendizagem.</p>
                <p v-if="form.errors.participation_level" class="mt-1 text-xs text-red-600">{{ form.errors.participation_level }}</p>
            </label>

            <label v-if="form.kind === 'progress' || form.kind === 'difficulty'" class="block text-sm">
                <span class="mb-1 block text-xs text-muted-foreground">Domínio relacionado — opcional</span>
                <select v-model="form.domain_id" class="w-full rounded-md border border-border bg-background px-2 py-1.5">
                    <option :value="null">Sem associação a domínio</option>
                    <option v-for="domain in domains" :key="domain.id" :value="domain.id">{{ domain.name }}</option>
                </select>
                <p class="mt-1 text-xs text-muted-foreground">Selecione apenas quando o registo estiver relacionado com uma aprendizagem específica.</p>
            </label>

            <label v-if="form.kind === 'incident'" class="block text-sm">
                <span class="mb-1 block text-xs text-muted-foreground">Gravidade</span>
                <select v-model="form.disciplinary_severity" class="w-full rounded-md border border-border bg-background px-2 py-1.5">
                    <option :value="null" disabled>Escolher…</option>
                    <option v-for="severity in severityOptions" :key="severity.value" :value="severity.value">{{ severity.label }}</option>
                </select>
                <p class="mt-1 text-xs text-muted-foreground">Selecione a ocorrência que melhor corresponde à situação registada.</p>
                <p v-if="form.errors.disciplinary_severity" class="mt-1 text-xs text-red-600">{{ form.errors.disciplinary_severity }}</p>
            </label>

            <div v-if="form.kind === 'activity'" class="grid gap-3 sm:grid-cols-2">
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Avaliação global</span>
                    <select v-model="form.activity_evaluation" class="w-full rounded-md border border-border bg-background px-2 py-1.5">
                        <option :value="null" disabled>Escolher…</option>
                        <option v-for="evaluation in ACTIVITY_EVALUATIONS" :key="evaluation.value" :value="evaluation.value">{{ evaluation.label }}</option>
                    </select>
                    <p class="mt-1 text-xs text-muted-foreground">Faça uma apreciação global do interesse e da participação dos alunos.</p>
                    <p v-if="form.errors.activity_evaluation" class="mt-1 text-xs text-red-600">{{ form.errors.activity_evaluation }}</p>
                </label>
                <div class="text-sm">
                    <!-- Q9: incluída por omissão; o professor só age para a excluir. -->
                    <label class="flex min-h-11 items-center gap-2">
                        <input
                            type="checkbox"
                            class="size-4"
                            :checked="form.activity_include_in_report === false"
                            data-test="activity-exclude-from-reports"
                            @change="form.activity_include_in_report = ($event.target as HTMLInputElement).checked ? false : true"
                        />
                        <span>Excluir dos relatórios</span>
                    </label>
                    <p class="mt-1 text-xs text-muted-foreground">Desmarcada, a atividade é considerada nos relatórios em que for pertinente.</p>
                </div>
            </div>

            <!-- Fase 1 — frases rápidas: registar sem teclado. Botões que se ligam e
            desligam (aria-pressed); nenhum leva o foco para a descrição. -->
            <fieldset v-if="!isHomeworkGrid && hasQuickPhrases" class="space-y-2" data-test="quick-phrases">
                <legend class="text-xs text-muted-foreground">Frases rápidas — escolha uma ou várias</legend>
                <div v-for="group in phraseGroups" :key="group.key" class="space-y-1.5" role="group" :aria-label="group.label ?? 'Frases rápidas'">
                    <p v-if="group.label" class="text-xs font-semibold" aria-hidden="true">{{ group.label }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="phrase in visiblePhrases(group)"
                            :key="phrase.key"
                            type="button"
                            class="inline-flex min-h-11 max-w-full items-center gap-1 rounded-full border px-3 py-1.5 text-left text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1 focus-visible:outline-none disabled:opacity-50"
                            :class="form.quick_phrases.includes(phrase.key) ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-background hover:bg-muted/40'"
                            :aria-pressed="form.quick_phrases.includes(phrase.key)"
                            :disabled="!form.quick_phrases.includes(phrase.key) && form.quick_phrases.length >= MAX_QUICK_PHRASES"
                            :data-phrase="phrase.key"
                            @click="togglePhrase(phrase.key)"
                        >
                            <Check v-if="form.quick_phrases.includes(phrase.key)" class="size-3.5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0 break-words">{{ phrase.text }}</span>
                        </button>
                        <button
                            v-if="!groupExpanded(group) && group.phrases.length > PHRASES_VISIBLE_PER_GROUP"
                            type="button"
                            class="inline-flex min-h-11 items-center rounded-full px-3 text-sm font-medium text-primary hover:underline"
                            :aria-label="`Mais frases${group.label ? ` — ${group.label}` : ''}`"
                            :aria-expanded="false"
                            @click="expandPhraseGroup(group)"
                        >
                            Mais ({{ group.phrases.length - PHRASES_VISIBLE_PER_GROUP }})
                        </button>
                    </div>
                </div>
                <p v-if="form.quick_phrases.length >= MAX_QUICK_PHRASES" class="text-xs text-muted-foreground">Pode escolher até {{ MAX_QUICK_PHRASES }} frases.</p>
                <p v-if="form.errors.quick_phrases" class="text-xs text-red-600">{{ form.errors.quick_phrases }}</p>
            </fieldset>

            <!-- Fase 1 — materiais: uma situação por aluno e momento, com vários materiais.
            Nada a configurar antes de usar: a lista é a efetiva do professor (catálogo do sistema). -->
            <fieldset v-if="!isHomeworkGrid && carriesMaterials && (phaseOne || materialOptions.length > 0)" class="space-y-1.5" data-test="materials">
                <legend class="text-xs text-muted-foreground">
                    {{ isEquipmentUnavailable ? 'Equipamento — escolha pelo menos um' : 'Materiais em falta — opcional, um ou vários' }}
                </legend>
                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="material in materialOptions"
                        :key="material.key"
                        type="button"
                        class="inline-flex min-h-11 max-w-full items-center gap-1 rounded-full border px-3 py-1.5 text-left text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1 focus-visible:outline-none"
                        :class="form.materials.includes(material.key) ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-background hover:bg-muted/40'"
                        :aria-pressed="form.materials.includes(material.key)"
                        :data-material="material.key"
                        @click="toggleMaterial(material.key)"
                    >
                        <Check v-if="form.materials.includes(material.key)" class="size-3.5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0 break-words">{{ material.label }}</span>
                    </button>
                </div>
                <!-- «Personalizar lista» (ocultar, acrescentar, reordenar) fica para quando existir
                a rota no servidor — hoje não há nenhuma. -->
                <p v-if="form.errors.materials" class="text-xs text-red-600">{{ form.errors.materials }}</p>
            </fieldset>

            <fieldset v-if="!isHomeworkGrid && isEquipmentUnavailable" class="space-y-1.5" data-test="unavailability-reason">
                <legend class="text-xs text-muted-foreground">Motivo — obrigatório</legend>
                <div class="flex flex-wrap gap-1.5">
                    <label
                        v-for="reason in unavailabilityReasons ?? []"
                        :key="reason.value"
                        class="inline-flex min-h-11 max-w-full cursor-pointer items-center gap-1 rounded-full border px-3 py-1.5 text-sm has-focus-visible:ring-2 has-focus-visible:ring-ring has-focus-visible:ring-offset-1"
                        :class="form.unavailability_reason === reason.value ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-background hover:bg-muted/40'"
                    >
                        <input v-model="form.unavailability_reason" type="radio" name="unavailability_reason" :value="reason.value" class="sr-only" />
                        <Check v-if="form.unavailability_reason === reason.value" class="size-3.5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0 break-words">{{ reason.label }}</span>
                    </label>
                </div>
                <p class="text-xs text-muted-foreground" data-test="equipment-hint">Não conta como incumprimento do aluno. Indique o motivo e pelo menos um equipamento.</p>
                <p v-if="form.errors.unavailability_reason" class="text-xs text-red-600">{{ form.errors.unavailability_reason }}</p>
            </fieldset>

            <!-- «Aplicar advertência (G2)» — atraso, falta de material, TPC não ou
            parcialmente realizado e observação comportamental (a regra é do
            servidor: `warning_eligible`, `warningHomeworkStatuses`). Desmarcada
            por omissão; o equipamento indisponível mostra-a desativada, com o motivo. -->
            <div v-if="warningOffered" class="rounded-md border border-border p-3 text-sm" data-test="apply-warning">
                <label class="flex min-h-11 items-center gap-3" :class="canApplyWarning ? 'cursor-pointer' : 'text-muted-foreground'">
                    <input
                        v-model="form.apply_warning"
                        type="checkbox"
                        class="size-5 shrink-0 rounded border-border"
                        :disabled="!canApplyWarning"
                        aria-describedby="apply-warning-hint"
                        data-test="apply-warning-checkbox"
                    />
                    <span class="font-medium">Aplicar advertência (G2)<template v-if="isEquipmentUnavailable"> — indisponível</template></span>
                </label>
                <p id="apply-warning-hint" class="text-xs text-muted-foreground" data-test="apply-warning-hint">
                    <template v-if="warningDisabledReason">{{ warningDisabledReason }}</template>
                    <template v-else>
                        Nunca é aplicada automaticamente.<template v-if="form.apply_warning && form.enrollment_ids.length > 1"> Será aplicada uma advertência a cada aluno selecionado ({{ form.enrollment_ids.length }}), associada ao respetivo registo.</template>
                    </template>
                </p>
                <p v-if="form.errors.apply_warning" class="mt-1 text-xs text-red-600">{{ form.errors.apply_warning }}</p>
            </div>

            <div v-if="!isHomeworkGrid" class="text-sm">
                <!-- A linha do rótulo tem sempre a mesma altura: «Repor frases»
                aparece e desaparece sem empurrar o botão «Guardar registo». -->
                <div class="flex min-h-11 flex-wrap items-center justify-between gap-x-2">
                    <label for="record-description" class="text-xs text-muted-foreground"
                        >{{ metaFor(form.kind).descriptionLabel }}<template v-if="descriptionOptional"> — facultativa</template></label
                    >
                    <button
                        v-if="hasQuickPhrases"
                        type="button"
                        class="inline-flex min-h-11 items-center text-xs font-medium text-primary hover:underline"
                        :class="{ invisible: !(form.quick_phrases.length > 0 && descriptionEdited) }"
                        :disabled="!(form.quick_phrases.length > 0 && descriptionEdited)"
                        aria-label="Repor frases: substitui a descrição pelo texto das frases escolhidas"
                        data-test="restore-phrases"
                        @click="restorePhrases"
                    >
                        Repor frases
                    </button>
                </div>
                <textarea
                    id="record-description"
                    v-model="form.description"
                    rows="2"
                    maxlength="1000"
                    :readonly="form.processing"
                    class="w-full rounded-md border border-border bg-background px-3 py-2"
                    :placeholder="metaFor(form.kind).descriptionPlaceholder"
                ></textarea>
                <p class="mt-1 text-xs text-muted-foreground">
                    <template v-if="hasQuickPhrases">As frases escolhidas preenchem a descrição, que pode editar. Depois de a editar, uma frase nova é acrescentada ao fim.</template>
                    <template v-else>{{ descriptionOptional ? 'O tipo de registo já indica a situação. Escreva só se quiser acrescentar alguma coisa.' : metaFor(form.kind).descriptionHint }}</template>
                </p>
            </div>
            <p v-if="!isHomeworkGrid && form.errors.description" class="text-xs text-red-600">{{ form.errors.description }}</p>
            <div v-if="!editingUlid && submissionErrors.submission_conflict" class="space-y-2 rounded-md border border-amber-600/40 p-3" role="alert" data-test="submission-conflict">
                <p class="text-sm">{{ submissionErrors.submission_conflict }}</p>
                <ul class="list-disc space-y-1 pl-4 text-sm">
                    <li v-for="effect in conflictEffects" :key="effect">{{ effect }}</li>
                </ul>
                <p class="text-xs text-muted-foreground">
                    <!-- Separador novo: sair da página deitava fora o que está composto. -->
                    Pode confirmar o que ficou guardado em
                    <a :href="consultationHref" target="_blank" rel="noopener" class="underline" data-test="conflict-consult">Registos (abre noutro separador)</a>.
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="conflictOptions.includes('update')"
                        type="button"
                        class="rounded-md border border-border px-3 py-1.5 text-sm font-medium"
                        data-test="conflict-update"
                        :disabled="form.processing || !canSubmitCreate"
                        @click="resolveConflict('update')"
                    >
                        {{ (submissionErrors.submission_conflict_uncorrectable ?? '0') === '0' ? 'Corrigir o que ficou guardado' : 'Corrigir os restantes' }}
                    </button>
                    <button
                        v-if="conflictOptions.includes('new')"
                        type="button"
                        class="rounded-md border border-border px-3 py-1.5 text-sm font-medium"
                        data-test="conflict-new"
                        :disabled="form.processing || !canSubmitCreate"
                        @click="resolveConflict('new')"
                    >
                        Guardar como novo registo
                    </button>
                    <button
                        v-if="conflictOptions.includes('missing')"
                        type="button"
                        class="rounded-md border border-border px-3 py-1.5 text-sm font-medium"
                        data-test="conflict-missing"
                        :disabled="form.processing || !canSubmitCreate"
                        @click="resolveConflict('missing')"
                    >
                        {{ submissionErrors.submission_conflict_missing === '0' ? 'Manter como está' : 'Gravar só o que falta' }}
                    </button>
                    <button
                        v-if="OFFER_RECREATE_REMOVED && conflictOptions.includes('recreate')"
                        type="button"
                        class="rounded-md border border-border px-3 py-1.5 text-sm font-medium"
                        data-test="conflict-recreate"
                        :disabled="form.processing || !canSubmitCreate"
                        @click="resolveConflict('missing', true)"
                    >
                        Recriar também o que foi eliminado
                    </button>
                </div>
            </div>

            <!-- «Aperfeiçoar redação» — só na ocorrência disciplinar, e só quando o
            servidor diz que a IA está disponível (CLAUDE.md §8.2: o endpoint volta
            a perguntar tudo). Nunca escreve nada sozinho: substitui o texto do
            formulário apenas quando o professor carrega em «Usar sugestão». -->
            <div v-if="form.kind === 'incident'" class="space-y-2">
                <div v-if="ai.available">
                    <button
                        v-if="!incidentPrivacy.awaitingConfirmation.value"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-sm text-muted-foreground hover:bg-muted/40 disabled:opacity-50"
                        :disabled="!canRewriteIncidentDescription || isRewritingIncident"
                        @click="requestIncidentRewrite"
                    >
                        <Spinner v-if="isRewritingIncident" class="size-3.5" />
                        <Sparkles v-else class="size-3.5" />
                        Aperfeiçoar redação
                    </button>
                    <AiTextPrivacyNotice
                        :findings="incidentPrivacy.findings.value"
                        notice="O texto é reescrito por inteligência artificial. Os nomes dos alunos da turma que a aplicação reconhece são substituídos antes do envio e repostos na sugestão; números, datas e horas escritos com algarismos não são enviados. Antes do envio, o texto é verificado: se contiver termos de saúde ou de outra natureza sensível que a aplicação reconheça, o pedido é recusado. A verificação não reconhece todas as formulações — reveja o texto antes de pedir."
                        action-label="Aperfeiçoar mesmo assim"
                        @edit="incidentPrivacy.edit()"
                        @proceed="incidentPrivacy.proceed()"
                    />
                </div>
                <p v-else class="text-xs text-muted-foreground">
                    {{ incidentAiUnavailableText[ai.reason ?? ''] ?? '' }}
                </p>

                <p v-if="incidentRewriteErrorMessage" class="text-xs text-red-600">{{ incidentRewriteErrorMessage }}</p>

                <div v-if="incidentRewriteSuggestion" class="space-y-3 rounded-lg border border-primary/40 bg-primary/5 p-3">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="text-sm font-medium">Sugestão de redação</p>
                        <p class="text-xs text-muted-foreground">
                            {{ incidentRewriteSuggestion.provider }} · {{ incidentRewriteSuggestion.model }}
                            <span v-if="incidentRewriteSuggestion.pseudonymised"> · nomes substituídos no envio</span>
                        </p>
                    </div>

                    <p v-if="incidentRewriteSuggestion.message" class="text-sm text-muted-foreground">
                        {{ incidentRewriteSuggestion.message }}
                    </p>

                    <div v-if="incidentRewriteSuggestion.text" class="grid gap-3 sm:grid-cols-2">
                        <div class="space-y-1">
                            <p class="text-xs font-medium text-muted-foreground uppercase">Texto atual</p>
                            <p class="rounded-md border border-border bg-background p-3 text-sm leading-relaxed whitespace-pre-line">
                                {{ incidentRewriteSuggestion.current }}
                            </p>
                        </div>
                        <div class="space-y-1">
                            <p class="text-xs font-medium text-muted-foreground uppercase">Sugestão</p>
                            <p class="rounded-md border border-primary/40 bg-background p-3 text-sm leading-relaxed whitespace-pre-line">
                                {{ incidentRewriteSuggestion.text }}
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <button
                            v-if="incidentRewriteSuggestion.text"
                            type="button"
                            class="inline-flex h-8 items-center gap-1 rounded-md bg-primary px-3 text-sm font-medium text-primary-foreground hover:opacity-90"
                            :disabled="isRewritingIncident"
                            @click="acceptIncidentSuggestion(incidentRewriteSuggestion.text)"
                        >
                            <Check class="size-3.5" />
                            Usar sugestão
                        </button>
                        <button
                            type="button"
                            class="inline-flex h-8 items-center gap-1 rounded-md px-3 text-sm text-muted-foreground hover:bg-muted/40"
                            :disabled="isRewritingIncident"
                            @click="requestIncidentRewrite"
                        >
                            <RefreshCw class="size-3.5" />
                            Voltar a tentar
                        </button>
                        <button
                            type="button"
                            class="inline-flex h-8 items-center gap-1 rounded-md px-3 text-sm text-muted-foreground hover:bg-muted/40"
                            @click="dismissIncidentSuggestion"
                        >
                            <X class="size-3.5" />
                            Manter atual
                        </button>
                    </div>

                    <p class="text-xs text-muted-foreground">
                        Nada foi alterado. A sugestão só é aplicada se carregar em «Usar sugestão».
                    </p>
                </div>
            </div>

            <!-- Cada modo com o seu par: sair sem gravar à esquerda, confirmar
            à direita. O verbo é o mesmo nos dois — «Guardar» —, porque o gesto
            é o mesmo; o que muda é o que se guarda. -->
            <div v-if="!isHomeworkGrid" class="flex flex-wrap items-center justify-end gap-2">
                <!-- O modo repetido: o tipo escolhido fica à vista junto do botão, para
                nunca se guardar um «Atraso» a pensar que era outra coisa. -->
                <p v-if="!editingUlid" class="basis-full text-sm sm:mr-auto sm:basis-auto" aria-live="polite" data-test="recording-kind">
                    A registar: <strong class="rounded-full bg-primary/10 px-2.5 py-1 font-semibold text-primary">{{ selectedKindLabel }}</strong>
                </p>
                <button
                    v-if="editingUlid"
                    type="button"
                    class="min-h-11 rounded-md px-3 py-2 text-sm text-muted-foreground hover:underline"
                    @click="cancelEdit"
                >
                    Cancelar
                </button>
                <button
                    v-else
                    type="button"
                    class="min-h-11 rounded-md px-3 py-2 text-sm text-muted-foreground hover:underline disabled:opacity-50 disabled:hover:no-underline"
                    :disabled="!createFormHasContent"
                    @click="clearCreateForm"
                >
                    Limpar
                </button>
                <button
                    type="submit"
                    class="min-h-11 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50"
                    :disabled="form.processing || (editingUlid ? !equipmentComplete : !canSubmitCreate)"
                >
                    {{ editingUlid ? 'Guardar alterações' : 'Guardar registo' }}
                </button>
            </div>
            <p v-if="savedIndividualUlid && !editingUlid" class="flex flex-wrap items-center justify-end gap-x-2 text-sm text-muted-foreground" data-test="saved-communication">
                Registo guardado.
                <button
                    type="button"
                    class="inline-flex min-h-11 items-center font-medium text-primary hover:underline"
                    @click="openCommunication(savedIndividualUlid, null, $event)"
                >
                    Preparar comunicação
                </button>
            </p>
            </fieldset>
        </form>

        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-semibold">Registos mais recentes</h2>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <NamesVisibilityToggle v-if="hasNamedRecords" v-model="namesRevealed" />
                <Link :href="consultationHref" class="inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline">
                    Consultar todos os registos desta turma
                </Link>
            </div>
        </div>

        <EmptyState v-if="!hasRecords" title="Ainda não há registos nesta turma." />

        <ul v-else class="space-y-2">
            <li v-for="record in records" :id="`record-${record.ulid}`" :key="record.ulid" tabindex="-1" class="flex scroll-mt-4 items-start gap-3 rounded-lg border border-border p-3 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-accent px-2 py-0.5 text-xs text-accent-foreground">{{ record.kind_label }}</span>
                        <span v-if="record.detail_label" class="text-xs text-muted-foreground">— {{ record.detail_label }}</span>
                        <span v-if="record.disciplinary_severity_label" class="rounded-full bg-destructive/10 px-2 py-0.5 text-xs text-destructive">{{ record.disciplinary_severity_label }}</span>
                        <span class="text-sm font-medium" data-test="record-subject">{{ recordSubject(record) }}</span>
                        <span class="ml-auto text-xs text-muted-foreground tabular-nums">{{ when(record.occurred_at) }}</span>
                    </div>
                    <p v-if="record.materials && record.materials.length > 0" class="mt-1 text-sm" data-test="record-materials">
                        <span class="sr-only">{{ record.kind === 'equipment_unavailable' ? 'Equipamento: ' : 'Materiais: ' }}</span>{{ record.materials.map((material) => material.label).join(', ') }}<template v-if="record.unavailability_reason_label"> · <span class="text-muted-foreground">{{ record.unavailability_reason_label }}</span></template>
                    </p>
                    <p v-else-if="record.unavailability_reason_label" class="mt-1 text-sm text-muted-foreground" data-test="record-materials">{{ record.unavailability_reason_label }}</p>
                    <p v-if="record.description" class="mt-1 text-sm text-muted-foreground">{{ record.description }}</p>
                    <!-- Advertência (G2) ↔ factos: o facto diz que motivou uma; a advertência diz por quê. -->
                    <p v-if="warningOf(record)" class="mt-1 flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground" data-test="record-linked-warning">
                        <button
                            v-if="isListed(warningOf(record)!)"
                            type="button"
                            class="inline-flex min-h-11 items-center underline-offset-2 hover:underline"
                            @click="showRecord(warningOf(record)!)"
                        >
                            Associado a uma advertência
                        </button>
                        <span v-else class="inline-flex min-h-11 items-center">Associado a uma advertência</span>
                        <button
                            v-if="canWriteRecords"
                            type="button"
                            class="inline-flex min-h-11 items-center px-1 font-medium text-primary hover:underline"
                            aria-label="Retirar este registo da advertência"
                            data-test="record-unlink"
                            @click="unlinkWarningFact(warningOf(record)!, record.ulid)"
                        >
                            Retirar
                        </button>
                    </p>
                    <div v-if="record.consequence?.role === 'warning'" class="mt-1 text-xs text-muted-foreground" data-test="record-warning-facts">
                        <template v-if="warningFactsOf(record).length > 0">
                            <p class="text-sm" data-test="record-motivated-by"><span class="font-medium text-foreground">Motivada por:</span> {{ motivatedBy(record) }}</p>
                            <ul class="mt-0.5">
                                <li v-for="fact in warningFactsOf(record)" :key="fact.ulid" class="flex flex-wrap items-center gap-x-2">
                                    <button
                                        v-if="isListed(fact.ulid)"
                                        type="button"
                                        class="inline-flex min-h-11 items-center underline-offset-2 hover:underline"
                                        @click="showRecord(fact.ulid)"
                                    >
                                        {{ fact.kind_label }} · {{ shortDate(fact.occurred_at) }}
                                    </button>
                                    <span v-else class="inline-flex min-h-11 items-center">{{ fact.kind_label }} · {{ shortDate(fact.occurred_at) }}</span>
                                    <button
                                        v-if="canWriteRecords"
                                        type="button"
                                        class="inline-flex min-h-11 items-center px-1 font-medium text-primary hover:underline"
                                        :aria-label="`Retirar da advertência o registo ${fact.kind_label} de ${shortDate(fact.occurred_at)}`"
                                        :data-unlink="fact.ulid"
                                        @click="unlinkWarningFact(record.ulid, fact.ulid)"
                                    >
                                        Retirar
                                    </button>
                                </li>
                            </ul>
                        </template>
                        <p v-else class="text-sm" data-test="record-warning-standalone">Advertência sem registos associados</p>
                        <button
                            v-if="canWriteRecords && phaseOne && record.enrollment_id !== null"
                            type="button"
                            class="inline-flex min-h-11 items-center text-xs font-medium text-primary hover:underline"
                            :aria-label="`Associar a advertência de ${recordSubjectInSentence(record)} a registos anteriores`"
                            data-test="record-link-facts"
                            @click="openWarningLinking(record, $event)"
                        >
                            Associar a registos anteriores
                        </button>
                    </div>
                    <button
                        v-if="record.enrollment_id !== null"
                        type="button"
                        class="inline-flex min-h-11 items-center text-xs font-medium text-primary hover:underline"
                        :aria-label="`Preparar comunicação sobre o registo de ${recordSubjectInSentence(record)}`"
                        @click="openCommunication(record.ulid, record.student, $event)"
                    >
                        Preparar comunicação
                    </button>
                </div>
                <div v-if="canWriteRecords" class="flex shrink-0 items-center gap-1">
                    <button
                        v-if="record.can_undo"
                        type="button"
                        class="inline-flex min-h-11 items-center rounded-md px-2 text-xs font-medium text-primary hover:bg-muted/40"
                        data-test="record-undo"
                        :disabled="isPending(`record:${record.ulid}`)" @click="undo(record)"
                    >
                        Desfazer
                    </button>
                    <button
                        type="button"
                        class="flex min-h-11 min-w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-muted/40"
                        :aria-label="`Editar registo de ${recordSubjectInSentence(record)}`"
                        :disabled="form.processing"
                        @click="edit(record)"
                    >
                        <Pencil class="size-4" />
                    </button>
                    <button
                        type="button"
                        class="flex min-h-11 min-w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-muted/40 hover:text-red-600"
                        :aria-label="`Remover registo de ${recordSubjectInSentence(record)}`"
                        :disabled="isPending(`record:${record.ulid}`)" @click="remove(record)"
                    >
                        <Trash2 class="size-4" />
                    </button>
                </div>
            </li>
        </ul>

        <RecordCommunicationDialog
            v-if="communication"
            :key="communication.ulid"
            :record-ulid="communication.ulid"
            :student-name="namesRevealed ? communication.student : null"
            :return-focus="communication.trigger"
            @close="communication = null"
        />

        <WarningFactsDialog
            v-if="warningLinking"
            :key="warningLinking.ulid"
            :warning-ulid="warningLinking.ulid"
            :student-name="namesRevealed ? warningLinking.student : null"
            :return-focus="warningLinking.trigger"
            @close="warningLinking = null"
        />
    </div>
</template>
