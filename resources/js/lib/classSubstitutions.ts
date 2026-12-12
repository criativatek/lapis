/**
 * Substituições de docentes (product-direction §2.7): tipos e pequenos textos partilhados
 * pelas páginas do responsável da organização.
 */
export type SubstitutionPending = { tone: 'warning' | 'info'; label: string };

export type ClassSubstitution = {
    ulid: string;
    kind: 'temporary' | 'handover';
    /** Sem nome quando a conta já foi encerrada e anonimizada. */
    name: string | null;
    starts_on: string;
    expected_end_on: string | null;
    ends_on: string | null;
    pending: SubstitutionPending | null;
};

export type HistoryPeriod = {
    name: string | null;
    role: string;
    started_on: string;
    ended_on: string | null;
    start_reason: string;
    end_reason: string | null;
};

export const UNNAMED_TEACHER = 'um professor que já não está na organização';

/** «2027-01-12» → «12/01/2027». */
export function shortDate(value: string): string {
    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

export function kindLabel(kind: ClassSubstitution['kind']): string {
    return kind === 'temporary' ? 'Substituto(a)' : 'Passagem de testemunho (consulta)';
}

/** «Rui Teste — Substituto(a) · de 12/01/2027 a 30/01/2027 · Início de substituição; Fim da substituição». */
export function historyLine(period: HistoryPeriod): string {
    const who = period.name ?? UNNAMED_TEACHER;
    const when = period.ended_on === null ? `desde ${shortDate(period.started_on)}` : `de ${shortDate(period.started_on)} a ${shortDate(period.ended_on)}`;
    const why = period.end_reason === null ? period.start_reason : `${period.start_reason}; ${period.end_reason}`;

    return `${who} — ${period.role} · ${when} · ${why}`;
}
