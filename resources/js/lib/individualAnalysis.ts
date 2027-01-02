/** «Analisar evolução com IA»: what `IndividualAnalysisPanel` sends to Evolução do Aluno. */
export type IndividualAnalysisEvidence = {
    groups: { title: string; facts: { id: string; text: string; sources: string[] }[] }[];
    /** Local only: what the teacher can check. None of it is part of a request. */
    table: {
        elements: IndividualEvidenceElement[];
        domains: IndividualEvidenceLine[];
        learnings: (IndividualEvidenceLine & {
            key: string;
            element: string;
            element_title: string;
            applied_on: string;
            value: string;
            codes: string[];
            result: string;
            same_name_elsewhere: boolean;
            sent: boolean;
        })[];
    };
    limitations: string[];
    elements: { reference: string; title: string; type: string; applied_on: string; result: string | null }[];
    reach: string;
    has_evidence: boolean;
    /** What was chosen: period, domains, with or without the class average. */
    scope: string;
    /** Fingerprint of the choice: two choices may read the same in words. */
    selection: string;
    /** Only on the preview: whether the request fits the ceiling. */
    fits?: boolean;
};

export type IndividualEvidenceElement = {
    ulid: string;
    url: string;
    title: string;
    type: string;
    applied_on: string;
    /** The last time a mark was saved, not the first time it was entered. */
    saved_on: string | null;
    moment: string;
    initial_assessment: boolean;
    result: string | null;
    questions: {
        code: string;
        label: string | null;
        domains: string[];
        state: string;
        state_label: string;
        points: string | null;
        possible: string | null;
        bonus: boolean;
    }[];
};

export type IndividualEvidenceLine = {
    name: string;
    level: 'limited' | 'to_confirm' | 'consistent';
    label: string;
    reason: string;
    days: number;
    questions: number;
    elements: string[];
    first_on: string | null;
    last_on: string | null;
};

/** «2026-10-12» as «12/10/2026», with no time zone in the way. */
export const shortDate = (day: string): string => day.split('-').reverse().join('/');

export type IndividualAnalysisLine = { text: string; facts: string[] };

export type IndividualAnalysisSection = { key: string; title: string; lines: IndividualAnalysisLine[] };

/** A suggestion, bound to facts. A field the engine gave no usable text for is null. */
export type IndividualAnalysisStrategy = {
    subject: string;
    facts: string[];
    aim: string;
    activity: string;
    differentiation: string | null;
    resources: string | null;
    check: string | null;
    next: string | null;
};

export type IndividualAnalysisPanel = {
    available: boolean;
    reason: string | null;
    enrollment_ulid: string;
    action: string;
    periods: { ulid: string; label: string }[];
    domains: { ulid: string; name: string }[];
    /** The choice `preview` describes; '' is the whole year. */
    choice: { period: string; domains: string[]; with_class: boolean; learnings: string[]; without_learnings: boolean };
    max_learnings: number;
    purposes: { value: string; label: string }[];
    /** What that choice would read, before anything is asked. */
    preview: IndividualAnalysisEvidence | null;
    result: {
        enrollment_ulid: string;
        analysis: {
            sections: IndividualAnalysisSection[];
            strategies: IndividualAnalysisStrategy[];
            checks: string[];
            withheld: number;
            over_limit: number;
        };
        purpose: string;
        strategies_title: string;
        evidence: IndividualAnalysisEvidence;
    } | null;
    error: { message: string; retryable?: boolean } | null;
};
