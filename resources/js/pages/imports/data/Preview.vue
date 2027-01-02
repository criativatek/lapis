<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import SubjectHomonymsDialog from '@/components/imports/SubjectHomonymsDialog.vue';
import type { SubjectAmbiguityGroup } from '@/components/imports/SubjectHomonymsDialog.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

type RowClassification =
    | 'new'
    | 'existing'
    | 'conflict'
    | 'invalid'
    | 'unsupported'
    | 'deleted'
    | 'recover';

type PlanRow = {
    classification: RowClassification;
    /** Why this row will NOT be written. */
    reason: string | null;
    /**
     * Something worth knowing about a row that WILL be written — today,
     * always historical authorship the import could not associate with the
     * current account. Deliberately not an error: the record is imported.
     */
    notice?: string | null;
    /**
     * A row that WILL be written but not whole — today, a «Registado no
     * Inovar» declaration whose records did not all come back. Said apart
     * from authorship, and never as a refusal.
     */
    warning?: string | null;
    /** Schema v62: restoring this row changes what the results of a student already in the account show. */
    results_notice?: string | null;
    /**
     * A rectification whose original author the import cannot map: it is
     * restored with the author empty (never in the importer's name).
     */
    rectifier_unidentified?: boolean;
    label?: string;
    name?: string;
    title?: string;
    pseudonym_code?: string;
    ulid?: string | null;
    /**
     * A conflict whose record already exists in the destination with
     * different data («alterado»): the current version stays.
     */
    changed?: boolean;
    /** Only on top-level 'deleted' rows: can be recovered by express choice. */
    recoverable?: boolean;
    /** Human-readable label of the deleted record. */
    recovery_label?: string | null;
    /** Why it cannot be recovered (permissions, an equivalent current record…). */
    recovery_blocked_reason?: string | null;
    /** 'deleted' only because it belongs to a deleted record: not selectable. */
    inherited?: boolean;
    /**
     * An enrolment whose STATE changed since the export (issue #189): the
     * current state stays, and it serves as the reference for the history
     * the account is missing.
     */
    history_anchor?: boolean;
    /** A row written only because such an enrolment served as its reference. */
    history_recovery?: boolean;
};

type RecoverPayload = {
    evidence_records: string[];
    interventions: string[];
    instruments: string[];
    assessment_profiles: string[];
};

const recoverDomains: (keyof RecoverPayload)[] = [
    'evidence_records',
    'interventions',
    'instruments',
    'assessment_profiles',
];

type Counts = {
    new: number;
    existing: number;
    conflict: number;
    invalid: number;
    unsupported: number;
    deleted?: number;
    recover?: number;
    /** Subset of `conflict`. */
    changed?: number;
};

type Plan = {
    rows: Record<string, PlanRow[]>;
    counts: Record<string, Counts>;
    can_confirm: boolean;
    /** Motivos que impedem o restauro inteiro (nada é gravado a meio). */
    blocking?: string[];
    /** Fingerprint of the analysed plan. */
    fingerprint?: string;
    /** Disciplinas homónimas de uma cópia antiga (sem referência estável nas linhas). */
    subject_ambiguities?: SubjectAmbiguityGroup[];
    /** Conjuntos dessas disciplinas por decidir: enquanto houver, nada é restaurado. */
    subject_pending?: number;
};

/**
 * Every domain BuildImportPlan can classify, grouped the way a teacher
 * thinks about a backup rather than the way the database is normalised
 * (§54). Flat child rows without their own identity — profile_version_
 * domains/periods, item_domain_allocations, self_assessment_questions/
 * responses, instrument_groups — are deliberately left out of both lists:
 * their counts already fold into totalNew, and any issue on them still
 * surfaces in "Pontos a rever" (allIssueRows scans every domain, shown or
 * not, labelled through hiddenDomainLabels), so nothing is silently hidden
 * — only kept off the summary table.
 */
const domainGroups: {
    title: string;
    domains: { key: string; label: string }[];
}[] = [
    {
        title: 'Estrutura',
        domains: [
            { key: 'academic_years', label: 'Anos letivos' },
            { key: 'subjects', label: 'Disciplinas' },
            { key: 'classes', label: 'Turmas' },
            { key: 'students', label: 'Alunos' },
            { key: 'enrollments', label: 'Inscrições' },
            { key: 'academic_periods', label: 'Períodos letivos' },
            { key: 'scales', label: 'Escalas' },
            { key: 'instrument_types', label: 'Tipos de elementos' },
            { key: 'domains', label: 'Domínios' },
            { key: 'assessment_profiles', label: 'Perfis de avaliação' },
            { key: 'assessment_profile_versions', label: 'Versões de perfis' },
        ],
    },
    {
        title: 'Avaliação',
        domains: [
            { key: 'instruments', label: 'Elementos de avaliação' },
            { key: 'instrument_items', label: 'Itens' },
            { key: 'student_item_scores', label: 'Pontuações' },
            {
                key: 'results_analysis_notes',
                label: 'Observações dos resultados',
            },
            {
                key: 'instrument_student_comments',
                label: 'Comentários sobre alunos',
            },
            {
                key: 'assessment_adaptation_exceptions',
                label: 'Exceções à aplicação de adaptações',
            },
            { key: 'classifications', label: 'Classificações' },
            {
                key: 'self_assessment_templates',
                label: 'Modelos de autoavaliação',
            },
            { key: 'self_assessments', label: 'Autoavaliações' },
        ],
    },
    {
        title: 'Acompanhamento',
        domains: [
            { key: 'interim_assessments', label: 'Avaliações intercalares' },
            { key: 'evaluation_sheet_exports', label: 'Pautas guardadas' },
            { key: 'assessment_moments', label: 'Momentos da avaliação' },
            { key: 'evidence_records', label: 'Registos pedagógicos' },
            { key: 'interventions', label: 'Estratégias e medidas' },
            { key: 'intervention_reviews', label: 'Revisões de estratégias' },
            {
                key: 'intervention_reading_anchors',
                label: 'Leituras que fundamentaram estratégias',
            },
            { key: 'class_notebook_entries', label: 'Caderno da turma' },
            { key: 'accompaniments', label: 'Acompanhamentos' },
            { key: 'student_goals', label: 'Objetivos individuais' },
            { key: 'diary_tags', label: 'Etiquetas do diário' },
            { key: 'accompaniment_syntheses', label: 'Sínteses de avaliação' },
            {
                key: 'student_pedagogical_profiles',
                label: 'Perfis pedagógicos',
            },
            { key: 'student_notebook_entries', label: 'Caderneta pedagógica' },
            { key: 'collaboration_requests', label: 'Pedidos de colaboração' },
            {
                key: 'pedagogical_resources',
                label: 'Recursos e estratégias da biblioteca',
            },
            { key: 'descriptors', label: 'Descritores' },
            { key: 'learning_entries', label: 'Aprendizagens da biblioteca' },
            { key: 'learning_links', label: 'Aprendizagens associadas às questões' },
            { key: 'timetable_activities', label: 'Outras atividades' },
            {
                key: 'timetable_activity_occurrences',
                label: 'Sessões das outras atividades',
            },
            {
                key: 'record_followup_cases',
                label: 'Casos de acompanhamento dos registos',
            },
            {
                key: 'record_followup_confirmations',
                label: 'Marcações «Registado no Inovar»',
            },
        ],
    },
    {
        title: 'Caracterização, frequência e calendário',
        domains: [
            {
                key: 'enrollment_characterisations',
                label: 'Caracterização dos alunos',
            },
            {
                key: 'class_characterisations',
                label: 'Caracterização das turmas',
            },
            {
                key: 'domain_appreciation_decisions',
                label: 'Decisões por domínio',
            },
            {
                key: 'subject_participations',
                label: 'Períodos sem frequência da disciplina',
            },
            { key: 'external_subject_results', label: 'Resultados externos' },
            {
                key: 'student_distinctions',
                label: 'Alunos marcados como diferentes',
            },
            { key: 'calendar_events', label: 'Acontecimentos do calendário' },
            {
                key: 'academic_calendar_exceptions',
                label: 'Feriados, interrupções e dias não letivos',
            },
            { key: 'lesson_sequences', label: 'Sequências de aulas' },
        ],
    },
    {
        title: 'Documentos',
        domains: [{ key: 'reports', label: 'Relatórios' }],
    },
    {
        title: 'Aulas e assiduidade',
        domains: [
            { key: 'class_groups', label: 'Grupos da turma' },
            { key: 'class_group_memberships', label: 'Pertenças a grupos' },
            { key: 'recurring_lesson_slots', label: 'Tempos do horário' },
            {
                key: 'cancelled_lesson_occurrences',
                label: 'Aulas canceladas',
            },
            { key: 'lessons', label: 'Aulas' },
            {
                key: 'lesson_outcome_rectifications',
                label: 'Correções de resultados de aulas',
            },
            { key: 'lesson_summaries', label: 'Sumários' },
            { key: 'lesson_plans', label: 'Planificações de aula' },
            { key: 'lesson_reminders', label: 'Lembretes pessoais' },
            { key: 'lesson_attendances', label: 'Assiduidade' },
        ],
    },
    {
        title: 'Ensino Superior',
        domains: [
            {
                key: 'higher_education_regimes',
                label: 'Regimes de avaliação',
            },
            { key: 'higher_education_components', label: 'Provas' },
            {
                key: 'higher_education_component_scores',
                label: 'Classificações das provas',
            },
            {
                key: 'higher_education_improvements',
                label: 'Melhorias de nota',
            },
            {
                key: 'higher_education_exam_attempts',
                label: 'Tentativas de exame',
            },
            {
                key: 'higher_education_score_events',
                label: 'Histórico das classificações',
            },
            {
                key: 'higher_education_corrections',
                label: 'Histórico das retificações',
            },
            {
                key: 'higher_education_grids',
                label: 'Grelhas de correção por questões',
            },
        ],
    },
];

