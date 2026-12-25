import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { installPopstateGate } from '@/lib/popstateGate';
import {
    installSafeExit,
    isExitPending,
    proceedExit,
    resetSafeExitForTests,
    stayInClassroom,
    useExitPending,
} from './safeExit';

function fakeRouter() {
    const listeners: ((event: CustomEvent) => boolean | void)[] = [];

    return {
        visit: vi.fn(),
        on: vi.fn(
            (
                _name: 'before',
                callback: (event: CustomEvent) => boolean | void,
            ) => {
                listeners.push(callback);

                return () => listeners.splice(listeners.indexOf(callback), 1);
            },
        ),
        before(href: string, method = 'get') {
            const event = new CustomEvent('inertia:before', {
                cancelable: true,
                detail: {
                    visit: { url: new URL(href, 'http://localhost'), method },
                },
            });

            listeners.forEach((listener) => listener(event));

            return event;
        },
    };
}

let uninstall: (() => void) | null = null;

beforeEach(() => {
    resetSafeExitForTests();
    window.history.replaceState(
        { page: { component: 'classroom/Index' } },
        '',
        '/sala-de-aula?aula=01X',
    );
});
afterEach(() => {
    uninstall?.();
    uninstall = null;
});

describe('saída segura da Sala de Aula (D-7)', () => {
    it('ao montar, empurra uma entrada-guarda igual à atual', () => {
        const before = window.history.length;

        uninstall = installSafeExit(fakeRouter());

        expect(window.history.length).toBe(before + 1);
        expect(window.history.state).toMatchObject({
            classroomExitGuard: true,
            page: { component: 'classroom/Index' },
        });
        expect(window.location.pathname).toBe('/sala-de-aula');
    });

    it('uma visita para fora da Sala para e espera pelo ecrã neutro; «Continuar» segue', () => {
        const router = fakeRouter();

        uninstall = installSafeExit(router);

        const event = router.before('/lessons/01X');

        expect(event.defaultPrevented).toBe(true);
        expect(useExitPending().value).toEqual({
            kind: 'visit',
            href: 'http://localhost/lessons/01X',
        });
        expect(isExitPending()).toBe(true);

        proceedExit(router);
        expect(router.visit).toHaveBeenCalledWith(
            'http://localhost/lessons/01X',
            expect.anything(),
        );
        expect(isExitPending()).toBe(false);
        // Depois de confirmar, a visita já não volta a parar.
        expect(router.before('/lessons/01X').defaultPrevented).toBe(false);
    });

    it('dentro da Sala (outra aula, mesmo caminho) ou um pedido que não é GET não param', () => {
        const router = fakeRouter();

        uninstall = installSafeExit(router);

        expect(router.before('/sala-de-aula?aula=01Y').defaultPrevented).toBe(
            false,
        );
        expect(
            router.before('/sala-de-aula/itens', 'post').defaultPrevented,
        ).toBe(false);
        expect(isExitPending()).toBe(false);
    });

    it('o Retroceder é apanhado antes do Inertia: a página anterior não se desenha', () => {
        const inertia = vi.fn();

        // Como em `app.ts`: a porta do «Voltar» antes do Inertia.
        installPopstateGate();
        window.addEventListener('popstate', inertia);
        uninstall = installSafeExit(fakeRouter());

        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );

        expect(inertia).not.toHaveBeenCalled();
        expect(useExitPending().value).toEqual({ kind: 'back' });
        expect(window.history.state).toMatchObject({
            classroomExitGuard: true,
        });

        stayInClassroom();
        expect(isExitPending()).toBe(false);
        window.removeEventListener('popstate', inertia);
    });

    it('«Continuar» depois do Retroceder recua a guarda e a Sala', () => {
        const go = vi
            .spyOn(window.history, 'go')
            .mockImplementation(() => undefined);
        const router = fakeRouter();

        uninstall = installSafeExit(router);
        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );
        proceedExit(router);

        expect(go).toHaveBeenCalledWith(-2);
        go.mockRestore();
    });
});

