<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowUpDown,
    Check,
    Copy,
    Eye,
    FileDown,
    Lock,
    Pencil,
    Printer,
    RefreshCw,
    RotateCcw,
    Save,
    Trash2,
    X,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import AiTextPrivacyNotice from '@/components/ai/AiTextPrivacyNotice.vue';
import PrintableDocument from '@/components/documents/PrintableDocument.vue';
import Heading from '@/components/Heading.vue';
import type { ChosenDifficulty } from '@/components/reports/DifficultyPicker.vue';
import DifficultyPicker from '@/components/reports/DifficultyPicker.vue';
import ReportLetterhead from '@/components/reports/ReportLetterhead.vue';
import ReportSectionData from '@/components/reports/ReportSectionData.vue';
import type { RewriteSuggestion } from '@/components/reports/RewritePreview.vue';
import RewritePreview from '@/components/reports/RewritePreview.vue';
import type { OrderableSection } from '@/components/reports/SectionOrderList.vue';
import SectionOrderList from '@/components/reports/SectionOrderList.vue';
import type { WritingModeOption } from '@/components/reports/SectionRewrite.vue';
import SectionRewrite from '@/components/reports/SectionRewrite.vue';
import SaveState from '@/components/SaveState.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isPending, queueWrite } from '@/composables/teacherWrites';
import { useAiTextPrivacyGuard } from '@/composables/useAiTextPrivacyGuard';
import { useTeacherWork } from '@/composables/useTeacherWork';
import { requestLeaving, useUnsavedForm } from '@/composables/useUnsavedForms';
import { writingAssistantUnavailableSentence } from '@/lib/writingAssistant';

type Option = { value: string; label: string };

type ReportPayload = {
    ulid: string;
    title: string;
    type: string;
    type_label: string;
    status: string;
    status_label: string;
    tone: string;
    scope_label: string;
    scope_kind: string;
    subject_label: string;
    teacher_input: Record<string, unknown>;
    name_students: boolean;
    author: string | null;
    updated_at: string;
    finalized_at: string | null;
    finalized_by: string | null;
    based_on: { ulid: string; title: string } | null;
    // E15-6: a síntese de passagem de testemunho — editor sem caracterização, sem
    // modelos e sem IA, com a nota de quem passa a turma.
    is_handover?: boolean;
    handover_note_max?: number;
};

// A section body, already cut into the blocks a document is made of.
//
// TYPED ON THE SERVER, NEVER PARSED HERE (§10). `Phrase::ITEM_MARKER` is a
// convention between the composers and `ReportDocumentBuilder`, and the screen
// has no business knowing it exists: it receives the same blocks the .docx and
// the PDF are built from and renders them.
type DocumentBlock =
    | { kind: 'paragraph'; text: string }
    | { kind: 'list'; lead: string | null; items: string[] };

type SectionPayload = {
    ulid: string;
    key: string;
    heading: string;
    position: number;
    included: boolean;
    body: string | null;
    blocks: DocumentBlock[];
    edited: boolean;
    can_restore: boolean;
    has_content: boolean;
    sources: string[];
    data: Record<string, unknown> | null;
    can_rewrite?: boolean;
    may_name_students?: boolean;
};

type Identity = {
    name: string;
    header_lines: string[];
    footer_note: string | null;
    logo_url: string | null;
    is_configured: boolean;
};

// What the document is called and the line under it, composed by
// ReportDocumentBuilder so the preview, the .docx and the PDF cannot disagree
// about it (§47).
type Heading = { title: string; subtitle: string };

// §50: whether this document carries the school's logo, and whether there is
// one to carry. `available` is about the school's configuration, not about this
// report — it is what lets the screen explain an empty choice instead of
// offering a checkbox that could not do anything.
type LogoChoice = { shown: boolean; available: boolean };

type Characterisation = {
    available: boolean;
    // Which questions this report type would actually print an answer to.
    asks_behaviour?: boolean;
    asks_difficulties?: boolean;
    asks_attention?: boolean;
    asks_planning: boolean;
    behaviour?: Option[];
    attitude?: Option[];
    indicators?: Option[];
    standings?: Option[];
    planning: Option[];
};

type LibraryEntry = { code: string | null; label: string; objective: string | null };

type Library = {
    difficulties: LibraryEntry[];
    strategies: Record<string, LibraryEntry[]>;
    domains: string[];
};

type EnrollmentRow = { id: number; class_number: number | null; name: string };

type Comparison = {
    base: { ulid: string; title: string; scope_label: string; status: string };
    rows: { label: string; from: string; to: string }[];
    caveat: string;
};

type MomentState = {
    kind: 'missing' | 'annulled' | 'superseded' | 'unusable';
    finalized: boolean;
    message: string;
    reason: string | null;
    date: string | null;
    blocks_finalizing: boolean;
    can_update: boolean;
    can_derive: boolean;
    current_version?: number;
    current_moment_ulid?: string;
};

const props = defineProps<{
    report: ReportPayload;
    sections: SectionPayload[];
    identity: Identity;
    heading: Heading;
    /** De que dia são os dados (ReportNotices), como no PDF e no Word. */
    notices?: string[];
    /** M5: o que mudou no momento em que o relatório se apoia. Só no ecrã, nunca no documento. */
    momentState?: MomentState | null;
    // §14: «Docente responsável», from ReportDocumentBuilder::SIGNATURE_CAPTION.
    // A role, never a gender, and never retyped on this side.
    signatureCaption: string;
    logo: LogoChoice;
    characterisation: Characterisation;
    library: Library | null;
    enrollments: EnrollmentRow[];
    comparison: Comparison | null;
    can: { update: boolean; finalize: boolean; delete: boolean; export: boolean; derive: boolean };
    canSaveTemplate: { personal: boolean; institutional: boolean };
    ai: { available: boolean; reason: string | null; modes: WritingModeOption[] };
    rewrite?: RewriteSuggestion | null;
    rewriteError?: { section: string; message: string } | null;
}>();

/**
 * O aviso do texto que pode seguir para a IA (Política, «Inteligência artificial», B):
 * pede que não se introduzam nomes, contactos nem outros dados pessoais dos alunos.
 */
const REWRITE_PRIVACY_NOTICE =
    'Este texto pode ser aperfeiçoado com inteligência artificial: não introduza nomes, contactos nem outros dados pessoais dos alunos. Os nomes da turma que a aplicação conhece são substituídos antes do envio.';

// A finalized report opens on the document, because that is all it is now.
const mode = ref<'edit' | 'preview'>(props.report.status === 'draft' ? 'edit' : 'preview');

// The closing sentence of a finished document, assembled as one string:
// built out of conditional fragments it acquires a space before the full stop.
const closing = computed(() => {
    const parts = [props.report.is_handover ? 'Síntese de passagem de testemunho finalizada' : 'Relatório finalizado'];

    if (props.report.finalized_by) {
        parts.push(`por ${props.report.finalized_by}`);
    }

    if (props.report.finalized_at) {
        parts.push(`em ${formatDate(props.report.finalized_at)}`);
    }

    return `${parts.join(' ')}.`;
});

const editing = ref<string | null>(null);
const draftBody = ref('');

const printable = computed(() => props.sections.filter((section) => section.included && section.has_content));

