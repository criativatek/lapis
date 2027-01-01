<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import type { PreviousSharedItem } from '@/components/accompaniment/AccompanimentBlock.vue';
import AccompanimentContinuityPanel from '@/components/accompaniment/AccompanimentContinuityPanel.vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import type { EnrollableClass } from '@/components/accompaniment/AddStudentToClass.vue';
import AddStudentToClass from '@/components/accompaniment/AddStudentToClass.vue';
import MeasureList from '@/components/accompaniment/MeasureList.vue';
import type { MeasureRow } from '@/components/accompaniment/MeasureList.vue';
import StudentGoalsSection from '@/components/accompaniment/StudentGoalsSection.vue';
import StudentNotebookSummary from '@/components/accompaniment/StudentNotebookSummary.vue';
import StudentProfileCard from '@/components/accompaniment/StudentProfileCard.vue';
import SynthesisPrepareForm from '@/components/accompaniment/SynthesisPrepareForm.vue';
import LinkedDirectRequests from '@/components/collaboration/LinkedDirectRequests.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { LinkedDirectRequest } from '@/lib/collaborationRequests';
import type { Continuity } from '@/lib/continuity';
import type { ObservationOptions, StudentGoal } from '@/lib/studentGoals';
import type { NotebookSummary } from '@/lib/studentNotebook';
import type { PedagogicalProfile, StudentProfile } from '@/lib/studentProfile';
import { synthesisDate } from '@/lib/syntheses';
import type { SynthesisPreset, SynthesisRow } from '@/lib/syntheses';

export type ClassRow = {
    label: string;
    subject: string;
    academic_year: string;
    /** Ano de escolaridade da turma (ex.: «7.º»), se registado. */
    grade_level?: string | null;
    /** Inscrição de hoje: ativa, numa turma não arquivada. */
    current?: boolean;
    status_label: string;
    teachers: string[];
    evolution_href: string | null;
};

export type HistoryRow = {
    ulid: string;
    professional: string;
    is_own: boolean;
    responsibility_label: string;
    starts_on: string;
    ends_on: string | null;
    current: boolean;
    shared_note: string | null;
    /** Só num acompanhamento terminado: o que partilhou item a item enquanto vigorava. */
    shared?: PreviousSharedItem[];
};

export type SupportRow = {
    weekday_label: string;
    start_time: string;
    end_time: string;
    modality_label: string | null;
    professional: string;
    is_own: boolean;
};

export type InterventionRow = {
    occurs_on: string;
    start_time: string;
    end_time: string;
    modality_label: string | null;
    status_label: string;
    professional: string;
    is_own: boolean;
    presence: string;
    presence_label: string;
    observation: string | null;
    next_steps: string | null;
    /** Diário com etiquetas (decisão 4): a apreciação da sessão sobre este aluno. */
    appraisal_label?: string | null;
    /** Os objetivos dele trabalhados na sessão (descrição só quando a pode ler). */
    worked_goals?: { description: string | null; area_label: string | null }[];
};

export type Props = {
    student: { ulid: string; identification: string; pseudonym: string };
    own: {
        ulid: string;
        responsibility_label: string;
        starts_on: string;
        ends_on: string | null;
        purpose: string | null;
        shared_note: string | null;
    };
    classes: ClassRow[];
    measures: MeasureRow[];
    /** «Medidas registadas nas turmas» (só leitura): as das turmas que quem lê pode ler. */
    classMeasures?: (MeasureRow & { can_open?: boolean })[];
    /** As turmas onde quem lê pode inscrever este aluno. */
    enrollableClasses?: EnrollableClass[];
    /** O mapa de adaptações ao processo de avaliação (incremento F): da turma e do acompanhamento. */
    assessmentAdaptations?: {
        designation: string;
        scope: string;
        anchor: 'class' | 'accompaniment';
        started_on: string | null;
        expected_end_on: string | null;
    }[];
    accompaniments: HistoryRow[];
    /** Apoios previstos e intervenções realizadas: a fatia DESTE aluno (incremento D). */
    supports?: SupportRow[];
    interventions?: InterventionRow[];
    area: { organization: boolean };
    canEditIdentification?: boolean;
    /** Continuidade (EE19): só quando o aluno tem acompanhamentos terminados. */
    continuity?: Continuity | null;
    /** Objetivos individuais (EE10) e as listas das observações em dois toques. */
    goals?: StudentGoal[];
    goalOptions?: ObservationOptions;
    /** Sínteses de avaliação do aluno (E13, decisão 1): rascunhos e finalizadas. */
    syntheses?: SynthesisRow[];
    synthesisPresets?: SynthesisPreset[];
    /** A ficha individual (contributo 1, decisão 5): o que o servidor acrescenta para o resumo. */
    profile?: StudentProfile;
    /** O perfil pedagógico (§10.20): interesses, potencialidades e atividades externas. */
    pedagogicalProfile?: PedagogicalProfile | null;
    /** A caderneta pedagógica (§10.22): os registos mais recentes que quem acompanha lê. */
    studentNotebook?: NotebookSummary | null;
    /** Os pedidos a colegas feitos a partir deste aluno (0.260.0): só para quem os fez. */
    directCollaborationRequests?: LinkedDirectRequest[];
};