const summaryGroups: {
    title: string;
    items: { key: string; label: string; tally?: boolean; unit?: string }[];
}[] = [
    {
        title: 'Fotografias e logótipo',
        items: [
            {
                key: 'student_photos_restored',
                label: 'Fotografias de alunos',
                unit: 'reposta(s)',
            },
            {
                key: 'school_logo_restored',
                label: 'Logótipo da escola',
                unit: 'reposto',
            },
            {
                key: 'student_photos_kept',
                label: 'Fotografias que ficaram de fora',
                unit: 'não reposta(s)',
            },
        ],
    },
    {
        title: 'Substituídos pelos valores da cópia',
        items: [
            {
                key: 'replaced.student_item_scores',
                label: 'Pontuações por questão',
                unit: 'substituída(s)',
            },
            {
                key: 'replaced.instrument_student_comments',
                label: 'Comentários sobre alunos',
                unit: 'substituído(s)',
            },
            {
                key: 'replaced.evidence_records',
                label: 'Texto de registos',
                unit: 'substituído(s)',
            },
        ],
    },
    {
        title: 'Estrutura',
        items: [
            { key: 'classes', label: 'Turmas', tally: true },
            { key: 'students', label: 'Alunos', tally: true },
            { key: 'enrollments', label: 'Inscrições', tally: true },
            { key: 'academic_periods_created', label: 'Períodos letivos' },
            { key: 'scales_created', label: 'Escalas' },
            { key: 'instrument_types_created', label: 'Tipos de elementos' },
            { key: 'domains_created', label: 'Domínios' },
            {
                key: 'assessment_profiles_created',
                label: 'Perfis de avaliação',
            },
            {
                key: 'assessment_profile_versions_created',
                label: 'Versões de perfis',
            },
        ],
    },
    {
        title: 'Avaliação',
        items: [
            { key: 'instruments_created', label: 'Elementos de avaliação' },
            { key: 'instrument_items_created', label: 'Itens' },
            { key: 'student_item_scores_created', label: 'Pontuações' },
            {
                key: 'results_analysis_notes_created',
                label: 'Observações dos resultados',
            },
            {
                key: 'instrument_student_comments_created',
                label: 'Comentários sobre alunos',
            },
            {
                key: 'assessment_adaptation_exceptions_created',
                label: 'Exceções à aplicação de adaptações',
            },
            { key: 'classifications_created', label: 'Classificações' },
            { key: 'self_assessments_created', label: 'Autoavaliações' },
        ],
    },
    {
        title: 'Acompanhamento',
        items: [
            {
                key: 'interim_assessments_created',
                label: 'Avaliações intercalares',
            },
            {
                key: 'evaluation_sheet_exports_created',
                label: 'Pautas guardadas',
            },
            {
                key: 'assessment_moments_created',
                label: 'Momentos da avaliação',
            },
            { key: 'evidence_records_created', label: 'Registos pedagógicos' },
            { key: 'interventions_created', label: 'Estratégias e medidas' },
            {
                key: 'intervention_reading_anchors_created',
                label: 'Leituras que fundamentaram estratégias',
            },
            {
                key: 'class_notebook_entries_created',
                label: 'Registos do caderno da turma',
            },
            { key: 'accompaniments_created', label: 'Acompanhamentos' },
            { key: 'student_goals_created', label: 'Objetivos individuais' },
            { key: 'diary_tags_created', label: 'Etiquetas do diário' },
            {
                key: 'accompaniment_syntheses_created',
                label: 'Sínteses de avaliação',
            },
            {
                key: 'collaboration_requests_created',
                label: 'Pedidos de colaboração',
            },
            {
                key: 'student_pedagogical_profiles_created',
                label: 'Perfis pedagógicos',
            },
            {
                key: 'student_notebook_entries_created',
                label: 'Registos da caderneta pedagógica',
            },
            {
                key: 'pedagogical_resources_created',
                label: 'Recursos e estratégias da biblioteca',
            },
            {
                key: 'pedagogical_resource_links_created',
                label: 'Recursos referidos em objetivos e sessões',
            },
            { key: 'descriptors_created', label: 'Descritores' },
            { key: 'learning_entries_created', label: 'Aprendizagens da biblioteca' },
            { key: 'learning_links_created', label: 'Aprendizagens associadas às questões' },
            { key: 'learnings_not_restored', label: 'Aprendizagens ou associações que já existiam ou passavam do máximo (não restauradas)' },
            {
                key: 'descriptors_not_restored',
                label: 'Descritores que já existiam ou passavam do máximo (não restaurados)',
            },
            {
                key: 'timetable_activities_created',
                label: 'Outras atividades do horário',
            },
            {
                key: 'timetable_activity_occurrences_created',
                label: 'Sessões das outras atividades',
            },
            {
                key: 'record_followup_cases_created',
                label: 'Casos de acompanhamento dos registos',
            },
            {
                key: 'record_followup_confirmations_created',
                label: 'Marcações «Registado no Inovar»',
            },
            {
                key: 'record_followup_confirmations_incomplete',
                label: 'Marcações restauradas sem todas as ocorrências',
            },
        ],
    },
    {
        title: 'Caracterização, frequência e calendário',
        items: [
            {
                key: 'enrollment_characterisations_created',
                label: 'Caracterização dos alunos',
            },
            {
                key: 'class_characterisations_created',
                label: 'Caracterização das turmas',
            },
            {
                key: 'domain_appreciation_decisions_created',
                label: 'Decisões por domínio',
            },
            {
                key: 'subject_participations_created',
                label: 'Períodos sem frequência da disciplina',
            },
            {
                key: 'external_subject_results_created',
                label: 'Resultados externos',
            },
            {
                key: 'student_distinctions_created',
                label: 'Alunos marcados como diferentes',
            },
            {
                key: 'student_context_not_restored',
                label: 'Caracterizações, decisões, períodos ou resultados que já existiam ou deixaram de caber (não restaurados)',
            },
            {
                key: 'calendar_events_created',
                label: 'Acontecimentos do calendário',
            },
            {
                key: 'academic_calendar_exceptions_created',
                label: 'Feriados, interrupções e dias não letivos',
            },
            { key: 'lesson_sequences_created', label: 'Sequências de aulas' },
            {
                key: 'personal_planning_not_restored',
                label: 'Feriados ou interrupções que já existiam (não restaurados)',
            },
        ],
    },
    {
        title: 'Documentos',
        items: [{ key: 'reports_created', label: 'Relatórios' }],
    },
    {
        title: 'Aulas e assiduidade',
        items: [
            { key: 'class_groups_created', label: 'Grupos da turma' },
            {
                key: 'class_group_memberships_created',
                label: 'Pertenças a grupos',
            },
            {
                key: 'recurring_lesson_slots_created',
                label: 'Tempos do horário',
            },
            {
                key: 'cancelled_lesson_occurrences_created',
                label: 'Aulas canceladas',
            },
            { key: 'lessons_created', label: 'Aulas' },
            {
                key: 'lesson_outcome_rectifications_created',
                label: 'Correções de resultados de aulas',
            },
            { key: 'lesson_summaries_created', label: 'Sumários' },
            { key: 'lesson_plans_created', label: 'Planificações de aula' },
            { key: 'lesson_reminders_created', label: 'Lembretes pessoais' },
            { key: 'lesson_attendances_created', label: 'Assiduidade' },
        ],
    },
    {
        title: 'Ensino Superior',
        items: [
            {
                key: 'higher_education_regimes_created',
                label: 'Regimes de avaliação',
            },
            { key: 'higher_education_components_created', label: 'Provas' },
            {
                key: 'higher_education_component_scores_created',
                label: 'Classificações das provas',
            },
            {
                key: 'higher_education_improvements_created',
                label: 'Melhorias de nota',
            },
            {
                key: 'higher_education_exam_attempts_created',
                label: 'Tentativas de exame',
            },
            {
                key: 'higher_education_score_events_created',
                label: 'Histórico das classificações',
            },
            {
                key: 'higher_education_corrections_created',
                label: 'Histórico das retificações',
            },
            {
                key: 'higher_education_grids_created',
                label: 'Grelhas de correção por questões',
            },
        ],
    },
    {
        title: 'Informação eliminada recuperada',
        items: [
            {
                key: 'evidence_records_recovered',
                label: 'Registos pedagógicos',
                unit: 'recuperados',
            },
            {
                key: 'interventions_recovered',
                label: 'Estratégias e medidas',
                unit: 'recuperados',
            },
            {
                key: 'instruments_recovered',
                label: 'Elementos de avaliação',
                unit: 'recuperados',
            },
            {
                key: 'assessment_profiles_recovered',
                label: 'Perfis de avaliação',
                unit: 'recuperados',
            },
        ],
    },
    {
        title: 'Histórico recuperado sem alterar os dados atuais',
        items: [
            {
                key: 'history_reference_classes',
                label: 'Turmas que mantiveram os dados atuais',
                unit: 'sem alteração',
            },
            {
                key: 'history_reference_students',
                label: 'Alunos que mantiveram os dados atuais',
                unit: 'sem alteração',
            },
            {
                key: 'history_reference_enrollments',
                label: 'Inscrições que mantiveram o estado atual',
                unit: 'sem alteração',
            },
            {
                key: 'history_records_recovered',
                label: 'Registos históricos recuperados',
                unit: 'recuperados',
            },
        ],
    },
    {
        title: 'Não reposto',
        items: [
            {
                key: 'quick_ratings_not_restored',
                label: 'Apreciações rápidas (a escala não está disponível)',
                unit: 'não repostas',
            },
        ],
    },
    {
        title: 'Autoria',
        items: [
            {
                key: 'records_without_original_author',
                label: 'Registos importados sem autoria associada',
            },
            {
                key: 'classifications_left_unconfirmed',
                label: 'Classificações que ficaram por confirmar',
            },
            {
                key: 'rectifications_without_original_author',
                label: 'Retificações com «Autor original não identificado»',
            },
        ],
    },
];

