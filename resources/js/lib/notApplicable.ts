/**
 * «Não aplicável», com o motivo — o par de `App\Domain\Assessment\NotApplicableReason`
 * (DEC-RESP-20261225-L, 13.6). O servidor decide o motivo; aqui só se diz. Mudar um é mudar o outro.
 */
export type NotApplicableReason = 'late_entry' | 'left' | 'not_attending' | 'teacher';

export const NOT_APPLICABLE_LABEL = 'Não aplicável';

export const NOT_APPLICABLE_DETAILS: Record<NotApplicableReason, string> = {
    late_entry: 'entrou depois',
    left: 'já tinha saído',
    not_attending: 'não frequentava a disciplina',
    teacher: 'marcado pelo professor',
};

/** «entrou depois»; null sem motivo conhecido. */
export function notApplicableDetail(reason: string | null | undefined): string | null {
    return reason ? (NOT_APPLICABLE_DETAILS[reason as NotApplicableReason] ?? null) : null;
}

/** «Não aplicável — entrou depois»; sem motivo conhecido, só «Não aplicável». */
export function notApplicableLabel(reason: string | null | undefined): string {
    const detail = notApplicableDetail(reason);

    return detail ? `${NOT_APPLICABLE_LABEL} — ${detail}` : NOT_APPLICABLE_LABEL;
}

/** A frase para um `title`: «Não aplicável — entrou depois: o elemento não conta para este aluno.» */
export function notApplicableTitle(reason: string | null | undefined): string {
    return `${notApplicableLabel(reason)}: este elemento não conta para este aluno.`;
}
