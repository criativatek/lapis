/**
 * O CONTEÚDO DE UMA ADAPTAÇÃO CURRICULAR (EE06, parte 1) e os objetivos que uma medida serve —
 * a forma como o servidor os envia (CurricularAdaptationContent, MeasureGoalLinks). O quarto
 * elemento, `strategies`, é a estratégia da própria medida: nunca uma segunda cópia.
 */
export type CurricularAdaptation = {
    changes: string | null;
    expectations: string | null;
    strategies: string | null;
    assessment: string | null;
};

export type MeasureGoal = {
    ulid: string;
    description: string | null;
    area_label: string | null;
    status_label: string;
    /** Só a quem acompanha hoje o aluno; os professores da turma leem o objetivo partilhado sem o abrir. */
    href: string | null;
    /** Só nas opções do formulário de uma turma: a inscrição do aluno do objetivo. */
    enrollment_id?: number | null;
};

/** O máximo de carateres de cada elemento (CurricularAdaptationContent::MAX_LENGTH). */
export const CURRICULAR_TEXT_MAX = 1000;

/** Os mesmos códigos nas redações de 2018 e de 2027, no tipo e na medida legal. */
const ADAPTATION_CODES = ['non_significant_curricular_adaptation', 'significant_curricular_adaptation'];

export function isCurricularAdaptation(types: string[], measureCodes: string[]): boolean {
    return [...types, ...measureCodes].some((code) => ADAPTATION_CODES.includes(code));
}

/**
 * Os objetivos que o formulário mostra: os dos alunos escolhidos (numa medida do acompanhamento,
 * todos os do aluno) e os que a medida já tinha ligados e já não se oferecem (por exemplo, de um
 * acompanhamento terminado), para uma edição não os perder.
 */
export function goalChoices(options: MeasureGoal[], linked: MeasureGoal[], enrollmentIds: number[] | null): MeasureGoal[] {
    const offered = options.filter((goal) => enrollmentIds === null || (goal.enrollment_id != null && enrollmentIds.includes(goal.enrollment_id)));
    const known = new Set(options.map((goal) => goal.ulid));

    return [...offered, ...linked.filter((goal) => !known.has(goal.ulid))];
}
