/**
 * Procurar um colega pelo nome (docs/colaboracao-entre-contas-pessoais.md, secção 16). Só ao
 * submeter, nunca a cada tecla; por POST, para o nome não ficar em endereços nem em registos. Nada
 * do que se procura ou encontra fica guardado no browser.
 *
 * `reference` é opaca e de curta duração: serve só para convidar a partir desta resposta. Vem nula
 * quando não há nada a convidar (já é colega, já tem convite).
 */
export type FoundColleague = {
    reference: string | null;
    name: string;
    info: string | null;
    status: 'available' | 'colleague' | 'invited' | 'waiting';
    available_from: string | null;
};

export type ColleagueSearchOutcome =
    | { kind: 'ok'; results: FoundColleague[]; more: boolean }
    | { kind: 'invalid' | 'failed'; message: string };

function xsrfToken(): string {
    return decodeURIComponent(
        document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
    );
}

export async function searchColleagues(
    name: string,
): Promise<ColleagueSearchOutcome> {
    try {
        const response = await fetch('/colaboracao/colegas/pesquisa', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({ name }),
        });

        if (response.status === 422) {
            const body = (await response.json()) as {
                errors?: Record<string, string[]>;
            };

            return {
                kind: 'invalid',
                message:
                    body.errors?.name?.[0] ??
                    'Verifique o nome que quer procurar.',
            };
        }

        if (response.status === 401 || response.status === 419) {
            return {
                kind: 'failed',
                message:
                    'A sua sessão terminou. Recarregue a página para voltar a entrar.',
            };
        }

        if (!response.ok) {
            return {
                kind: 'failed',
                message: 'Não foi possível pesquisar. Tente outra vez.',
            };
        }

        const body = (await response.json()) as {
            results: FoundColleague[];
            more: boolean;
        };

        return { kind: 'ok', results: body.results, more: body.more };
    } catch {
        return {
            kind: 'failed',
            message:
                'Não foi possível pesquisar. Verifique a ligação e tente outra vez.',
        };
    }
}