type Replacement = {
    total: number;
    fingerprint: string;
    domains: {
        domain: string;
        label: string;
        count: number;
        fingerprint: string;
        examples: { label: string; current: string; backup: string }[];
        refused: { reason: string; count: number }[];
    }[];
};

const props = defineProps<{
    dataImport: {
        ulid: string;
        status: string;
        status_label: string;
        original_filename: string | null;
        source_schema_version: number | null;
        source_app_version: string | null;
        source_generated_at: string | null;
        /** O backup não trouxe as pautas guardadas nem os momentos: não cabiam no tamanho que o restauro lê. */
        evaluation_sheets_omitted?: boolean;
        source_organization: {
            ulid: string;
            name: string;
            type: string;
        } | null;
        summary: Record<string, unknown> | null;
        failure_reason: string | null;
    };
    destination: { name: string; type: string };
    plan: Plan | null;
    /** Áreas que o plano da conta não abre e que este restauro grava na mesma. */
    areaNotices?: string[];
    /** O restauro com substituição: o que mudaria, sem os valores. */
    replacement?: Replacement | null;
    /** As fotografias e o logótipo que a cópia traz: quantos, nunca quais. */
    images?: {
        photos: number;
        kept: { reason: string; count: number }[];
        logo: boolean;
        logo_in_file: boolean;
        refused: number;
    } | null;
}>();

const blocking = computed(() => props.plan?.blocking ?? []);
const areaNotices = computed(() => props.areaNotices ?? []);

// Disciplinas com o mesmo nome: só há passo para o professor quando há mesmo uma decisão a tomar.
const subjectGroups = computed(() =>
    (props.plan?.subject_ambiguities ?? []).filter(
        (group) => group.needs_decision,
    ),
);
const subjectPending = computed(() => props.plan?.subject_pending ?? 0);
const subjectDialogOpen = ref(subjectPending.value > 0);

/**
 * Only groups that actually have something to show for this backup — a
 * purely structural restore should not render an empty "Documentos"
 * section full of zeroes.
 */
const visiblePlanGroups = computed(() => {
    if (props.plan === null) {
        return [];
    }

    const counts = props.plan.counts;

    return domainGroups
        .map((group) => ({
            ...group,
            domains: group.domains.filter((domain) => domain.key in counts),
        }))
        .filter(
            (group) =>
                group.domains.length > 0 &&
                group.domains.some((domain) => {
                    const tally = counts[domain.key];

                    return (
                        tally.new > 0 ||
                        tally.existing > 0 ||
                        tally.conflict > 0 ||
                        tally.invalid > 0 ||
                        tally.unsupported > 0 ||
                        (tally.deleted ?? 0) > 0 ||
                        (tally.recover ?? 0) > 0
                    );
                }),
        );
});

function summaryTallyOf(key: string): { created: number; skipped: number } {
    const summary = props.dataImport.summary as Record<string, unknown> | null;
    const value = summary?.[key] as
        { created?: number; skipped?: number } | undefined;

    return { created: value?.created ?? 0, skipped: value?.skipped ?? 0 };
}

function summaryCountOf(key: string): number {
    const summary = props.dataImport.summary as Record<string, unknown> | null;
    // `replaced.<domain>`: the restore with replacement keeps its counts in one object.
    const [head, tail] = key.split('.');
    const value =
        tail === undefined
            ? summary?.[key]
            : (summary?.[head] as Record<string, unknown> | undefined)?.[tail];

    return typeof value === 'number' ? value : 0;
}

const visibleSummaryGroups = computed(() => {
    if (props.dataImport.summary === null) {
        return [];
    }

    return summaryGroups
        .map((group) => ({
            ...group,
            items: group.items.filter((item) =>
                item.tally
                    ? summaryTallyOf(item.key).created > 0
                    : summaryCountOf(item.key) > 0,
            ),
        }))
        .filter((group) => group.items.length > 0);
});

const totalNew = computed(() => {
    if (props.plan === null) {
        return 0;
    }

    return Object.values(props.plan.counts).reduce((sum, c) => sum + c.new, 0);
});

/**
 * The flat child domains kept off the summary table (see domainGroups) still
 * need a human name when one of their rows lands in "Pontos a rever": a row
 * the validator refused has no label of its own, so without this the teacher
 * would read a bare "—" next to the reason.
 */
const hiddenDomainLabels: [string, string][] = [
    ['instrument_groups', 'Grupos de elementos de avaliação'],
    ['item_domain_allocations', 'Alocações de itens a domínios'],
    ['profile_version_domains', 'Pesos dos domínios nos perfis'],
    ['profile_version_periods', 'Pesos dos períodos nos perfis'],
    ['self_assessment_questions', 'Perguntas de autoavaliação'],
    ['self_assessment_responses', 'Respostas de autoavaliação'],
];

const domainLabels = new Map<string, string>([
    ...domainGroups.flatMap((group) =>
        group.domains.map((domain) => [domain.key, domain.label] as const),
    ),
    ...hiddenDomainLabels,
]);

/**
 * Each issue keeps the domain it came from: a row the backup validator
 * refused has no label of its own (only its reason is kept — never its
 * content), so the domain name is what tells the teacher which kind of
 * record it was.
 */
const allIssueRows = computed<{ domain: string; row: PlanRow }[]>(() => {
    if (props.plan === null) {
        return [];
    }

    return Object.entries(props.plan.rows).flatMap(([domain, rows]) =>
        rows
            .filter(
                (row) =>
                    // An enrolment that only changed state, or a class or a
                    // student whose data changed (same identity), is not a
                    // point to review: it has its own section.
                    row.history_anchor !== true &&
                    (row.classification === 'conflict' ||
                        row.classification === 'invalid' ||
                        row.classification === 'unsupported'),
            )
            .map((row) => ({ domain, row })),
    );
});

/**
 * Issues #189 and #214 — two different things, shown apart: what changed since
 * the export and keeps its current data (enrolments keep their state; classes
 * and students keep their designation, name and code), and the history that
 * comes back through them (new rows, by kind).
 */
function anchorsOf(domain: string): PlanRow[] {
    return (props.plan?.rows[domain] ?? []).filter(
        (row) => row.history_anchor === true,
    );
}

