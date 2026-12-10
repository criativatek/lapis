/**
 * O BANCO DE RECURSOS E ESTRATÉGIAS (E13, EE17; docs/domain-model.md §10.23): estratégias,
 * atividades, materiais, ligações e modelos que um profissional guarda para reutilizar no diário e
 * nos objetivos. Privados por omissão; numa instituição o dono pode partilhá-los com a escola.
 *
 * Não são sobre alunos e não guardam ficheiros: título, descrição, ligação (http/https), fonte e
 * nota de licença escritas pelo próprio.
 */
export type ResourceKind = 'strategy' | 'activity' | 'material' | 'external_link' | 'template';

export type Option = { value: string; label: string };

/** Um recurso tal como a biblioteca o mostra. */
export type PedagogicalResourceRow = {
    ulid: string;
    kind: ResourceKind;
    kind_label: string;
    title: string;
    description: string | null;
    url: string | null;
    source: string | null;
    licence_note: string | null;
    areas: Option[];
    tags: { facet: string; facet_label: string; value: string }[];
    favourite: boolean;
    shared: boolean;
    archived: boolean;
    own: boolean;
    author: string;
};

/**
 * Uma REFERÊNCIA a um recurso num objetivo ou numa sessão: o que quem a lê vê — o título, o tipo e
 * a ligação. Mais nada.
 */
export type ResourceReference = {
    ulid: string;
    title: string;
    kind: ResourceKind;
    kind_label: string;
    url: string | null;
    archived: boolean;
    /** Não está partilhado com a escola (privado do dono). */
    private: boolean;
    /** É de quem lê. */
    own: boolean;
};

/** Uma opção do seletor do diário e dos objetivos. */
export type ResourceOption = ResourceReference & { favourite: boolean; author: string };

/**
 * Só ligações web: o servidor já recusa outra coisa, e aqui nunca se faz uma ligação clicável de um
 * endereço que não comece por http:// ou https:// (nem `javascript:`, nem `data:`).
 */
export function safeResourceUrl(url: string | null | undefined): string | null {
    if (typeof url !== 'string') {
        return null;
    }

    const trimmed = url.trim();

    return /^https?:\/\/[^\s]+$/i.test(trimmed) ? trimmed : null;
}

/** O servidor do endereço, para mostrar ao lado do título («exemplo.pt»). */
export function resourceHost(url: string | null | undefined): string | null {
    const safe = safeResourceUrl(url);

    if (safe === null) {
        return null;
    }

    try {
        return new URL(safe).host.replace(/^www\./, '');
    } catch {
        return null;
    }
}

/**
 * A partir da lista de ulids escolhidos, quais exigem o aviso antes de confirmar: os PRIVADOS que
 * ainda não estavam referidos — ao referi-los, quem lê o objetivo passa a ver o título, o tipo e a
 * ligação.
 */
export function needsPrivateNotice(option: Pick<ResourceOption, 'private'>, alreadyChosen: boolean): boolean {
    return option.private && !alreadyChosen;
}

export type FetchOptionsResult = { kind: 'ok'; resources: ResourceOption[] } | { kind: 'failed'; message: string };

/**
 * O seletor pede as opções só quando se abre (a página não as traz): os recursos do próprio e os
 * partilhados com a escola, por arquivar, favoritos primeiro. Nunca lança.
 */
export async function fetchResourceOptions(query: string): Promise<FetchOptionsResult> {
    try {
        const params = new URLSearchParams();

        if (query.trim() !== '') {
            params.set('q', query.trim());
        }

        const suffix = params.toString() === '' ? '' : `?${params.toString()}`;
        const response = await fetch(`/acompanhamento/biblioteca/opcoes${suffix}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (!response.ok) {
            return { kind: 'failed', message: 'Não foi possível carregar a biblioteca. O que já escreveu continua aqui — tente outra vez.' };
        }

        return { kind: 'ok', resources: ((await response.json()) as { resources: ResourceOption[] }).resources };
    } catch {
        return { kind: 'failed', message: 'Não foi possível carregar a biblioteca: a ligação falhou. O que já escreveu continua aqui.' };
    }
}
