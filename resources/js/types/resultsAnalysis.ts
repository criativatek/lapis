/**
 * Anexo A — Contrato do payload (Inertia `instruments/Results` e
 * `instruments/ResultsReport`).
 *
 * Ver docs/superpowers/specs/2026-09-25-assessment-results-analysis-design.md
 * §Anexo A. Estes tipos são o contrato vinculativo com o backend: valores
 * numéricos viajam como strings decimais com ponto, já arredondados a 1 casa
 * para apresentação; `exact` leva o valor do motor (6 casas). `null` = sem
 * valor, nunca zero.
 */

import type { DomainAssignment } from '@/components/instruments/DomainAssignmentCallout.vue';
import type { FullAbsenceState } from '@/lib/participation';

export type Band = {
    key: string;
    code: string;
    label: string;
    sequence: number;
    is_negative: boolean;
};

export type Cell = {
    value: string | null;
    /** Valor truncado a 2 casas — só definido quando o valor a 1 casa sugeria outra banda ou outro lado do limiar. */
    value_precise: string | null;
    exact: string | null;
    band: Band | null;
    below_threshold: boolean | null;
    is_partial: boolean;
    /** Totais do domínio no motor (numerador/denominador da percentagem). Só nas células de domínio com valor. */
    points_earned?: string | null;
    points_possible?: string | null;
};

export type Count = {
    count: number;
    percent: string | null;
};

export type Analysis = {
    universe: number;
    classified: number;
    partial: number;
    out_of_scope: number;
    missing: {
        total: number;
        pending: number;
        under_review: number;
        absent: number;
        absent_justified: number;
        exempt: number;
        not_applicable: number;
        annulled: number;
    };
    mean: string | null;
    median: string | null;
    min: string | null;
    max: string | null;
    threshold: { value: string | null; available: boolean; below: Count | null; at_or_above: Count | null };
    quantitative: {
        total: number;
        classes: Array<{ key: string; label: string; count: number; percent: string | null; below_threshold: boolean }>;
    };
    qualitative: {
        available: boolean;
        total: number;
        unplaced: number;
        categories: Array<Band & Count>;
    };
};

export type ResultsContext = {
    kind: 'instrument';
    is_diagnostic: boolean;
    classificatory: boolean;
    counts_toward_classification: boolean;
    instrument: {
        ulid: string;
        title: string;
        applied_on: string;
        status: string;
        status_label: string;
        type: string | null;
        purpose: string;
        purpose_label: string;
    };
    class: { ulid: string; label: string };
    period: { label: string };
    absence_mode: string;
    absence_mode_label: string;
    /** value = null: a escala não define um limiar inequívoco — nunca assumir 49,5. */
    threshold: { value: string | null; label: string | null; explanation: string };
    scale: { name: string | null; has_bands: boolean; bands: Band[] };
    domains: Array<{ key: string; id: number; name: string; weight_percent: string | null }>;
    items_without_domain: number;
    notes: string[];
};

export type ResultsStudent = {
    enrollment_id: number;
    class_number: number | null;
    name: string;
    status: string;
    status_label: string;
    /** Só quando faltou a tudo (B2): o rótulo é «Faltou» e o número fica o do motor. */
    full_absence?: FullAbsenceState;
    global: Cell;
    domains: Record<string, Cell | null>;
};

export type Dimension = {
    key: 'global' | string;
    label: string;
    analysis: Analysis;
};

export type ReportSection = {
    key: string;
    title: string;
    paragraphs: string[];
    table: { columns: string[]; rows: string[][] } | null;
};

export type ResultsReport = {
    title: string;
    generated_at: string;
    sections: ReportSection[];
};

export type ResultsNote = {
    body: string;
    lock_version: number;
    updated_at: string | null;
    updated_by: string | null;
};

export type ResultsLinks = {
    grid: string;
    results: string;
    report: string;
    report_with_individual: string;
    note: string;
};

export type ResultsAvailability = {
    official: boolean;
    status: string;
    status_label: string;
    message: string | null;
};

/** «Análise por questão» — números descritivos, nunca um sinal interpretativo (DR-7). */
export type ItemAnalysisQuestion = {
    code: string;
    content: string;
    /** Só no separador «Resultados»: a questão e se tem critérios de correção (o texto lê-se a pedido). */
    item_id?: number;
    item_ulid?: string;
    has_criterion_note?: boolean;
    group_id: number;
    quota: string;
    is_bonus: boolean;
    without_quota: boolean;
    covered: number;
    assessed: number;
    mean_points: string | null;
    mean_percent: string | null;
    full: number | null;
    partial: number | null;
    zero: number | null;
    minimum: string | null;
    maximum: string | null;
    pending: number;
    absent: number;
    exempt: number;
    not_applicable: number;
    other: number;
};

export type ItemAnalysisAggregate = {
    key: string;
    label: string;
    questions: number;
    cells: number;
    assessed: number;
    mean_percent: string | null;
    pending: number;
    absent: number;
    exempt: number;
    not_applicable: number;
    other: number;
};

/** «Respostas no Plickers»: só agregados do ficheiro importado, sem nomes. */
export type PlickersOption = {
    letter: string;
    count: number;
    percent: string | null;
    is_correct: boolean;
};

export type PlickersQuestion = {
    code: string;
    has_answer_key: boolean;
    correct: string | null;
    total: number;
    options: PlickersOption[];
    unanswered: number;
    unanswered_percent: string | null;
};

export type PlickersDistribution = {
    imported_on: string | null;
    in_file: number;
    not_in_file: number;
    notes: string[];
    questions: PlickersQuestion[];
};

export type ItemAnalysis = {
    covered: number;
    caution: string | null;
    note: string;
    domain_note: string;
    bonus_note: string;
    questions_without_domain: number;
    questions: ItemAnalysisQuestion[];
    groups: ItemAnalysisAggregate[];
    domains: ItemAnalysisAggregate[];
    contents: ItemAnalysisAggregate[];
    /** DR-7: limiares por decidir pelo responsável — vazio de propósito. */
    signals: unknown[];
    plickers?: PlickersDistribution;
};

export type ResultsAnalysisProps = {
    /** Perguntas ainda sem domínio e o passo que o resolve (DomainAssignmentCallout). */
    domainAssignment?: DomainAssignment;
    availability: ResultsAvailability;
    context: ResultsContext;
    students: ResultsStudent[];
    dimensions: Dimension[];
    report: ResultsReport | null;
    note: ResultsNote;
    can_edit: boolean;
    include_individual: boolean;
    links: ResultsLinks;
    /** Nulo num elemento em preparação ou anulado. */
    item_analysis?: ItemAnalysis | null;
};