const props = defineProps<Props>();

/**
 * Sessão de suporte técnico: esta página nem chega a abrir (área reservada,
 * EnforceSupportSessionReservedAreas responde 403). A marca fica como segunda defesa: se algum dia
 * abrir, não altera nada — nem inscreve o aluno numa turma (o servidor recusa na mesma,
 * SupportClassStudentController::store).
 */
const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));

/** As do acompanhamento (ligadas ao aluno); as das turmas leem-se à parte, só leitura. */
function accompanimentMeasures(rows: MeasureRow[]): MeasureRow[] {
    return rows.filter((row) => row.anchor === 'accompaniment');
}

const classMeasureLinks = computed(() => {
    const seen = new Map<string, { ulid: string; label: string }>();

    for (const row of props.classMeasures ?? []) {
        if (row.can_open && row.class_ulid && !seen.has(row.class_ulid)) {
            seen.set(row.class_ulid, {
                ulid: row.class_ulid,
                label: row.class_label ?? 'a turma',
            });
        }
    }

    return [...seen.values()];
});

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}
</script>

<template>
    <!-- O título é genérico de propósito: o nome do aluno nunca vai para o título da página. -->
    <Head title="Aluno acompanhado" />

    <div class="mx-auto w-full max-w-3xl space-y-2 p-4">
        <PageHeader
            :title="student.identification"
            :description="`${own.responsibility_label} · desde ${date(own.starts_on)}`"
        >
            <template #actions>
                <Button
                    v-if="canEditIdentification"
                    as-child
                    variant="outline"
                    size="sm"
                    class="min-h-11"
                >
                    <Link
                        :href="`/acompanhamento/alunos/${student.ulid}/identificacao`"
                        >Identificação</Link
                    >
                </Button>
                <!-- Pedidos de colaboração (E14): a partir da ficha, com o acompanhamento como contexto. -->
                <Button as-child variant="outline" size="sm" class="min-h-11">
                    <Link
                        :href="`/colaboracao/alunos/${student.ulid}/pedidos/novo?acompanhamento=${own.ulid}`"
                        data-testid="request-collaboration"
                        >Pedir colaboração</Link
                    >
                </Button>
                <Button as-child variant="outline" size="sm" class="min-h-11"
                    ><Link href="/acompanhamento/alunos">Voltar</Link></Button
                >
            </template>
        </PageHeader>

        <AccompanimentTabs current="students" :area="area" />

        <LinkedDirectRequests
            v-if="directCollaborationRequests"
            :requests="directCollaborationRequests"
        />

        <!--
            Secções recolhíveis (<details>): no telemóvel a ficha abre pela
            identificação e pelo que escreveu, e cada bloco abre quando se precisa.
        -->
        <div class="space-y-3">
            <StudentProfileCard
                v-if="profile"
                :student-ulid="student.ulid"
                :identification="student.identification"
                :pseudonym="student.pseudonym"
                :classes="classes"
                :measures="measures"
                :assessment-adaptations="assessmentAdaptations ?? []"
                :goals="goals ?? []"
                :supports="supports ?? []"
                :interventions="interventions ?? []"
                :profile="profile"
                :pedagogical-profile="pedagogicalProfile ?? null"
            />

            <details
                class="group rounded-xl border border-border"
                open
                data-testid="section-own"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    O meu acompanhamento
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="space-y-3 px-4 pb-4 text-sm">
                    <div>
                        <p class="text-xs font-medium text-muted-foreground">
                            Finalidade da intervenção
                        </p>
                        <p v-if="own.purpose" class="whitespace-pre-line">
                            {{ own.purpose }}
                        </p>
                        <p v-else class="text-muted-foreground">Sem texto.</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium text-muted-foreground">
                            O que fazer na aula com este aluno
                        </p>
                        <p v-if="own.shared_note" class="whitespace-pre-line">
                            {{ own.shared_note }}
                        </p>
                        <p v-else class="text-muted-foreground">Sem texto.</p>
                    </div>
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        class="min-h-11"
                    >
                        <Link :href="`/acompanhamento/${own.ulid}/editar`"
                            >Editar</Link
                        >
                    </Button>
                </div>
            </details>

            <details
                v-if="studentNotebook"
                id="seccao-caderneta"
                class="group scroll-mt-4 rounded-xl border border-border"
                open
                data-testid="section-notebook"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Caderneta pedagógica
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="px-4 pb-4">
                    <StudentNotebookSummary :notebook="studentNotebook" />
                </div>
            </details>

            <!-- Continuidade (EE19): o que fica de acompanhamentos anteriores, para decidir. -->
            <AccompanimentContinuityPanel
                v-if="continuity"
                :continuity="continuity"
            />

            <details
                class="group rounded-xl border border-border"
                open
                data-testid="section-classes"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Turmas do aluno
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="px-4 pb-4">
                    <p
                        v-if="classes.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        O aluno não está inscrito em nenhuma turma.
                    </p>
                    <ul v-else class="space-y-2">
                        <li
                            v-for="(row, index) in classes"
                            :key="index"
                            class="space-y-0.5 text-sm"
                        >
                            <p class="font-medium">
                                {{ row.label }} · {{ row.subject }}
                                <span class="font-normal text-muted-foreground"
                                    >· {{ row.academic_year }} ·
                                    {{ row.status_label }}</span
                                >
                            </p>
                            <p
                                v-if="row.teachers.length > 0"
                                class="text-xs text-muted-foreground"
                            >
                                {{ row.teachers.join(', ') }}
                            </p>
                            <Link
                                v-if="row.evolution_href"
                                :href="row.evolution_href"
                                class="inline-flex min-h-11 items-center text-xs underline underline-offset-4"
                            >
                                Abrir a Evolução do aluno desta turma
                            </Link>
                        </li>
                    </ul>
                    <AddStudentToClass
                        v-if="
                            !impersonating &&
                            enrollableClasses &&
                            enrollableClasses.length > 0
                        "
                        class="mt-3"
                        :student-ulid="student.ulid"
                        :classes="enrollableClasses"
                    />
                </div>
            </details>

            <details
                id="seccao-medidas"
                class="group scroll-mt-4 rounded-xl border border-border"
                open
                data-testid="section-measures"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Medidas, estratégias e adaptações ativas
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="space-y-3 px-4 pb-4">
                    <p
                        v-if="accompanimentMeasures(measures).length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Não há medidas, estratégias ou adaptações ativas
                        registadas no acompanhamento.
                    </p>
                    <MeasureList
                        v-else
                        :measures="accompanimentMeasures(measures)"
                    />
                    <div
                        v-if="
                            assessmentAdaptations &&
                            assessmentAdaptations.length > 0
                        "
                        class="space-y-1"
                        data-testid="assessment-adaptations-map"
                    >
                        <h3 class="text-sm font-semibold">
                            Adaptações ao processo de avaliação
                        </h3>
                        <ul class="divide-y divide-border text-sm">
                            <li
                                v-for="(row, index) in assessmentAdaptations"
                                :key="index"
                                class="py-1.5"
                            >
                                <span class="font-medium">{{
                                    row.designation
                                }}</span>
                                <span class="text-muted-foreground">
                                    · {{ row.scope }}</span
                                >
                                <span
                                    v-if="row.expected_end_on"
                                    class="text-muted-foreground"
                                >
                                    · até
                                    {{
                                        row.expected_end_on
                                            .split('-')
                                            .reverse()
                                            .join('/')
                                    }}</span
                                >
                            </li>
                        </ul>
                    </div>
                    <!-- Medidas ligadas diretamente ao aluno (incremento F): criam-se, revêem-se
                         e continuam-se na página própria, com o formulário das «Estratégias e
                         Medidas». -->
                    <div class="flex flex-wrap gap-2">
                        <Button as-child variant="outline" class="min-h-11">
                            <Link
                                :href="`/acompanhamento/alunos/${student.ulid}/medidas`"
                                data-testid="new-measure"
                            >
                                Nova medida
                            </Link>
                        </Button>
                        <Link
                            :href="`/acompanhamento/alunos/${student.ulid}/medidas`"
                            class="inline-flex min-h-11 items-center px-1 text-sm underline underline-offset-4"
                            data-testid="manage-measures"
                        >
                            Medidas do acompanhamento e história
                        </Link>
                    </div>
                </div>
            </details>

            <!-- As medidas registadas nas turmas do aluno (0.277.0): só leitura, com a turma e a disciplina
                 de origem, à parte das do acompanhamento. Nada se copia nem se edita a partir daqui. -->
            <details
                id="seccao-medidas-turmas"
                class="group scroll-mt-4 rounded-xl border border-border"
                open
                data-testid="section-class-measures"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Medidas registadas nas turmas
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="space-y-3 px-4 pb-4">
                    <p class="text-xs text-muted-foreground">
                        Só leitura: estas medidas foram registadas pelos
                        professores das turmas e corrigem-se lá. A ligação à
                        turma só aparece nas turmas que leciona.
                    </p>
                    <p
                        v-if="!classMeasures || classMeasures.length === 0"
                        class="text-sm text-muted-foreground"
                        data-testid="class-measures-none"
                    >
                        Não há medidas ativas registadas nas turmas deste aluno.
                    </p>
                    <template v-else>
                        <MeasureList :measures="classMeasures" />
                        <ul class="flex flex-wrap gap-x-4 text-sm">
                            <li
                                v-for="link in classMeasureLinks"
                                :key="link.ulid"
                            >
                                <Link
                                    :href="`/classes/${link.ulid}`"
                                    class="inline-flex min-h-11 items-center underline underline-offset-4"
                                    >Abrir {{ link.label }}</Link
                                >
                            </li>
                        </ul>
                    </template>
                </div>
            </details>

            <details
                v-if="goalOptions"
                id="seccao-objetivos"
                class="group scroll-mt-4 rounded-xl border border-border"
                open
                data-testid="section-goals"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Objetivos
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="px-4 pb-4">
                    <StudentGoalsSection
                        :student-ulid="student.ulid"
                        :goals="goals ?? []"
                        :options="goalOptions"
                    />
                </div>
            </details>

            <details
                v-if="synthesisPresets"
                id="seccao-sinteses"
                class="group scroll-mt-4 rounded-xl border border-border"
                open
                data-testid="section-syntheses"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Sínteses de avaliação
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="space-y-3 px-4 pb-4">
                    <p
                        v-if="!syntheses || syntheses.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Ainda não há sínteses deste aluno.
                    </p>
                    <ul v-else class="divide-y divide-border">
                        <li v-for="row in syntheses" :key="row.ulid">
                            <Link
                                :href="row.href"
                                class="flex min-h-11 flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2 hover:bg-muted/60"
                                data-testid="synthesis-row"
                            >
                                <span class="text-sm">
                                    <span class="font-medium"
                                        >{{ synthesisDate(row.starts_on) }} a
                                        {{ synthesisDate(row.ends_on) }}</span
                                    >
                                    <span class="text-muted-foreground">
                                        · {{ row.author }}</span
                                    >
                                </span>
                                <Badge
                                    :variant="
                                        row.status === 'finalized'
                                            ? 'default'
                                            : 'secondary'
                                    "
                                    >{{ row.status_label }}</Badge
                                >
                            </Link>
                        </li>
                    </ul>
                    <SynthesisPrepareForm
                        :presets="synthesisPresets"
                        :student-ulid="student.ulid"
                    />
                </div>
            </details>

            <details
                class="group rounded-xl border border-border"
                open
                data-testid="section-supports"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Apoios previstos
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="px-4 pb-4">
                    <p
                        v-if="!supports || supports.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Este aluno não participa em nenhum apoio do horário.
                    </p>
                    <ul v-else class="space-y-1 text-sm">
                        <li v-for="(row, index) in supports" :key="index">
                            <span class="font-medium"
                                >{{ row.weekday_label }},
                                {{ row.start_time }}–{{ row.end_time }}</span
                            >
                            <span class="text-muted-foreground">
                                <template v-if="row.modality_label">
                                    · {{ row.modality_label }}</template
                                >
                                · {{ row.professional }}
                            </span>
                        </li>
                    </ul>
                    <!-- «Marcar apoio» (contributo 2): abre o apoio novo em «Horários e apoios», já com
                         este aluno escolhido — não é preciso que tenha turma com quem o acompanha. -->
                    <Button as-child variant="outline" class="mt-2 min-h-11">
                        <Link
                            :href="`/acompanhamento/horarios?aluno=${student.ulid}`"
                            data-testid="schedule-support"
                        >
                            Marcar apoio
                        </Link>
                    </Button>
                </div>
            </details>

            <details
                id="seccao-intervencoes"
                class="group scroll-mt-4 rounded-xl border border-border"
                data-testid="section-interventions"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Intervenções realizadas
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="px-4 pb-4">
                    <p
                        v-if="!interventions || interventions.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Ainda não há sessões registadas com este aluno.
                    </p>
                    <ul v-else class="space-y-3">
                        <li
                            v-for="(row, index) in interventions"
                            :key="index"
                            class="space-y-1 text-sm"
                            data-testid="intervention-row"
                        >
                            <p class="font-medium">
                                {{ date(row.occurs_on) }} ·
                                {{ row.start_time }}–{{ row.end_time }}
                                <span class="font-normal text-muted-foreground">
                                    <template v-if="row.modality_label">
                                        · {{ row.modality_label }}</template
                                    >
                                    · {{ row.status_label }} ·
                                    {{ row.presence_label }} ·
                                    {{ row.professional }}
                                </span>
                            </p>
                            <p
                                v-if="row.appraisal_label"
                                class="text-xs"
                                data-testid="intervention-appraisal"
                            >
                                <span class="font-medium text-muted-foreground"
                                    >Apreciação: </span
                                >{{ row.appraisal_label }}
                            </p>
                            <p
                                v-if="
                                    row.worked_goals &&
                                    row.worked_goals.length > 0
                                "
                                class="text-xs"
                                data-testid="intervention-goals"
                            >
                                <span class="font-medium text-muted-foreground"
                                    >Objetivos trabalhados:
                                </span>
                                {{
                                    row.worked_goals
                                        .map(
                                            (goal) =>
                                                goal.description ??
                                                goal.area_label ??
                                                'Objetivo',
                                        )
                                        .join('; ')
                                }}
                            </p>
                            <p
                                v-if="row.observation"
                                class="rounded-md bg-muted/40 p-2 text-xs whitespace-pre-line"
                            >
                                {{ row.observation }}
                            </p>
                            <p
                                v-if="row.next_steps"
                                class="text-xs whitespace-pre-line"
                            >
                                <span class="font-medium text-muted-foreground"
                                    >Próximos passos: </span
                                >{{ row.next_steps }}
                            </p>
                        </li>
                    </ul>
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        class="mt-3 min-h-11"
                    >
                        <Link href="/acompanhamento/diario"
                            >Abrir o diário</Link
                        >
                    </Button>
                </div>
            </details>

            <details
                class="group rounded-xl border border-border"
                data-testid="section-history"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-4 py-2 text-sm font-semibold"
                >
                    Quem acompanha e histórico
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <ul class="space-y-3 px-4 pb-4">
                    <li
                        v-for="row in accompaniments"
                        :key="row.ulid"
                        class="space-y-1 text-sm"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{
                                row.professional
                            }}</span>
                            <Badge variant="secondary">{{
                                row.current ? 'Em curso' : 'Terminado'
                            }}</Badge>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ row.responsibility_label }} · desde
                            {{ date(row.starts_on) }}
                            <template v-if="row.ends_on">
                                até {{ date(row.ends_on) }}</template
                            >
                        </p>
                        <p
                            v-if="row.shared_note && row.ulid !== own.ulid"
                            class="rounded-md bg-muted/40 p-2 text-xs whitespace-pre-line"
                        >
                            <span
                                class="block font-medium text-muted-foreground"
                                >O que fazer na aula com este aluno</span
                            >
                            {{ row.shared_note }}
                        </p>
                        <ul
                            v-if="row.shared && row.shared.length > 0"
                            class="space-y-1"
                            data-testid="history-shared"
                        >
                            <li
                                v-for="(item, index) in row.shared"
                                :key="index"
                                class="space-y-0.5 rounded-md bg-muted/40 p-2 text-xs"
                            >
                                <p class="text-muted-foreground">
                                    {{ date(item.occurs_on) }}
                                </p>
                                <p
                                    v-if="item.observation"
                                    class="whitespace-pre-line"
                                >
                                    {{ item.observation }}
                                </p>
                                <p
                                    v-if="item.next_steps"
                                    class="whitespace-pre-line"
                                >
                                    <span
                                        class="font-medium text-muted-foreground"
                                        >Próximos passos: </span
                                    >{{ item.next_steps }}
                                </p>
                            </li>
                        </ul>
                    </li>
                </ul>
            </details>
        </div>
    </div>
</template>
