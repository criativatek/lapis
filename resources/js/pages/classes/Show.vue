<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Archive, ArchiveRestore, ClipboardList, Ellipsis, FileUp, Footprints, Pencil, Trash2, TriangleAlert, UserPlus } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, useId } from 'vue';
import ClassGroupsSection from '@/components/classes/ClassGroupsSection.vue';
import type { ClassGroup } from '@/components/classes/ClassGroupsSection.vue';
import ClassRightNow from '@/components/classes/ClassRightNow.vue';
import type { RightNow } from '@/components/classes/ClassRightNow.vue';
import ExistingStudentPicker from '@/components/classes/ExistingStudentPicker.vue';
import FormerStudentsPanel from '@/components/classes/FormerStudentsPanel.vue';
import type { ExceptionHistoryEntry } from '@/components/classes/FormerStudentsPanel.vue';
import PreviousClassStudentsPicker from '@/components/classes/PreviousClassStudentsPicker.vue';
import ContextualHelp from '@/components/ContextualHelp.vue';
import EmptyState from '@/components/EmptyState.vue';
import FileInput from '@/components/FileInput.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import LessonScheduleEditor from '@/components/lessons/LessonScheduleEditor.vue';
import type { RecurringLessonSlot } from '@/components/lessons/LessonScheduleEditor.vue';
import StudentAvatar from '@/components/StudentAvatar.vue';
import PossibleStudentsDialog from '@/components/students/PossibleStudentsDialog.vue';
import TableShell from '@/components/TableShell.vue';
import ScheduleChangeNotice from '@/components/timetable/ScheduleChangeNotice.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useClassAccess } from '@/composables/useClassAccess';
import { withoutYearWord } from '@/lib/gradeLevel';
import { findPossibleStudents } from '@/lib/possibleStudents';
import type { PossibleStudent } from '@/lib/possibleStudents';
import { pendingTask, rememberPendingTask, storageOwner } from '@/lib/profileRequirement';
import { statusToneClasses } from '@/lib/statusTone';
import { preparePhotoForUpload } from '@/lib/studentPhoto';

type Student = {
    ulid: string;
    name: string;
    has_identity: boolean;
    /** E13, D7: presente só com a área «Acompanhamento»; verdadeiro com um acompanhamento VIGENTE. Sem conteúdo. */
    accompanied?: boolean;
    pseudonym: string;
    class_number: number | null;
    /** The school's own identifier for this student. Optional, and often absent. */
    process_number: string | null;
    enrolled_on: string;
    is_late_entry: boolean;
    status_label: string;
    photo_url: string | null;
    /**
     * Só numa turma de apoio: a turma de origem e o n.º do aluno lá — lidos da
     * inscrição de origem, nunca copiados. Pode haver mais do que uma.
     */
    origins: { label: string; class_number: number | null }[];
    /**
     * Falso quando já existe história pedagógica presa a esta inscrição —
     * avaliações, classificações, registos, medidas. Serve para explicar o
     * botão, nunca para autorizar o que quer que seja: quem recusa é
     * EnrollmentController::destroy(), que volta a perguntar ao servidor.
     */
    can_be_removed: boolean;
    /**
     * O que o professor perde se remover este aluno e confirmar — hoje, as
     * observações nos elementos de avaliação e as exceções à aplicação de adaptações.
     * Vazio quando não há nada a apagar ou quando o aluno nem pode ser
     * removido.
     */
    removal_discards: string[];
    /** A chave que a secção «Grupos» devolve ao servidor. */
    id: number;
    /**
     * O grupo a que pertence agora, ou aquele em que entra quando a sua
     * pertença começar. `null` é «Sem grupo», e é um estado legítimo.
     */
    class_group_id: number | null;
    /** Desde quando essa pertença vale (§ ClassRoster::compositionFor()). */
    class_group_since: string | null;
    /**
     * A janela de não-frequência em vigor hoje — `null` quando frequenta
     * normalmente, que é o estado mais comum (§ ClassCohort).
     */
    subject_participation: {
        reason: string;
        reason_label: string;
        reason_detail: string | null;
        note: string | null;
        effective_from: string;
    } | null;
    /** O resultado externo mais recente desta inscrição, se houver algum. */
    external_result: {
        ulid: string;
        origin: string;
        level_code: string | null;
        numeric_value: string | null;
        recorded_on: string;
    } | null;
};

type ProfileOption = {
    version_id: number;
    /** Perfil · disciplina · versão · escala (e o ano letivo, se não for o da turma). */
    label: string;
    group: 'same_year_subject' | 'same_year_other' | 'other_year_subject';
    same_year: boolean;
    same_subject: boolean;
    /** A versão que a turma já usa. */
    is_current: boolean;
    grade_levels_label?: string;
    /** O perfil não declara o ano de escolaridade da turma. */
    grade_level_mismatch?: boolean;
};

const props = defineProps<{
    schoolClass: {
        id: number;
        ulid: string;
        label: string;
        is_support_class: boolean;
        subject: string;
        academic_year: string;
        grade_level: string | null;
        status: string;
        status_label: string;
        profile_name: string | null;
        profile_version_ulid?: string | null;
        /** A versão DA TURMA (não a corrente do perfil): nome, versão e escala. */
        profile?: {
            name: string;
            version_number: number;
            scale_name: string | null;
        } | null;
        /**
         * Só quando existe uma versão ativa mais recente e quem vê pode alterar
         * a turma. Não migra nada: `review_url` abre a pré-visualização.
         */
        profile_update?: {
            version_number: number;
            scale_name: string | null;
            review_url: string;
        } | null;
        /** Há uma versão por rever que quem olha não pode aplicar (só o titular aplica). */
        profile_update_blocked?: { version_number: number } | null;
        /** Só o professor titular aplica uma versão nova de perfil à turma. */
        can_apply_profile?: boolean;
        /** Domínios fora do cálculo do período que os elementos da turma ainda usam (só para quem pode aplicar o perfil). */
        domains_outside_count?: number;
        archived: boolean;
        archived_at: string | null;
        eligible_for_deletion_at: string | null;
        /**
         * Retenção cumprida E quem olha pode eliminar (o titular): é o que
         * desenha o botão. A permissão vem do servidor — nunca se deduz aqui.
         */
        is_eligible_for_deletion: boolean;
        /** Só o facto da retenção, sem a permissão: serve para a nota informativa. */
        retention_elapsed: boolean;
        /** Em preparação, sem história e com permissão para eliminar. */
        can_delete_in_preparation: boolean;
    };
    /**
     * Atalhos para as funcionalidades desta turma (E11): já só os que o plano
     * inclui e quem olha pode usar. Apresentação — cada destino volta a perguntar.
     */
    shortcuts?: { key: string; label: string; href: string }[];
    rightNow?: RightNow | null;
    /**
     * «Enquanto esteve ausente» (E15-5): só com uma substituição temporária a decorrer ou
     * terminada há pouco, e só para quem leciona a turma sem ser observador.
     */
    othersWork?: { label: string; href: string; from: string; to: string; current: boolean; name: string | null } | null;
    students: Student[];
    /** Students who were on this roll and are no longer part of the class. */
    former_students: {
        ulid: string;
        name: string;
        class_number: number | null;
        /** «Mudou de turma» — why they left, in words. */
        state_label: string;
        status_label?: string;
        /** E09: a autorização excecional de lançar avaliações após a saída, se existir. */
        late_assessment?: { authorized_at: string; reason: string | null } | null;
        left_on?: string | null;
        enrolled_on?: string;
    }[];
    availableProfiles: ProfileOption[];
    /** «Precisa de ajuda?» — os artigos do Centro de Ajuda que declaram esta página. */
    helpArticles?: { id: string; title: string; summary: string }[];
    /** Há perfis desta disciplina ainda em preparação (sem versão disponível). */
    profilesInPreparation?: boolean;
    canManageProfiles?: boolean;
    recurringLessonSlots: RecurringLessonSlot[] | null;
    /** A vigência que um tempo novo propõe (0.276.0): o ano letivo desta turma. */
    scheduleDefaultValidity?: { starts_on: string; ends_on: string; label: string } | null;
    /**
     * `null` — e não uma lista vazia — quando o módulo das aulas não está no
     * plano. É o mesmo sinal que `recurringLessonSlots` dá, e é o que faz a
     * secção inteira não existir em vez de aparecer vazia a convidar a um
     * clique que o servidor recusaria.
     */
    classGroups: ClassGroup[] | null;
    /**
     * «Hoje» limitado ao ano letivo desta turma — a data por omissão dos
     * diálogos «Mover» e «Permutar». Nula quando não há módulo de aulas, pelo
     * mesmo sinal que `classGroups`.
     */
    classGroupsDefaultDate: string | null;
    /** Os motivos do domínio (SubjectParticipationReason) — nunca escritos à mão aqui. */
    subjectParticipationReasons: { value: string; label: string }[];
    /**
     * Falso para um observer: pode ver esta secção, mas os botões que abrem
     * ou fecham a frequência da disciplina ficam escondidos (§
     * SubjectParticipationPolicy::manage()).
     */
    canManageSubjectParticipation: boolean;
    previousClasses: { ulid: string; label: string; academic_year: string; students_count: number }[];
    /** O professor já tem alunos a que possa recorrer (as suas turmas, os que acompanha): só então a pesquisa «Adicionar aluno existente» se oferece. */
    canReuseStudents?: boolean;
    /**
     * E09: se quem olha pode dar as duas autorizações excecionais sobre um
     * aluno que já não frequenta a turma. Apresentação apenas — o servidor
     * volta a perguntar à mesma política em cada pedido.
     */
    canGrantEnrollmentExceptions?: boolean;
    /** Numa instituição, quem não as pode dar é informado de quem as dá. */
    exceptionsAreGrantedByOwner?: boolean;
    /** O histórico das exceções e saídas; nulo para quem não o pode consultar. */
    enrollment_exception_history?: ExceptionHistoryEntry[] | null;
    /** O cartão «Caderno da turma»: só o número dos registos de quem olha. */
    notebook?: { count: number };
}>();

