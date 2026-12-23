/**
 * Rascunho local do comentário do professor sobre um aluno num elemento de
 * avaliação. Vive em sessionStorage, por URL do comentário (instrumento ×
 * inscrição), para que Esc, ×, clicar fora ou uma falha de rede não percam o
 * texto, incluindo ao recarregar.
 *
 * PORQUÊ ESTAS SALVAGUARDAS: no servidor o comentário é cifrado; aqui fica em
 * claro. Por isso:
 *  - sessionStorage e não localStorage: não sobrevive ao fecho do navegador;
 *  - cada rascunho tem DONO (utilizador × organização): o de outra pessoa ou de
 *    outra organização, no mesmo separador, é descartado e nunca mostrado;
 *  - `forgetCommentDrafts()` corre em todas as saídas de sessão;
 *  - gravar com sucesso apaga-o.
 * Guarda apenas o dono, o texto e a data — nunca o nome do aluno.
 */
const KEY_PREFIX = 'lapis:comment-draft:';

type StoredCommentDraft = {
    owner: string;
    text: string;
    savedAt: string;
};

type AuthLike =
    | {
          user?: { id?: number | string } | null;
          organization?: { ulid?: string } | null;
      }
    | null
    | undefined;

export function commentDraftKey(url: string): string {
    return `${KEY_PREFIX}${url}`;
}

/** O dono de um rascunho: o utilizador na organização em que está. */
export function commentDraftOwner(auth: AuthLike): string {
    return `${auth?.user?.id ?? 'anónimo'}:${auth?.organization?.ulid ?? 'sem-organização'}`;
}

function storage(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        return null;
    }
}

/** Apaga todos os rascunhos de comentários deste separador. Chamado em todas as saídas de sessão. */
export function forgetCommentDrafts(): void {
    const target = storage();

    if (target === null) {
        return;
    }

    try {
        const keys: string[] = [];

        for (let index = 0; index < target.length; index++) {
            const key = target.key(index);

            if (key !== null && key.startsWith(KEY_PREFIX)) {
                keys.push(key);
            }
        }

        keys.forEach((key) => target.removeItem(key));
    } catch {
        // Sem armazenamento não havia nada guardado.
    }
}

export function useCommentDraft(getUrl: () => string, getOwner: () => string) {
    function clear(): void {
        try {
            storage()?.removeItem(commentDraftKey(getUrl()));
        } catch {
            // Armazenamento indisponível: o rascunho é uma rede de segurança, não um requisito.
        }
    }

    function read(): string | null {
        try {
            const raw = storage()?.getItem(commentDraftKey(getUrl())) ?? null;

            if (raw === null) {
                return null;
            }

            const parsed = JSON.parse(raw) as Partial<StoredCommentDraft> | null;

            if (parsed?.owner !== getOwner() || typeof parsed.text !== 'string') {
                // De outra pessoa, de outra organização ou ilegível: nunca se mostra.
                clear();

                return null;
            }

            return parsed.text;
        } catch {
            clear();

            return null;
        }
    }

    /** Escreve o rascunho; se o texto for igual ao gravado, não há nada por guardar. */
    function write(text: string, savedBody: string | null): void {
        if (text === (savedBody ?? '')) {
            clear();

            return;
        }

        try {
            const stored: StoredCommentDraft = { owner: getOwner(), text, savedAt: new Date().toISOString() };

            storage()?.setItem(commentDraftKey(getUrl()), JSON.stringify(stored));
        } catch {
            // Ver `clear`.
        }
    }

    /** Há rascunho deste dono diferente do texto gravado? */
    function hasUnsaved(savedBody: string | null): boolean {
        const stored = read();

        return stored !== null && stored !== (savedBody ?? '');
    }

    return { read, write, clear, hasUnsaved };
}