// A frase de indisponibilidade do apoio à redação, quando alguma secção o poderia usar.
const rewriteUnavailableSentence = computed(() =>
    props.report.is_handover || props.ai.available || !props.sections.some((section) => section.can_rewrite === true)
        ? ''
        : writingAssistantUnavailableSentence(props.ai.reason),
);

const isDraft = computed(() => props.report.status === 'draft');

const dateTimeFormatter = new Intl.DateTimeFormat('pt-PT', {
    day: '2-digit',
    month: 'long',
    year: 'numeric',
});

function formatDate(value: string): string {
    return dateTimeFormatter.format(new Date(value));
}

// ------------------------------------------------------------------ envelope

const titleForm = useForm({ title: props.report.title });

// SAVED ON THE TOGGLE, not behind a «Guardar». It is one boolean whose whole
// effect is visible in the preview beside it, so asking for a second click to
// confirm it would be asking twice for the same decision.
const logoForm = useForm({ show_logo: props.logo.shown });

// Passa pela fila da página; a caixa marcada não é trabalho a perder.
useUnsavedForm(logoForm, { label: 'Logótipo do relatório', isDirty: () => false, pageWritesPass: true });
useUnsavedForm(titleForm, { label: 'Título do relatório', pageWritesPass: true });

function saveLogoChoice() {
    logoForm.put(`/reports/${props.report.ulid}`, { preserveScroll: true, preserveState: true });
}

function saveTitle() {
    titleForm.put(`/reports/${props.report.ulid}`, { preserveScroll: true });
}

// ---------------------------------------------------------- characterisation

type IndicatorChoice = { indicator: string; standing: string };

type FlaggedStudent = { enrollment_id: number; note: string | null };

const input = props.report.teacher_input as {
    behaviour?: string;
    attitude?: string;
    indicators?: IndicatorChoice[];
    observation?: string;
    difficulties?: ChosenDifficulty[];
    students_requiring_attention?: FlaggedStudent[];
    planning?: {
        compliance?: string;
        pending_content?: string[];
        postponed_content?: string[];
        reason?: string;
        recovery_plan?: string;
        note?: string;
    };
    final_note?: string;
};

const characterisationForm = useForm({
    name_students: props.report.name_students,
    teacher_input: {
        behaviour: input.behaviour ?? '',
        attitude: input.attitude ?? '',
        indicators: (input.indicators ?? []) as IndicatorChoice[],
        observation: input.observation ?? '',
        difficulties: (input.difficulties ?? []) as ChosenDifficulty[],
        students_requiring_attention: (input.students_requiring_attention ?? []) as FlaggedStudent[],
        planning: {
            compliance: input.planning?.compliance ?? '',
            pending_content: (input.planning?.pending_content ?? []).join('\n'),
            postponed_content: (input.planning?.postponed_content ?? []).join('\n'),
            reason: input.planning?.reason ?? '',
            recovery_plan: input.planning?.recovery_plan ?? '',
            note: input.planning?.note ?? '',
        },
        final_note: input.final_note ?? '',
    },
});

useUnsavedForm(characterisationForm, { label: 'Caracterização do relatório', submit: () => saveCharacterisation(), pageWritesPass: true });

function standingOf(indicator: string): string | null {
    return characterisationForm.teacher_input.indicators.find((row) => row.indicator === indicator)?.standing ?? null;
}

function setStanding(indicator: string, standing: string) {
    const rows = characterisationForm.teacher_input.indicators;
    const index = rows.findIndex((row) => row.indicator === indicator);

    if (standing === '') {
        if (index !== -1) {
            rows.splice(index, 1);
        }

        return;
    }

    if (index === -1) {
        rows.push({ indicator, standing });
    } else {
        rows[index].standing = standing;
    }
}

function isFlagged(enrollmentId: number): boolean {
    return characterisationForm.teacher_input.students_requiring_attention.some(
        (row) => row.enrollment_id === enrollmentId,
    );
}

function toggleFlagged(enrollmentId: number) {
    const rows = characterisationForm.teacher_input.students_requiring_attention;
    const index = rows.findIndex((row) => row.enrollment_id === enrollmentId);

    if (index === -1) {
        rows.push({ enrollment_id: enrollmentId, note: null });
    } else {
        rows.splice(index, 1);
    }
}

function setFlaggedNote(enrollmentId: number, note: string) {
    const row = characterisationForm.teacher_input.students_requiring_attention.find(
        (candidate) => candidate.enrollment_id === enrollmentId,
    );

    if (row) {
        row.note = note.trim() === '' ? null : note;
    }
}

function saveCharacterisation() {
    characterisationForm
        .transform((data) => ({
            name_students: data.name_students,
            teacher_input: {
                ...data.teacher_input,
                // Empty means "unanswered", and unanswered must reach the server
                // as absent — never as a value that would print a sentence.
                behaviour: data.teacher_input.behaviour || null,
                attitude: data.teacher_input.attitude || null,
                observation: data.teacher_input.observation || null,
                final_note: data.teacher_input.final_note || null,
                planning: {
                    ...data.teacher_input.planning,
                    compliance: data.teacher_input.planning.compliance || null,
                    pending_content: splitLines(data.teacher_input.planning.pending_content),
                    postponed_content: splitLines(data.teacher_input.planning.postponed_content),
                    reason: data.teacher_input.planning.reason || null,
                    recovery_plan: data.teacher_input.planning.recovery_plan || null,
                    note: data.teacher_input.planning.note || null,
                },
            },
        }))
        .put(`/reports/${props.report.ulid}`, { preserveScroll: true });
}

// ------------------------------------------------- passagem de testemunho (E15-6)

// O único contributo do autor numa passagem de testemunho: a nota, e a decisão de
// identificar alunos. Guardar regenera as secções que ainda têm o texto automático.
const handoverForm = useForm({
    name_students: props.report.name_students,
    teacher_input: {
        handover_note: typeof props.report.teacher_input.handover_note === 'string' ? props.report.teacher_input.handover_note : '',
    },
});

useUnsavedForm(handoverForm, { label: 'Nota de quem passa a turma', submit: () => saveHandover(), pageWritesPass: true });

function saveHandover() {
    handoverForm
        .transform((data) => ({
            name_students: data.name_students,
            teacher_input: { handover_note: data.teacher_input.handover_note.trim() === '' ? null : data.teacher_input.handover_note },
        }))
        .put(`/reports/${props.report.ulid}`, { preserveScroll: true });
}