// O que o servidor diz que esta pessoa pode fazer na turma (observador, arquivada).
const { canUpdate, canManageRoster, canRestore } = useClassAccess();
const weekdayNames = ['segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado', 'domingo'];

/**
 * «Acompanhamento» straight from the roll — the same (turma, inscrição) pair
 * `student-progress.student` has always answered at, and nothing else: no new
 * route, no new payload, no reading computed here. The class page is where a
 * teacher already has the roll in front of them, and having to go back out to
 * «Acompanhamento → Aluno» to pick the same turma again was the detour.
 *
 * Presentation only, and `canRead` rather than `modules` so a suspended
 * organization — whose data stays consultable — keeps the link. The route's own
 * `module:student_progress` gate is the actual authority.
 */
const canFollowUp = computed(
    () =>
        usePage().props.modules.includes('student_progress') ||
        usePage().props.readOnlyModules.includes('student_progress'),
);

/**
 * Sessão de suporte técnico: inscrever um aluno que já existe recusa no servidor
 * (SupportClassStudentController::store), por isso nem o seletor nem o «Usar
 * este aluno» do diálogo «Já existe um aluno parecido» aparecem — um botão que
 * só dá 403 não serve a ninguém.
 */
const impersonating = computed(() => Boolean(usePage().props.impersonating));

/**
 * N.os de processo, by enrolment. Seeded from what is stored, edited in place,
 * and sent as one column — which is how a teacher has them.
 */
const processNumbers = ref<Record<string, string>>(
    Object.fromEntries(
        props.students.map((student) => [
            student.ulid,
            student.process_number ?? '',
        ]),
    ),
);

const missingProcessNumbers = computed(
    () =>
        props.students.filter(
            (student) => (student.process_number ?? '') === '',
        ).length,
);

const processNumberForm = useForm({});

function saveProcessNumbers(): void {
    processNumberForm
        .transform(() => ({
            numbers: props.students.map((student) => ({
                enrollment_ulid: student.ulid,
                // An empty field is «no number recorded», which is a real state.
                process_number:
                    processNumbers.value[student.ulid]?.trim() || null,
            })),
        }))
        .put(`/classes/${props.schoolClass.ulid}/process-numbers`, {
            preserveScroll: true,
        });
}

// Numa turma sem perfil, um único perfil do ano da turma E da sua disciplina
// vem escolhido no seletor, mas NÃO gravado: só «Associar» o grava. Em «Mudar
// de perfil» não há escolha prévia.
const sameYearSubjectProfiles = props.availableProfiles.filter(
    (profile) => profile.same_year === true && profile.same_subject === true,
);
const profileForm = useForm<{ assessment_profile_version_id: number | null }>({
    assessment_profile_version_id:
        !props.schoolClass.profile_name && sameYearSubjectProfiles.length === 1
            ? sameYearSubjectProfiles[0].version_id
            : null,
});

const changingProfile = ref(false);

/**
 * O REGRESSO À TURMA depois de criar ou tornar disponível um perfil: a mesma tarefa em
 * espera que o elemento de avaliação já usa (rememberPendingTask), com dono, validade de
 * 24 h e limpeza à saída, e a faixa «Voltar…» que associa num gesto (ProfileReturnBanner).
 * Antes, desta ligação não havia caminho de volta (ensaio transversal de 31/12/2026).
 */
function rememberClassForProfile(): void {
    const owner = storageOwner((usePage().props as { auth?: Parameters<typeof storageOwner>[0] }).auth);
    const current = pendingTask(owner);

    // Já há uma tarefa desta turma com um rascunho do elemento de avaliação: não se lhe
    // escreve por cima (com has_draft a false, «Cancelar» na faixa apagava-o sem perguntar).
    if (current !== null && current.class_ulid === props.schoolClass.ulid && current.has_draft) {
        return;
    }

    rememberPendingTask(
        {
            class_ulid: props.schoolClass.ulid,
            class_label: props.schoolClass.label,
            return_label: `Voltar à turma ${props.schoolClass.label}`,
            return_url: `/classes/${props.schoolClass.ulid}`,
            has_draft: false,
        },
        owner,
    );
}

// O seletor separa os perfis em grupos, pela ordem em que o servidor os dá.
const profileGroups = computed(() => {
    const titles: Record<ProfileOption['group'], string> = {
        same_year_subject: `Este ano letivo — ${props.schoolClass.subject}`,
        same_year_other: 'Este ano letivo — outras disciplinas',
        other_year_subject: `Outros anos letivos — ${props.schoolClass.subject}`,
    };

    return (Object.keys(titles) as ProfileOption['group'][])
        .map((group) => ({
            group,
            title: titles[group],
            options: props.availableProfiles.filter((profile) => profile.group === group),
        }))
        .filter((entry) => entry.options.length > 0);
});

// «Mudar de perfil» só se oferece a quem pode aplicar um perfil, numa turma não
// arquivada, e quando há outra opção além da atual.
const canChangeProfile = computed(
    () =>
        Boolean(props.schoolClass.can_apply_profile) &&
        !props.schoolClass.archived &&
        props.availableProfiles.some((profile) => !profile.is_current),
);

// Um perfil de outro ano de escolaridade pode ser legítimo: avisa-se antes, e o
// botão passa a dizer «na mesma» — carregar nele é a escolha explícita.
const gradeLevelChosen = computed(() =>
    props.availableProfiles.find(
        (profile) =>
            profile.version_id === profileForm.assessment_profile_version_id &&
            profile.grade_level_mismatch === true &&
            !profile.is_current,
    ),
);

// As recusas do servidor, num só sítio: depois de uma, a página recarrega com o
// perfil atual e o formulário pode já não ser o mesmo (ou não existir).
const profileRefusal = computed(() => {
    const errors = profileForm.errors as Record<string, string | undefined>;

    return (
        errors.expected_profile_version ??
        errors.grade_level_confirmed ??
        errors.assessment_profile_version_id
    );
});

// Um perfil de outra disciplina tem outros domínios: os elementos da turma
// ficam associados aos domínios da disciplina da turma e só voltam a contar
// quando forem associados aos do novo perfil (nada é apagado).
const otherSubjectChosen = computed(() => {
    const chosen = props.availableProfiles.find(
        (profile) => profile.version_id === profileForm.assessment_profile_version_id,
    );

    return chosen !== undefined && !chosen.same_subject;
});

function assignProfile(): void {
    // O perfil que a ficha mostra neste momento: se entretanto a turma ficou com
    // outro (outro separador, outra pessoa), o servidor recusa em vez de o substituir.
    profileForm.transform((data) => ({
        ...data,
        expected_profile_version:
            props.schoolClass.profile_version_ulid ?? null,
        grade_level_confirmed: gradeLevelChosen.value !== undefined,
    }));

    profileForm.put(`/classes/${props.schoolClass.ulid}/profile`, {
        preserveScroll: true,
        onSuccess: () => {
            changingProfile.value = false;
            profileForm.reset();
        },
    });
}

function cancelChangeProfile(): void {
    changingProfile.value = false;
    profileForm.reset();
    profileForm.clearErrors();
}

// O plano pode não ter lugar para a turma: a razão fica junto ao botão.
const restoreRefusal = ref<string | null>(null);

function activateClass(): void {
    restoreRefusal.value = null;
    router.post(
        `/classes/${props.schoolClass.ulid}/activate`,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                restoreRefusal.value = errors.limit ?? null;
            },
        },
    );
}

function archiveClass(): void {
    if (
        !confirm(
            'Arquivar esta turma?\n\nDeixará de aparecer nas turmas ativas, mas todos os dados serão preservados e poderá restaurá-la mais tarde.',
        )
    ) {
        return;
    }

    router.post(`/classes/${props.schoolClass.ulid}/archive`, {}, { preserveScroll: true });
}

function restoreClass(): void {
    restoreRefusal.value = null;
    router.delete(`/classes/${props.schoolClass.ulid}/archive`, {
        preserveScroll: true,
        onError: (errors) => {
            restoreRefusal.value = errors.limit ?? null;
        },
    });
}

const deleteClassDialogOpen = ref(false);
const deletingClass = ref(false);

/** Confirmada no diálogo — o servidor volta a verificar tudo. */
function deleteClassPermanently(): void {
    router.delete(`/classes/${props.schoolClass.ulid}`, {
        onStart: () => {
            deletingClass.value = true;
        },
        onFinish: () => {
            deletingClass.value = false;
            deleteClassDialogOpen.value = false;
        },
    });
}

/** «YYYY-MM-DD» → «DD/MM/YYYY», sem passar por `Date` — uma data sem hora não
 * tem fuso horário a desviar o dia. */
function formatDate(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

/** «substituição de Sílvio Substituto de 11/01/2027 a 20/01/2027», ou «… desde 11/01/2027». */
const othersWorkWhen = computed(() => {
    const entry = props.othersWork;

    if (!entry) {
        return '';
    }

    const who = entry.name ? ` de ${entry.name}` : '';
    const when = entry.current ? `desde ${formatDate(entry.from)}` : `de ${formatDate(entry.from)} a ${formatDate(entry.to)}`;

    return `substituição${who} ${when}`;
});

// class_number is '' when empty (the backend treats empty as null); a plain
// null would not satisfy the Input's string|number model type.
const form = useForm<{
    name: string;
    class_number: number | string;
    enrolled_on: string;
}>({
    name: '',
    class_number: '',
    enrolled_on: '',
});

// UM ALUNO TEM UMA IDENTIDADE ÚNICA. Antes de criar um aluno novo, pergunta-se se já existe um
// parecido ao alcance do professor; ele escolhe «usar este» ou «é outro aluno». O servidor
// também protege (`possible_duplicates`), e o ecrã abre o mesmo diálogo.
const possibleStudents = ref<PossibleStudent[]>([]);
const possibleDialogOpen = ref(false);
const possibleBusy = ref(false);
const possibleError = ref<string | null>(null);

async function showPossibleStudents(): Promise<boolean> {
    const found = await findPossibleStudents(
        `/classes/${props.schoolClass.ulid}/possible-students`,
        { name: form.name },
    );

    if (found === null || found.length === 0) {
        return false;
    }

    possibleStudents.value = found;
    possibleError.value = null;
    possibleDialogOpen.value = true;

    return true;
}

// Turma ainda sem alunos: a secção abre com duas portas («Importar lista» e
// «Adicionar um a um»); o formulário só se desdobra quando se escolhe a segunda.
const manualEntryOpen = ref(false);
const rosterIsEmpty = computed(() => props.students.length === 0 && !props.schoolClass.is_support_class);
// A ordem decide-se ao abrir a página: inscrever o primeiro aluno não faz o
// formulário saltar para baixo do horário a meio do trabalho.
const setupBlocks: ('schedule' | 'students')[] = rosterIsEmpty.value ? ['students', 'schedule'] : ['schedule', 'students'];
const showManualEntry = computed(() => !rosterIsEmpty.value || manualEntryOpen.value);

async function openManualEntry(): Promise<void> {
    manualEntryOpen.value = true;
    await nextTick();
    document.getElementById('name')?.focus();
}

async function enroll(): Promise<void> {
    if (form.name.trim() !== '' && (await showPossibleStudents())) {
        return;
    }

    createNewStudent(false);
}

function createNewStudent(confirmNew: boolean): void {
    form.transform((data) => ({ ...data, confirm_new: confirmNew })).post(
        `/classes/${props.schoolClass.ulid}/students`,
        {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                possibleDialogOpen.value = false;
            },
            onError: (errors) => {
                if (errors.possible_duplicates) {
                    void showPossibleStudents();
                }
            },
        },
    );
}

