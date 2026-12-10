import type { GoalObservation } from '@/lib/studentGoals';

/**
 * Continuidade pedagógica (E13, EE19; docs/domain-model.md §10.19): o que o servidor envia
 * para o painel «Continuidade» da ficha do aluno acompanhado. Só o que quem acompanha hoje
 * já pode ler — o servidor decide; aqui só se mostra.
 */
export type ContinuityOption = { value: string; label: string };

export type ContinuityDecisionOption = ContinuityOption & {
    requires_grounds: boolean;
    /** Manter e ajustar continuam a medida no acompanhamento de quem decide. */
    continues: boolean;
};

export type ContinuityPrevious = {
    professional: string;
    responsibility_label: string;
    starts_on: string;
    ends_on: string | null;
};

export type ContinuityReview = {
    reviewed_on: string;
    implementation_label: string | null;
    adequacy_label: string | null;
    effectiveness_label: string | null;
    decision_label: string | null;
    reviewer: string;
};

export type ContinuityMeasure = {
    ulid: string;
    title: string | null;
    type_label: string | null;
    status: string;
    status_label: string;
    started_on: string;
    expected_end_on: string | null;
    strategy: string | null;
    author: string;
    anchor_professional: string;
    anchor_ended_on: string | null;
    last_review: ContinuityReview | null;
    transition_decision: ContinuityReview | null;
    to_review: boolean;
    can_decide: boolean;
};

export type ContinuityGoal = {
    ulid: string;
    href: string;
    /** Escrito por quem lê: o texto e a última observação leem-se por inteiro. */
    full: boolean;
    area_label: string | null;
    /** Nulo quando o objetivo é de outro autor e não foi partilhado. */
    description: string | null;
    strategies: string | null;
    expected_outcome: string | null;
    status: string;
    status_label: string;
    /**
     * «Por rever» (§10.19): em curso quando o acompanhamento terminou, e ainda por continuar.
     * Derivado no servidor; o estado do objetivo não muda.
     */
    to_review: boolean;
    starts_on: string;
    ended_on: string | null;
    author: string;
    last_observation: GoalObservation | null;
    continued: { ulid: string; href: string } | null;
    can_continue: boolean;
};

export type ContinuityStrategy = {
    text: string;
    source: 'measure' | 'goal';
    source_label: string;
    context: string;
    /** Só nas medidas: «adequate» ou «partly_adequate» (a última revisão). */
    adequacy?: 'adequate' | 'partly_adequate';
    /** «Adequada em parte»: as limitações escritas nessa revisão, se houver. */
    limitations?: string | null;
};

export type ContinuitySynthesis = {
    ulid: string;
    href: string;
    starts_on: string | null;
    ends_on: string | null;
    author: string;
    finalized_on: string | null;
};

export type Continuity = {
    previous: ContinuityPrevious[];
    goals: ContinuityGoal[];
    measures: ContinuityMeasure[];
    strategies: ContinuityStrategy[];
    synthesis: ContinuitySynthesis | null;
    decisionOptions: ContinuityDecisionOption[];
    implementationOptions: ContinuityOption[];
    adequacyOptions: ContinuityOption[];
};

/** «2026-10-02» → «02/10/2026»; vazio → «—». */
export function continuityDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

/** Uma linha de revisão, como foi registada: só os campos preenchidos, sem conclusões. */
export function reviewSummary(review: ContinuityReview): string {
    return [review.implementation_label && `Implementação: ${review.implementation_label}`, review.adequacy_label && `Adequação: ${review.adequacy_label}`, review.decision_label && `Decisão: ${review.decision_label}`]
        .filter((part): part is string => Boolean(part))
        .join(' · ');
}
