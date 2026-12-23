/**
 * Um segundo olhar, local, sobre o texto livre que vai ser projetado (sumário,
 * TPC, mensagens, agradecimento próprio, atividades): o servidor nunca manda
 * dados de alunos para a Sala de Aula, mas o próprio professor pode ter escrito
 * um nome, um contacto ou uma nota sem reparar.
 *
 * Regras deliberadas:
 *  - corre só no navegador: o texto não sai daqui para ser verificado;
 *  - é um aviso, nunca um bloqueio: o professor decide se projeta;
 *  - diz só a CATEGORIA («um número de telefone»), nunca repete o trecho —
 *    o aviso pode estar ele próprio a ser projetado com o ecrã duplicado;
 *  - prefere falhar por defeito a incomodar: um sumário de Português fala de
 *    «frases negativas», de «classificação de orações» e de «Lição n.º 12»,
 *    e isso não pode disparar nada.
 */

import type { StageConfig } from './engine';

export type PrivacyHintKind =
    | 'email'
    | 'phone'
    | 'long-number'
    | 'student-number'
    | 'student-name'
    | 'health'
    | 'discipline'
    | 'grade'
    | 'attendance'
    | 'family';

export const PRIVACY_HINT_LABELS: Record<PrivacyHintKind, string> = {
    email: 'um endereço de email',
    phone: 'um número de telefone',
    'long-number': 'um número longo (NIF, cartão ou processo)',
    'student-number': 'um número de aluno',
    'student-name': 'o que parece o nome de um aluno',
    health: 'informação de saúde ou de necessidades educativas',
    discipline: 'informação disciplinar',
    grade: 'uma nota ou classificação de um aluno',
    attendance: 'informação sobre faltas',
    family: 'um contacto ou dado da família',
};

const UPPER = 'A-ZÁÀÂÃÉÊÍÓÔÕÚÇ';
const LOWER = 'a-záàâãéêíóôõúç';

const RULES: Array<[PrivacyHintKind, RegExp]> = [
    ['email', /[^\s@]+@[^\s@]+\.[^\s@]{2,}/u],
    [
        'phone',
        /(?<!\d)(?:\+351[ .-]?)?(?:[29]\d{2}[ .-]?\d{3}[ .-]?\d{3}|9\d[ .-]\d{3}[ .-]\d{2}[ .-]\d{2})(?!\d)/u,
    ],
    // Um NIF, cartão ou processo (também em grupos de três); um ISBN não conta.
    [
        'long-number',
        /(?<![\d,.])(?!97[89]\d{10}(?!\d))(?:[013-8]\d{8}|[013-8]\d{2} \d{3} \d{3}|\d{10,})(?![\d,.])/u,
    ],
    [
        'student-number',
        /\b(?:alun[oa]s?|estudantes?|processo)\s*(?:n\.?\s*[ºo°]\.?|n[úu]mero)\s*\d+/iu,
    ],
    // Só na mesma linha: «…ao colega» no fim do sumário e o TPC na linha seguinte não são um nome.
    [
        'student-name',
        new RegExp(
            `\\b(?:[Aa]lun[oa]|[Ee]studante|[Cc]olega)[ \\t]+[${UPPER}][${LOWER}]{2,}`,
            'u',
        ),
    ],
    [
        'health',
        /\b(?:sa[úu]de|m[ée]dic[oa]s?|diagn[óo]stic[oa]s?|medica[çc][ãa]o|terapia|terapeuta|psic[óo]log[oa]|dislexia|hiperatividade|autismo|epilepsia|diabetes)\b/iu,
    ],
    // As siglas só em maiúsculas («pei», «pit» minúsculos são outra coisa).
    ['health', /\b(?:PEI|NEE|PHDA|PIT)\b/u],
    [
        'discipline',
        /\b(?:participa[çc][ãa]o|ocorr[êe]ncia|processo|medida|falta)\s+disciplinar(?:es)?\b|(?<!pontos\s+de\s+)\bsuspens[ãa]o\b/iu,
    ],
    // Uma nota DE ALGUÉM: «teve negativa», «tirou 12», «ficou com 9,5 valores».
    // «nota 3 do poema» ou «vale 20 valores» não contam.
    [
        'grade',
        /\b(?:teve|tirou|obteve)\s+(?:nota|n[íi]vel|negativa|positiva|um|uma|\d)|\bficou\s+com\s+(?:nota|n[íi]vel|negativa|positiva|\d)/iu,
    ],
    [
        'attendance',
        /\bfaltas?\s+(?:injustificadas?|justificadas?|de\s+presen[çc]a|de\s+material|de\s+pontualidade)\b|\bfaltou\b/iu,
    ],
    [
        'family',
        /\bencarregad[oa]s?\s+de\s+educa[çc][ãa]o\b|\bmorada\b|\bc[óo]digo\s+postal\b|\b\d{4}-\d{3}\b/iu,
    ],
];