function useExistingStudent(student: PossibleStudent): void {
    possibleBusy.value = true;
    possibleError.value = null;

    router.post(
        `/classes/${props.schoolClass.ulid}/existing-students`,
        {
            student_ulid: student.ulid,
            class_number: form.class_number === '' ? null : form.class_number,
            enrolled_on: form.enrolled_on === '' ? null : form.enrolled_on,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                possibleDialogOpen.value = false;
            },
            onError: (errors) => {
                possibleError.value =
                    errors.student_ulid ?? errors.limit ?? 'Não foi possível usar o aluno.';
            },
            onFinish: () => {
                possibleBusy.value = false;
            },
        },
    );
}

// `limit` (App\Support\Limits\Limits::assertCanIncreaseFor) is never a field
// of the enrollment form — read through a string index the same way
// academic-years/Form.vue does for its own dynamic error keys.
const enrollmentLimitError = computed(() => (form.errors as Record<string, string>).limit);

// Correcting a student already enrolled. Kept separate from the enrollment
// form above so an open correction never clobbers a half-typed new student.
const editDialogOpen = ref(false);
const editingUlid = ref<string | null>(null);

// Derived from the props rather than held as a copy: managing the photo
// reloads the page data, and the open dialog has to show the new photo.
const editingStudent = computed<Student | null>(
    () => props.students.find((s) => s.ulid === editingUlid.value) ?? null,
);

const editForm = useForm<{
    name: string;
    class_number: number | string;
    enrolled_on: string;
}>({
    name: '',
    class_number: '',
    enrolled_on: '',
});

function openEdit(student: Student): void {
    editingUlid.value = student.ulid;
    editForm.clearErrors();
    // A student imported without an identity has no name to offer — the field
    // starts empty rather than pre-filled with the "(sem identidade)" marker.
    editForm.name = student.has_identity ? student.name : '';
    editForm.class_number = student.class_number ?? '';
    editForm.enrolled_on = student.enrolled_on;
    editDialogOpen.value = true;
}

function submitEdit(): void {
    if (editingUlid.value === null) {
        return;
    }

    editForm.put(
        `/classes/${props.schoolClass.ulid}/students/${editingUlid.value}`,
        {
            preserveScroll: true,
            onSuccess: () => {
                editDialogOpen.value = false;
                editingUlid.value = null;
            },
        },
    );
}

// The photo is its own request, sent as soon as a file is chosen: an upload and
// a data edit fail in different ways, and a rejected image must not throw away
// a name the teacher has just corrected.
const photoInput = ref<HTMLInputElement | null>(null);
const studentPhotoForm = useForm<{ photo: File | null }>({ photo: null });

async function onStudentPhotoChange(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    if (file === null || editingUlid.value === null) {
        return;
    }

    studentPhotoForm.clearErrors();

    // Validated and, where possible, shrunk client-side first — most phone
    // photos are far bigger than an avatar needs, and this is what keeps a
    // 12 MB original from ever reaching the network at all. The backend
    // still validates everything again on arrival; this only saves a round
    // trip for the common case.
    const prepared = await preparePhotoForUpload(file);

    if (!prepared.ok) {
        studentPhotoForm.setError('photo', prepared.message);

        if (photoInput.value) {
            photoInput.value.value = '';
        }

        return;
    }

    studentPhotoForm.photo = prepared.file;
    studentPhotoForm.post(
        `/classes/${props.schoolClass.ulid}/students/${editingUlid.value}/photo`,
        {
            forceFormData: true,
            preserveScroll: true,
            // Always clear the file input, so picking the same file again after
            // a rejection still fires a change event.
            onFinish: () => {
                studentPhotoForm.photo = null;

                if (photoInput.value) {
                    photoInput.value.value = '';
                }
            },
        },
    );
}

function removeStudentPhoto(): void {
    if (editingUlid.value === null) {
        return;
    }

    if (!confirm('Remover a fotografia deste aluno?')) {
        return;
    }

    router.delete(
        `/classes/${props.schoolClass.ulid}/students/${editingUlid.value}/photo`,
        { preserveScroll: true },
    );
}

/**
 * Quem já está a ser removido não volta a ser pedido.
 *
 * O botão ficava ativo enquanto o DELETE ia a caminho, e o segundo clique
 * pedia a remoção de uma inscrição que o primeiro já tinha apagado — que o
 * servidor deixou de responder com um 404, mas que continua a ser um pedido
 * que nunca devia ter partido. É o ULID e não o índice da linha: a pauta
 * volta a ser desenhada quando a resposta chega.
 */
const removing = ref<Set<string>>(new Set());

/**
 * O que a remoção apaga, por palavras. As etiquetas vêm do servidor
 * (EnrollmentHistory) e são todas femininas — «observações nos elementos de
 * avaliação», «exceções à aplicação de adaptações» —, por isso a frase não precisa de
 * concordar com nada.
 */
function discardsPhrase(discards: string[]): string {
    return discards.map((label) => `as ${label}`).join(' e ');
}

function capitalised(text: string): string {
    return `${text.charAt(0).toUpperCase()}${text.slice(1)}`;
}

/**
 * Sessão de suporte técnico: remover um aluno que levaria consigo texto do
 * professor (observações, exceções à aplicação de adaptações) recusa no servidor
 * (EnrollmentController::destroy). O botão fica desativado, e não escondido,
 * com a razão; remover um aluno sem essa história continua possível.
 */
function removalBlockedBySupportSession(student: Student): boolean {
    return impersonating.value && student.can_be_removed && student.removal_discards.length > 0;
}

/**
 * A razão dita UMA vez, à vista, junto à tabela: o `title` de um botão
 * desativado não aparece (sem eventos do ponteiro) nem num ecrã tátil. Os
 * botões desativados por esta razão apontam-lhe com `aria-describedby`.
 */
const supportRemovalNoticeId = useId();
const hasRemovalBlockedBySupportSession = computed(
    () => canManageRoster.value && props.students.some((student) => removalBlockedBySupportSession(student)),
);

function removeButtonLabel(student: Student): string {
    if (!student.can_be_removed) {
        return `${student.name} não pode ser removido: já tem registos pedagógicos nesta turma`;
    }

    if (removalBlockedBySupportSession(student)) {
        return `Remover ${student.name} da turma: não disponível numa sessão de suporte técnico, porque apagaria ${discardsPhrase(student.removal_discards)}`;
    }

    return student.removal_discards.length > 0
        ? `Remover ${student.name} da turma (apaga ${discardsPhrase(student.removal_discards)})`
        : `Remover ${student.name} da turma`;
}

function removeButtonTitle(student: Student): string {
    if (!student.can_be_removed) {
        return 'Já tem registos pedagógicos nesta turma — os dados são preservados';
    }

    if (removalBlockedBySupportSession(student)) {
        return `Não disponível numa sessão de suporte técnico: apagaria ${discardsPhrase(student.removal_discards)} deste aluno`;
    }

    return student.removal_discards.length > 0
        ? `Remover (apaga ${discardsPhrase(student.removal_discards)} deste aluno)`
        : 'Remover';
}

function remove(student: Student): void {
    if (removing.value.has(student.ulid) || removalBlockedBySupportSession(student)) {
        return;
    }

    const discards = student.removal_discards ?? [];

    const question =
        discards.length > 0
            ? `Remover ${student.name} da turma?\n\n${capitalised(discardsPhrase(discards))} sobre este aluno serão apagadas. Esta ação não pode ser desfeita.`
            : `Remover ${student.name} da turma?`;

    if (!confirm(question)) {
        return;
    }

    removing.value = new Set(removing.value).add(student.ulid);

    router.delete(`/classes/${props.schoolClass.ulid}/students/${student.ulid}`, {
        preserveScroll: true,
        ...(discards.length > 0 ? { data: { confirm_discard: true } } : {}),
        onFinish: () => {
            const pending = new Set(removing.value);
            pending.delete(student.ulid);
            removing.value = pending;
        },
    });
}

const importDialogOpen = ref(false);
const importForm = useForm<{ roster: File | null }>({
    roster: null,
});

function openImportDialog(): void {
    importForm.reset();
    importForm.clearErrors();
    importDialogOpen.value = true;
}

/**
 * «Escolher outro ficheiro», visto deste lado.
 *
 * Quem desiste da pré-visualização volta ao passo de onde saiu — o diálogo de
 * carregamento — e não apenas à turma com o botão algures no ecrã. O parâmetro
 * é apagado do URL a seguir, para que uma atualização da página não reabra um
 * diálogo que o professor entretanto fechou.
 *
 * São dois diálogos porque são dois pontos de partida: importar a lista da
 * turma, e corrigir as fotos de uma turma que já existe. Desistir de uma
 * correção de fotos e cair no diálogo do Excel seria mandar o professor
 * recomeçar por um sítio onde nunca esteve.
 */