function splitLines(value: string): string[] {
    return value
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

const planningNeedsDetail = computed(() =>
    ['partially_complied', 'not_complied'].includes(characterisationForm.teacher_input.planning.compliance),
);

// ------------------------------------------------------------------ sections

// A secção aberta no editor, ou nenhuma. NUNCA SE PROCURA COM `editing` A NULL: as
// secções de um relatório finalizado vêm do documento fixado, sem ulid (null), e
// `null === null` fazia de todas elas «a secção em edição» — sair da página ou
// descarregar o PDF pedia para guardar texto que ninguém escreveu.
function sectionInEditor(): SectionPayload | undefined {
    const ulid = editing.value;

    return ulid === null ? undefined : props.sections.find((section) => section.ulid === ulid);
}

// O texto de uma secção em edição é trabalho do professor: sair, ou abrir outra secção,
// pergunta antes de o deitar fora.
const sectionWork = useTeacherWork({
    label: 'Texto de uma secção do relatório',
    isDirty: () => {
        const current = sectionInEditor();

        return current !== undefined && draftBody.value !== (current.body ?? '');
    },
    discard: () => cancelEditing(),
    save: () => {
        const current = sectionInEditor();

        return current === undefined ? Promise.resolve(true) : saveSection(current);
    },
});

function startEditing(section: SectionPayload) {
    sectionWork.request(() => {
        editing.value = section.ulid;
        draftBody.value = section.body ?? '';
    });
}

function cancelEditing() {
    editing.value = null;
    draftBody.value = '';
}

function saveSection(section: SectionPayload): Promise<boolean> {
    const sent = draftBody.value;

    return sectionWork.write((track) =>
        router.put(
            `/reports/${props.report.ulid}/seccoes/${section.ulid}`,
            { body: sent },
            track({
                preserveScroll: true,
                onSuccess: () => {
                    // O que se escreveu depois de enviar fica no editor, por guardar.
                    if (editing.value === section.ulid && draftBody.value === sent) {
                        cancelEditing();
                    }
                },
            }),
        ),
        `section:${section.ulid}`,
    );
}

function toggleIncluded(section: SectionPayload) {
    void queueWrite((track) =>
        router.put(
            `/reports/${props.report.ulid}/seccoes/${section.ulid}`,
            { included: !section.included },
            track({ preserveScroll: true }),
        ),
        { key: `section:${section.ulid}` },
    );
}

function regenerateSection(section: SectionPayload) {
    void queueWrite((track) => router.post(`/reports/${props.report.ulid}/seccoes/${section.ulid}/gerar`, {}, track({ preserveScroll: true })), { key: `section:${section.ulid}` });
}

function restoreSection(section: SectionPayload) {
    void queueWrite((track) => router.post(`/reports/${props.report.ulid}/seccoes/${section.ulid}/restaurar`, {}, track({ preserveScroll: true })), { key: `section:${section.ulid}` });
}

function regenerateAll() {
    void queueWrite((track) => router.post(`/reports/${props.report.ulid}/gerar`, {}, track({ preserveScroll: true })), { key: 'report' });
}

// ------------------------------------------------------- aperfeiçoar redação

// The suggestion is a transient answer to one click. It arrives flashed in the
// props, lives here until the teacher decides, and is gone the moment anything
// else happens — because nothing about it was ever written (§19, §51).
const suggestion = ref<RewriteSuggestion | null>(props.rewrite ?? null);
const rewriteError = ref<{ section: string; message: string } | null>(props.rewriteError ?? null);
const rewritingSection = ref<string | null>(null);
const lastMode = ref<string | null>(null);

watch(
    () => props.rewrite,
    (value) => {
        suggestion.value = value ?? null;
    },
);

watch(
    () => props.rewriteError,
    (value) => {
        rewriteError.value = value ?? null;
    },
);

/**
 * THE PRIVACY GUARD HERE HAS A DIFFERENT JOB FROM THE OTHER TWO.
 *
 * On the Centro de Ajuda and on Evolução, the rule is «não escreva nomes». In a
 * report it is the opposite: a report about a student is ABOUT a named student,
 * the name belongs in the prose, and `PseudonymMap` already replaces every name
 * this application knows before the section leaves. So no name is passed to the
 * guard and none is flagged — flagging one would be telling a teacher off for
 * writing the report correctly.
 *
 * WHAT IS WORTH FLAGGING is a contact, an address, a postal code or an internal
 * identifier that found its way into a paragraph. None of those belongs in a
 * report section for its own sake.
 *
 * ONE GUARD, ONE SECTION AT A TIME. `privacySection` records which section is
 * being asked about, so the confirmation appears beside the paragraph it is
 * about rather than on all of them at once.
 */
const rewritePrivacy = useAiTextPrivacyGuard();
const privacySection = ref<string | null>(null);

function requestRewrite(section: SectionPayload, mode: string) {
    const submit = () => {
        privacySection.value = null;
        sendRewrite(section, mode);
    };

    if (rewritePrivacy.run(section.body ?? '', submit)) {
        return;
    }

    privacySection.value = section.ulid;
}

function dismissRewritePrivacy(): void {
    privacySection.value = null;
    rewritePrivacy.edit();
}

function sendRewrite(section: SectionPayload, mode: string) {
    lastMode.value = mode;
    rewritingSection.value = section.ulid;
    suggestion.value = null;
    rewriteError.value = null;

    router.post(
        `/reports/${props.report.ulid}/seccoes/${section.ulid}/aperfeicoar`,
        { mode },
        {
            preserveScroll: true,
            onFinish: () => {
                rewritingSection.value = null;
            },
        },
    );
}

function retryRewrite(section: SectionPayload) {
    // Straight to the request: this is «tentar novamente» after a failure the
    // teacher already saw, on text they have already been asked about.
    sendRewrite(section, lastMode.value ?? props.ai.modes[0]?.value ?? 'same_tone');
}

// The one place that writes a body is the section editor, which is where this
// goes too. `assisted` changes nothing about what is stored — only what the
// audit trail records (§20, §21).
function acceptSuggestion(section: SectionPayload, text: string) {
    rewritingSection.value = section.ulid;

    void queueWrite((track) =>
        router.put(
            `/reports/${props.report.ulid}/seccoes/${section.ulid}`,
            { body: text, assisted: true },
            track({
                preserveScroll: true,
                onSuccess: () => {
                    suggestion.value = null;
                },
                onFinish: () => {
                    rewritingSection.value = null;
                },
            }),
        ),
    );
}

function suggestionFor(section: SectionPayload): RewriteSuggestion | null {
    return suggestion.value?.section === section.ulid ? suggestion.value : null;
}

function errorFor(section: SectionPayload): string | null {
    return rewriteError.value?.section === section.ulid ? rewriteError.value.message : null;
}

// ----------------------------------------------------------------- reordering

const reordering = ref(false);
const savingOrder = ref(false);

// A working copy. Nothing is written until the teacher saves, so abandoning the
// panel leaves the report exactly as it was (§50, §51 — no autosave).
const draftOrder = ref<OrderableSection[]>([]);

function openReorder() {
    draftOrder.value = props.sections.map((section) => ({
        key: section.key,
        heading: section.heading,
        included: section.included,
    }));
    reordering.value = true;
}

const orderIsDirty = computed(() => {
    if (!reordering.value) {
        return false;
    }

    return draftOrder.value.some((section, index) => section.key !== props.sections[index]?.key);
});

function saveOrder() {
    savingOrder.value = true;

    void queueWrite((track) =>
        router.put(
            `/reports/${props.report.ulid}/seccoes/ordem`,
            // The server matches by ulid; the working copy carries keys, so they
            // are mapped back here rather than shipped as indices (§8).
            {
                order: draftOrder.value
                    .map((section) => props.sections.find((row) => row.key === section.key)?.ulid)
                    .filter((ulid): ulid is string => typeof ulid === 'string'),
            },
            track({
                preserveScroll: true,
                onSuccess: () => {
                    reordering.value = false;
                },
                onFinish: () => {
                    savingOrder.value = false;
                },
            }),
        ),
    );
}

function cancelReorder() {
    reordering.value = false;
    draftOrder.value = [];
}

// ------------------------------------------------------- save as template

const savingTemplate = ref(false);

const templateForm = useForm({
    kind: props.canSaveTemplate.institutional ? 'institutional' : 'personal',
    name: `${props.report.type_label} — ${props.report.subject_label}`,
    description: '',
    is_default: false,
});

useUnsavedForm(templateForm, { label: 'Novo modelo', isDirty: () => savingTemplate.value && templateForm.isDirty, pageWritesPass: true });

function saveAsTemplate() {
    templateForm.post(`/reports/${props.report.ulid}/guardar-modelo`, {
        onSuccess: () => {
            savingTemplate.value = false;
        },
    });
}

const confirmingDelete = ref(false);
const deletingReport = ref(false);

function destroyReport() {
    deletingReport.value = true;
    router.delete(`/reports/${props.report.ulid}`, {
        onFinish: () => {
            deletingReport.value = false;
        },
    });
}

// ------------------------------------------------------------- finalization

const confirmingFinalize = ref(false);

// Finalizar e derivar tiram os editores do ecrã: qualquer coisa por guardar (título, caracterização,
// nota de passagem, texto de uma secção) pergunta antes.
function finalize() {
    requestLeaving(() =>
        router.post(`/reports/${props.report.ulid}/finalizar`, {}, {
            preserveScroll: true,
            onFinish: () => {
                confirmingFinalize.value = false;
            },
        }),
    );
}

function derive() {
    requestLeaving(() => router.post(`/reports/${props.report.ulid}/derivar`, {}));
}

// M5: «Atualizar para a versão em vigor» troca a versão do momento e mantém o texto escrito.
function updateMoment() {
    void queueWrite((track) => router.post(`/reports/${props.report.ulid}/momento`, {}, track({ preserveScroll: true })), { key: 'moment' });
}

// M5: um relatório novo sobre a versão em vigor, pela derivação que já existe.
function deriveOnCurrentMoment() {
    requestLeaving(() => router.post(`/reports/${props.report.ulid}/derivar`, { moment: props.momentState?.current_moment_ulid ?? null }));
}

/**
 * IMPRIMIR A PRÉ-VISUALIZAÇÃO, e não uma composição só para o papel (§45).
 *
 * O que sai é o documento que o professor tem à frente — o mesmo timbre, o
 * mesmo título, as mesmas secções, o mesmo fecho e a mesma assinatura que o PDF
 * e o Word levam. Uma segunda vista escrita só para a impressora seria uma
 * TERCEIRA composição a manter em dia com as outras duas, e a primeira a
 * divergir na primeira correção feita só de um lado.
 *
 * Passa para a pré-visualização antes de imprimir: num rascunho o ecrã pode
 * estar em modo de edição, e imprimir campos de formulário não é imprimir um
 * relatório.
 */
function print(): void {
    mode.value = 'preview';

    // Depois de o Vue ter desenhado a pré-visualização — sem isto, um rascunho
    // em edição chegaria à impressora com o formulário ainda no ecrã.
    void nextTick(() => window.print());
}
</script>

<template>
    <Head :title="report.title" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <Link href="/reports" class="text-sm text-muted-foreground hover:underline">← Relatórios</Link>

        <div class="flex flex-wrap items-start justify-between gap-4">
            <!-- One hierarchy on the page too: the same title and the same
                 metadata line the document itself carries, rather than a third
                 phrasing that says «Relatório de turma» twice (§47). -->
            <div class="min-w-0">
                <Heading :title="heading.title" :description="heading.subtitle" />
                <p v-for="notice in notices ?? []" :key="notice" class="text-xs text-muted-foreground" data-testid="report-notice">{{ notice }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="rounded-full px-2.5 py-1 text-xs font-medium"
                    :class="
                        isDraft
                            ? 'bg-amber-500/10 text-amber-700 dark:text-amber-400'
                            : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                    "
                >
                    {{ report.status_label }}
                </span>

                <!-- Plain links, not Inertia visits: a binary response cannot
                     come back through one. -->
                <div v-if="can.export" class="flex items-center gap-1">
                    <!-- IMPRIMIR SAI DESTE ECRÃ, e não de uma página paralela.
                         O que se imprime é a pré-visualização — o documento que
                         o professor tem à frente —, e uma segunda vista só para
                         o papel seria uma terceira composição a manter em dia
                         com a do PDF e a do Word (§45). -->
                    <Button variant="outline" size="sm" @click="print">
                        <Printer class="size-3.5" />
                        Imprimir
                    </Button>
                    <Button variant="outline" size="sm" as-child>
                        <a :href="`/reports/${report.ulid}/pdf`">
                            <FileDown class="size-3.5" />
                            PDF
                        </a>
                    </Button>
                    <Button variant="outline" size="sm" as-child>
                        <a :href="`/reports/${report.ulid}/word`">
                            <FileDown class="size-3.5" />
                            Word
                        </a>
                    </Button>
                </div>

                <div class="flex overflow-hidden rounded-md border border-border">
                    <button
                        v-if="isDraft"
                        type="button"
                        class="flex items-center gap-1.5 px-3 py-1.5 text-xs"
                        :class="mode === 'edit' ? 'bg-muted font-medium' : ''"
                        @click="mode = 'edit'"
                    >
                        <Pencil class="size-3.5" />
                        Editar
                    </button>
                    <button
                        type="button"
                        class="flex items-center gap-1.5 px-3 py-1.5 text-xs"
                        :class="mode === 'preview' ? 'bg-muted font-medium' : ''"
                        @click="mode = 'preview'"
                    >
                        <Eye class="size-3.5" />
                        Pré-visualizar
                    </button>
                </div>
            </div>
        </div>

        <!-- A finalized report is a document, and says so before anything else
             on the page suggests it can still be worked on (§37). -->
        <div
            v-if="!isDraft"
            class="rounded-lg border border-emerald-500/30 bg-emerald-500/5 p-4 text-sm"
        >
            <p class="font-medium">Relatório finalizado</p>
            <p class="mt-1 text-muted-foreground">
                O conteúdo está fixado — o texto, os números e a identidade da escola são os que existiam quando
                foi finalizado, a
                {{ report.finalized_at ? formatDate(report.finalized_at) : '—' }}
                <template v-if="report.finalized_by"> por {{ report.finalized_by }}</template>.
                Alterações posteriores aos dados não o reescrevem.
            </p>
            <Button v-if="can.derive" variant="outline" size="sm" class="mt-3" @click="derive">
                <Copy class="size-3.5" />
                Criar novo a partir deste
            </Button>
        </div>

        <!-- M5: o momento em que o relatório se apoia mudou. Só informa e oferece a ação; nada se
             reemite, e o documento guardado não leva esta nota. -->
        <div
            v-if="momentState"
            class="rounded-lg border border-amber-500/40 bg-amber-500/5 p-4 text-sm"
            role="status"
            data-testid="report-moment-state"
        >
            <p>{{ momentState.message }}</p>
            <p v-if="momentState.reason" class="mt-1 text-muted-foreground">Motivo: {{ momentState.reason }}</p>
            <Button v-if="momentState.can_update && can.update" size="sm" variant="outline" class="mt-3" data-testid="report-moment-update" :disabled="isPending('moment')" @click="updateMoment">
                Atualizar para a versão em vigor
            </Button>
            <Button v-if="momentState.can_derive && can.derive" size="sm" variant="outline" class="mt-3" data-testid="report-moment-derive" @click="deriveOnCurrentMoment">
                Criar relatório sobre a versão em vigor
            </Button>
        </div>

        <!-- §35: what moved since the report this one started from. -->
        <section v-if="comparison" class="space-y-3 rounded-lg border border-border p-4">
            <div>
                <h2 class="font-medium">Desde «{{ comparison.base.title }}»</h2>
                <p class="mt-1 text-xs text-muted-foreground">{{ comparison.base.scope_label }}</p>
            </div>

            <ul class="divide-y divide-border overflow-hidden rounded-md border border-border">
                <li
                    v-for="row in comparison.rows"
                    :key="row.label"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                >
                    <span>{{ row.label }}</span>
                    <span class="tabular-nums">
                        <span class="text-muted-foreground">{{ row.from }}</span>
                        <span class="mx-2 text-muted-foreground">→</span>
                        <span class="font-medium">{{ row.to }}</span>
                    </span>
                </li>
            </ul>

            <p class="text-xs text-muted-foreground">{{ comparison.caveat }}</p>
        </section>

        <!-- ============================================================ EDIT -->
        <template v-if="mode === 'edit' && isDraft">
            <section v-if="can.update" class="space-y-3 rounded-lg border border-border p-4">
                <div class="grid gap-2">
                    <Label for="title">Título</Label>
                    <div class="flex gap-2">
                        <Input id="title" v-model="titleForm.title" class="flex-1" />
                        <Button variant="outline" :disabled="titleForm.processing" @click="saveTitle">Guardar</Button>
                    </div>
                </div>

                <!-- §50: the logo is a decision about THIS document, and the
                     teacher may revise it for as long as the report is a
                     draft. Finalizing freezes it with everything else. -->
                <div class="border-t border-border pt-4">
                    <label v-if="logo.available" class="block">
                        <span class="flex items-center gap-2 text-sm font-medium">
                            <input
                                v-model="logoForm.show_logo"
                                type="checkbox"
                                class="size-4"
                                :disabled="logoForm.processing"
                                @change="saveLogoChoice"
                            />
                            Mostrar logótipo da instituição
                        </span>
                        <span class="mt-1 block text-xs text-muted-foreground">
                            Por omissão o cabeçalho leva apenas o nome e os contactos da escola. Ao finalizar, esta
                            escolha fica fixada no documento.
                        </span>
                    </label>

                    <!-- No checkbox where there is nothing to turn on, and no
                         blank where the checkbox would have been. -->
                    <!-- Sem identidade configurada, o cabeçalho leva o nome da conta: diz-se
                         aqui, junto das escolhas do documento, e não só na pré-visualização
                         e no documento já fixado. Quem a preenche é quem gere a conta. -->
                    <p v-else-if="!identity.is_configured" class="text-xs text-muted-foreground" data-testid="identity-missing-draft">
                        <span class="font-medium text-foreground">Cabeçalho do documento.</span>
                        A identidade da escola ainda não foi configurada, por isso o cabeçalho leva o nome da conta.
                        O nome, os contactos e o logótipo da escola preenchem-se em Configurações → Identidade da escola
                        (por quem gere a conta), antes de finalizar.
                    </p>
                    <p v-else class="text-xs text-muted-foreground">
                        <span class="font-medium text-foreground">Logótipo da instituição.</span>
                        Ainda não foi carregado nenhum logótipo, por isso o cabeçalho leva apenas o nome e os
                        contactos da escola. Pode carregá-lo em Configurações → Identidade da escola.
                    </p>
                </div>
            </section>

            <!-- ------------------------------- passagem de testemunho (E15-6) -->
            <section
                v-if="can.update && report.is_handover"
                class="space-y-4 rounded-lg border border-border p-4"
                data-testid="handover-panel"
            >
                <div>
                    <h2 class="font-medium">Nota de quem passa a turma</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        O resto do documento é composto a partir do que está registado, sem inteligência artificial.
                        Esta nota é o que só o professor sabe: escreva-a como a diria a quem vai assumir a turma.
                    </p>
                </div>

                <div class="grid gap-2">
                    <Label for="handover-note">Nota</Label>
                    <textarea
                        id="handover-note"
                        v-model="handoverForm.teacher_input.handover_note"
                        rows="6"
                        :maxlength="report.handover_note_max ?? 5000"
                        class="rounded-md border border-border bg-background p-2 text-sm"
                        placeholder="O que quem assume a turma precisa de saber e os registos não dizem."
                    ></textarea>
                    <InputError :message="handoverForm.errors['teacher_input.handover_note']" />
                    <p class="text-xs text-muted-foreground">
                        Fica guardada cifrada, lê-a quem leciona a turma e nunca é enviada a um motor de inteligência
                        artificial. Sem nota, a secção não aparece no documento.
                    </p>
                </div>

                <label class="flex items-start gap-2 text-sm">
                    <input v-model="handoverForm.name_students" type="checkbox" class="mt-0.5 size-4" />
                    <span>
                        <span class="block font-medium">Identificar alunos pelo nome</span>
                        <span class="block text-xs text-muted-foreground">
                            Lista os alunos com medidas, com adaptações à avaliação e com alertas por tratar. Sem
                            isto, o documento só os conta.
                        </span>
                    </span>
                </label>

                <Button :disabled="handoverForm.processing" @click="saveHandover">Guardar e regenerar</Button>
            </section>

            <!-- ------------------------------------------- caracterização -->
            <section v-if="can.update && !report.is_handover" class="space-y-5 rounded-lg border border-border p-4">
                <div>
                    <h2 class="font-medium">Caracterização</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        O Lapispro não dispõe de informação para caracterizar comportamento, atitude ou cumprimento da
                        planificação. O que indicar aqui é seu — e é o que dá origem às secções correspondentes.
                    </p>
                </div>

                <template v-if="characterisation.available && characterisation.asks_behaviour">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="behaviour">Comportamento</Label>
                            <select
                                id="behaviour"
                                v-model="characterisationForm.teacher_input.behaviour"
                                class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                            >
                                <option value="">Sem resposta</option>
                                <option v-for="option in characterisation.behaviour" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-2">
                            <Label for="attitude">Atitude face às aprendizagens</Label>
                            <select
                                id="attitude"
                                v-model="characterisationForm.teacher_input.attitude"
                                class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                            >
                                <option value="">Sem resposta</option>
                                <option v-for="option in characterisation.attitude" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <Label>Aspetos a assinalar</Label>
                        <p class="text-xs text-muted-foreground">
                            Só entram no relatório os que assinalar, e sempre com o sentido que indicar.
                        </p>
                        <ul class="divide-y divide-border overflow-hidden rounded-md border border-border">
                            <li
                                v-for="indicator in characterisation.indicators"
                                :key="indicator.value"
                                class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                            >
                                <span>{{ indicator.label }}</span>
                                <select
                                    class="h-8 rounded-md border border-border bg-background px-2 text-xs"
                                    :value="standingOf(indicator.value) ?? ''"
                                    @change="setStanding(indicator.value, ($event.target as HTMLSelectElement).value)"
                                >
                                    <option value="">Não assinalar</option>
                                    <option v-for="standing in characterisation.standings" :key="standing.value" :value="standing.value">
                                        {{ standing.label }}
                                    </option>
                                </select>
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-2">
                        <Label for="observation">Observação complementar</Label>
                        <textarea
                            id="observation"
                            v-model="characterisationForm.teacher_input.observation"
                            rows="3"
                            class="rounded-md border border-border bg-background p-2 text-sm"
                        ></textarea>
                    </div>

                    <!-- §14: dificuldade → estratégia → objetivo. -->
                    <div v-if="library && characterisation.asks_difficulties" class="space-y-2 border-t border-border pt-4">
                        <Label>Dificuldades identificadas ({{ characterisationForm.teacher_input.difficulties.length }})</Label>
                        <p class="text-xs text-muted-foreground">
                            O Lapispro não infere dificuldades a partir dos resultados. Estas são as que validar — e
                            as estratégias que escolher ficam ligadas a cada uma.
                        </p>
                        <DifficultyPicker
                            v-model="characterisationForm.teacher_input.difficulties"
                            :difficulties="library.difficulties"
                            :strategies="library.strategies"
                            :domains="library.domains"
                        />
                    </div>

                    <!-- §57: two separate decisions, and both are the teacher's. -->
                    <div
                        v-if="enrollments.length > 0 && characterisation.asks_attention"
                        class="space-y-2 border-t border-border pt-4"
                    >
                        <Label>Alunos que requerem acompanhamento particular</Label>
                        <p class="text-xs text-muted-foreground">
                            Assinalar não é o mesmo que identificar. Sem a autorização abaixo, o relatório diz
                            quantos são e não diz quem.
                        </p>

                        <ul class="divide-y divide-border overflow-hidden rounded-md border border-border">
                            <li v-for="enrollment in enrollments" :key="enrollment.id" class="px-3 py-2 text-sm">
                                <label class="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        class="size-4"
                                        :checked="isFlagged(enrollment.id)"
                                        @change="toggleFlagged(enrollment.id)"
                                    />
                                    <span>
                                        <template v-if="enrollment.class_number">{{ enrollment.class_number }}. </template>
                                        {{ enrollment.name }}
                                    </span>
                                </label>
                                <Input
                                    v-if="isFlagged(enrollment.id)"
                                    class="mt-2 h-8"
                                    placeholder="Nota (opcional)"
                                    :aria-label="`Nota sobre ${enrollment.name}`"
                                    @update:model-value="setFlaggedNote(enrollment.id, String($event))"
                                />
                            </li>
                        </ul>

                        <label class="flex items-start gap-2 rounded-md border border-amber-500/30 bg-amber-500/5 p-3 text-sm">
                            <input v-model="characterisationForm.name_students" type="checkbox" class="mt-0.5 size-4" />
                            <span>
                                <span class="block font-medium">Identificar os alunos pelo nome no relatório</span>
                                <span class="block text-xs text-muted-foreground">
                                    Um relatório de turma é agregado por omissão.
                                </span>
                            </span>
                        </label>
                    </div>
                </template>

                <p
                    v-else-if="!characterisation.available"
                    class="rounded-md bg-muted/50 p-3 text-sm text-muted-foreground"
                >
                    A caracterização de comportamento, atitude e dificuldades faz parte do plano Pro. As secções
                    descritivas do relatório não dependem dela.
                </p>

                <!-- Planning is Base: transcription, not analysis. -->
                <div v-if="characterisation.asks_planning" class="space-y-4 border-t border-border pt-4">
                    <div class="grid gap-2">
                        <Label for="compliance">Cumprimento da planificação</Label>
                        <select
                            id="compliance"
                            v-model="characterisationForm.teacher_input.planning.compliance"
                            class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                        >
                            <option value="">Sem resposta</option>
                            <option v-for="option in characterisation.planning" :key="option.value" :value="option.value">
                                {{ option.label }}
                            </option>
                        </select>
                    </div>

                    <template v-if="planningNeedsDetail">
                        <div class="grid gap-2">
                            <Label for="pending">Conteúdos não abordados (um por linha)</Label>
                            <textarea
                                id="pending"
                                v-model="characterisationForm.teacher_input.planning.pending_content"
                                rows="2"
                                class="rounded-md border border-border bg-background p-2 text-sm"
                            ></textarea>
                        </div>

                        <div class="grid gap-2">
                            <Label for="postponed">Conteúdos adiados (um por linha)</Label>
                            <textarea
                                id="postponed"
                                v-model="characterisationForm.teacher_input.planning.postponed_content"
                                rows="2"
                                class="rounded-md border border-border bg-background p-2 text-sm"
                            ></textarea>
                        </div>

                        <div class="grid gap-2">
                            <Label for="reason">Motivo</Label>
                            <Input id="reason" v-model="characterisationForm.teacher_input.planning.reason" />
                        </div>
                    </template>
                </div>

                <div class="grid gap-2 border-t border-border pt-4">
                    <Label for="final-note">Nota de síntese final</Label>
                    <textarea
                        id="final-note"
                        v-model="characterisationForm.teacher_input.final_note"
                        rows="3"
                        class="rounded-md border border-border bg-background p-2 text-sm"
                        placeholder="Perspetivas para o período seguinte."
                    ></textarea>
                </div>

                <Button :disabled="characterisationForm.processing" @click="saveCharacterisation">
                    Guardar e regenerar
                </Button>
            </section>

            <!-- ------------------------------------------------- as secções -->
            <section class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-medium">Secções</h2>
                    <div class="flex flex-wrap items-center gap-2">
                        <Button
                            v-if="can.update && !reordering"
                            variant="outline"
                            size="sm"
                            @click="openReorder"
                        >
                            <ArrowUpDown class="size-3.5" />
                            Reordenar
                        </Button>
                        <Button v-if="can.update" variant="outline" size="sm" :disabled="isPending('report')" @click="regenerateAll">
                            <RefreshCw class="size-3.5" />
                            Regenerar tudo
                        </Button>
                    </div>
                </div>

                <!-- §9, §10: mouse and keyboard, and nothing is written until
                     the teacher saves (§50, §51). -->
                <div v-if="reordering" class="space-y-3 rounded-lg border border-border p-4">
                    <div>
                        <h3 class="text-sm font-medium">Ordem das secções</h3>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Arraste, ou use as setas de cada linha. A ordem escolhida é a ordem do documento, da
                            pré-visualização e das exportações. Alterar a ordem não toca no texto.
                        </p>
                    </div>

                    <SectionOrderList v-model="draftOrder" />

                    <div class="flex flex-wrap items-center gap-2">
                        <Button size="sm" :disabled="!orderIsDirty || savingOrder" @click="saveOrder">
                            Guardar ordem
                        </Button>
                        <Button variant="ghost" size="sm" @click="cancelReorder">Cancelar</Button>
                        <span v-if="orderIsDirty" class="text-xs text-amber-700 dark:text-amber-400">
                            Alterações por guardar.
                        </span>
                    </div>
                </div>

                <p class="text-xs text-muted-foreground">
                    Regenerar não apaga o que reescreveu: só as secções que ainda têm o texto automático são
                    atualizadas.
                </p>

                <!-- Porque não há «Aperfeiçoar redação», dito UMA vez para todas as
                     secções, e não repetido em cada uma (ensaio de 31/12/2026). -->
                <p
                    v-if="can.update && rewriteUnavailableSentence !== ''"
                    class="text-xs text-muted-foreground"
                    data-testid="rewrite-unavailable"
                >
                    {{ rewriteUnavailableSentence }}
                </p>

                <article
                    v-for="section in sections"
                    :key="section.ulid"
                    class="rounded-lg border p-4"
                    :class="section.included ? 'border-border' : 'border-dashed border-border bg-muted/20'"
                >
                    <header class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <h3 class="font-medium">{{ section.heading }}</h3>
                            <p class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                <span v-if="section.edited" class="rounded-full bg-blue-500/10 px-2 py-0.5 text-blue-700 dark:text-blue-400">
                                    Editada por si
                                </span>
                                <span v-if="!section.has_content">Sem conteúdo — não será impressa</span>
                            </p>
                        </div>

                        <div v-if="can.update" class="flex items-center gap-1">
                            <!-- Nunca numa passagem de testemunho (E15-6): nenhuma
                                 secção dela chega a um motor de IA. -->
                            <SectionRewrite
                                v-if="!report.is_handover && ai.available"
                                :can-rewrite="section.can_rewrite === true"
                                :may-name-students="section.may_name_students === true"
                                :available="ai.available"
                                :reason="ai.reason"
                                :modes="ai.modes"
                                :busy="rewritingSection === section.ulid"
                                @request="(mode) => requestRewrite(section, mode)"
                            />
                            <Button variant="ghost" size="sm" :disabled="isPending(`section:${section.ulid}`)" @click="toggleIncluded(section)">
                                {{ section.included ? 'Excluir' : 'Incluir' }}
                            </Button>
                            <Button
                                v-if="section.can_restore"
                                variant="ghost"
                                size="sm"
                                title="Restaurar o texto automático"
                                :disabled="isPending(`section:${section.ulid}`)" @click="restoreSection(section)"
                            >
                                <RotateCcw class="size-3.5" />
                            </Button>
                            <Button variant="ghost" size="sm" title="Regenerar a partir dos dados atuais" :disabled="isPending(`section:${section.ulid}`)" @click="regenerateSection(section)">
                                <RefreshCw class="size-3.5" />
                            </Button>
                            <Button v-if="editing === null || editing !== section.ulid" variant="ghost" size="sm" @click="startEditing(section)">
                                <Pencil class="size-3.5" />
                            </Button>
                        </div>
                    </header>

                    <!-- O aviso que a Política promete para o texto que pode seguir
                         para a IA: sempre visível onde o «Aperfeiçoar redação» é
                         oferecido, como na pergunta ao assistente e no objetivo das
                         estratégias. -->
                    <p
                        v-if="can.update && ai.available && section.can_rewrite === true && !report.is_handover"
                        class="mt-2 text-xs text-muted-foreground"
                        data-test="rewrite-privacy-notice"
                    >
                        {{ REWRITE_PRIVACY_NOTICE }}
                    </p>

                    <!-- Beside the paragraph it is about, and only there: the
                         request was held back and this is where the teacher
                         decides what to do with it. -->
                    <AiTextPrivacyNotice
                        v-if="privacySection === section.ulid"
                        :findings="rewritePrivacy.findings.value"
                        :notice="REWRITE_PRIVACY_NOTICE"
                        action-label="Aperfeiçoar mesmo assim"
                        @edit="dismissRewritePrivacy()"
                        @proceed="rewritePrivacy.proceed()"
                    />

                    <div v-if="editing !== null && editing === section.ulid" class="mt-3 space-y-2">
                        <textarea
                            v-model="draftBody"
                            rows="8"
                            class="w-full rounded-md border border-border bg-background p-3 text-sm leading-relaxed"
                        ></textarea>
                        <div class="flex gap-2">
                            <Button size="sm" :disabled="isPending(`section:${section.ulid}`)" @click="saveSection(section)">
                                <Check class="size-3.5" />
                                Guardar
                            </Button>
                            <Button variant="ghost" size="sm" @click="cancelEditing">
                                <X class="size-3.5" />
                                Cancelar
                            </Button>
                            <SaveState :status="sectionWork.status.value" :saved-at="sectionWork.savedAt.value" />
                        </div>
                    </div>

                    <template v-else>
                        <p v-if="section.body" class="mt-3 text-sm leading-relaxed whitespace-pre-line">
                            {{ section.body }}
                        </p>
                        <p v-else class="mt-3 text-sm text-muted-foreground italic">
                            Sem texto gerado.
                        </p>

                        <ReportSectionData :section-key="section.key" :data="section.data" />
                    </template>

                    <p
                        v-if="errorFor(section)"
                        class="mt-3 rounded-md border border-amber-500/40 bg-amber-500/5 p-3 text-sm text-amber-800 dark:text-amber-400"
                    >
                        {{ errorFor(section) }}
                    </p>

                    <RewritePreview
                        v-if="suggestionFor(section)"
                        :suggestion="suggestionFor(section)!"
                        :busy="rewritingSection === section.ulid"
                        @accept="(text) => acceptSuggestion(section, text)"
                        @retry="retryRewrite(section)"
                        @dismiss="suggestion = null"
                    />
                </article>
            </section>

            <!-- ------------------------------------- guardar como modelo -->
            <section
                v-if="can.update && (canSaveTemplate.personal || canSaveTemplate.institutional)"
                class="space-y-3 rounded-lg border border-border p-4"
            >
                <div>
                    <h2 class="font-medium">Guardar estrutura como modelo</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Guarda apenas a organização deste relatório — que secções entram, por que ordem e com que
                        registo. Nenhum número, nome ou texto deste relatório vai para o modelo.
                    </p>
                </div>

                <template v-if="savingTemplate">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="grid gap-2 sm:col-span-2">
                            <Label for="template-name">Nome</Label>
                            <Input id="template-name" v-model="templateForm.name" />
                            <InputError :message="templateForm.errors.name" />
                        </div>

                        <div class="grid gap-2 sm:col-span-2">
                            <Label for="template-description">Descrição (opcional)</Label>
                            <Input id="template-description" v-model="templateForm.description" />
                        </div>

                        <div v-if="canSaveTemplate.institutional" class="grid gap-2">
                            <Label for="template-kind">Disponível para</Label>
                            <select
                                id="template-kind"
                                v-model="templateForm.kind"
                                class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                            >
                                <option v-if="canSaveTemplate.personal" value="personal">Apenas para mim</option>
                                <option value="institutional">Toda a escola</option>
                            </select>
                        </div>
                    </div>

                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="templateForm.is_default" type="checkbox" class="size-4" />
                        Usar por omissão em novos relatórios deste tipo
                    </label>

                    <div class="flex flex-wrap items-center gap-2">
                        <Button size="sm" :disabled="templateForm.processing" @click="saveAsTemplate">
                            Guardar modelo
                        </Button>
                        <Button variant="ghost" size="sm" @click="savingTemplate = false">Cancelar</Button>
                    </div>
                </template>

                <Button v-else variant="outline" size="sm" @click="savingTemplate = true">
                    <Save class="size-3.5" />
                    Guardar como modelo
                </Button>
            </section>

            <!-- ---------------------------------------------- finalização -->
            <section v-if="can.finalize" class="space-y-3 rounded-lg border border-border p-4">
                <div>
                    <h2 class="font-medium">Finalizar</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Fixa o conteúdo. A partir daí, alterações às classificações, ao logótipo ou ao nome da
                        escola deixam de afetar este documento. Não é reversível — para o corrigir, cria-se um
                        novo a partir dele.
                    </p>
                </div>

                <div v-if="confirmingFinalize" class="flex flex-wrap items-center gap-2">
                    <Button size="sm" @click="finalize">Sim, finalizar</Button>
                    <Button variant="ghost" size="sm" @click="confirmingFinalize = false">Cancelar</Button>
                </div>
                <Button v-else variant="outline" size="sm" @click="confirmingFinalize = true">
                    <Lock class="size-3.5" />
                    Finalizar relatório
                </Button>
            </section>

            <div v-if="can.delete" class="border-t border-border pt-6">
                <div v-if="confirmingDelete" class="flex flex-wrap items-center gap-2">
                    <span class="text-sm text-muted-foreground">Eliminar este rascunho? Não é reversível.</span>
                    <Button variant="destructive" size="sm" :disabled="deletingReport" @click="destroyReport">Sim, eliminar</Button>
                    <Button variant="ghost" size="sm" :disabled="deletingReport" @click="confirmingDelete = false">Cancelar</Button>
                </div>
                <Button v-else variant="ghost" size="sm" class="text-destructive" @click="confirmingDelete = true">
                    <Trash2 class="size-3.5" />
                    Eliminar rascunho
                </Button>
            </div>
        </template>

        <!-- ========================================================= PREVIEW -->
        <!--
            THE REFERENCE RENDERING. This is what the teacher checks before
            exporting, so it is laid out as the document is: a discreet
            letterhead, one title, a metadata line, sections with room to
            breathe between them, and the same closing the .docx and the PDF
            carry. The words and the figures are the exported ones — nothing
            here composes text.
        -->
        <template v-else>
            <!-- `report-print` é um GANCHO DE IMPRESSÃO, não estilo. O seletor
                 pelas classes utilitárias partir-se-ia na primeira vez que
                 alguém mudasse o `max-w-[46rem]`. Sem `overflow-hidden`: cortava
                 o fim do relatório no papel. -->
            <PrintableDocument class="report-print rounded-lg border border-border bg-card">
                <div class="mx-auto max-w-[46rem] px-8 py-10 sm:px-12">
                    <ReportLetterhead :identity="identity" />

                    <!-- One hierarchy: the document's name, then what it is
                         about. Neither repeats the other (§47). O título é em
                         serifa — é um documento, não um ecrã — e respira mais
                         desde o timbre (SUP-DTQLDG). -->
                    <div class="mt-12 border-b border-border pb-5">
                        <h1 class="font-serif text-[1.55rem] leading-tight">{{ heading.title }}</h1>
                        <p v-if="heading.subtitle" class="mt-1.5 text-sm text-muted-foreground">
                            {{ heading.subtitle }}
                        </p>
                        <p v-for="notice in notices ?? []" :key="notice" class="mt-1 text-xs text-muted-foreground" data-testid="report-document-notice">{{ notice }}</p>
                    </div>

                    <div class="mt-8 space-y-7">
                        <section v-for="section in printable" :key="section.key" class="space-y-2.5">
                            <h2 class="text-[0.95rem] font-semibold leading-snug">{{ section.heading }}</h2>
                            <!-- The blocks the exported file is built from, in
                                 the order the document has them: a paragraph is
                                 a paragraph, and a list is a list (§10). -->
                            <template v-for="(block, index) in section.blocks" :key="index">
                                <template v-if="block.kind === 'list'">
                                    <!-- The lead-in is a sentence, not an item:
                                         a paragraph above the list, exactly as
                                         `document.blade.php` prints it. -->
                                    <p
                                        v-if="block.lead"
                                        class="text-justify text-sm leading-relaxed hyphens-auto"
                                    >
                                        {{ block.lead }}
                                    </p>
                                    <ul class="ml-5 list-disc space-y-1 text-sm leading-relaxed">
                                        <li v-for="(item, itemIndex) in block.items" :key="itemIndex">
                                            {{ item }}
                                        </li>
                                    </ul>
                                </template>
                                <p
                                    v-else
                                    class="text-justify text-sm leading-relaxed whitespace-pre-line hyphens-auto"
                                >
                                    {{ block.text }}
                                </p>
                            </template>
                            <ReportSectionData :section-key="section.key" :data="section.data" />
                        </section>

                        <p v-if="printable.length === 0" class="mt-8 text-sm text-muted-foreground">
                            Nenhuma secção com conteúdo. Preencha a caracterização ou verifique se existem dados no
                            período escolhido.
                        </p>

                        <!-- O fecho e a nota de rodapé são um só bloco no papel:
                             nem a assinatura nem a nota vão sozinhas para outra
                             folha. DENTRO do contentor das secções: fora dele o
                             Chromium ignorava o `break-before: avoid`. -->
                        <div class="report-closing">
                            <!-- §37: the same closing the exported files carry, so
                                 the preview is not a shorter document than the
                                 file. -->
                            <div v-if="printable.length > 0" class="mt-12 space-y-10 text-sm">
                                <p v-if="!isDraft" class="text-muted-foreground">{{ closing }}</p>
                                <p v-else-if="report.author" class="text-muted-foreground">{{ report.author }}</p>

                                <div class="w-56 border-t border-foreground/40 pt-1.5 text-xs text-muted-foreground">
                                    {{ signatureCaption }}
                                </div>
                            </div>

                            <p
                                v-if="identity.footer_note"
                                class="mt-10 border-t border-border pt-4 text-xs text-muted-foreground"
                            >
                                {{ identity.footer_note }}
                            </p>
                        </div>
                    </div>
                </div>
            </PrintableDocument>
        </template>
    </div>
</template>

<style>
/* IMPRIMIR SÓ O RELATÓRIO é trabalho do PrintableDocument (gancho, `@page`,
   visibilidade e quebras de página). Aqui fica só o que é próprio desta folha. */
@media print {
    /* O documento já tem as suas margens: o miolo perde a largura de leitura e o
       padding de ecrã. */
    .report-print > div {
        max-width: none !important;
        padding: 0 !important;
    }
    /* Uma secção pode partir-se entre páginas; é o título que não fica sozinho
       (regra do componente). */
    .report-print section {
        break-inside: auto;
    }

    /* A dica para configurar a identidade é da aplicação, não do documento. */
    .report-print .identity-hint {
        display: none !important;
    }

    /* O fecho puxa consigo o fim do conteúdo em vez de abrir uma folha só
       para si. */
    .report-print .report-closing {
        break-before: avoid;
        break-inside: avoid;
    }
}
</style>