/** As categorias que o texto parece conter, sem repetições, pela ordem das regras. */
export function privacyHints(
    text: string | null | undefined,
): PrivacyHintKind[] {
    const value = (text ?? '').trim();

    if (value === '') {
        return [];
    }

    const kinds = RULES.filter(([, pattern]) => pattern.test(value)).map(
        ([kind]) => kind,
    );

    return [...new Set(kinds)];
}

/** A frase do aviso — só as categorias, nunca o trecho. Vazio quando não há nada. */
export function privacyHintMessage(kinds: PrivacyHintKind[]): string {
    if (kinds.length === 0) {
        return '';
    }

    const labels = kinds.map((kind) => PRIVACY_HINT_LABELS[kind]);
    const list =
        labels.length === 1
            ? labels[0]
            : `${labels.slice(0, -1).join(', ')} e ${labels[labels.length - 1]}`;

    return `Parece conter ${list}. Confirmar que pode ser visto pela turma.`;
}

/**
 * Os textos que o professor já confirmou nesta página: confirmados uma vez, não
 * se volta a perguntar pelo mesmo texto. Só em memória — fechar a página esquece.
 */
const confirmed = new Set<string>();

export function confirmForProjection(text: string): void {
    confirmed.add(text.trim());
}

export function isConfirmedForProjection(text: string): boolean {
    return confirmed.has(text.trim());
}

/**
 * Confirma o texto inteiro E cada parte (sumário, TPC, instruções), para que
 * projetar depois só o TPC já confirmado não volte a perguntar.
 */
export function confirmConfigForProjection(cfg: StageConfig): void {
    for (const part of [projectedTextOf(cfg), ...projectedPartsOf(cfg)]) {
        confirmForProjection(part);
    }
}

/**
 * Se uma configuração tem avisos ainda por confirmar: numa parte (o TPC por si),
 * ou só no conjunto — um padrão que se forma ao juntar o sumário e o TPC.
 */
export function configNeedsProjectionCheck(cfg: StageConfig): boolean {
    const whole = projectedTextOf(cfg);

    if (!needsProjectionCheck(whole)) {
        return false;
    }

    const parts = projectedPartsOf(cfg);

    if (parts.some(needsProjectionCheck)) {
        return true;
    }

    const partKinds = new Set(parts.flatMap((part) => privacyHints(part)));

    return privacyHints(whole).some((kind) => !partKinds.has(kind));
}

/** Se um texto precisa de confirmação antes de ir para o ecrã. */
export function needsProjectionCheck(text: string | null | undefined): boolean {
    const value = (text ?? '').trim();

    return privacyHints(value).length > 0 && !isConfirmedForProjection(value);
}

function projectedPartsOf(cfg: StageConfig): string[] {
    return [cfg.text, cfg.sub?.text, cfg.instructions]
        .filter(
            (part): part is string =>
                typeof part === 'string' && part.trim() !== '',
        )
        .map((part) => part.trim());
}

/** Todo o texto livre que uma configuração põe no ecrã. */
export function projectedTextOf(cfg: StageConfig): string {
    return [cfg.text, cfg.sub?.text, cfg.instructions]
        .filter(
            (part): part is string =>
                typeof part === 'string' && part.trim() !== '',
        )
        .join('\n');
}

/** Só para os testes. */
export function resetProjectionConfirmations(): void {
    confirmed.clear();
}