onMounted(() => {
    const parameters = new URL(window.location.href).searchParams;

    if (parameters.has('fotos')) {
        openPhotoDialog();
    } else if (parameters.has('importar')) {
        openImportDialog();
    } else {
        return;
    }

    window.history.replaceState({}, '', window.location.pathname);
});

function onRosterFileChange(event: Event): void {
    importForm.roster = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function submitImport(): void {
    importForm.post(`/classes/${props.schoolClass.ulid}/roster-imports`, {
        forceFormData: true,
    });
}

const photoDialogOpen = ref(false);
const photoForm = useForm<{ photos: File | null }>({
    photos: null,
});

function openPhotoDialog(): void {
    photoForm.reset();
    photoForm.clearErrors();
    photoDialogOpen.value = true;
}

function onPhotosFileChange(event: Event): void {
    photoForm.photos = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function submitPhotos(): void {
    photoForm.post(`/classes/${props.schoolClass.ulid}/photos`, {
        forceFormData: true,
        onSuccess: () => {
            photoDialogOpen.value = false;
        },
    });
}

// ------------------------------------------------------------------
// Frequência da disciplina e resultado externo. Colocados DEPOIS de todos
// os outros formulários — nunca entre eles — para não deslocar o índice que
// `Show.test.ts` já usa para encontrar cada `useForm()` pela sua posição.
// ------------------------------------------------------------------

const today = new Date().toISOString().slice(0, 10);

const participationDialogOpen = ref(false);
const participatingStudent = ref<Student | null>(null);

const participationForm = useForm<{
    enrollment_id: number | null;
    effective_from: string;
    reason: string;
    reason_detail: string;
    note: string;
}>({
    enrollment_id: null,
    effective_from: today,
    reason: props.subjectParticipationReasons[0]?.value ?? '',
    reason_detail: '',
    note: '',
});

/** Abre o diálogo «Não frequenta a disciplina» — de novo, ou para corrigir
 * a janela já em vigor (§ MarkNotAttendingSubject: mesma data == correção). */
function openMarkNotAttending(student: Student): void {
    participatingStudent.value = student;
    participationForm.clearErrors();
    participationForm.enrollment_id = student.id;
    participationForm.effective_from = student.subject_participation?.effective_from ?? today;
    participationForm.reason = student.subject_participation?.reason ?? props.subjectParticipationReasons[0]?.value ?? '';
    participationForm.reason_detail = student.subject_participation?.reason_detail ?? '';
    participationForm.note = student.subject_participation?.note ?? '';
    participationDialogOpen.value = true;
}

function submitMarkNotAttending(): void {
    participationForm.post(`/classes/${props.schoolClass.ulid}/participations`, {
        preserveScroll: true,
        onSuccess: () => {
            participationDialogOpen.value = false;
        },
    });
}

const reactivateDialogOpen = ref(false);
const reactivatingStudent = ref<Student | null>(null);

const reactivateForm = useForm<{ enrollment_id: number | null; effective_from: string }>({
    enrollment_id: null,
    effective_from: today,
});

function openReactivate(student: Student): void {
    reactivatingStudent.value = student;
    reactivateForm.clearErrors();
    reactivateForm.enrollment_id = student.id;
    reactivateForm.effective_from = today;
    reactivateDialogOpen.value = true;
}

function submitReactivate(): void {
    reactivateForm.post(`/classes/${props.schoolClass.ulid}/participations/reactivations`, {
        preserveScroll: true,
        onSuccess: () => {
            reactivateDialogOpen.value = false;
        },
    });
}

const resultDialogOpen = ref(false);
const resultStudent = ref<Student | null>(null);

const resultForm = useForm<{
    enrollment_id: number | null;
    origin: string;
    recorded_on: string;
    level_code: string;
    numeric_value: string;
}>({
    enrollment_id: null,
    origin: '',
    recorded_on: today,
    level_code: '',
    numeric_value: '',
});

/** Abre o diálogo do resultado externo — vazio, ou a corrigir o que já
 * existe (§ RecordExternalSubjectResult: mesmo período == correção). */
function openRecordResult(student: Student): void {
    resultStudent.value = student;
    resultForm.clearErrors();
    resultForm.enrollment_id = student.id;
    resultForm.origin = student.external_result?.origin ?? '';
    resultForm.recorded_on = student.external_result?.recorded_on ?? today;
    resultForm.level_code = student.external_result?.level_code ?? '';
    resultForm.numeric_value = student.external_result?.numeric_value ?? '';
    resultDialogOpen.value = true;
}

function submitRecordResult(): void {
    resultForm.post(`/classes/${props.schoolClass.ulid}/external-results`, {
        preserveScroll: true,
        onSuccess: () => {
            resultDialogOpen.value = false;
        },
    });
}

function deleteResult(student: Student): void {
    if (student.external_result === null) {
        return;
    }

    if (!confirm(`Remover o resultado externo de ${student.name}?`)) {
        return;
    }

    router.delete(`/classes/${props.schoolClass.ulid}/external-results/${student.external_result.ulid}`, {
        preserveScroll: true,
    });
}

// Os atalhos da turma, pelo momento em que se usam. A ordem dentro de cada grupo é a do servidor.
const DAILY_SHORTCUTS = ['lessons', 'records', 'interventions'];
const shortcutGroups = computed(() =>
    [
        { key: 'daily', label: 'Dia a dia', items: (props.shortcuts ?? []).filter((shortcut) => DAILY_SHORTCUTS.includes(shortcut.key)) },
        { key: 'assessment', label: 'Avaliação', items: (props.shortcuts ?? []).filter((shortcut) => !DAILY_SHORTCUTS.includes(shortcut.key)) },
    ].filter((group) => group.items.length > 0),
);
</script>

<template>
    <Head :title="schoolClass.label" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <ScheduleChangeNotice />

        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="schoolClass.label"
                :description="`${schoolClass.subject} · ${schoolClass.academic_year}`"
            />
            <div class="flex flex-col items-end gap-1.5">
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <template v-if="!schoolClass.archived">
                        <Button
                            v-if="canUpdate && schoolClass.status === 'preparation'"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="min-h-11 sm:min-h-9"
                            @click="activateClass"
                        >
                            Ativar turma
                        </Button>
                        <Button v-if="canUpdate" as-child variant="outline" size="sm">
                            <Link
                                :href="`/classes/${schoolClass.ulid}/edit`"
                                :aria-label="`Editar turma ${schoolClass.label}`"
                            >
                                <Pencil class="size-4" /> Editar turma
                            </Link>
                        </Button>
                        <!-- Posição secundária, de propósito (§11): a ação
                             visível para uma turma ativa ou em preparação é
                             arquivar, nunca eliminar. -->
                        <Button
                            v-if="canUpdate && (schoolClass.status === 'preparation' || schoolClass.status === 'active')"
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="archiveClass"
                        >
                            <Archive class="size-4" /> Arquivar turma
                        </Button>
                        <!-- «Eliminar definitivamente» não é uma ação à vista numa turma
                             nova: vive no menu ⋯, a um gesto de distância. -->
                        <DropdownMenu v-if="schoolClass.can_delete_in_preparation">
                            <DropdownMenuTrigger as-child>
                                <Button type="button" variant="outline" size="sm" class="min-h-11 sm:min-h-9" aria-label="Mais ações da turma" data-test="class-more-actions">
                                    <Ellipsis class="size-4" aria-hidden="true" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem class="min-h-11 cursor-pointer text-destructive focus:text-destructive" data-test="delete-class-item" @select="deleteClassDialogOpen = true">
                                    <Trash2 class="size-4" /> Eliminar definitivamente
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </template>
                    <template v-else>
                        <Button v-if="canRestore" type="button" variant="outline" size="sm" class="min-h-11 sm:min-h-9" @click="restoreClass">
                            <ArchiveRestore class="size-4" /> Restaurar turma
                        </Button>
                        <Button
                            v-if="schoolClass.is_eligible_for_deletion"
                            type="button"
                            variant="destructive"
                            size="sm"
                            @click="deleteClassDialogOpen = true"
                        >
                            <Trash2 class="size-4" /> Eliminar definitivamente
                        </Button>
                    </template>
                    <Badge v-if="schoolClass.is_support_class" variant="outline">
                        Turma de apoio
                    </Badge>
                    <Badge v-if="!schoolClass.archived" variant="secondary" :class="statusToneClasses(schoolClass.status)">{{
                        schoolClass.status_label
                    }}</Badge>
                </div>
                <p
                    v-if="restoreRefusal"
                    role="alert"
                    class="max-w-xs text-right text-sm text-destructive"
                    data-test="restore-refusal"
                >
                    {{ restoreRefusal }}
                </p>
                <p
                    v-if="!schoolClass.archived && schoolClass.status === 'preparation'"
                    class="max-w-xs text-right text-xs text-muted-foreground"
                    data-test="activation-hint"
                >
                    Em preparação: pode inscrever alunos e configurar a turma. «Ativar turma» só muda o estado, para quando começar a trabalhar com ela — não apaga nem altera nada.
                </p>
                <p v-if="schoolClass.archived" class="text-xs text-muted-foreground">
                    Arquivada
                    <template v-if="schoolClass.retention_elapsed">
                        · Elegível para eliminação definitiva
                    </template>
                    <template v-else-if="schoolClass.eligible_for_deletion_at">
                        · Elegível para eliminação definitiva a partir de
                        {{ formatDate(schoolClass.eligible_for_deletion_at) }}
                    </template>
                </p>
            </div>
        </div>

        <!-- O trabalho de hoje antes da configuração. Sem alunos, a inscrição
             é o passo seguinte e este bloco não aparece. -->
        <ClassRightNow
            v-if="rightNow && !rosterIsEmpty"
            :right-now="rightNow"
        />

        <!-- Atalhos em dois grupos e sem caixa: a ação principal da ficha é a de
             «Agora nesta turma», por cima. -->
        <nav
            v-if="shortcuts?.length"
            aria-label="Atalhos da turma"
            class="space-y-1 border-y border-border py-2"
            data-test="class-shortcuts"
        >
            <div
                v-for="group in shortcutGroups"
                :key="group.key"
                class="flex flex-col sm:flex-row sm:items-baseline sm:gap-2"
                :data-test="`shortcut-group-${group.key}`"
            >
                <p :id="`shortcut-group-${group.key}`" class="shrink-0 text-xs text-muted-foreground sm:w-20">
                    {{ group.label }}
                </p>
                <ul class="flex flex-wrap gap-x-1" :aria-labelledby="`shortcut-group-${group.key}`">
                    <li v-for="shortcut in group.items" :key="shortcut.key">
                        <Button as-child variant="ghost" size="sm" class="min-h-11 px-2 text-primary hover:text-primary md:min-h-9">
                            <Link :href="shortcut.href" :data-test="`shortcut-${shortcut.key}`">{{ shortcut.label }}</Link>
                        </Button>
                    </li>
                </ul>
            </div>
        </nav>

        <p v-if="othersWork" class="text-sm text-muted-foreground" data-test="others-work-entry">
            <Link
                :href="othersWork.href"
                class="inline-flex min-h-11 items-center font-medium text-foreground underline underline-offset-4 sm:min-h-0"
                >{{ othersWork.label }}</Link
            >
            · {{ othersWorkWhen }}
        </p>

        <p
            v-if="profileRefusal"
            role="alert"
            data-testid="profile-refusal"
            class="text-sm font-medium text-destructive"
        >
            {{ profileRefusal }}
        </p>

        <div v-if="schoolClass.profile_name" class="space-y-3">
            <p class="text-sm text-muted-foreground">
                Avaliada por:
                <span class="font-medium text-foreground">{{
                    schoolClass.profile_name
                }}</span>
                <template v-if="schoolClass.profile">
                    · versão {{ schoolClass.profile.version_number
                    }}<template v-if="schoolClass.profile.scale_name">
                        · {{ schoolClass.profile.scale_name }}</template
                    >
                </template>
            </p>
            <p
                v-if="schoolClass.can_apply_profile && (schoolClass.domains_outside_count ?? 0) > 0"
                class="text-sm text-muted-foreground"
                data-testid="domain-reassociation-entry"
            >
                Há elementos de avaliação associados a domínios fora do
                cálculo do período.
                <Link
                    :href="`/classes/${schoolClass.ulid}/domain-reassociation`"
                    class="inline-flex min-h-11 items-center font-medium text-foreground underline underline-offset-4 sm:min-h-0"
                    >Associar elementos aos domínios do perfil</Link
                >
            </p>
            <div
                v-if="schoolClass.profile_update"
                data-testid="profile-update"
                class="flex flex-col gap-3 rounded-md border border-border bg-muted/40 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="text-muted-foreground">
                    Existe uma versão mais recente deste perfil: versão
                    {{ schoolClass.profile_update.version_number
                    }}<template v-if="schoolClass.profile_update.scale_name"
                        >, {{ schoolClass.profile_update.scale_name }}</template
                    >. A turma continua na versão
                    {{ schoolClass.profile?.version_number }} até rever e
                    aplicar as alterações.
                </p>
                <Button
                    as-child
                    variant="outline"
                    class="min-h-11 shrink-0"
                >
                    <Link :href="schoolClass.profile_update.review_url"
                        >Rever e aplicar alterações</Link
                    >
                </Button>
            </div>
            <p
                v-else-if="schoolClass.profile_update_blocked"
                data-testid="profile-update-blocked"
                class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground"
            >
                Existe uma versão mais recente deste perfil (versão
                {{ schoolClass.profile_update_blocked.version_number }}). Só o
                professor titular pode aplicar uma nova versão.
            </p>
            <div v-if="canChangeProfile" data-testid="change-profile">
                <Button
                    v-if="!changingProfile"
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    @click="changingProfile = true"
                    >Mudar de perfil</Button
                >
                <form
                    v-else
                    class="space-y-2"
                    @submit.prevent="assignProfile"
                >
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <select
                            v-model.number="profileForm.assessment_profile_version_id"
                            aria-label="Novo perfil de avaliação"
                            class="min-h-11 w-full min-w-0 rounded-md border border-border bg-background px-3 text-sm text-foreground sm:w-auto sm:max-w-xl"
                        >
                            <option :value="null" disabled>Escolher perfil…</option>
                            <optgroup
                                v-for="entry in profileGroups"
                                :key="entry.group"
                                :label="entry.title"
                            >
                                <option
                                    v-for="profile in entry.options"
                                    :key="profile.version_id"
                                    :value="profile.version_id"
                                    :disabled="profile.is_current"
                                >
                                    {{ profile.label
                                    }}{{ profile.is_current ? ' (atual)' : '' }}
                                </option>
                            </optgroup>
                        </select>
                        <div class="flex gap-2">
                            <Button
                                type="submit"
                                class="min-h-11"
                                :disabled="
                                    profileForm.processing ||
                                    profileForm.assessment_profile_version_id === null
                                "
                                >{{ gradeLevelChosen ? 'Mudar na mesma' : 'Mudar' }}</Button
                            >
                            <Button
                                type="button"
                                variant="ghost"
                                class="min-h-11"
                                @click="cancelChangeProfile"
                                >Cancelar</Button
                            >
                        </div>
                    </div>
                    <p
                        v-if="gradeLevelChosen"
                        role="alert"
                        data-testid="grade-level-note"
                        class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <TriangleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" />O perfil escolhido é do
                        {{ gradeLevelChosen.grade_levels_label }} ano de escolaridade, e esta turma é do
                        {{ withoutYearWord(schoolClass.grade_level ?? '') }} ano. Confirme que é este o perfil que pretende.
                    </p>
                    <p
                        v-if="otherSubjectChosen"
                        data-testid="other-subject-note"
                        class="rounded-md border border-sky-300 bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                    >
                        <TriangleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" />Este perfil é de outra disciplina, com outros domínios.
                        Os elementos de avaliação desta turma estão associados
                        aos domínios de {{ schoolClass.subject }} e deixam de
                        contar para as propostas até serem associados aos
                        domínios do novo perfil. Nada é apagado: ao voltar ao
                        perfil anterior, voltam a contar. Depois da mudança, pode associar os elementos aos novos domínios de uma só vez, numa página própria que mostra o impacto antes de confirmar.
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Se a turma já tem classificações, o passo seguinte
                        mostra o impacto da mudança e pede um motivo antes de
                        confirmar.
                    </p>
                </form>
            </div>
        </div>
        <div
            v-else
            class="space-y-2 rounded-md border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
        >
            <p>Esta turma ainda não tem perfil de avaliação associado.</p>
            <p
                v-if="schoolClass.can_apply_profile === false"
                data-testid="profile-assign-blocked"
                class="text-xs"
            >
                Só o professor titular pode aplicar uma nova versão.
            </p>
            <form
                v-else-if="availableProfiles.length"
                class="flex flex-wrap items-center gap-2"
                @submit.prevent="assignProfile"
            >
                <select
                    v-model.number="profileForm.assessment_profile_version_id"
                    class="h-9 rounded-md border border-sky-300 bg-white px-3 text-sm text-foreground dark:border-sky-900 dark:bg-background"
                >
                    <option :value="null" disabled>Escolher perfil…</option>
                    <optgroup
                        v-for="entry in profileGroups"
                        :key="entry.group"
                        :label="entry.title"
                    >
                        <option
                            v-for="profile in entry.options"
                            :key="profile.version_id"
                            :value="profile.version_id"
                        >
                            {{ profile.label }}
                        </option>
                    </optgroup>
                </select>
                <Button
                    type="submit"
                    size="sm"
                    :disabled="profileForm.processing"
                    >{{ gradeLevelChosen ? 'Associar na mesma' : 'Associar' }}</Button
                >
                <p
                    v-if="gradeLevelChosen"
                    role="alert"
                    data-testid="grade-level-note"
                    class="basis-full text-xs font-medium"
                >
                    <TriangleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" />O perfil escolhido é do
                    {{ gradeLevelChosen.grade_levels_label }} ano de escolaridade, e esta turma é do
                    {{ withoutYearWord(schoolClass.grade_level ?? '') }} ano. Confirme que é este o perfil que pretende.
                </p>
                <p
                    v-if="otherSubjectChosen"
                    data-testid="other-subject-note"
                    class="basis-full text-xs"
                >
                    <TriangleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" />Este perfil é de outra disciplina, com outros domínios. Os
                    elementos de avaliação desta turma estão associados aos
                    domínios de {{ schoolClass.subject }} e deixam de contar
                    para as propostas até serem associados aos domínios do novo
                    perfil. Depois da mudança, pode associá-los de uma só vez numa página própria.
                </p>
                <!-- Só há perfis de outras disciplinas: o caminho para criar um desta, com
                     o regresso à turma (ensaio de 31/12/2026). -->
                <p
                    v-if="canManageProfiles && !availableProfiles.some((profile) => profile.same_subject)"
                    class="basis-full text-xs"
                    data-test="no-same-subject-profile"
                >
                    Ainda não há um perfil de {{ schoolClass.subject }} disponível.
                    <Link href="/assessment-profiles" class="font-medium underline" data-test="profiles-from-class" @click="rememberClassForProfile">Criar ou reutilizar um perfil</Link>
                </p>
            </form>
            <p v-else-if="canUpdate" class="text-xs" data-test="no-available-profiles">
                Não há perfis disponíveis para este ano letivo nem para {{ schoolClass.subject }}<template v-if="profilesInPreparation"> (há perfis ainda em preparação)</template>.
                <template v-if="canManageProfiles">
                    <!-- Ao sair por aqui fica uma tarefa em espera: depois de «Tornar disponível»,
                         a faixa oferece o regresso à turma (ensaio de 31/12/2026). -->
                    <Link href="/assessment-profiles" class="font-medium underline" data-test="profiles-from-class" @click="rememberClassForProfile">
                        {{ profilesInPreparation ? 'Tornar um perfil disponível' : 'Criar ou reutilizar um perfil' }}
                    </Link>
                </template>
                <template v-else>Peça ao responsável da organização que o torne disponível.</template>
            </p>
        </div>

        <!-- Horário, grupos e alunos num só bloco: enquanto a turma não tem alunos, a
             inscrição vem primeiro (na própria estrutura, para o teclado e o leitor de
             ecrã seguirem a mesma ordem) — o horário e os grupos esperam por eles.
             Com alunos, a ordem é a de sempre. -->
        <div class="flex flex-col gap-6" data-test="class-setup-blocks">
        <template v-for="block in setupBlocks" :key="block">
        <template v-if="block === 'schedule'">
        <div v-if="recurringLessonSlots != null && !schoolClass.archived && canUpdate" id="horario">
            <LessonScheduleEditor
                :class-id="schoolClass.id"
                :slots="recurringLessonSlots"
                :groups="classGroups ?? []"
                :default-validity="scheduleDefaultValidity"
            />
        </div>

        <!-- Quem só observa a turma, ou uma turma arquivada, lê o horário e os grupos, sem os editores. -->
        <section
            v-if="!canUpdate && ((recurringLessonSlots?.length ?? 0) > 0 || (classGroups?.length ?? 0) > 0)"
            class="space-y-2 rounded-lg border border-border p-4"
            data-test="schedule-readonly"
        >
            <template v-if="recurringLessonSlots?.length">
                <h2 class="text-sm font-semibold">Horário</h2>
                <ul class="text-sm text-muted-foreground">
                    <li v-for="slot in recurringLessonSlots" :key="slot.ulid">
                        {{ weekdayNames[slot.day_of_week - 1] }}, {{ slot.starts_at }}–{{ slot.ends_at }}<template v-if="slot.class_group_label"> · {{ slot.class_group_label }}</template>
                    </li>
                </ul>
            </template>
            <template v-if="classGroups?.length">
                <h2 class="text-sm font-semibold">Grupos</h2>
                <ul class="text-sm text-muted-foreground">
                    <li v-for="group in classGroups.filter((item) => !item.archived)" :key="group.ulid">{{ group.label }} · {{ group.members_count }} alunos</li>
                </ul>
            </template>
        </section>

        <!--
            Entre o Horário e os Alunos, encostada aos dois: os grupos saem da
            relação de turma e servem os tempos do horário, e é entre essas
            duas coisas que se lêem. Aparece pelo mesmo sinal que o editor de
            horário — sem o módulo das aulas, não há tempos onde usar um grupo.
        -->
        <ClassGroupsSection
            v-if="classGroups != null && !schoolClass.archived && canUpdate"
            id="grupos"
            :class-ulid="schoolClass.ulid"
            :groups="classGroups"
            :students="students"
            :default-date="classGroupsDefaultDate ?? ''"
        />
        </template>

        <!-- Uma turma arquivada não recebe alunos pela interface: tem de ser
             restaurada primeiro. (O servidor, hoje, não o recusa — ver nota
             do E12; isto é apresentação.) -->
        <section v-else-if="!schoolClass.archived && canManageRoster" class="space-y-3" data-test="add-students-section">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold">{{ rosterIsEmpty ? 'Alunos' : 'Adicionar aluno' }}</h2>
                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="students.length"
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="openPhotoDialog"
                    >
                        <FileUp class="size-4" /> Adicionar ou corrigir fotos
                    </Button>
                    <!-- Também depois de escolher «Adicionar um a um» numa turma vazia:
                         a outra porta não desaparece por se ter aberto esta. -->
                    <Button
                        v-if="!rosterIsEmpty || manualEntryOpen"
                        type="button"
                        variant="outline"
                        size="sm"
                        class="min-h-11 sm:min-h-9"
                        @click="openImportDialog"
                    >
                        <FileUp class="size-4" /> Importar lista
                    </Button>
                    <!-- Navegação pura, nunca uma submissão: a importação da
                         lista e das fotos já deixam o professor de volta
                         nesta página, sem um sinal explícito de «terminei».
                         Este botão é esse sinal — um gesto de saída, não uma
                         mutação de dados. -->
                    <Button v-if="students.length" as-child variant="outline" size="sm" class="min-h-11 sm:min-h-9">
                        <Link href="/classes">
                            Concluir
                        </Link>
                    </Button>
                </div>
            </div>
            <!-- Turma normal ainda sem alunos: trazer os que transitam de uma
                 turma anterior do professor (o mesmo aluno, inscrição nova). -->
            <PreviousClassStudentsPicker
                v-if="previousClasses.length && !students.length && !schoolClass.is_support_class"
                :class-ulid="schoolClass.ulid"
                :classes="previousClasses"
            />
            <!-- Turma sem alunos: duas portas, sem mais nada à frente. -->
            <EmptyState
                v-if="rosterIsEmpty && !manualEntryOpen"
                title="Esta turma ainda não tem alunos."
                description="Importe a lista da turma (Excel do Inovar) ou adicione os alunos um a um."
                data-test="roster-empty"
            >
                <template #action>
                    <div class="flex flex-wrap justify-center gap-2">
                        <Button type="button" class="min-h-11" data-test="roster-import" @click="openImportDialog">
                            <FileUp class="size-4" /> Importar lista
                        </Button>
                        <Button type="button" variant="outline" class="min-h-11" data-test="roster-add-one" @click="openManualEntry">
                            <UserPlus class="size-4" /> Adicionar um a um
                        </Button>
                    </div>
                </template>
            </EmptyState>
            <!-- A pesquisa de alunos existentes só serve a quem já os tem (as suas
                 turmas, os que acompanha); uma turma de apoio vive dela. -->
            <ExistingStudentPicker
                v-if="!impersonating && !schoolClass.archived && showManualEntry && (canReuseStudents || schoolClass.is_support_class)"
                :class-ulid="schoolClass.ulid"
            />
            <p
                v-if="!impersonating && !schoolClass.archived && showManualEntry && (canReuseStudents || schoolClass.is_support_class)"
                class="text-xs font-medium text-muted-foreground"
            >
                Aluno ainda não existe no Lapispro? Adicione-o como novo:
            </p>
            <!-- Os modelos do Inovar (EB058e, EB019) explicam-se nos diálogos de
                 «Importar lista» e «Adicionar ou corrigir fotos». Aqui ficavam entre
                 «Adicione-o como novo:» e o formulário manual, e numa turma vazia
                 sem nenhum botão de importação à vista (ensaio de 31/12/2026). -->
            <form
                v-if="showManualEntry"
                class="grid items-end gap-3 rounded-lg border border-border p-4 sm:grid-cols-[1fr_6rem_auto_auto]"
                @submit.prevent="enroll"
            >
                <div class="grid gap-1.5">
                    <Label for="name" class="text-xs">Nome</Label>
                    <Input
                        id="name"
                        v-model="form.name"
                        placeholder="Nome do aluno"
                    />
                    <InputError :message="form.errors.name ?? (form.errors as Record<string, string | undefined>).possible_duplicates" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="class_number" class="text-xs">N.º</Label>
                    <Input
                        id="class_number"
                        v-model.number="form.class_number"
                        type="number"
                        min="1"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="enrolled_on" class="text-xs">Entrada</Label>
                    <Input
                        id="enrolled_on"
                        v-model="form.enrolled_on"
                        type="date"
                    />
                </div>
                <Button type="submit" data-emphasis="when-another" :disabled="form.processing"
                    ><UserPlus class="size-4" /> Inscrever</Button
                >
                <InputError :message="enrollmentLimitError" class="sm:col-span-4" />
            </form>
            <p v-if="showManualEntry" class="text-xs text-muted-foreground">
                O nome fica guardado de forma cifrada e separada. Só o código
                pseudónimo é usado no processamento por IA.
            </p>
            <PossibleStudentsDialog
                v-model:open="possibleDialogOpen"
                :candidates="possibleStudents"
                :busy="possibleBusy || form.processing"
                :error="possibleError"
                :can-use="!impersonating"
                @use="useExistingStudent"
                @create-new="createNewStudent(true)"
            />
        </section>
        </template>
        </div>

        <!--
          Dados administrativos: the school's own identifiers, kept out of the
          way. Optional everywhere in Lapispro — a class typed in by hand works
          without them — and needed the day somebody exports to INOVAR.
        -->
        <details v-if="students.length" class="rounded-lg border border-border">
            <summary class="cursor-pointer px-4 py-3 text-sm font-medium">
                Dados administrativos
                <span class="ml-1 font-normal text-muted-foreground">
                    · N.º de processo<template v-if="missingProcessNumbers > 0">
                        — {{ missingProcessNumbers }} por preencher</template
                    >
                </span>
            </summary>

            <div class="space-y-3 border-t border-border p-4">
                <p class="text-sm text-muted-foreground">
                    O N.º de processo é o identificador do aluno na escola.
                    Chega preenchido quando a turma é importada de uma Relação
                    de Turma (EB058e); de outro modo, pode escrevê-lo aqui. É
                    opcional — só a exportação para o INOVAR precisa dele.
                </p>

                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-1.5 font-medium">N.º</th>
                            <th class="py-1.5 font-medium">Aluno</th>
                            <th class="py-1.5 font-medium">N.º de processo</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr
                            v-for="student in students"
                            :key="`processo-${student.ulid}`"
                        >
                            <td
                                class="py-1.5 text-muted-foreground tabular-nums"
                            >
                                {{ student.class_number ?? '—' }}
                            </td>
                            <td class="py-1.5">{{ student.name }}</td>
                            <td class="py-1.5">
                                <!-- Text, never a number input: a leading zero is
                                     part of an identifier, and some schools use
                                     letters. -->
                                <input
                                    v-model="processNumbers[student.ulid]"
                                    type="text"
                                    maxlength="64"
                                    inputmode="text"
                                    class="w-40 rounded-md border border-border bg-background px-2 py-1 tabular-nums"
                                    :disabled="!canManageRoster"
                                    placeholder="—"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>

                <div v-if="canManageRoster" class="flex items-center justify-end gap-3">
                    <p
                        v-if="processNumberForm.recentlySuccessful"
                        class="text-sm text-emerald-600"
                    >
                        Guardado.
                    </p>
                    <Button
                        type="button"
                        :disabled="processNumberForm.processing"
                        @click="saveProcessNumbers"
                    >
                        Guardar N.º de processo
                    </Button>
                </div>
            </div>
        </details>

        <p
            v-if="students.length && hasRemovalBlockedBySupportSession"
            :id="supportRemovalNoticeId"
            class="text-sm text-muted-foreground"
            data-test="support-removal-notice"
        >
            Numa sessão de suporte técnico não é possível remover alunos com observações ou exceções à aplicação de adaptações registadas.
        </p>
        <section
            v-if="students.length"
            class="overflow-hidden rounded-lg border border-border"
        >
            <TableShell>
                <template #head>
                    <tr>
                        <th class="px-4 py-2.5 font-medium">N.º</th>
                        <th class="px-4 py-2.5 font-medium">Nome</th>
                        <th class="px-4 py-2.5 font-medium">Pseudónimo</th>
                        <th class="px-4 py-2.5 font-medium">Entrada</th>
                        <th class="px-4 py-2.5 text-right font-medium">
                            Ações
                        </th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="student in students" :key="student.ulid">
                        <td class="px-4 py-3 text-muted-foreground">
                            {{ student.class_number ?? '—' }}
                        </td>
                        <td class="px-4 py-3 font-medium">
                            <div class="flex items-center gap-2">
                                <StudentAvatar :photo-url="student.photo_url" :student-name="student.name" zoomable />
                                <div class="min-w-0">
                                    <span>{{ student.name }}</span>
                                    <!-- E13, D7: só a marca. O conteúdo está na «Evolução do aluno». -->
                                    <span
                                        v-if="student.accompanied"
                                        class="ml-2 inline-flex items-center rounded-full bg-muted px-2 py-0.5 text-xs font-normal text-muted-foreground"
                                        title="Tem acompanhamento — ver na Evolução do aluno"
                                        aria-label="Tem acompanhamento — ver na Evolução do aluno"
                                        data-testid="accompanied-marker"
                                    >
                                        acompanhado/a
                                    </span>
                                    <!-- Turma de apoio: de onde vem o aluno.
                                         Todas as origens, nunca uma escolhida. -->
                                    <p
                                        v-if="schoolClass.is_support_class && student.origins.length"
                                        class="text-xs font-normal text-muted-foreground"
                                    >
                                        <template v-for="(origin, index) in student.origins" :key="`${origin.label}-${index}`">
                                            <template v-if="index > 0"> · </template>{{ origin.label }}<template v-if="origin.class_number != null">, n.º {{ origin.class_number }}</template>
                                        </template>
                                    </p>
                                    <!-- Estado / Motivo / Desde / Resultado externo — a
                                         frequência da disciplina, ao lado do nome. -->
                                    <p
                                        v-if="student.subject_participation"
                                        class="text-xs font-normal text-muted-foreground"
                                    >
                                        Motivo: {{ student.subject_participation.reason_label }}<template v-if="student.subject_participation.reason_detail">, {{ student.subject_participation.reason_detail }}</template>
                                        · Desde {{ formatDate(student.subject_participation.effective_from) }}
                                        <template v-if="canManageSubjectParticipation">
                                            ·
                                            <button type="button" class="underline" @click="openMarkNotAttending(student)">Editar</button>
                                            ·
                                            <button type="button" class="underline" @click="openReactivate(student)">Reativar</button>
                                        </template>
                                    </p>
                                    <p
                                        v-if="student.external_result"
                                        class="text-xs font-normal text-muted-foreground"
                                    >
                                        Resultado externo: {{ student.external_result.level_code ?? student.external_result.numeric_value }}
                                        ({{ student.external_result.origin }}, {{ formatDate(student.external_result.recorded_on) }})
                                        <template v-if="canManageSubjectParticipation">
                                            ·
                                            <button type="button" class="underline" @click="openRecordResult(student)">Editar</button>
                                        </template>
                                    </p>
                                </div>
                                <Badge
                                    v-if="student.is_late_entry"
                                    variant="outline"
                                    >ingresso tardio</Badge
                                >
                                <!-- Discreto de propósito: «não frequenta» não é
                                     uma falta nem um alarme, é um facto como
                                     outro qualquer sobre o aluno. -->
                                <Badge
                                    v-if="student.subject_participation"
                                    variant="secondary"
                                    :title="`Desde ${formatDate(student.subject_participation.effective_from)}`"
                                    >não frequenta {{ schoolClass.subject }}</Badge
                                >
                            </div>
                        </td>
                        <td
                            class="px-4 py-3 font-mono text-xs text-muted-foreground"
                        >
                            {{ student.pseudonym }}
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-muted-foreground">
                            {{ formatDate(student.enrolled_on) }}
                        </td>
                        <td class="px-4 py-3 text-right">
                            <div class="flex justify-end gap-1">
                                <Button
                                    v-if="canFollowUp"
                                    as-child
                                    variant="ghost"
                                    size="icon"
                                    class="size-11"
                                >
                                    <Link
                                        :href="`/classes/${schoolClass.ulid}/evolucao/${student.ulid}`"
                                        :aria-label="`Acompanhamento de ${student.name}`"
                                        title="Acompanhamento"
                                    >
                                        <Footprints class="size-4" />
                                    </Link>
                                </Button>
                                <Button
                                    v-if="canManageSubjectParticipation && !student.subject_participation"
                                    variant="ghost"
                                    size="icon"
                                    class="size-11"
                                    :aria-label="`Marcar ${student.name} como não frequentando ${schoolClass.subject}`"
                                    title="Marcar como não frequentando a disciplina"
                                    @click="openMarkNotAttending(student)"
                                >
                                    <ClipboardList class="size-4" />
                                </Button>
                                <Button
                                    v-if="canManageSubjectParticipation && !student.external_result"
                                    variant="ghost"
                                    size="icon"
                                    class="size-11"
                                    :aria-label="`Registar resultado externo de ${student.name}`"
                                    title="Registar resultado externo"
                                    @click="openRecordResult(student)"
                                >
                                    <FileUp class="size-4" />
                                </Button>
                                <Button
                                    v-if="canManageRoster"
                                    variant="ghost"
                                    size="icon"
                                    class="size-11"
                                    :aria-label="`Editar dados de ${student.name}`"
                                    title="Editar"
                                    @click="openEdit(student)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                                <!-- Desativado, e não escondido: um botão que
                                     desaparece deixa o professor a procurá-lo.
                                     O `title` diz porquê, e o `aria-label`
                                     leva a mesma razão a quem não vê o
                                     tooltip. -->
                                <Button
                                    v-if="canManageRoster"
                                    variant="ghost"
                                    size="icon"
                                    class="size-11"
                                    :disabled="
                                        !student.can_be_removed ||
                                        removalBlockedBySupportSession(student) ||
                                        removing.has(student.ulid)
                                    "
                                    :aria-label="removeButtonLabel(student)"
                                    :aria-describedby="removalBlockedBySupportSession(student) ? supportRemovalNoticeId : undefined"
                                    :title="removeButtonTitle(student)"
                                    @click="remove(student)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>
                        </td>
                    </tr>
                </template>
            </TableShell>
        </section>

        <!-- Um cartão, não um link solto: a caracterização pedagógica é um
             destino próprio da turma, e o resto da página já fala por
             cartões. -->
        <Card v-if="students.length">
            <CardHeader>
                <CardTitle class="text-sm font-medium">Caracterização pedagógica</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-muted-foreground">
                    Registe e acompanhe informação pedagógica relevante da turma e dos alunos.
                </p>
                <Button as-child variant="outline" size="sm" class="min-h-11 w-full sm:w-auto">
                    <Link :href="`/classes/${schoolClass.ulid}/characterisation`">Abrir caracterização</Link>
                </Button>
            </CardContent>
        </Card>

        <!-- O caderno da turma: privado de quem o escreve e sempre visível —
             não precisa de alunos. A contagem é só a dos registos de quem
             olha (o servidor não conta os de mais ninguém). -->
        <Card>
            <CardHeader>
                <CardTitle class="text-sm font-medium">Caderno da turma</CardTitle>
            </CardHeader>
            <CardContent class="space-y-3">
                <p class="text-sm text-muted-foreground">
                    Registo e consulta de observações, informações gerais e assuntos a acompanhar sobre a turma.
                </p>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm font-medium">
                        <template v-if="(notebook?.count ?? 0) === 0">Ainda não há registos neste caderno.</template>
                        <template v-else-if="notebook?.count === 1">1 registo</template>
                        <template v-else>{{ notebook?.count }} registos</template>
                    </p>
                    <Button as-child variant="outline" size="sm" class="min-h-11 w-full sm:w-auto">
                        <Link :href="`/classes/${schoolClass.ulid}/notebook`">Abrir caderno</Link>
                    </Button>
                </div>
            </CardContent>
        </Card>

        <!-- NOT DELETED, JUST NOT HERE ANY MORE. Folded away, because a
             teacher works with the class as it stands — but visible, so
             importing a roll that moves three students somewhere else does not
             read as three students having vanished. -->
        <details
            v-if="former_students.length || (enrollment_exception_history?.length ?? 0) > 0"
            class="rounded-lg border border-dashed border-border"
        >
            <summary
                class="cursor-pointer px-4 py-3 text-sm font-medium select-none"
            >
                Alunos que já não integram a turma
                <span v-if="former_students.length" class="ml-1 text-muted-foreground"
                    >· {{ former_students.length }}</span
                >
            </summary>

            <div class="border-t border-border px-4 py-3">
                <FormerStudentsPanel
                    :class-ulid="schoolClass.ulid"
                    :students="former_students"
                    :can-grant="canGrantEnrollmentExceptions"
                    :granted-by-owner-note="exceptionsAreGrantedByOwner"
                    :history="enrollment_exception_history"
                />
            </div>
        </details>

        <!-- O mesmo «Concluir» do topo, no fim da lista: numa turma de trinta
             alunos o de cima já saiu do ecrã. Navegação pura, mesmo destino. -->
        <div v-if="students.length && !schoolClass.archived && canManageRoster" class="flex justify-end">
            <Button as-child variant="outline" size="sm" class="min-h-11 w-full sm:w-auto">
                <Link href="/classes">Concluir</Link>
            </Button>
        </div>

        <ContextualHelp :articles="helpArticles ?? []" />

        <Dialog v-model:open="deleteClassDialogOpen">
            <DialogContent class="sm:max-w-md">
                <DialogHeader class="space-y-2">
                    <DialogTitle>Eliminar definitivamente esta turma?</DialogTitle>
                    <DialogDescription>
                        Esta ação não pode ser anulada. Os alunos partilhados
                        noutras turmas não serão eliminados.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button type="button" variant="outline" class="min-h-11" @click="deleteClassDialogOpen = false">Cancelar</Button>
                    <Button type="button" variant="destructive" class="min-h-11" :disabled="deletingClass" @click="deleteClassPermanently">
                        Eliminar definitivamente
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="editDialogOpen">
            <DialogContent>
                <form @submit.prevent="submitEdit">
                    <DialogHeader>
                        <DialogTitle>Editar dados do aluno</DialogTitle>
                        <DialogDescription>
                            O nome, o número e a data de entrada podem ser corrigidos. O
                            pseudónimo
                            <span class="font-mono">{{
                                editingStudent?.pseudonym
                            }}</span>
                            não muda, e todos os registos, avaliações e
                            intervenções continuam associados a este aluno.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label>Fotografia</Label>
                            <div class="flex items-center gap-4">
                                <img
                                    v-if="editingStudent?.photo_url"
                                    :src="editingStudent.photo_url"
                                    alt=""
                                    class="size-20 rounded-md border border-border object-cover"
                                />
                                <div
                                    v-else
                                    class="flex size-20 items-center justify-center rounded-md border border-dashed border-border text-center text-xs text-muted-foreground"
                                >
                                    Sem fotografia
                                </div>
                                <div class="grid gap-2">
                                    <input
                                        ref="photoInput"
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        class="text-sm file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-sm file:font-medium"
                                        :disabled="
                                            !editingStudent?.has_identity ||
                                            studentPhotoForm.processing
                                        "
                                        @change="onStudentPhotoChange"
                                    />
                                    <Button
                                        v-if="editingStudent?.photo_url"
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        class="justify-self-start text-destructive"
                                        @click="removeStudentPhoto"
                                    >
                                        Remover fotografia
                                    </Button>
                                </div>
                            </div>
                            <p
                                v-if="!editingStudent?.has_identity"
                                class="text-xs text-muted-foreground"
                            >
                                É preciso guardar primeiro o nome do aluno para
                                associar uma fotografia.
                            </p>
                            <p v-else class="text-xs text-muted-foreground">
                                JPG, PNG ou WEBP, até 5 MB. A fotografia é
                                opcional e guardada em armazenamento privado.
                            </p>
                            <InputError
                                :message="studentPhotoForm.errors.photo"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="edit-student-name">Nome</Label>
                            <Input
                                id="edit-student-name"
                                v-model="editForm.name"
                                autocomplete="off"
                                required
                            />
                            <InputError :message="editForm.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="edit-student-number">N.º</Label>
                            <Input
                                id="edit-student-number"
                                v-model="editForm.class_number"
                                type="number"
                                min="1"
                                max="65535"
                            />
                            <InputError
                                :message="editForm.errors.class_number"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="edit-student-enrolled-on"
                                >Data de entrada</Label
                            >
                            <Input
                                id="edit-student-enrolled-on"
                                v-model="editForm.enrolled_on"
                                type="date"
                                required
                            />
                            <InputError
                                :message="editForm.errors.enrolled_on"
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="editDialogOpen = false"
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" :disabled="editForm.processing">
                            Guardar alterações
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="importDialogOpen">
            <DialogContent>
                <form @submit.prevent="submitImport">
                    <DialogHeader>
                        <DialogTitle>Importar lista de turma</DialogTitle>
                        <DialogDescription
                            >Ficheiro Excel exportado do Inovar — modelo
                            EB058e. Depois de revista a lista, é possível associar
                            fotos num passo separado.</DialogDescription
                        >
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="roster-file">Ficheiro Excel</Label>
                            <FileInput
                                id="roster-file"
                                accept=".xls,.xlsx"
                                @change="onRosterFileChange"
                            />
                            <InputError :message="importForm.errors.roster" />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="submit" :disabled="importForm.processing"
                            >Continuar</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="photoDialogOpen">
            <DialogContent>
                <form @submit.prevent="submitPhotos">
                    <DialogHeader>
                        <DialogTitle>Adicionar ou corrigir fotos</DialogTitle>
                        <DialogDescription>
                            Ficheiro Word exportado do Inovar — modelo EB019.
                            Serve para adicionar fotos e para corrigir as que
                            ficaram erradas: a associação é revista antes de ser
                            aplicada, e nenhum aluno é eliminado nem recriado.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="class-photos-file"
                                >Ficheiro Word (fotos)</Label
                            >
                            <FileInput
                                id="class-photos-file"
                                accept=".doc,.docx"
                                @change="onPhotosFileChange"
                            />
                            <InputError :message="photoForm.errors.photos" />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="submit" :disabled="photoForm.processing">
                            Rever associação
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="participationDialogOpen">
            <DialogContent>
                <form @submit.prevent="submitMarkNotAttending">
                    <DialogHeader>
                        <DialogTitle
                            >{{ participatingStudent?.subject_participation ? 'Corrigir' : 'Marcar como não frequentando' }}
                            {{ schoolClass.subject }}</DialogTitle
                        >
                        <DialogDescription>
                            {{ participatingStudent?.name }} continua inscrito na turma — só deixa de ser
                            avaliado a {{ schoolClass.subject }} a partir da data indicada.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="participation-effective-from">A partir de</Label>
                            <Input
                                id="participation-effective-from"
                                v-model="participationForm.effective_from"
                                type="date"
                            />
                            <InputError :message="participationForm.errors.effective_from" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="participation-reason">Motivo</Label>
                            <select
                                id="participation-reason"
                                v-model="participationForm.reason"
                                class="h-10 w-full rounded-md border border-border bg-background px-3 text-sm"
                            >
                                <option v-for="reason in subjectParticipationReasons" :key="reason.value" :value="reason.value">
                                    {{ reason.label }}
                                </option>
                            </select>
                            <InputError :message="participationForm.errors.reason" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="participation-reason-detail">Detalhe (opcional)</Label>
                            <Input
                                id="participation-reason-detail"
                                v-model="participationForm.reason_detail"
                                maxlength="64"
                                placeholder="Ex.: PLNM"
                            />
                            <InputError :message="participationForm.errors.reason_detail" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="participation-note">Nota (opcional)</Label>
                            <Input id="participation-note" v-model="participationForm.note" maxlength="255" />
                            <InputError :message="participationForm.errors.note" />
                        </div>
                    </div>
                    <DialogFooter class="gap-2">
                        <Button type="button" variant="outline" class="min-h-11" @click="participationDialogOpen = false">
                            Cancelar
                        </Button>
                        <Button type="submit" class="min-h-11" :disabled="participationForm.processing">
                            Guardar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="reactivateDialogOpen">
            <DialogContent>
                <form @submit.prevent="submitReactivate">
                    <DialogHeader>
                        <DialogTitle>Voltar a frequentar {{ schoolClass.subject }}</DialogTitle>
                        <DialogDescription>
                            {{ reactivatingStudent?.name }} volta aos fluxos normais de avaliação de
                            {{ schoolClass.subject }} a partir da data indicada.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="reactivate-effective-from">A partir de</Label>
                            <Input
                                id="reactivate-effective-from"
                                v-model="reactivateForm.effective_from"
                                type="date"
                            />
                            <InputError :message="reactivateForm.errors.effective_from" />
                        </div>
                    </div>
                    <DialogFooter class="gap-2">
                        <Button type="button" variant="outline" class="min-h-11" @click="reactivateDialogOpen = false">
                            Cancelar
                        </Button>
                        <Button type="submit" class="min-h-11" :disabled="reactivateForm.processing">
                            Reativar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="resultDialogOpen">
            <DialogContent>
                <form @submit.prevent="submitRecordResult">
                    <DialogHeader>
                        <DialogTitle>Resultado externo — {{ schoolClass.subject }}</DialogTitle>
                        <DialogDescription>
                            {{ resultStudent?.name }}. Uma classificação obtida fora do sistema — indique pelo
                            menos o código de nível ou o valor numérico.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="result-origin">Origem</Label>
                            <Input id="result-origin" v-model="resultForm.origin" maxlength="64" placeholder="Ex.: PLNM" />
                            <InputError :message="resultForm.errors.origin" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="result-recorded-on">Data</Label>
                            <Input id="result-recorded-on" v-model="resultForm.recorded_on" type="date" />
                            <InputError :message="resultForm.errors.recorded_on" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="result-level-code">Código de nível</Label>
                            <Input id="result-level-code" v-model="resultForm.level_code" maxlength="16" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="result-numeric-value">Valor numérico</Label>
                            <Input id="result-numeric-value" v-model="resultForm.numeric_value" type="number" step="0.001" />
                            <!-- `scale_level_id` — o campo do lado do servidor
                                 quando nem o código nem o valor chegam — não é
                                 um campo deste formulário; lido por índice de
                                 string, como `enrollmentLimitError` já faz. -->
                            <InputError :message="(resultForm.errors as Record<string, string>).scale_level_id" />
                        </div>
                    </div>
                    <DialogFooter class="gap-2 sm:justify-between">
                        <Button
                            v-if="resultStudent?.external_result"
                            type="button"
                            variant="ghost"
                            class="min-h-11 text-destructive"
                            @click="resultStudent && deleteResult(resultStudent)"
                        >
                            Remover
                        </Button>
                        <div class="flex gap-2">
                            <Button type="button" variant="outline" class="min-h-11" @click="resultDialogOpen = false">
                                Cancelar
                            </Button>
                            <Button type="submit" class="min-h-11" :disabled="resultForm.processing">
                                Guardar
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
