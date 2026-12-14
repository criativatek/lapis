/**
 * Sínteses de avaliação do acompanhamento (E13, contributo 1, decisão 1). Os tipos que o
 * servidor envia — a lista do aluno, os atalhos de intervalo e o editor.
 */
export type SynthesisPreset = {
    key: 'period' | 'last_30_days' | 'school_year';
    label: string;
    starts_on: string;
    ends_on: string;
};

/** As medidas e os objetivos que a síntese levaria no intervalo, para escolher (EE21-4). */
export type SynthesisChoices = {
    measures: { ulid: string; label: string; scope: string }[];
    goals: { ulid: string; label: string }[];
};

export type SynthesisRow = {
    ulid: string;
    title: string;
    status: 'draft' | 'finalized';
    status_label: string;
    scope_label: string;
    starts_on: string | null;
    ends_on: string | null;
    author: string;
    is_own: boolean;
    finalized_at: string | null;
    href: string;
};

export type SynthesisTable = {
    caption: string | null;
    headers: string[];
    rows: string[][];
};

export type SynthesisSection = {
    ulid: string | null;
    key: string;
    heading: string;
    included: boolean;
    body: string | null;
    edited: boolean;
    can_restore: boolean;
    tables: SynthesisTable[];
};

export type SynthesisStudentOption = { ulid: string; identification: string };

/** «2026-10-02» → «02/10/2026». */
export function synthesisDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}
