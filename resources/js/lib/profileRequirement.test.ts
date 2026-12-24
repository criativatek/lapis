import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    destinationOf,
    forgetProfileTasks,
    instrumentDraft,
    isInternalPath,
    isReloadOfCurrentPage,
    pendingTask,
    PROFILE_TASK_TTL_MS,
    rememberPendingTask,
    saveInstrumentDraft,
    storageOwner,
    storedInstrumentDraft,
    unsavedProfileWork,
} from './profileRequirement';

const OWNER = storageOwner({
    user: { id: 7 },
    organization: { ulid: 'org-a' },
});
const TASK = {
    class_ulid: 'class-b',
    class_label: '7.º B',
    return_label: 'Voltar à pauta de 7.º B',
    return_url: '/classes/class-b/pauta-avaliacao',
    has_draft: false,
};

beforeEach(() => window.sessionStorage.clear());
afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

function navigationEntry(type: string, name: string) {
    return vi
        .spyOn(performance, 'getEntriesByType')
        .mockReturnValue([{ type, name }] as unknown as PerformanceEntryList);
}

describe('profileRequirement', () => {
    it('só aceita caminhos internos desta origem', () => {
        expect(isInternalPath('/classes/x/instruments/create?period=1')).toBe(
            true,
        );

        for (const url of [
            '//evil.test',
            '/\\evil.test',
            '/\t/evil.test',
            '/\n/evil.test',
            '/\r/evil.test',
            'https://evil.test/',
            'javascript:alert(1)',
            '',
            null,
            undefined,
        ]) {
            expect(isInternalPath(url)).toBe(false);
        }
    });

    it('não guarda uma tarefa com regresso para fora', () => {
        expect(
            rememberPendingTask({ ...TASK, return_url: '//evil.test' }, OWNER),
        ).toBe(false);
        expect(pendingTask(OWNER)).toBeNull();
    });

    it('o que se guarda é do dono: outra conta ou outra organização não o lê', () => {
        expect(rememberPendingTask(TASK, OWNER)).toBe(true);
        expect(saveInstrumentDraft('class-b', { title: 'T' }, OWNER)).toBe(
            true,
        );

        const otherOrganization = storageOwner({
            user: { id: 7 },
            organization: { ulid: 'org-b' },
        });
        expect(pendingTask(otherOrganization)).toBeNull();
        expect(instrumentDraft('class-b', otherOrganization)).toBeNull();
        // Descartados à leitura.
        expect(pendingTask(OWNER)).toBeNull();
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
    });

    it('ler o rascunho não o consome: só sai ao guardar, descartar ou expirar (H)', () => {
        saveInstrumentDraft('class-b', { title: 'T' }, OWNER, { resume: true });

        expect(instrumentDraft('class-b', OWNER)).toEqual({ title: 'T' });
        expect(storedInstrumentDraft('class-b', OWNER)).toMatchObject({
            draft: { title: 'T' },
            resume: true,
        });
        expect(instrumentDraft('class-b', OWNER)).toEqual({ title: 'T' });
    });

    it('sem indicação, um rascunho é só para oferecer, nunca para recuperar sozinho', () => {
        saveInstrumentDraft('class-b', { title: 'T' }, OWNER);

        expect(storedInstrumentDraft('class-b', OWNER)?.resume).toBe(false);
    });

    it('a tarefa e o rascunho expiram 24 h depois da última gravação', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-23T08:00:00Z'));
        rememberPendingTask(TASK, OWNER);
        saveInstrumentDraft('class-b', { title: 'T' }, OWNER);

        vi.setSystemTime(Date.now() + PROFILE_TASK_TTL_MS - 1000);
        expect(pendingTask(OWNER)).not.toBeNull();
        expect(storedInstrumentDraft('class-b', OWNER)?.savedAt).toBe(
            new Date('2026-12-23T08:00:00Z').getTime(),
        );

        vi.setSystemTime(Date.now() + 2000);
        expect(pendingTask(OWNER)).toBeNull();
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
        // Expirado é apagado, não fica no separador.
        expect(window.sessionStorage.length).toBe(0);
    });

    it('B1: um rascunho gravado sem data (antes da validade) conta como expirado e é apagado', () => {
        window.sessionStorage.setItem(
            'lapispro:perfil-em-falta:elemento:class-b',
            JSON.stringify({ owner: OWNER, value: { title: 'Antigo' } }),
        );

        expect(storedInstrumentDraft('class-b', OWNER)).toBeNull();
        expect(window.sessionStorage.length).toBe(0);
    });

    it('P1: depois de terminar a sessão, as gravações em segundo plano são recusadas até um gesto do professor', () => {
        forgetProfileTasks();

        expect(
            saveInstrumentDraft('class-b', { title: 'T' }, OWNER, {
                background: true,
            }),
        ).toBe(false);
        expect(window.sessionStorage.length).toBe(0);

        expect(saveInstrumentDraft('class-b', { title: 'T' }, OWNER)).toBe(
            true,
        );
        expect(
            saveInstrumentDraft('class-b', { title: 'U' }, OWNER, {
                background: true,
            }),
        ).toBe(true);
    });

    it('cada turma tem o seu rascunho', () => {
        saveInstrumentDraft('class-b', { title: 'B' }, OWNER);

        expect(instrumentDraft('class-c', OWNER)).toBeNull();
        expect(instrumentDraft('class-b', OWNER)).toEqual({ title: 'B' });
    });

    it('terminar a sessão apaga a tarefa e todos os rascunhos, e nada mais', () => {
        rememberPendingTask(TASK, OWNER);
        saveInstrumentDraft('class-b', { title: 'T' }, OWNER);
        saveInstrumentDraft('class-c', { title: 'U' }, OWNER);
        window.sessionStorage.setItem('outra-chave', '1');

        forgetProfileTasks();

        expect(window.sessionStorage.length).toBe(1);
        expect(window.sessionStorage.getItem('outra-chave')).toBe('1');
    });

    it('o destino lê-se do texto do botão', () => {
        expect(destinationOf('Voltar à pauta de 8.º A')).toBe(
            'à pauta de 8.º A',
        );
        expect(
            destinationOf('Voltar a criar o elemento de avaliação de 7.º B'),
        ).toBe('a criar o elemento de avaliação de 7.º B');
    });

    it('recarregar ESTA página conta como recarregamento', () => {
        window.history.replaceState(
            {},
            '',
            '/classes/class-b/instruments/create',
        );
        navigationEntry('reload', window.location.href);

        expect(isReloadOfCurrentPage()).toBe(true);
    });

    it('um «reload» do documento de outro URL não é o recarregamento desta página', () => {
        // O F5 foi noutra página (a lista de perfis); depois, uma visita
        // Inertia trouxe o formulário: não se recupera nada sozinho.
        window.history.replaceState(
            {},
            '',
            '/classes/class-b/instruments/create',
        );
        navigationEntry(
            'reload',
            `${window.location.origin}/assessment-profiles`,
        );

        expect(isReloadOfCurrentPage()).toBe(false);
    });

    it('a mesma página com outra query, ou uma navegação que não é «reload», também não', () => {
        window.history.replaceState(
            {},
            '',
            '/classes/class-b/instruments/create',
        );
        navigationEntry(
            'reload',
            `${window.location.origin}/classes/class-b/instruments/create?modo=detalhado`,
        );
        expect(isReloadOfCurrentPage()).toBe(false);

        vi.restoreAllMocks();
        navigationEntry('navigate', window.location.href);
        expect(isReloadOfCurrentPage()).toBe(false);
    });

    it('G: o trabalho por guardar é a tarefa em espera ou um rascunho deste dono, e nunca o de outro', () => {
        expect(unsavedProfileWork(OWNER)).toBeNull();

        saveInstrumentDraft('class-b', { class_label: '7.º B' }, OWNER);
        expect(unsavedProfileWork(OWNER)).toEqual({ class_label: '7.º B' });

        // Outra organização do mesmo utilizador: não vê o rascunho, e ler
        // não o apaga (continua do seu dono).
        const otherOrganization = storageOwner({
            user: { id: 7 },
            organization: { ulid: 'org-b' },
        });
        expect(unsavedProfileWork(otherOrganization)).toBeNull();
        expect(instrumentDraft('class-b', OWNER)).not.toBeNull();

        window.sessionStorage.clear();
        rememberPendingTask(TASK, OWNER);
        expect(unsavedProfileWork(OWNER)).toEqual({ class_label: '7.º B' });
    });

    it('G: um rascunho expirado ou sem a turma conta como deve', () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date(2026, 11, 23, 9, 0));
        saveInstrumentDraft('class-b', { title: 'Sem turma' }, OWNER);

        expect(unsavedProfileWork(OWNER)).toEqual({ class_label: null });

        vi.setSystemTime(
            new Date(2026, 11, 23, 9, 0).getTime() + PROFILE_TASK_TTL_MS + 1,
        );
        expect(unsavedProfileWork(OWNER)).toBeNull();
    });
});
