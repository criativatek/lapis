/** «Analisar evolução com IA»: what `IndividualAnalysisPanel` sends to Evolução do Aluno. */
export type IndividualAnalysisEvidence = {
    facts: { id: string; text: string }[];
    limitations: string[];
    elements: {
        reference: string;
        title: string;
        type: string;
        applied_on: string;
        result: string | null;
    }[];
    reach: string;
};

export type IndividualAnalysisLine = { text: string; facts: string[] };

export type IndividualAnalysisPanel = {
    available: boolean;
    reason: string | null;
    enrollment_ulid: string;
    action: string;
    evidence: IndividualAnalysisEvidence | null;
    options: {
        moments: { key: string; label: string }[];
        domains: { ulid: string; name: string }[];
    };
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
