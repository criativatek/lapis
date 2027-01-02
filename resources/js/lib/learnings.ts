/**
 * AS APRENDIZAGENS COM IDENTIDADE: conteúdos, competências e aprendizagens essenciais da biblioteca
 * pessoal do professor, cada uma com um ulid estável, que se associam às questões da grelha. Associar
 * nunca altera o cálculo: é o que a questão avalia, não a nota. Nada aqui junta aprendizagens pelo nome.
 */
export type LearningKindValue =
    'learning_content' | 'learning_competence' | 'learning_essential';

export type LearningKindOption = { value: LearningKindValue; label: string };

export type LearningSubject = { ulid: string; name: string };

/** Uma aprendizagem como o seletor e a biblioteca a mostram. */
export type PickerLearning = {
    ulid: string;
    kind: LearningKindValue;
    kind_label: string;
    label: string;
    /** Outras designações: só para encontrar. */
    aliases: string[];
    subject: LearningSubject | null;
    grade_level: string | null;
    /** Da biblioteca do próprio (as outras são do sistema, de uma fonte curricular registada). */
    mine: boolean;
    system: boolean;
};

export type LearningPickerPayload = {
    learnings: PickerLearning[];
    /** Há mais do que as mostradas: as restantes encontram-se pela pesquisa (`?q=`). */
    truncated: boolean;
    kinds: LearningKindOption[];
    manage_url: string;
};

/** Uma associação ativa de uma questão. `entry_ulid` só quando a aprendizagem está na biblioteca de quem vê. */
export type ItemLearningLink = {
    ulid: string;
    entry_ulid: string | null;
    label: string;
    kind_label: string;
    mine: boolean;
};

/** O que a grelha recebe quando a funcionalidade está ligada (ausente, a grelha fica como era). */
export type GridLearnings = {
    links: Record<string, ItemLearningLink[]>;
    subject: LearningSubject | null;
    grade_level: string | null;
    manage_url: string;
};

function xsrfToken(): string {
    return decodeURIComponent(
        document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
    );
}

function headers(): Record<string, string> {
    return {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
    };
}

async function firstError(
    response: Response,
    fallback: string,
): Promise<string> {
    if (response.status !== 422 && response.status !== 403) {
        return fallback;
    }

    try {
        const body = (await response.json()) as {
            errors?: Record<string, string[]>;
            message?: string;
        };
        const first = Object.values(body.errors ?? {})[0]?.[0];

        if (first) {
            return first;
        }

        if (response.status === 403) {
            return body.message &&
                body.message !== 'This action is unauthorized.'
                ? body.message
                : 'Não tem permissão para alterar esta questão.';
        }

        return body.message ?? fallback;
    } catch {
        return fallback;
    }
}

export type CreateLearningInput = {
    kind: LearningKindValue;
    label: string;
    subject: string | null;
    grade_level: string | null;
};

/** Acrescenta uma aprendizagem à biblioteca a partir do seletor (POST JSON). */
export async function createLearning(
    input: CreateLearningInput,
): Promise<{ learning: PickerLearning } | { error: string }> {
    try {
        const response = await fetch('/aprendizagens', {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers(),
            body: JSON.stringify(input),
        });

        if (response.status === 201) {
            return (await response.json()) as { learning: PickerLearning };
        }

        return {
            error: await firstError(
                response,
                'Não foi possível guardar a aprendizagem. Tente de novo.',
            ),
        };
    } catch {
        return {
            error: 'Não foi possível guardar a aprendizagem. Verifique a ligação e tente de novo.',
        };
    }
}

/**
 * Grava as aprendizagens de uma questão; devolve as associações como ficaram. `seenLinks`: as associações
 * que estavam no ecrã — só essas podem sair (o que outro separador acrescentou entretanto fica).
 */
export async function saveItemLearnings(
    instrumentUlid: string,
    itemUlid: string,
    entries: string[],
    seenLinks: string[],
    removeLinks: string[],
): Promise<{ links: ItemLearningLink[] } | { error: string }> {
    try {
        const response = await fetch(
            `/instruments/${instrumentUlid}/items/${itemUlid}/aprendizagens`,
            {
                method: 'PUT',
                credentials: 'same-origin',
                headers: headers(),
                body: JSON.stringify({
                    entries,
                    seen_links: seenLinks,
                    remove_links: removeLinks,
                }),
            },
        );

        if (response.ok) {
            return (await response.json()) as { links: ItemLearningLink[] };
        }

        return {
            error: await firstError(
                response,
                'Não foi possível guardar as aprendizagens da questão. Tente de novo.',
            ),
        };
    } catch {
        return {
            error: 'Não foi possível guardar as aprendizagens da questão. Verifique a ligação e tente de novo.',
        };
    }
}

/** Sem maiúsculas nem acentos, como a pesquisa do servidor. */
export function foldLearningText(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}
