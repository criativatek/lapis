import { beforeEach, describe, expect, it } from 'vitest';

import { commentDraftKey, commentDraftOwner, forgetCommentDrafts, useCommentDraft } from './useCommentDraft';

const owner = () => '17:organization-a';

const url = '/instruments/i/students/e/comment';

describe('useCommentDraft', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
    });

    it('escreve e lê o rascunho sob a chave derivada do URL', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('Texto novo', 'Texto gravado');

        expect(draft.read()).toBe('Texto novo');
        expect(window.sessionStorage.getItem(`lapis:comment-draft:${url}`)).not.toBeNull();
        expect(commentDraftKey(url)).toBe(`lapis:comment-draft:${url}`);
    });

    it('guarda só o texto e uma data', () => {
        useCommentDraft(() => url, owner).write('abc', null);

        const stored = JSON.parse(window.sessionStorage.getItem(commentDraftKey(url))!);

        expect(Object.keys(stored).sort()).toEqual(['owner', 'savedAt', 'text']);
        expect(stored.owner).toBe('17:organization-a');
    });

    it('texto igual ao gravado limpa o rascunho', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('Mudado', 'Gravado');
        draft.write('Gravado', 'Gravado');

        expect(draft.read()).toBeNull();
    });

    it('hasUnsaved só é verdadeiro com rascunho diferente do gravado', () => {
        const draft = useCommentDraft(() => url, owner);

        expect(draft.hasUnsaved(null)).toBe(false);
        draft.write('Rascunho', null);
        expect(draft.hasUnsaved(null)).toBe(true);
        expect(draft.hasUnsaved('Rascunho')).toBe(false);
    });

    it('um rascunho vazio sobre um comentário gravado conta como por guardar', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('', 'Gravado');

        expect(draft.read()).toBe('');
        expect(draft.hasUnsaved('Gravado')).toBe(true);
    });

    it('ignora valores corrompidos', () => {
        window.sessionStorage.setItem(commentDraftKey(url), '{não é json');

        expect(useCommentDraft(() => url, owner).read()).toBeNull();
    });

    it('clear remove o rascunho', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('x', null);
        draft.clear();

        expect(draft.read()).toBeNull();
    });

    it('o rascunho de outro utilizador ou de outra organização é descartado e nunca mostrado', () => {
        useCommentDraft(() => url, owner).write('Texto do Rui', null);

        expect(useCommentDraft(() => url, () => '18:organization-a').read()).toBeNull();
        expect(window.sessionStorage.getItem(commentDraftKey(url))).toBeNull();

        useCommentDraft(() => url, owner).write('Texto do Rui', null);

        expect(useCommentDraft(() => url, () => '17:organization-b').hasUnsaved(null)).toBe(false);
        expect(window.sessionStorage.getItem(commentDraftKey(url))).toBeNull();
    });

    it('o dono é o utilizador na organização em que está', () => {
        expect(commentDraftOwner({ user: { id: 17 }, organization: { ulid: 'organization-a' } })).toBe('17:organization-a');
        expect(commentDraftOwner(null)).toBe('anónimo:sem-organização');
    });

    it('forgetCommentDrafts apaga todos os rascunhos de comentários e mais nada', () => {
        useCommentDraft(() => url, owner).write('a', null);
        useCommentDraft(() => '/instruments/i/students/f/comment', owner).write('b', null);
        window.sessionStorage.setItem('outra-coisa', 'fica');

        forgetCommentDrafts();

        expect(window.sessionStorage.getItem(commentDraftKey(url))).toBeNull();
        expect(window.sessionStorage.getItem(commentDraftKey('/instruments/i/students/f/comment'))).toBeNull();
        expect(window.sessionStorage.getItem('outra-coisa')).toBe('fica');
    });
});
