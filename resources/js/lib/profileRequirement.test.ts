import { beforeEach, describe, expect, it } from 'vitest';
import {
    destinationOf,
    forgetProfileTasks,
    instrumentDraft,
    isInternalPath,
    pendingTask,
    rememberPendingTask,
    saveInstrumentDraft,
    storageOwner,
    takeInstrumentDraft,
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

    it('o rascunho recuperado é consumido', () => {
        saveInstrumentDraft('class-b', { title: 'T' }, OWNER);

        expect(takeInstrumentDraft('class-b', OWNER)).toEqual({ title: 'T' });
        expect(takeInstrumentDraft('class-b', OWNER)).toBeNull();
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
});
