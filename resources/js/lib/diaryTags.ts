import {
    announceLegalAcceptanceRefusal,
    readLegalAcceptanceRefusal,
} from '@/lib/legalAcceptanceRefusal';

/**
 * O DIÁRIO COM ETIQUETAS (E13, contributo 1 de docentes, decisão 4): a biblioteca de
 * atividades e estratégias frequentes que se marcam numa sessão, a apreciação qualitativa por
 * aluno e o sumário gerado das seleções — SEM IA: composição determinística de texto, que o
 * professor edita. As mesmas entradas dão sempre o mesmo texto.
 */
export type DiaryTagOption = {
    ulid: string;
    label: string;
    area: string | null;
    area_label: string | null;
    default_sentence: string | null;
    system: boolean;
    favourite: boolean;
    hidden: boolean;
    archived: boolean;
    last_used_on: string | null;
};

export type SessionAppraisalValue = 'with_difficulty' | 'with_some_support' | 'as_expected' | 'above_expected';

export type SessionAppraisalOption = {
    value: SessionAppraisalValue;
    label: string;
    /** O que fica escrito no objetivo ao registar (uma só leitura: autonomia OU desempenho). */
    goal_label: string;
};

/** O que o servidor envia às páginas que abrem o registo de uma sessão de apoio. */
export type DiaryTagLibrary = {
    tags: DiaryTagOption[];
    areas: { value: string; label: string }[];
    appraisals: SessionAppraisalOption[];
};

/** Um objetivo que o autor pode marcar como trabalhado nesta sessão, para um aluno. */
export type SessionGoalOption = {
    ulid: string;
    description: string;
    area: string | null;
    area_label: string | null;
    /** Já há uma observação deste objetivo registada a partir desta sessão. */
    observed: boolean;
};

/** Quantas etiquetas se mostram de imediato (favoritas e recentes primeiro). */
export const QUICK_TAGS = 8;

/** «leitura» encontra «Reeducação da Leitura»; sem acentos nem maiúsculas. */
export function normaliseForSearch(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .trim();
}

/**
 * As etiquetas à vista: sem pesquisa, as primeiras da biblioteca (já ordenada pelo servidor:
 * favoritas, recentes, por área) mais as escolhidas; com pesquisa, todas as que a contêm.
 */
export function visibleTags(library: DiaryTagOption[], selected: string[], search: string, limit = QUICK_TAGS): DiaryTagOption[] {
    const needle = normaliseForSearch(search);

    if (needle !== '') {
        return library.filter((tag) => normaliseForSearch(tag.label).includes(needle));
    }

    const quick = library.slice(0, limit);
    const extra = library.filter((tag, index) => index >= limit && selected.includes(tag.ulid));

    return [...quick, ...extra];
}

function cleanText(value: string): string {
    return value.replace(/\s+/g, ' ').trim();
}

/** Primeira letra maiúscula e ponto final — sem tocar no resto da frase. */
function asSentence(value: string): string {
    const text = cleanText(value);

    if (text === '') {
        return '';
    }

    const capitalised = text.charAt(0).toLocaleUpperCase('pt-PT') + text.slice(1);

    return /[.!?…]$/.test(capitalised) ? capitalised : `${capitalised}.`;
}

function withoutFinalStop(value: string): string {
    return cleanText(value).replace(/[.;:]+$/, '');
}

/**
 * O SUMÁRIO GERADO DAS SELEÇÕES (sem IA). Regra fixa, pela ordem em que as etiquetas foram
 * escolhidas:
 *
 *  1. cada etiqueta com frase para o sumário dá essa frase;
 *  2. as restantes juntam-se numa só: «Atividades e estratégias: A; B.»;
 *  3. os objetivos trabalhados (sem repetir) numa linha própria: «Objetivos trabalhados: X; Y.».
 *
 * Nada é inventado: só entram textos que o professor (ou a biblioteca do sistema) escreveu.
 */
