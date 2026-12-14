import type { MeasureReference } from '@/lib/measureReferences';
import type { ResourceReference } from '@/lib/pedagogicalResources';

/**
 * Os tipos dos objetivos individuais (E13, EE10, EE11), partilhados pelas páginas da área
 * «Acompanhamento». O servidor decide o que cada pessoa lê (StudentGoalReader): um objetivo
 * que é história de outro autor chega com `full: false` e sem os textos privados.
 */
export type Option = { value: string; label: string };

export type GoalObservation = {
    ulid: string;
    observed_on: string;
    value: string | null;
    value_label: string | null;
    scale_level: string | null;
    scale_label: string | null;
    autonomy_level: string | null;
    autonomy_label: string | null;
    performance: string | null;
    performance_label: string | null;
    note: string | null;
    author: string;
    is_own: boolean;
    can_remove: boolean;
    session_on: string | null;
};

export type GoalReview = {
    ulid: string;
    reviewed_on: string;
    decision: string;
    decision_label: string;
    grounds: string | null;
    reviewer: string;
};

export type GoalIndicator = {
    type: string;
    label: string;
    unit: string | null;
    target: string | null;
    target_label: string | null;
};

export type StudentGoal = {
    ulid: string;
    active: boolean;
    full: boolean;
    can_write: boolean;
    area: string | null;
    area_label: string | null;
    starts_on: string;
    due_on: string | null;
    overdue: boolean;
    status: string;
    status_label: string;
    status_changed_on: string | null;
    /** «Por rever» (§10.19): em curso, de um acompanhamento terminado, por continuar. */
    to_review?: boolean;
    shared: boolean;
    author: string;
    indicator: GoalIndicator;
    observations_count: number;
    description: string | null;
    strategies: string | null;
    initial_situation: string | null;
    expected_outcome: string | null;
    monitoring_criteria: string | null;
    responsibles: string[];
    responsible_ids: number[];
    observations: GoalObservation[];
    reviews: GoalReview[];
    /** Os recursos da biblioteca referidos (EE17): só na página do objetivo, a quem o lê por inteiro. */
    resources?: ResourceReference[];
    /** As medidas que o suportam (EE06): também só na página do objetivo, a quem o lê por inteiro. */
    measures?: {
        ulid: string;
        references: MeasureReference[];
        type_label: string | null;
        status_label: string;
        started_on: string;
        class_label: string | null;
        href: string | null;
    }[];
};

export type ObservationOptions = {
    scaleLevels: Option[];
    autonomyLevels: Option[];
    performances: Option[];
    today: string;
};

export const NUMERIC_INDICATORS = ['frequency', 'percentage', 'duration'];

export function isNumericIndicator(type: string): boolean {
    return NUMERIC_INDICATORS.includes(type);
}

/** «2026-10-15» → «15/10/2026». */
export function shortDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

/** O título de um objetivo cuja descrição não se lê (história de outro autor, não partilhada). */
export function goalTitle(goal: Pick<StudentGoal, 'description' | 'area_label'>): string {
    if (goal.description) {
        return goal.description;
    }

    return goal.area_label ? `Objetivo de ${goal.area_label}` : 'Objetivo';
}

/**
 * Os objetivos por área, as áreas por ordem alfabética — «Outra» e os sem área no fim —, sem
 * mexer na ordem dos objetivos dentro de cada uma. Só arruma: nenhuma área tem pontuação.
 */
export function goalsByArea(goals: StudentGoal[]): { key: string; label: string; goals: StudentGoal[] }[] {
    const groups = new Map<string, { key: string; label: string; goals: StudentGoal[] }>();

    for (const goal of goals) {
        const key = goal.area ?? '';
        const group = groups.get(key) ?? { key, label: goal.area_label ?? 'Sem área indicada', goals: [] };
        group.goals.push(goal);
        groups.set(key, group);
    }

    const rank = (key: string): number => (key === '' ? 2 : key === 'other' ? 1 : 0);

    return [...groups.values()].sort((a, b) => rank(a.key) - rank(b.key) || a.label.localeCompare(b.label, 'pt'));
}

/** O que uma observação diz, numa linha: valor, autonomia e desempenho, separados. */
export function observationSummary(observation: GoalObservation): string {
    return [observation.value_label, observation.scale_label, observation.autonomy_label, observation.performance_label]
        .filter((part): part is string => part !== null && part !== '')
        .join(' · ');
}
