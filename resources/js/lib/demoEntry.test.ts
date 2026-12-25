import { beforeEach, describe, expect, it } from 'vitest';
import { sheet as demoSheet } from '@/routes/demo';
import { DEMO_ENTRY_HREF, demoAvailable, demoEntryKey, isNewAccount, readDemoEntry, startCta, writeDemoEntry } from './demoEntry';

const profile = (completed: boolean) => ({ id: 'assessment_profile', tier: 'assess' as const, name: 'p', description: 'd', completed, can_act: false, is_next: false, cta: null });

describe('demoEntry', () => {
    beforeEach(() => window.localStorage.clear());

    it('a entrada é a rota demo.sheet (Wayfinder), a pauta da turma de exemplo', () => {
        expect(DEMO_ENTRY_HREF).toBe(demoSheet.url());
        expect(DEMO_ENTRY_HREF).toBe('/demonstracao/pauta');
    });

    it('a chave é por pessoa e organização', () => {
        expect(demoEntryKey(7, 'org-a')).toBe('lapis.dashboard.demo-entry.v1:7:org-a');
        expect(demoEntryKey(null, undefined)).toBe('lapis.dashboard.demo-entry.v1:x:x');
    });

    it('lê e escreve a preferência; sem escolhas não deixa nada guardado', () => {
        const key = demoEntryKey(7, 'org-a');
        expect(readDemoEntry(key)).toEqual({ explored: false, hidden: false });

        writeDemoEntry(key, { explored: true, hidden: false });
        expect(readDemoEntry(key)).toEqual({ explored: true, hidden: false });

        writeDemoEntry(key, { explored: false, hidden: false });
        expect(window.localStorage.getItem(key)).toBeNull();
    });

    it('um valor estranho no storage não escolhe nada', () => {
        const key = demoEntryKey(7, 'org-a');
        window.localStorage.setItem(key, 'não é json');
        expect(readDemoEntry(key)).toEqual({ explored: false, hidden: false });
        window.localStorage.setItem(key, JSON.stringify({ explored: 'sim', hidden: 1 }));
        expect(readDemoEntry(key)).toEqual({ explored: false, hidden: false });
    });

    it('a demonstração é do lado das turmas da escola', () => {
        expect(demoAvailable(true, ['classes'], undefined)).toBe(true);
        expect(demoAvailable(true, ['classes'], { active: false })).toBe(true);
        expect(demoAvailable(true, ['classes'], { active: true })).toBe(false);
        expect(demoAvailable(true, [], undefined)).toBe(false);
        // A chave do servidor desligada (o defeito): nunca, nem com o módulo.
        expect(demoAvailable(undefined, ['classes'], undefined)).toBe(false);
        expect(demoAvailable(false, ['classes'], { active: false })).toBe(false);
    });

    it('conta nova: sem turma, sem perfil, sem ano anterior por preparar e não só de acompanhamento', () => {
        expect(isNewAccount({ has_class: false, items: [profile(false)] })).toBe(true);
        expect(isNewAccount({ has_class: true, items: [profile(false)] })).toBe(false);
        expect(isNewAccount({ items: [profile(false)] })).toBe(false);
        expect(isNewAccount({ has_class: false, items: [profile(true)] })).toBe(false);
        expect(isNewAccount({ has_class: false, items: [], accompaniment_only: true })).toBe(false);
        expect(isNewAccount({ has_class: false, items: [], prepare_year: { label: 'l', href: '/h' } })).toBe(false);
    });

    it('«Começar» usa o passo da primeira turma e, sem ele, o próximo passo da prontidão', () => {
        const next = { id: 'subjects', tier: 'work' as const, name: 's', description: 'd', completed: false, can_act: true, is_next: true, cta: { label: 'Configurar disciplinas', href: '/subjects' } };

        expect(startCta({ items: [next] }, { items: [{ id: 'class', description: 'd', cta: { label: 'Criar turma', href: '/classes/create' } }] }).cta?.href).toBe('/classes/create');
        expect(startCta({ items: [next] }, { items: [] }).cta?.href).toBe('/subjects');
        expect(startCta({ items: [] }, { items: [{ id: 'class', description: 'Peça ao responsável.', cta: null }] })).toEqual({ cta: null, waitingFor: 'Peça ao responsável.' });
    });
});
