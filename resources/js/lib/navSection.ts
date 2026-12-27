/**
 * A entrada do menu que responde por uma página profunda, pelo prefixo da rota («onde estou»
 * numa turma, numa grelha, numa pauta). A ordem importa: o mais específico primeiro.
 */
const RULES: [RegExp, string][] = [
    [
        /^\/classes\/[^/]+\/(pauta-avaliacao|momentos|avaliacoes-intercalares|exports)(\/|$)/,
        'evaluation-sheets',
    ],
    [/^\/classes\/[^/]+\/classifications(\/|$)/, 'assessments'],
    [/^\/classes\/[^/]+\/(results|analise-avaliacao)(\/|$)/, 'class-analysis'],
    [/^\/classes\/[^/]+\/records(\/|$)/, 'records'],
    [/^\/classes\/[^/]+\/instruments(\/|$)/, 'instruments'],
    [/^\/classes\/[^/]+\/evolucao(\/|$)/, 'student-progress'],
    [/^\/classes\/[^/]+\/self-assessments(\/|$)/, 'self-assessments'],
    [/^\/classes\/[^/]+\/interventions(\/|$)/, 'interventions'],
    [/^\/classes\/[^/]+\/retificacoes(\/|$)/, 'rectifications'],
    [/^\/classes(\/|$)/, 'classes'],
    [/^\/instruments\/(create$|[^/]+\/edit$)/, 'instruments'],
    [/^\/instruments\/[^/]+/, 'assessments'],
    [/^\/reports(\/|$)/, 'reports'],
    [/^\/records(\/|$)/, 'records'],
    [/^\/students(\/|$)/, 'students'],
    [/^\/assessment-profiles(\/|$)/, 'assessment-profiles'],
];

export function sectionKeyFor(path: string): string | null {
    return RULES.find(([pattern]) => pattern.test(path))?.[1] ?? null;
}
