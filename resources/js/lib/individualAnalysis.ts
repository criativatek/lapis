/** «Analisar evolução com IA»: what `IndividualAnalysisPanel` sends to Evolução do Aluno. */
export type IndividualAnalysisEvidence = {
    groups: { title: string; facts: { id: string; text: string }[] }[];
    limitations: string[];
    elements: { reference: string; title: string; type: string; applied_on: string; result: string | null }[];
    reach: string;
    has_evidence: boolean;
    /** What was chosen: period, domains, with or without the class average. */
    scope: string;
};

export type IndividualAnalysisLine = { text: string; facts: string[] };

export type IndividualAnalysisPanel = {
    available: boolean;
    reason: string | null;
    enrollment_ulid: string;
    action: string;
    periods: { ulid: string; label: string }[];
    domains: { ulid: string; name: string }[];
    /** The choice `preview` describes; '' is the whole year. */
    choice: { period: string; domains: string[]; with_class: boolean };
    /** What that choice would read, before anything is asked. */
    preview: IndividualAnalysisEvidence | null;
    result: {
        enrollment_ulid: string;
        analysis: {
            summary: string;
            progress: IndividualAnalysisLine[];
            to_consolidate: IndividualAnalysisLine[];
            strategies: string[];
            withheld: number;
            progress_withheld: boolean;
            consolidate_withheld: boolean;
        };
        evidence: IndividualAnalysisEvidence;
    } | null;
    error: { message: string; retryable?: boolean } | null;
};