const historyAnchors = computed<PlanRow[]>(() => anchorsOf('enrollments'));
const classAnchors = computed<PlanRow[]>(() => anchorsOf('classes'));
const studentAnchors = computed<PlanRow[]>(() => anchorsOf('students'));

const anchorRows = computed<{ kind: string | null; row: PlanRow }[]>(() => [
    ...classAnchors.value.map((row) => ({ kind: 'Turma', row })),
    ...studentAnchors.value.map((row) => ({ kind: 'Aluno', row })),
    ...historyAnchors.value.map((row) => ({ kind: null, row })),
]);

const historyRecovered = computed<{ label: string; count: number }[]>(() => {
    if (props.plan === null) {
        return [];
    }

    return Object.entries(props.plan.rows)
        .map(([domain, rows]) => ({
            label: domainLabels.get(domain) ?? domain,
            count: rows.filter(
                (row) =>
                    row.classification === 'new' &&
                    row.history_recovery === true,
            ).length,
        }))
        .filter((entry) => entry.count > 0);
});

function issueLabel(entry: { domain: string; row: PlanRow }): string {
    const own = rowLabel(entry.row);

    return own !== '—' ? own : (domainLabels.get(entry.domain) ?? '—');
}

/**
 * Rows that WILL be imported and carry something the teacher should read
 * — kept apart from "Pontos a rever" on purpose. Mixing "we could not
 * attribute this authorship" into a list of blocked rows is what made the
 * old behaviour read as a refusal even after it stopped being one.
 */
const authorshipNotices = computed<{ notice: string; count: number }[]>(() => {
    if (props.plan === null) {
        return [];
    }

    const counts = new Map<string, number>();

    for (const row of Object.values(props.plan.rows).flat()) {
        if (row.classification !== 'new') {
            continue;
        }

        const notice = row.notice;

        if (typeof notice === 'string' && notice.length > 0) {
            counts.set(notice, (counts.get(notice) ?? 0) + 1);
        }
    }

    return [...counts.entries()].map(([notice, count]) => ({
        notice,
        count,
    }));
});

/** Rectifications that will arrive without an identified original author. */
const unidentifiedRectifiers = computed<number>(() => {
    if (props.plan === null) {
        return 0;
    }

    return Object.values(props.plan.rows)
        .flat()
        .filter(
            (row) =>
                row.classification === 'new' &&
                row.rectifier_unidentified === true,
        ).length;
});

/**
 * Rows that WILL be imported but not whole. Apart from authorship (a
 * different question) and from "Pontos a rever" (those are not written).
 */
const restoreWarnings = computed<{ warning: string; count: number }[]>(() => {
    if (props.plan === null) {
        return [];
    }

    const counts = new Map<string, number>();

    for (const row of Object.values(props.plan.rows).flat()) {
        if (row.classification !== 'new') {
            continue;
        }

        const warning = row.warning;

        if (typeof warning === 'string' && warning.length > 0) {
            counts.set(warning, (counts.get(warning) ?? 0) + 1);
        }
    }

    return [...counts.entries()].map(([warning, count]) => ({
        warning,
        count,
    }));
});

// Numa instituição o restauro não atribui professores: as turmas novas ficam por atribuir.
const leavesClassesUnassigned = computed(
    () =>
        props.destination.type === 'institutional' &&
        (props.plan?.counts.classes?.new ?? 0) > 0,
);

/**
 * Rows that WILL be imported and change what the results show (schema v62:
 * a window of non-attendance or a decision per domain for a student who is
 * already in the account). Apart from authorship and from the incomplete
 * restores: it is neither.
 */
const resultsNotices = computed<{ notice: string; count: number }[]>(() => {
    if (props.plan === null) {
        return [];
    }

    const counts = new Map<string, number>();

    for (const row of Object.values(props.plan.rows).flat()) {
        if (row.classification !== 'new') {
            continue;
        }

        const notice = row.results_notice;

        if (typeof notice === 'string' && notice.length > 0) {
            counts.set(notice, (counts.get(notice) ?? 0) + 1);
        }
    }

    return [...counts.entries()].map(([notice, count]) => ({
        notice,
        count,
    }));
});

function emptyRecover(): RecoverPayload {
    return {
        evidence_records: [],
        interventions: [],
        instruments: [],
        assessment_profiles: [],
    };
}

/** Top-level deleted rows, grouped by domain (inherited children are only counted). */
const recoverableGroups = computed<
    { domain: string; label: string; rows: PlanRow[] }[]
>(() => {
    if (props.plan === null) {
        return [];
    }

    return Object.entries(props.plan.rows)
        .map(([domain, rows]) => ({
            domain,
            label: domainLabels.get(domain) ?? domain,
            rows: rows.filter(
                (row) =>
                    (row.classification === 'deleted' ||
                        row.classification === 'recover') &&
                    row.inherited !== true,
            ),
        }))
        .filter((group) => group.rows.length > 0);
});

function isSelectable(row: PlanRow): boolean {
    return (
        row.recoverable !== false &&
        typeof row.ulid === 'string' &&
        row.ulid.length > 0
    );
}

const recoverOptIn = ref(false);
const recoverSelection = ref<RecoverPayload>(emptyRecover());

function isRecoverDomain(domain: string): domain is keyof RecoverPayload {
    return (recoverDomains as string[]).includes(domain);
}

function isSelected(domain: string, ulid: string | null | undefined): boolean {
    return (
        ulid != null &&
        isRecoverDomain(domain) &&
        recoverSelection.value[domain].includes(ulid)
    );
}

function setSelected(domain: string, ulid: string, checked: boolean): void {
    if (!isRecoverDomain(domain)) {
        return;
    }

    const others = recoverSelection.value[domain].filter((u) => u !== ulid);

    recoverSelection.value[domain] = checked ? [...others, ulid] : others;
}

function selectAllIn(group: { domain: string; rows: PlanRow[] }): void {
    if (!isRecoverDomain(group.domain)) {
        return;
    }

    recoverSelection.value[group.domain] = group.rows
        .filter(isSelectable)
        .map((row) => row.ulid as string);
}

function clearIn(domain: string): void {
    if (isRecoverDomain(domain)) {
        recoverSelection.value[domain] = [];
    }
}

function onOptIn(checked: boolean | 'indeterminate'): void {
    recoverOptIn.value = checked === true;

    if (!recoverOptIn.value) {
        recoverSelection.value = emptyRecover();
    }
}

const selectedCount = computed(() =>
    recoverDomains.reduce(
        (sum, domain) => sum + recoverSelection.value[domain].length,
        0,
    ),
);

// A refused confirmation comes back with a fresh plan: the choice made on the
// old one no longer applies.
watch(
    () => props.plan?.fingerprint,
    () => {
        recoverOptIn.value = false;
        recoverSelection.value = emptyRecover();
    },
);

// The restore with replacement — an express option, off by default, one box per domain.
const replaceSelection = ref<Record<string, boolean>>({});

watch(
    () => props.replacement?.fingerprint,
    () => {
        replaceSelection.value = {};
    },
);

const chosenReplacements = computed(() =>
    (props.replacement?.domains ?? []).filter(
        (domain) =>
            domain.count > 0 && replaceSelection.value[domain.domain] === true,
    ),
);
const replacementTotal = computed(() =>
    chosenReplacements.value.reduce((sum, domain) => sum + domain.count, 0),
);
const replacing = computed(() => replacementTotal.value > 0);

// A restore that brings only photos or the logo (nothing new otherwise): the dialog says that.
const imagesOnly = computed(
    () =>
        totalNew.value === 0 &&
        ((props.images?.photos ?? 0) > 0 || props.images?.logo === true),
);

// «Repor 1 pontuação» / «Repor 3 pontuações»: the noun of each domain.
const replaceNouns: Record<string, [string, string]> = {
    student_item_scores: ['pontuação', 'pontuações'],
    instrument_student_comments: ['comentário', 'comentários'],
    evidence_records: ['texto de registo', 'textos de registos'],
};

function replaceLabel(domain: string, count: number): string {
    const [one, many] = replaceNouns[domain] ?? ['valor', 'valores'];

    return `Repor ${count === 1 ? `1 ${one}` : `${count} ${many}`} da cópia`;
}

// Only when something can actually be replaced do the other texts mention it.
const replaceOffered = computed(() =>
    (props.replacement?.domains ?? []).some((domain) => domain.count > 0),
);

function setReplace(domain: string, checked: boolean | 'indeterminate'): void {
    replaceSelection.value = {
        ...replaceSelection.value,
        [domain]: checked === true,
    };
}

