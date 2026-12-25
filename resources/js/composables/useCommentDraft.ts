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
 *  - caduca ao fim de 8 h; `sweepCommentDrafts` apaga os de outro dono, os
 *    caducados e os ilegíveis, uma vez por carregamento de página;
 *  - guarda a versão do comentário (`baseLockVersion`) sobre a qual se começou a
 *    escrever: se entretanto mudou, o rascunho não é aplicado em silêncio;
 *  - `forgetCommentDrafts()` corre em todas as saídas de sessão, na troca de
 *    organização e no fim de personificação;
 *  - gravar com sucesso apaga-o.
 * Guarda apenas o dono, o texto, a data e a versão base — nunca o nome do aluno.
 */
const KEY_PREFIX = 'lapis:comment-draft:';

/** Um rascunho caduca ao fim de 8 horas. */
export const COMMENT_DRAFT_TTL_MS = 8 * 60 * 60 * 1000;

type StoredCommentDraft = {
    owner: string;
    text: string;
    savedAt: string;
    baseLockVersion: number;
};

export type CommentDraftRecord = { text: string; baseLockVersion: number };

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

/**
 * O dono de um rascunho: o utilizador na organização em que está.
 * O payload partilhado não expõe um ULID do utilizador (o modelo User não o tem), por isso usa-se o `id`.
 */
export function commentDraftOwner(auth: AuthLike): string {
    return `${auth?.user?.id ?? 'anónimo'}:${auth?.organization?.ulid ?? 'sem-organização'}`;
}

/** Dois textos são «iguais» como o servidor os vê: com trim. */
export function sameComment(left: string | null, right: string | null): boolean {
    return (left ?? '').trim() === (right ?? '').trim();
}

function isExpired(savedAt: unknown): boolean {
    const time = typeof savedAt === 'string' ? Date.parse(savedAt) : Number.NaN;

    return Number.isNaN(time) || Date.now() - time > COMMENT_DRAFT_TTL_MS;
}

function storage(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        return null;
    }
}

function removeWhere(shouldRemove: (key: string) => boolean): void {
    const target = storage();

    if (target === null) {
        return;
    }

    try {
        const keys: string[] = [];

        for (let index = 0; index < target.length; index++) {
            const key = target.key(index);

            if (key !== null && key.startsWith(KEY_PREFIX) && shouldRemove(key)) {
                keys.push(key);
            }
        }

        keys.forEach((key) => target.removeItem(key));
    } catch {
        // Sem armazenamento não havia nada guardado.
    }
}

/** Apaga todos os rascunhos de comentários deste separador. Chamado em saídas de sessão, troca de organização e fim de personificação. */
export function forgetCommentDrafts(): void {
    removeWhere(() => true);
}

let swept = false;

/**
 * Apaga os rascunhos de outro dono, caducados ou ilegíveis. Por omissão corre uma
 * vez por carregamento de página, quando o primeiro botão de comentário monta.
 */
export function sweepCommentDrafts(owner: string, once = true): void {
    if (once) {
        if (swept) {
            return;
        }

        swept = true;
    }

    removeWhere((key) => {
        try {
            const parsed = JSON.parse(storage()?.getItem(key) ?? '') as Partial<StoredCommentDraft> | null;

            return parsed?.owner !== owner || typeof parsed.text !== 'string' || isExpired(parsed.savedAt);
        } catch {
            return true;
        }
    });
}

/** Só para testes: volta a permitir o varrimento «uma vez por página». */
export function resetCommentDraftSweep(): void {
    swept = false;
}

export function useCommentDraft(getUrl: () => string, getOwner: () => string) {
    function clear(): void {
        try {
            storage()?.removeItem(commentDraftKey(getUrl()));
        } catch {
            // Armazenamento indisponível: o rascunho é uma rede de segurança, não um requisito.
        }
    }

    function readRecord(): CommentDraftRecord | null {
        try {
            const raw = storage()?.getItem(commentDraftKey(getUrl())) ?? null;

            if (raw === null) {
                return null;
            }

            const parsed = JSON.parse(raw) as Partial<StoredCommentDraft> | null;

            if (parsed?.owner !== getOwner() || typeof parsed.text !== 'string' || isExpired(parsed.savedAt)) {
                // De outra pessoa, de outra organização, caducado ou ilegível: nunca se mostra.
                clear();

                return null;
            }

            return {
                text: parsed.text,
                baseLockVersion: typeof parsed.baseLockVersion === 'number' ? parsed.baseLockVersion : -1,
            };
        } catch {
            clear();

            return null;
        }
    }

    function read(): string | null {
        return readRecord()?.text ?? null;
    }

    /**
     * Escreve o rascunho; se o texto for igual ao gravado, não há nada por guardar.
     * `baseLockVersion` é a versão do comentário sobre a qual se escreve.
     */
    function write(text: string, savedBody: string | null, baseLockVersion = 0): void {
        if (sameComment(text, savedBody)) {
            clear();

            return;
        }

        try {
            const stored: StoredCommentDraft = {
                owner: getOwner(),
                text,
                savedAt: new Date().toISOString(),
                baseLockVersion,
            };

            storage()?.setItem(commentDraftKey(getUrl()), JSON.stringify(stored));
        } catch {
            // Ver `clear`.
        }
    }

    /** Há rascunho deste dono diferente do texto gravado? */
    function hasUnsaved(savedBody: string | null): boolean {
        const stored = read();

        return stored !== null && !sameComment(stored, savedBody);
    }

    return { read, readRecord, write, clear, hasUnsaved };
}
