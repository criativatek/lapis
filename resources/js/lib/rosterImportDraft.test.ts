import { afterEach, describe, expect, it } from 'vitest';
import { forgetRosterImportDrafts, rosterImportDraftKey } from './rosterImportDraft';

describe('rosterImportDraft', () => {
    afterEach(() => sessionStorage.clear());

    it('terminar a sessão apaga os rascunhos das revisões e mais nada', () => {
        sessionStorage.setItem(rosterImportDraftKey('a'), '{}');
        sessionStorage.setItem(rosterImportDraftKey('b'), '{}');
        sessionStorage.setItem('lapis.lessons.confirmedSummaries', '{}');

        forgetRosterImportDrafts();

        expect(sessionStorage.getItem(rosterImportDraftKey('a'))).toBeNull();
        expect(sessionStorage.getItem(rosterImportDraftKey('b'))).toBeNull();
        expect(sessionStorage.getItem('lapis.lessons.confirmedSummaries')).toBe('{}');
    });
});