const backupDate = computed(() => {
    const iso = props.dataImport.source_generated_at;

    return iso
        ? new Date(iso).toLocaleString('pt-PT', {
              dateStyle: 'short',
              timeStyle: 'short',
          })
        : null;
});

const canSubmit = computed(
    () =>
        (props.plan?.can_confirm === true ||
            selectedCount.value > 0 ||
            replacing.value) &&
        blocking.value.length === 0 &&
        subjectPending.value === 0,
);

function changedOf(counts: Counts | undefined): number {
    return counts?.changed ?? 0;
}

function deletedOf(counts: Counts | undefined): number {
    return (counts?.deleted ?? 0) + (counts?.recover ?? 0);
}

function conflictOf(counts: Counts | undefined): number {
    return Math.max(0, (counts?.conflict ?? 0) - changedOf(counts));
}

const confirmForm = useForm<{
    plan_fingerprint: string | null;
    recover: RecoverPayload;
    replace?: Record<string, string>;
    replace_confirmed?: boolean;
}>({ plan_fingerprint: null, recover: emptyRecover() });

// The error a refused confirmation comes back with, under `import`: a failed
// restore, or restores suspended while the self-assessment is read-only.
const importError = computed(() => {
    const errors = confirmForm.errors as
        Record<string, string | undefined> | undefined;

    return errors?.import ?? errors?.replace_confirmed ?? null;
});
function confirmImport(): void {
    confirmForm.plan_fingerprint = props.plan?.fingerprint ?? null;
    confirmForm.recover = {
        evidence_records: [...recoverSelection.value.evidence_records],
        interventions: [...recoverSelection.value.interventions],
        instruments: [...recoverSelection.value.instruments],
        assessment_profiles: [...recoverSelection.value.assessment_profiles],
    };
    confirmForm.transform((data) =>
        replacing.value
            ? {
                  ...data,
                  replace: Object.fromEntries(
                      chosenReplacements.value.map((domain) => [
                          domain.domain,
                          domain.fingerprint,
                      ]),
                  ),
                  replace_confirmed: true,
              }
            : {
                  plan_fingerprint: data.plan_fingerprint,
                  recover: data.recover,
              },
    );
    confirmForm.post(`/data-imports/${props.dataImport.ulid}/confirm`);
}

const cancelForm = useForm({});
function cancelImport(): void {
    cancelForm.delete(`/data-imports/${props.dataImport.ulid}`);
}

function rowLabel(row: PlanRow): string {
    return row.label ?? row.name ?? row.title ?? row.pseudonym_code ?? '—';
}

const needingReassignment = computed(() => {
    const summary = props.dataImport.summary;

    if (summary === null || typeof summary !== 'object') {
        return 0;
    }

    const value = (summary as Record<string, unknown>)
        .classes_needing_reassignment;

    return typeof value === 'number' ? value : 0;
});

/** «1 registo» / «3 registos», em vez de «registo(s)». */
function countOfRecords(count: number): string {
    return count === 1 ? '1 registo' : `${count} registos`;
}

/** O subtítulo diz o que se faz neste ecrã, conforme o estado da importação. */
const headingDescription = computed(() => {
    switch (props.dataImport.status) {
        case 'imported':
            return 'A importação terminou: o resumo do que foi criado está abaixo.';
        case 'failed':
        case 'cancelled':
            return 'Esta importação não foi aplicada. Para tentar de novo, use «Nova importação».';
        default:
            return 'Reveja o que esta cópia contém antes de confirmar.';
    }
});
</script>

