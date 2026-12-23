/**
 * Rascunho local do comentário do professor sobre um aluno num elemento de
 * avaliação. Vive em localStorage, por URL do comentário (instrumento ×
 * inscrição), para que Esc, ×, clicar fora ou uma falha de rede não percam o
 * texto. Guarda apenas o texto e a data — nunca o nome do aluno.
 */
const KEY_PREFIX = 'lapis:comment-draft:';

type StoredCommentDraft = {
    text: string;
    savedAt: string;
};

export function commentDraftKey(url: string): string {
    return `${KEY_PREFIX}${url}`;
}

export function useCommentDraft(getUrl: () => string) {
    function read(): string | null {
        try {
            const raw = window.localStorage.getItem(commentDraftKey(getUrl()));

            if (raw === null) {
                return null;
            }

            const parsed = JSON.parse(raw) as Partial<StoredCommentDraft> | null;

            return typeof parsed?.text === 'string' ? parsed.text : null;
        } catch {
            return null;
        }
    }

    function clear(): void {
        try {
            window.localStorage.removeItem(commentDraftKey(getUrl()));
        } catch {
            // Armazenamento indisponível: o rascunho é uma rede de segurança, não um requisito.
        }
    }

    /** Escreve o rascunho; se o texto for igual ao gravado, não há nada por guardar. */
    function write(text: string, savedBody: string | null): void {
        if (text === (savedBody ?? '')) {
            clear();

            return;
        }

        try {
            const stored: StoredCommentDraft = { text, savedAt: new Date().toISOString() };

            window.localStorage.setItem(commentDraftKey(getUrl()), JSON.stringify(stored));
        } catch {
            // Ver `clear`.
        }
    }

    /** Há rascunho diferente do texto gravado? */
    function hasUnsaved(savedBody: string | null): boolean {
        const stored = read();

        return stored !== null && stored !== (savedBody ?? '');
    }

    return { read, write, clear, hasUnsaved };
}
