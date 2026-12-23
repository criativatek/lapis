import { beforeEach, describe, expect, it } from 'vitest';

import { commentDraftKey, useCommentDraft } from './useCommentDraft';

const url = '/instruments/i/students/e/comment';

describe('useCommentDraft', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
    });

    it('escreve e lê o rascunho sob a chave derivada do URL', () => {
        const draft = useCommentDraft(() => url);

        draft.write('Texto novo', 'Texto gravado');

        expect(draft.read()).toBe('Texto novo');
        expect(window.sessionStorage.getItem(`lapis:comment-draft:${url}`)).not.toBeNull();
        expect(commentDraftKey(url)).toBe(`lapis:comment-draft:${url}`);
    });

    it('guarda só o texto e uma data', () => {
        useCommentDraft(() => url).write('abc', null);

        const stored = JSON.parse(window.sessionStorage.getItem(commentDraftKey(url))!);

        expect(Object.keys(stored).sort()).toEqual(['savedAt', 'text']);
    });

    it('texto igual ao gravado limpa o rascunho', () => {
        const draft = useCommentDraft(() => url);

        draft.write('Mudado', 'Gravado');
        draft.write('Gravado', 'Gravado');

        expect(draft.read()).toBeNull();
    });

    it('hasUnsaved só é verdadeiro com rascunho diferente do gravado', () => {
        const draft = useCommentDraft(() => url);

        expect(draft.hasUnsaved(null)).toBe(false);
        draft.write('Rascunho', null);
        expect(draft.hasUnsaved(null)).toBe(true);
        expect(draft.hasUnsaved('Rascunho')).toBe(false);
    });

    it('um rascunho vazio sobre um comentário gravado conta como por guardar', () => {
        const draft = useCommentDraft(() => url);

        draft.write('', 'Gravado');

        expect(draft.read()).toBe('');
        expect(draft.hasUnsaved('Gravado')).toBe(true);
    });

    it('ignora valores corrompidos', () => {
        window.sessionStorage.setItem(commentDraftKey(url), '{não é json');

        expect(useCommentDraft(() => url).read()).toBeNull();
    });

    it('clear remove o rascunho', () => {
        const draft = useCommentDraft(() => url);

        draft.write('x', null);
        draft.clear();

        expect(draft.read()).toBeNull();
    });
});
