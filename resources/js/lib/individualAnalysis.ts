/** «Analisar evolução com IA»: what `IndividualAnalysisPanel` sends to Evolução do Aluno. */
export type IndividualAnalysisEvidence = {
    groups: { title: string; facts: { id: string; text: string }[] }[];
    limitations: string[];
    elements: { reference: string; title: string; type: string; applied_on: string; result: string | null }[];
    reach: string;
    has_evidence: boolean;
};

export type IndividualAnalysisLine = { text: string; facts: string[] };

export type IndividualAnalysisPanel = {
    available: boolean;
    reason: string | null;
    enrollment_ulid: string;
    action: string;
    /** What can be read: the whole year first, then each period, each with its own evidence. */
    selections: { value: string; label: string; evidence: IndividualAnalysisEvidence }[];
    domains: { ulid: string; name: string }[];
    result: {
        enrollment_ulid: string;
        analysis: {
            summary: string;
            progress: IndividualAnalysisLine[];
            to_consolidate: IndividualAnalysisLine[];
            strategies: string[];
            withheld: number;
        };
        evidence: IndividualAnalysisEvidence;
    } | null;
    error: { message: string; retryable?: boolean } | null;
};