describe('saída segura — separador sem página anterior', () => {
    it('«Continuar» depois do Retroceder vai para o Painel quando não há nada antes da Sala', () => {
        resetSafeExitForTests();

        const length = vi
            .spyOn(window.history, 'length', 'get')
            .mockReturnValue(2);
        const router = fakeRouter();
        const stop = installSafeExit(router);

        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );
        proceedExit(router);

        expect(router.visit).toHaveBeenCalledWith(
            '/dashboard',
            expect.anything(),
        );
        length.mockRestore();
        stop();
    });
});

describe('saída segura — o recuo parou na própria Sala (depois de recarregar)', () => {
    it('as guardas voltam a valer: «Sair» e o Retroceder passam outra vez pelo ecrã neutro', () => {
        resetSafeExitForTests();
        installPopstateGate();

        const go = vi
            .spyOn(window.history, 'go')
            .mockImplementation(() => undefined);
        const length = vi
            .spyOn(window.history, 'length', 'get')
            .mockReturnValue(5);
        const router = fakeRouter();
        const stop = installSafeExit(router);

        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );
        proceedExit(router);
        expect(go).toHaveBeenCalledWith(-2);

        // O recuo chegou a outra entrada da Sala (mesmo caminho): não se saiu.
        window.history.replaceState({ page: {} }, '', '/sala-de-aula');
        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );

        expect(window.history.state).toMatchObject({
            classroomExitGuard: true,
        });
        expect(router.before('/dashboard').defaultPrevented).toBe(true);
        expect(isExitPending()).toBe(true);

        stayInClassroom();
        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );
        expect(useExitPending().value).toEqual({ kind: 'back' });

        go.mockRestore();
        length.mockRestore();
        stop();
    });

    it('uma visita confirmada que não sai da Sala (falhou) volta a armar as guardas', () => {
        resetSafeExitForTests();

        const router = fakeRouter();
        const stop = installSafeExit(router);

        router.before('/lessons/01X');
        proceedExit(router);

        const options = router.visit.mock.calls[0][1] as {
            onFinish: () => void;
        };

        options.onFinish();
        expect(router.before('/lessons/01X').defaultPrevented).toBe(true);
        stop();
    });
});

describe('saída segura — Navigation API: a página anterior fora da Sala num só passo', () => {
    afterEach(() => {
        delete (window as unknown as { navigation?: unknown }).navigation;
    });

    it('depois de recarregar (várias entradas da Sala), «Continuar» vai direto à página anterior', () => {
        resetSafeExitForTests();

        const traverseTo = vi.fn(() => ({ finished: Promise.resolve() }));
        const entries = [
            { key: 'p', url: 'http://localhost/settings/profile', index: 0 },
            { key: 's1', url: 'http://localhost/sala-de-aula', index: 1 },
            { key: 's2', url: 'http://localhost/sala-de-aula', index: 2 },
            {
                key: 's3',
                url: 'http://localhost/sala-de-aula?aula=01X',
                index: 3,
            },
        ];

        (window as unknown as { navigation: unknown }).navigation = {
            entries: () => entries,
            currentEntry: entries[3],
            traverseTo,
        };

        const go = vi
            .spyOn(window.history, 'go')
            .mockImplementation(() => undefined);
        const router = fakeRouter();
        const stop = installSafeExit(router);

        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );
        proceedExit(router);

        expect(traverseTo).toHaveBeenCalledWith('p');
        expect(go).not.toHaveBeenCalled();
        go.mockRestore();
        stop();
    });

    it('só com entradas da Sala no separador, segue para o Painel', () => {
        resetSafeExitForTests();

        const entries = [
            { key: 's1', url: 'http://localhost/sala-de-aula', index: 0 },
            { key: 's2', url: 'http://localhost/sala-de-aula', index: 1 },
        ];

        (window as unknown as { navigation: unknown }).navigation = {
            entries: () => entries,
            currentEntry: entries[1],
            traverseTo: vi.fn(),
        };

        const router = fakeRouter();
        const stop = installSafeExit(router);

        window.dispatchEvent(
            new PopStateEvent('popstate', { state: { page: {} } }),
        );
        proceedExit(router);

        expect(router.visit).toHaveBeenCalledWith(
            '/dashboard',
            expect.anything(),
        );
        stop();
    });
});
