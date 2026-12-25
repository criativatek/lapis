import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { COMMENT_DRAFT_TTL_MS, commentDraftKey, commentDraftOwner, forgetCommentDrafts, resetCommentDraftSweep, sweepCommentDrafts, useCommentDraft } from './useCommentDraft';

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

    it('guarda só o dono, o texto, a data e a versão base', () => {
        useCommentDraft(() => url, owner).write('abc', null);

        const stored = JSON.parse(window.sessionStorage.getItem(commentDraftKey(url))!);

        expect(Object.keys(stored).sort()).toEqual(['baseLockVersion', 'owner', 'savedAt', 'text']);
        expect(stored.owner).toBe('17:organization-a');
    });

    it('guarda e devolve exatamente um rascunho de 10 000 caracteres com emojis, tabulações e NBSP', () => {
        const draft = useCommentDraft(() => url, owner);
        const text = ('Parágrafo «longo» – ação\u00a0à vista\t• 😀\n\n').repeat(300).slice(0, 10000);

        draft.write(text, null);

        expect(text).toHaveLength(10000);
        expect(draft.read()).toBe(text);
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

    it('guarda a versão base e devolve-a em readRecord', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('Texto', 'Gravado', 3);

        expect(draft.readRecord()).toEqual({ text: 'Texto', baseLockVersion: 3 });
    });

    it('compara com trim dos dois lados: só espaços de diferença não é rascunho', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('  Gravado  ', 'Gravado');

        expect(draft.read()).toBeNull();
        expect(draft.hasUnsaved('Gravado')).toBe(false);
    });
});

describe('useCommentDraft — caducidade e varrimento', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        resetCommentDraftSweep();
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-23T10:00:00Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('um rascunho com mais de 8 h é tratado como inexistente e apagado', () => {
        const draft = useCommentDraft(() => url, owner);

        draft.write('Antigo', null);
        vi.setSystemTime(Date.now() + COMMENT_DRAFT_TTL_MS - 1000);
        expect(draft.read()).toBe('Antigo');

        vi.setSystemTime(Date.now() + 2000);
        expect(draft.read()).toBeNull();
        expect(window.sessionStorage.getItem(commentDraftKey(url))).toBeNull();
    });

    it('sweepCommentDrafts apaga os de outro dono, caducados e ilegíveis, e mantém os do dono', () => {
        const other = '/instruments/i/students/outro/comment';
        const old = '/instruments/i/students/velho/comment';
        const broken = '/instruments/i/students/partido/comment';

        useCommentDraft(() => url, owner).write('Meu', null);
        useCommentDraft(() => other, () => '99:organization-a').write('Alheio', null);
        window.sessionStorage.setItem(commentDraftKey(old), JSON.stringify({ owner: owner(), text: 'x', savedAt: '2026-12-22T00:00:00Z', baseLockVersion: 0 }));
        window.sessionStorage.setItem(commentDraftKey(broken), '{partido');
        window.sessionStorage.setItem('outra-coisa', 'fica');

        sweepCommentDrafts(owner());

        expect(window.sessionStorage.getItem(commentDraftKey(url))).not.toBeNull();
        expect(window.sessionStorage.getItem(commentDraftKey(other))).toBeNull();
        expect(window.sessionStorage.getItem(commentDraftKey(old))).toBeNull();
        expect(window.sessionStorage.getItem(commentDraftKey(broken))).toBeNull();
        expect(window.sessionStorage.getItem('outra-coisa')).toBe('fica');
    });

    it('o varrimento corre uma só vez por carregamento de página', () => {
        sweepCommentDrafts(owner());
        useCommentDraft(() => url, () => '99:organization-a').write('Alheio', null);

        sweepCommentDrafts(owner());

        expect(window.sessionStorage.getItem(commentDraftKey(url))).not.toBeNull();
    });
});