<template>
    <Head title="Importar dados" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <div>
            <Heading title="Importar dados" :description="headingDescription" />
            <Link
                href="/data-imports/create"
                class="text-sm text-muted-foreground hover:underline"
                >← Nova importação</Link
            >
        </div>

        <!-- Resultado: importação concluída -->
        <div
            v-if="dataImport.status === 'imported'"
            class="space-y-4 rounded-lg border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-900 dark:bg-emerald-950"
        >
            <h2
                class="text-sm font-medium text-emerald-800 dark:text-emerald-300"
            >
                Importação concluída
            </h2>
            <div v-if="dataImport.summary" class="space-y-4">
                <div v-for="group in visibleSummaryGroups" :key="group.title">
                    <h3
                        class="mb-1.5 text-xs font-semibold tracking-wider text-emerald-800/70 uppercase dark:text-emerald-300/70"
                    >
                        {{ group.title }}
                    </h3>
                    <div class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                        <div v-for="item in group.items" :key="item.key">
                            <p class="text-muted-foreground">
                                {{ item.label }}
                            </p>
                            <p class="font-medium">
                                <template v-if="item.tally">
                                    {{ summaryTallyOf(item.key).created }}
                                    {{
                                        summaryTallyOf(item.key).created === 1
                                            ? 'registo criado'
                                            : 'registos criados'
                                    }}
                                    ·
                                    {{ summaryTallyOf(item.key).skipped }}
                                    {{
                                        summaryTallyOf(item.key).skipped === 1
                                            ? 'ignorado'
                                            : 'ignorados'
                                    }}
                                </template>
                                <template v-else>
                                    {{ summaryCountOf(item.key) }}
                                    {{
                                        item.unit ??
                                        (summaryCountOf(item.key) === 1
                                            ? 'registo criado'
                                            : 'registos criados')
                                    }}
                                </template>
                            </p>
                        </div>
                    </div>
                </div>
            </div>
            <p
                v-if="dataImport.evaluation_sheets_omitted"
                class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
                data-test="sheets-omitted-done"
            >
                O ficheiro importado não trazia o histórico das pautas guardadas
                nem dos momentos de consolidação, por isso estes não foram
                restaurados. Se precisar deles, estão na conta de onde o
                ficheiro foi exportado.
            </p>
            <p v-if="needingReassignment > 0" class="text-sm">
                {{ needingReassignment }} turma(s) necessitam de reatribuição.
                <Link
                    href="/classes/reassignment"
                    class="font-medium text-primary hover:underline"
                    >Ver turmas a reatribuir</Link
                >
            </p>
        </div>

        <!-- Resultado: falhou -->
        <div
            v-else-if="dataImport.status === 'failed'"
            class="space-y-2 rounded-lg border border-red-200 bg-red-50 p-4 dark:border-red-900 dark:bg-red-950"
        >
            <h2 class="text-sm font-medium text-red-800 dark:text-red-300">
                A importação falhou
            </h2>
            <p class="text-sm text-red-700 dark:text-red-400">
                {{ dataImport.failure_reason }}
            </p>
        </div>

        <!-- Resultado: cancelada -->
        <div
            v-else-if="dataImport.status === 'cancelled'"
            class="rounded-lg border border-border p-4 text-sm text-muted-foreground"
        >
            Esta importação foi cancelada.
        </div>

        <!-- Preview, antes de confirmar -->
        <template v-else>
            <div
                class="grid gap-4 rounded-lg border border-border p-4 sm:grid-cols-2"
            >
                <div>
                    <h2
                        class="mb-2 text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Origem
                    </h2>
                    <dl class="space-y-1 text-sm">
                        <div>
                            <dt class="inline text-muted-foreground">
                                Organização:
                            </dt>
                            <dd class="inline">
                                {{
                                    dataImport.source_organization?.name ?? '—'
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="inline text-muted-foreground">
                                Gerado em:
                            </dt>
                            <dd class="inline">
                                {{
                                    dataImport.source_generated_at
                                        ? new Date(
                                              dataImport.source_generated_at,
                                          ).toLocaleString('pt-PT')
                                        : '—'
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="inline text-muted-foreground">
                                Versão do Lapispro:
                            </dt>
                            <dd class="inline">
                                {{ dataImport.source_app_version ?? '—' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="inline text-muted-foreground">
                                Ficheiro:
                            </dt>
                            <dd class="inline">
                                {{ dataImport.original_filename ?? '—' }}
                            </dd>
                        </div>
                    </dl>
                </div>
                <div>
                    <h2
                        class="mb-2 text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        Destino
                    </h2>
                    <dl class="space-y-1 text-sm">
                        <div>
                            <dt class="inline text-muted-foreground">
                                Organização:
                            </dt>
                            <dd class="inline">{{ destination.name }}</dd>
                        </div>
                        <div>
                            <dt class="inline text-muted-foreground">Tipo:</dt>
                            <dd class="inline">
                                {{
                                    destination.type === 'institutional'
                                        ? 'Institucional'
                                        : 'Pessoal'
                                }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </div>

            <div v-if="plan" class="space-y-2">
                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full min-w-[40rem] text-sm">
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-2.5 font-medium">Tipo</th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Novos
                                </th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Existentes
                                </th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Alterados
                                </th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Eliminados
                                </th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Conflitos
                                </th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Inválidos
                                </th>
                                <th class="px-4 py-2.5 text-right font-medium">
                                    Não suportados
                                </th>
                            </tr>
                        </thead>
                        <template
                            v-for="group in visiblePlanGroups"
                            :key="group.title"
                        >
                            <tbody class="border-t border-border">
                                <tr>
                                    <td
                                        colspan="8"
                                        class="bg-muted/30 px-4 py-1.5 text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                                    >
                                        {{ group.title }}
                                    </td>
                                </tr>
                            </tbody>
                            <tbody class="divide-y divide-border">
                                <tr
                                    v-for="domain in group.domains"
                                    :key="domain.key"
                                >
                                    <td class="px-4 py-3 font-medium">
                                        {{ domain.label }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right tabular-nums"
                                    >
                                        {{ plan.counts[domain.key]?.new ?? 0 }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                                    >
                                        {{
                                            plan.counts[domain.key]?.existing ??
                                            0
                                        }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right tabular-nums"
                                        :class="
                                            changedOf(plan.counts[domain.key]) >
                                            0
                                                ? 'text-amber-600'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        {{ changedOf(plan.counts[domain.key]) }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right tabular-nums"
                                        :class="
                                            deletedOf(plan.counts[domain.key]) >
                                            0
                                                ? 'text-amber-600'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        {{ deletedOf(plan.counts[domain.key]) }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right tabular-nums"
                                        :class="
                                            conflictOf(
                                                plan.counts[domain.key],
                                            ) > 0
                                                ? 'text-amber-600'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        {{
                                            conflictOf(plan.counts[domain.key])
                                        }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right tabular-nums"
                                        :class="
                                            (plan.counts[domain.key]?.invalid ??
                                                0) > 0
                                                ? 'text-red-600'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        {{
                                            plan.counts[domain.key]?.invalid ??
                                            0
                                        }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right text-muted-foreground tabular-nums"
                                    >
                                        {{
                                            plan.counts[domain.key]
                                                ?.unsupported ?? 0
                                        }}
                                    </td>
                                </tr>
                            </tbody>
                        </template>
                    </table>
                </div>
                <ul
                    class="space-y-0.5 text-xs text-muted-foreground"
                    data-test="counts-legend"
                >
                    <li>
                        <strong>Novos:</strong> ainda não existem na conta e
                        serão criados.
                    </li>
                    <li>
                        <strong>Existentes:</strong> já existem na conta,
                        iguais; nada a fazer.
                    </li>
                    <li>
                        <strong>Alterados:</strong> já existem na conta com
                        dados diferentes; mantém-se a versão atual<template
                            v-if="replaceOffered"
                            >, salvo o que escolher repor abaixo</template
                        >.
                    </li>
                    <li>
                        <strong>Eliminados:</strong> foram eliminados na conta
                        depois da exportação; continuam eliminados, salvo se
                        escolher recuperá-los abaixo.
                    </li>
                    <li>
                        <strong>Conflitos:</strong> não podem ser importados sem
                        decisão; ficam de fora.
                    </li>
                    <li>
                        <strong>Inválidos / Não suportados:</strong> não
                        passaram na validação ou não são suportados nesta
                        versão; ficam de fora.
                    </li>
                </ul>
            </div>

            <!-- Informação eliminada depois da exportação: só se recupera por
                 escolha expressa, registo a registo. -->
            <div
                v-if="recoverableGroups.length > 0"
                class="space-y-3 rounded-lg border border-border p-4 text-sm"
                data-test="restore-deleted"
            >
                <h2 class="font-medium">
                    Informação eliminada depois da exportação
                </h2>
                <p class="text-muted-foreground">
                    Estes registos estavam na cópia, mas foram eliminados na
                    conta depois da exportação. Por omissão continuam
                    eliminados; só são recuperados os que escolher. A
                    recuperação repõe o registo tal como estava quando foi
                    eliminado e não substitui dados atuais. O que foi apagado
                    definitivamente e não consta da cópia não pode ser
                    recuperado.
                </p>
                <div class="flex items-center gap-2">
                    <Checkbox
                        id="recover-opt-in"
                        data-test="recover-opt-in"
                        :model-value="recoverOptIn"
                        @update:model-value="onOptIn"
                    />
                    <Label for="recover-opt-in"
                        >Quero recuperar informação eliminada</Label
                    >
                </div>
                <div v-if="recoverOptIn" class="space-y-4">
                    <div v-for="group in recoverableGroups" :key="group.domain">
                        <div class="mb-1.5 flex items-center gap-3">
                            <h3
                                class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                {{ group.label }}
                            </h3>
                            <Button
                                v-if="group.rows.some(isSelectable)"
                                type="button"
                                variant="link"
                                size="sm"
                                class="h-auto p-0 text-xs"
                                @click="selectAllIn(group)"
                                >Selecionar todos</Button
                            >
                            <Button
                                v-if="group.rows.some(isSelectable)"
                                type="button"
                                variant="link"
                                size="sm"
                                class="h-auto p-0 text-xs"
                                @click="clearIn(group.domain)"
                                >Limpar</Button
                            >
                        </div>
                        <ul class="space-y-1.5">
                            <li
                                v-for="(row, index) in group.rows"
                                :key="row.ulid ?? index"
                                data-test="recover-row"
                            >
                                <div
                                    v-if="isSelectable(row)"
                                    class="flex items-center gap-2"
                                >
                                    <Checkbox
                                        :id="`recover-${group.domain}-${row.ulid}`"
                                        :model-value="
                                            isSelected(group.domain, row.ulid)
                                        "
                                        @update:model-value="
                                            (checked) =>
                                                setSelected(
                                                    group.domain,
                                                    row.ulid as string,
                                                    checked === true,
                                                )
                                        "
                                    />
                                    <Label
                                        :for="`recover-${group.domain}-${row.ulid}`"
                                        class="font-normal"
                                        >{{
                                            row.recovery_label ?? rowLabel(row)
                                        }}</Label
                                    >
                                </div>
                                <p v-else class="text-muted-foreground">
                                    <strong class="text-foreground">{{
                                        row.recovery_label ?? rowLabel(row)
                                    }}</strong>
                                    —
                                    {{
                                        row.recovery_blocked_reason ??
                                        'Não pode ser recuperado.'
                                    }}
                                </p>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Turmas, alunos e inscrições que mudaram desde a exportação (#189, #214):
                 os dados atuais ficam, o histórico em falta volta. Duas coisas, ditas em separado. -->
            <div
                v-if="anchorRows.length > 0"
                class="space-y-3 rounded-lg border border-border p-4 text-sm"
                data-test="history-recovery"
            >
                <h2 class="font-medium">
                    {{
                        classAnchors.length + studentAnchors.length > 0
                            ? 'Turmas, alunos ou inscrições que mudaram depois da exportação'
                            : 'Alunos cuja inscrição mudou de estado depois da exportação'
                    }}
                </h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="space-y-1.5" data-test="history-state">
                        <h3
                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            O que existe hoje na conta — não é alterado
                        </h3>
                        <p
                            v-if="classAnchors.length > 0"
                            class="text-muted-foreground"
                            data-test="history-state-classes"
                        >
                            Turmas que mantêm os dados que têm hoje na conta:
                            {{ classAnchors.length }}. Nenhuma turma é renomeada
                            nem muda de estado.
                        </p>
                        <p
                            v-if="studentAnchors.length > 0"
                            class="text-muted-foreground"
                            data-test="history-state-students"
                        >
                            Alunos que mantêm os dados que têm hoje na conta:
                            {{ studentAnchors.length }}. Nenhum nome nem código
                            é alterado, e nenhum aluno é duplicado.
                        </p>
                        <p
                            v-if="historyAnchors.length > 0"
                            class="text-muted-foreground"
                        >
                            Inscrições que mantêm o estado que têm hoje na
                            conta: {{ historyAnchors.length }}. Nenhum aluno é
                            reinscrito nem reativado por este restauro.
                        </p>
                    </div>
                    <div class="space-y-1.5" data-test="history-records">
                        <h3
                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Histórico — é recuperado o que falta
                        </h3>
                        <ul
                            v-if="historyRecovered.length > 0"
                            class="space-y-0.5 text-muted-foreground"
                        >
                            <li
                                v-for="entry in historyRecovered"
                                :key="entry.label"
                            >
                                <strong class="text-foreground tabular-nums">{{
                                    entry.count
                                }}</strong>
                                · {{ entry.label }}
                            </li>
                        </ul>
                        <p v-else class="text-muted-foreground">
                            Não falta nada na conta: este histórico já lá está.
                        </p>
                    </div>
                </div>
                <ul class="space-y-1 border-t border-border pt-3">
                    <li
                        v-for="(entry, index) in anchorRows.slice(0, 20)"
                        :key="entry.row.ulid ?? index"
                        data-test="history-anchor-row"
                    >
                        <span
                            v-if="entry.kind !== null"
                            class="text-muted-foreground"
                            >{{ `${entry.kind} ` }}</span
                        ><strong>{{ rowLabel(entry.row) }}</strong>
                        <span class="text-muted-foreground">
                            — {{ entry.row.reason }}</span
                        >
                    </li>
                </ul>
                <p
                    v-if="anchorRows.length > 20"
                    class="text-xs text-muted-foreground"
                >
                    E mais {{ anchorRows.length - 20 }}.
                </p>
                <p class="text-xs text-muted-foreground">
                    Recuperar o histórico não permite, por si, lançar novas
                    avaliações a um aluno que já não frequenta a turma, e não
                    substitui o que existe hoje na conta.
                </p>
            </div>

            <div
                v-if="
                    authorshipNotices.length > 0 || unidentifiedRectifiers > 0
                "
                class="space-y-2 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm dark:border-blue-900 dark:bg-blue-950"
            >
                <h2 class="font-medium text-blue-900 dark:text-blue-200">
                    Autoria original
                </h2>
                <p class="text-blue-900 dark:text-blue-200">
                    Estes registos são importados normalmente. A autoria
                    original fica por associar — não é atribuída à conta atual,
                    porque não foi esta conta que os escreveu.
                </p>
                <ul
                    class="list-inside list-disc space-y-1 text-blue-900 dark:text-blue-200"
                >
                    <li v-for="entry in authorshipNotices" :key="entry.notice">
                        <strong>{{ countOfRecords(entry.count) }}</strong> —
                        {{ entry.notice }}
                    </li>
                    <li v-if="unidentifiedRectifiers > 0">
                        <strong
                            >{{ unidentifiedRectifiers }} retificações</strong
                        >
                        ficam com «Autor original não identificado»: o histórico
                        (valores, datas, motivos e notas) é preservado e nenhuma
                        é atribuída à conta que importa.
                    </li>
                </ul>
            </div>

            <p
                v-if="dataImport.evaluation_sheets_omitted"
                class="rounded-lg border border-border bg-muted/30 p-4 text-sm text-foreground"
                data-test="sheets-omitted"
            >
                O histórico das pautas guardadas e dos momentos de consolidação
                não vinha neste ficheiro: não cabia no tamanho que o restauro
                lê. O resto dos dados restaura-se normalmente.
            </p>

            <!-- Disciplinas com o mesmo nome numa cópia antiga: só quando há uma decisão a tomar. -->
            <div
                v-if="subjectGroups.length > 0"
                :role="subjectPending > 0 ? 'alert' : undefined"
                class="space-y-2 rounded-lg border p-4 text-sm"
                :class="
                    subjectPending > 0
                        ? 'border-amber-300 bg-amber-50 dark:border-amber-900 dark:bg-amber-950'
                        : 'border-border'
                "
                data-test="subject-homonyms"
            >
                <h2 class="font-medium">Disciplinas com o mesmo nome</h2>
                <p v-if="subjectPending > 0">
                    Esta cópia tem mais do que uma disciplina
                    {{
                        subjectGroups
                            .map((group) => `«${group.name}»`)
                            .join(', ')
                    }}
                    e não é possível saber, com segurança, a qual pertencem
                    algumas turmas ou perfis. Indique a correspondência; até lá,
                    nada é restaurado.
                </p>
                <p v-if="subjectPending > 0" data-test="subject-homonyms-limits">
                    Os limites do plano são verificados depois da escolha.
                </p>
                <p v-else>
                    Indicou a que disciplina pertence cada turma e cada perfil.
                    Pode rever a escolha antes de confirmar.
                </p>
                <ul
                    v-for="group in subjectGroups.filter(
                        (item) => (item.problems ?? []).length > 0,
                    )"
                    :key="`problems-${group.key}`"
                    class="list-inside list-disc space-y-1 text-destructive"
                    data-test="subject-homonyms-problems"
                >
                    <li v-for="problem in group.problems" :key="problem">
                        {{ problem }}
                    </li>
                </ul>
                <Button
                    type="button"
                    :variant="subjectPending > 0 ? 'default' : 'outline'"
                    data-test="subject-homonyms-open"
                    @click="subjectDialogOpen = true"
                >
                    {{
                        subjectPending > 0
                            ? 'Indicar a correspondência'
                            : 'Rever a correspondência'
                    }}
                </Button>
            </div>
            <p
                v-else-if="(plan?.subject_ambiguities ?? []).length > 0"
                class="text-sm text-muted-foreground"
                data-test="subject-homonyms-automatic"
            >
                Esta cópia tem disciplinas com o mesmo nome; foram associadas
                automaticamente pelo que já existe nesta conta ou pelo que a
                cópia usa.
            </p>
            <SubjectHomonymsDialog
                v-if="subjectGroups.length > 0"
                v-model:open="subjectDialogOpen"
                :import-ulid="dataImport.ulid"
                :groups="subjectGroups"
            />

            <!-- Números de lição que colidem com aulas que o destino já tem, ou
                 turmas e alunos ativos acima do limite do plano: o restauro
                 inteiro fica por fazer até serem resolvidos. -->
            <div
                v-if="blocking.length > 0"
                role="alert"
                class="space-y-2 rounded-lg border border-destructive/40 bg-destructive/10 p-4 text-sm"
                data-test="restore-blocking"
            >
                <h2 class="font-medium text-destructive">
                    Antes de restaurar, resolva isto
                </h2>
                <p class="text-foreground">
                    Enquanto isto não for resolvido, o restauro não é feito e
                    nada é gravado.
                </p>
                <ul class="list-inside list-disc space-y-1 text-foreground">
                    <li v-for="message in blocking" :key="message">
                        {{ message }}
                    </li>
                </ul>
            </div>

            <div
                v-if="props.images"
                class="space-y-1 rounded-lg border border-border p-4 text-sm"
                data-test="restore-images"
            >
                <h2 class="font-medium">Fotografias e logótipo</h2>
                <p class="text-muted-foreground">
                    <template v-if="props.images.photos > 0"
                        >{{ props.images.photos === 1 ? 'Entra' : 'Entram' }}
                        {{ props.images.photos }}
                        {{
                            props.images.photos === 1
                                ? 'fotografia de um aluno que ainda não tem fotografia'
                                : 'fotografias de alunos que ainda não têm fotografia'
                        }}.</template
                    >
                    <template v-else>Nenhuma fotografia entra.</template>
                    <template v-if="props.images.logo_in_file">
                        {{
                            props.images.logo
                                ? 'Entra também o logótipo da escola.'
                                : 'O logótipo da cópia não entra: a escola já tem um, ou só o responsável da conta o pode repor.'
                        }}
                    </template>
                    As imagens que já existem não mudam.
                </p>
                <ul
                    v-if="
                        props.images.kept.length > 0 || props.images.refused > 0
                    "
                    class="space-y-0.5 text-xs text-muted-foreground"
                >
                    <li v-for="entry in props.images.kept" :key="entry.reason">
                        Ficam de fora: {{ entry.count }} — {{ entry.reason }}
                    </li>
                    <li v-if="props.images.refused > 0">
                        Ficam de fora: {{ props.images.refused }} — não eram
                        imagens válidas ou não correspondiam à cópia.
                    </li>
                </ul>
            </div>

            <div
                v-if="areaNotices.length > 0"
                class="space-y-2 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm dark:border-blue-900 dark:bg-blue-950"
                data-test="area-notices"
            >
                <h2 class="font-medium text-blue-900 dark:text-blue-200">
                    Fica guardado, mas o seu plano não o mostra
                </h2>
                <ul
                    class="list-inside list-disc space-y-1 text-blue-900 dark:text-blue-200"
                >
                    <li v-for="notice in areaNotices" :key="notice">
                        {{ notice }}
                    </li>
                </ul>
            </div>

            <p
                v-if="leavesClassesUnassigned"
                class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900 dark:border-blue-900 dark:bg-blue-950 dark:text-blue-200"
                data-test="unassigned-classes"
            >
                As turmas novas ficam sem professor até o responsável as
                atribuir.
            </p>

            <div
                v-if="resultsNotices.length > 0"
                class="space-y-2 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm dark:border-blue-900 dark:bg-blue-950"
                data-test="results-notices"
            >
                <h2 class="font-medium text-blue-900 dark:text-blue-200">
                    O que muda nos resultados
                </h2>
                <p class="text-blue-900 dark:text-blue-200">
                    Estes registos são de alunos que já estão na conta. Depois
                    do restauro, os resultados e a pauta desses alunos passam a
                    contar com eles.
                </p>
                <ul
                    class="list-inside list-disc space-y-1 text-blue-900 dark:text-blue-200"
                >
                    <li v-for="entry in resultsNotices" :key="entry.notice">
                        <strong>{{ entry.count }} registo(s)</strong> —
                        {{ entry.notice }}
                    </li>
                </ul>
            </div>

            <div
                v-if="restoreWarnings.length > 0"
                class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm dark:border-amber-900 dark:bg-amber-950"
                data-test="restore-warnings"
            >
                <h2 class="font-medium text-amber-800 dark:text-amber-300">
                    Restauro incompleto
                </h2>
                <p class="text-amber-900 dark:text-amber-200">
                    Estes registos são importados, mas não ficam completos.
                </p>
                <ul
                    class="list-inside list-disc space-y-1 text-amber-900 dark:text-amber-200"
                >
                    <li v-for="entry in restoreWarnings" :key="entry.warning">
                        <strong>{{ countOfRecords(entry.count) }}</strong> —
                        {{ entry.warning }}
                    </li>
                </ul>
            </div>

            <div
                v-if="allIssueRows.length > 0"
                class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm dark:border-amber-900 dark:bg-amber-950"
            >
                <h2 class="font-medium text-amber-800 dark:text-amber-300">
                    Pontos a rever
                </h2>
                <ul
                    class="list-inside list-disc space-y-1 text-amber-900 dark:text-amber-200"
                >
                    <li
                        v-for="(entry, index) in allIssueRows.slice(0, 20)"
                        :key="index"
                    >
                        <strong>{{ issueLabel(entry) }}</strong> —
                        <template v-if="entry.row.changed"
                            >Alterado (fica a versão atual<template
                                v-if="replaceOffered"
                                >, salvo o que escolher repor</template
                            >) ·
                        </template>
                        {{ entry.row.reason }}
                    </li>
                </ul>
                <p
                    v-if="allIssueRows.length > 20"
                    class="text-xs text-amber-700 dark:text-amber-400"
                >
                    E mais {{ allIssueRows.length - 20 }} ponto(s).
                </p>
            </div>

            <!-- Restauro com substituição: opção expressa, desligada por omissão.
                 Só aparece quando há registos alterados depois da cópia que a
                 substituição repõe; nunca mostra os valores de texto. -->
            <div
                v-if="replacement && replacement.domains.length > 0"
                class="space-y-3 rounded-lg border border-border p-4 text-sm"
                data-test="restore-replace"
            >
                <h2 class="font-medium">Registos alterados depois da cópia</h2>
                <p class="text-muted-foreground">
                    Por omissão, o restauro só acrescenta o que falta e deixa
                    ficar o que está hoje na conta.
                    <template v-if="backupDate"
                        >Esta cópia é de {{ backupDate }}.</template
                    >
                    Se alterou alguma coisa por engano desde então, pode repor
                    os valores da cópia, escolhendo o que quer repor.
                </p>
                <div
                    v-for="domain in replacement.domains"
                    :key="domain.domain"
                    class="space-y-1.5 border-t border-border pt-3"
                    data-test="replace-domain"
                >
                    <div v-if="domain.count > 0" class="flex items-start gap-2">
                        <Checkbox
                            :id="`replace-${domain.domain}`"
                            :data-test="`replace-opt-in-${domain.domain}`"
                            :model-value="
                                replaceSelection[domain.domain] === true
                            "
                            @update:model-value="
                                (checked) => setReplace(domain.domain, checked)
                            "
                        />
                        <Label
                            :for="`replace-${domain.domain}`"
                            class="leading-snug"
                            >{{ replaceLabel(domain.domain, domain.count) }}
                            <span class="text-muted-foreground"
                                >({{ domain.label }})</span
                            ></Label
                        >
                    </div>
                    <h3 v-else class="font-medium">{{ domain.label }}</h3>
                    <ul
                        v-if="domain.examples.length > 0"
                        class="list-inside list-disc space-y-0.5 text-muted-foreground"
                    >
                        <li
                            v-for="(example, index) in domain.examples"
                            :key="index"
                        >
                            {{ example.label }}
                            <template v-if="example.current !== ''">
                                — hoje
                                <strong class="text-foreground">{{
                                    example.current
                                }}</strong
                                >; na cópia
                                <strong class="text-foreground">{{
                                    example.backup
                                }}</strong>
                            </template>
                            <template v-else>
                                — o texto de hoje é diferente do da cópia
                            </template>
                        </li>
                    </ul>
                    <p
                        v-if="domain.count > domain.examples.length"
                        class="text-xs text-muted-foreground"
                    >
                        E mais {{ domain.count - domain.examples.length }}.
                    </p>
                    <ul
                        v-if="domain.refused.length > 0"
                        class="space-y-0.5 text-xs text-muted-foreground"
                    >
                        <li
                            v-for="refusal in domain.refused"
                            :key="refusal.reason"
                        >
                            Ficam como estão: {{ refusal.count }} —
                            {{ refusal.reason }}
                        </li>
                    </ul>
                </div>
                <p
                    v-if="replacing"
                    class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
                    data-test="replace-warning"
                >
                    Os valores de hoje do que escolheu são trocados pelos da
                    cópia, incluindo correções que tenha feito de propósito
                    desde então, e só os recupera com uma cópia feita antes. Se
                    quiser guardá-los, faça primeiro uma cópia em
                    <a
                        href="/data-exports"
                        target="_blank"
                        rel="noopener"
                        class="underline"
                        >Exportar os meus dados</a
                    >
                    (abre noutro separador). Se alguma coisa falhar durante o
                    restauro, nada é gravado.
                </p>
            </div>

            <!-- Why a confirmation did not import: a failure, or restores
                 suspended while the self-assessment is read-only. -->
            <p
                v-if="importError"
                role="alert"
                class="rounded-md border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                data-test="import-error"
            >
                {{ importError }}
            </p>

            <div class="flex items-center gap-3 border-t border-border pt-5">
                <Dialog>
                    <DialogTrigger as-child>
                        <Button :disabled="!canSubmit">
                            {{
                                canSubmit
                                    ? 'Importar dados'
                                    : subjectPending > 0
                                      ? 'Indique a correspondência das disciplinas'
                                      : blocking.length > 0
                                        ? 'Resolva os pontos assinalados'
                                        : 'Nada novo para importar'
                            }}
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader class="space-y-3">
                            <DialogTitle>Importar dados</DialogTitle>
                            <DialogDescription>
                                <template
                                    v-if="
                                        totalNew > 0 ||
                                        (selectedCount === 0 &&
                                            !replacing &&
                                            !imagesOnly)
                                    "
                                    >{{
                                        totalNew === 1
                                            ? 'Será criado 1 registo'
                                            : `Serão criados ${totalNew} registos`
                                    }}
                                    na organização
                                    <strong>{{ destination.name }}</strong
                                    >.
                                </template>
                                <template v-if="(props.images?.photos ?? 0) > 0"
                                    >{{
                                        props.images?.photos === 1
                                            ? 'Entra 1 fotografia de um aluno. '
                                            : `Entram ${props.images?.photos} fotografias de alunos. `
                                    }}
                                </template>
                                <template v-if="props.images?.logo">{{
                                    'Entra o logótipo da escola. '
                                }}</template>
                                <template v-if="selectedCount > 0"
                                    >{{
                                        selectedCount === 1
                                            ? 'Será recuperado 1 registo eliminado'
                                            : `Serão recuperados ${selectedCount} registos eliminados`
                                    }}
                                    na organização
                                    <strong>{{ destination.name }}</strong
                                    >.
                                </template>
                                <template v-if="replacing"
                                    >Serão repostos os valores da cópia em
                                    {{ replacementTotal }}
                                    {{
                                        replacementTotal === 1
                                            ? 'item que escolheu'
                                            : 'itens que escolheu'
                                    }}; o resto dos dados existentes não
                                    muda.</template
                                >
                                <template v-else
                                    >Os dados existentes não serão
                                    substituídos.</template
                                >
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button variant="secondary">Cancelar</Button>
                            </DialogClose>
                            <Button
                                :disabled="confirmForm.processing"
                                @click="confirmImport"
                            >
                                {{
                                    confirmForm.processing
                                        ? 'A importar…'
                                        : replacing
                                          ? 'Confirmar e substituir'
                                          : 'Confirmar importação'
                                }}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
                <Button
                    variant="outline"
                    :disabled="cancelForm.processing || confirmForm.processing"
                    @click="cancelImport"
                    >Cancelar importação</Button
                >
            </div>
        </template>
    </div>
</template>