export function composeSessionSummary(
    tags: Pick<DiaryTagOption, 'label' | 'default_sentence'>[],
    goals: Pick<SessionGoalOption, 'description'>[] = [],
): string {
    const sentences: string[] = [];
    const labelsOnly: string[] = [];

    for (const tag of tags) {
        const sentence = tag.default_sentence === null ? '' : asSentence(tag.default_sentence);

        if (sentence !== '') {
            sentences.push(sentence);
        } else if (cleanText(tag.label) !== '') {
            labelsOnly.push(withoutFinalStop(tag.label));
        }
    }

    if (labelsOnly.length > 0) {
        sentences.push(`Atividades e estratégias: ${labelsOnly.join('; ')}.`);
    }

    const goalTexts: string[] = [];

    for (const goal of goals) {
        const text = withoutFinalStop(goal.description);

        if (text !== '' && !goalTexts.includes(text)) {
            goalTexts.push(text);
        }
    }

    const lines = [sentences.join(' ')];

    if (goalTexts.length > 0) {
        lines.push(`Objetivos trabalhados: ${goalTexts.join('; ')}.`);
    }

    return lines.filter((line) => line !== '').join('\n');
}

/**
 * O QUE FAZER COM O TEXTO GERADO, sem nunca apagar em silêncio o que o professor escreveu:
 *
 *  - `insert`: o campo está vazio;
 *  - `replace`: o campo tem exatamente o último texto gerado (ainda não foi mexido);
 *  - `same`: o campo já tem este texto;
 *  - `ask`: o campo tem texto escrito pelo professor — pede-se confirmação (substituir ou
 *    acrescentar no fim).
 */
export type SummaryMergeDecision = 'insert' | 'replace' | 'same' | 'ask';

export function summaryMergeDecision(current: string, lastGenerated: string | null, generated: string): SummaryMergeDecision {
    if (current === generated) {
        return 'same';
    }

    if (current.trim() === '') {
        return 'insert';
    }

    if (lastGenerated !== null && current === lastGenerated) {
        return 'replace';
    }

    return 'ask';
}

/** Acrescenta o texto gerado no fim do que já lá estava, numa linha nova. */
export function appendGenerated(current: string, generated: string): string {
    return `${current.trimEnd()}\n${generated}`;
}

/**
 * Os objetivos SUGERIDOS pelas etiquetas escolhidas: os da mesma área. Só uma sugestão — nunca
 * se marcam sozinhos.
 */
export function suggestedGoalUlids(goals: SessionGoalOption[], tags: Pick<DiaryTagOption, 'area'>[]): string[] {
    const areas = new Set(tags.map((tag) => tag.area).filter((area): area is string => area !== null));

    return goals.filter((goal) => goal.area !== null && areas.has(goal.area)).map((goal) => goal.ulid);
}

function xsrfToken(): string {
    return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
}

export type CreateTagResult = { kind: 'ok'; tag: DiaryTagOption } | { kind: 'invalid' | 'failed'; message: string };

/**
 * «+ nova etiqueta» sem sair do formulário: um pedido que devolve a etiqueta criada (ou a que
 * já tinha esse nome). Nunca lança — o que estava escrito na sessão fica onde estava.
 */
export async function createDiaryTag(label: string, area: string | null): Promise<CreateTagResult> {
    try {
        const response = await fetch('/acompanhamento/etiquetas', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({ label, area }),
        });

        if (response.status === 422) {
            const body = (await response.json()) as { errors?: Record<string, string[]> };

            return { kind: 'invalid', message: body.errors?.label?.[0] ?? body.errors?.area?.[0] ?? 'Verifique o nome da etiqueta.' };
        }

        const refusal = await readLegalAcceptanceRefusal(response);

        if (refusal) {
            announceLegalAcceptanceRefusal(refusal);

            return { kind: 'failed', message: `${refusal.message} O registo da sessão continua aqui.` };
        }

        if (!response.ok) {
            return { kind: 'failed', message: 'Não foi possível criar a etiqueta. O registo da sessão continua aqui — tente outra vez.' };
        }

        return { kind: 'ok', tag: ((await response.json()) as { tag: DiaryTagOption }).tag };
    } catch {
        return { kind: 'failed', message: 'Não foi possível criar a etiqueta: a ligação falhou. O registo da sessão continua aqui.' };
    }
}
