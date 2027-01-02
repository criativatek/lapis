export type Option = { value: string; label: string };

export type Followup = {
    decision_state: string;
    reason_category: string | null;
    reason: string | null;
    owner_label: string | null;
    priority: string | null;
    next_step: string | null;
    review_on: string | null;
    notes: string | null;
    updated_at: string | null;
    updated_by: string | null;
};

export type FeatureRow = {
    id: string;
    name: string;
    area: string;
    description: string;
    development: string;
    development_label: string;
    version: string | null;
    state: string;
    state_label: string;
    explanation: string;
    plans: string[] | null;
    experimental: boolean;
    incoherences: string[];
    followup: Followup | null;
    stale: boolean;
    overdue: boolean;
    unavailable: boolean;
    /** Fora do catálogo do repositório: só existe no acompanhamento. */
    private: boolean;
};

export type Options = {
    areas: Option[];
    states: Option[];
    versions: Option[];
    plans: Option[];
    owners: Option[];
    priorities: Option[];
    reasons: Option[];
    decisions: Option[];
    reviews: Option[];
    sorts: Option[];
};

/** A cor nunca é a única portadora: o rótulo do estado está sempre escrito. */
export function stateClasses(state: string): string {
    switch (state) {
        case 'available':
        case 'experimental':
            return 'bg-green-100 text-green-900 dark:bg-green-950 dark:text-green-200';
        case 'scheduled':
        case 'pilot':
        case 'demo_only':
            return 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200';
        case 'off':
        case 'blocked':
        case 'unknown':
            return 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200';
        default:
            return 'bg-muted text-muted-foreground';
    }
}

/** `AAAA-MM-DD` (ou uma data ISO) como se escreve cá, sem mudar de dia com o fuso. */
export function formatDate(value: string): string {
    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}
