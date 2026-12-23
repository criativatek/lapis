import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
    handlers: {} as Record<string, (event: CustomEvent) => void>,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        on: (name: string, handler: (event: CustomEvent) => void) => {
            mocks.handlers[name] = handler;
        },
        reload: vi.fn(),
    },
}));

import {
    WORK_CONTEXT_HEADER,
    installWorkContextHeader,
    resetWorkContextForTests,
    storedWorkContext,
    syncWorkContext,
} from './workContext';

const school = { active: false, common: false, href: '/superior' };
const higher = { active: true, common: false, href: '/superior' };
const commonAsSchool = { active: false, common: true, href: '/superior' };
const commonAsHigher = { active: true, common: true, href: '/superior' };

function before(headers?: Record<string, string>) {
    const visit = { headers };
    mocks.handlers.before(new CustomEvent('before', { detail: { visit } }));

    return visit.headers;
}

describe('workContext — o contexto de origem por separador (decisão de 23/12)', () => {
    beforeEach(() => {
        resetWorkContextForTests();
        mocks.handlers = {};
    });

    it('uma página não comum regista o contexto deste separador', () => {
        syncWorkContext(higher, '/superior', vi.fn());
        expect(storedWorkContext()).toBe('higher');

        syncWorkContext(school, '/dashboard', vi.fn());
        expect(storedWorkContext()).toBe('school');
    });

    it('sem a capacidade (sem a chave) nada se guarda nem se recarrega', () => {
        const reload = vi.fn();

        expect(syncWorkContext(undefined, '/settings/profile', reload)).toBe(false);
        expect(storedWorkContext()).toBeNull();
        expect(reload).not.toHaveBeenCalled();
    });

    it('envia o cabeçalho com o contexto guardado em todas as visitas, e nada sem contexto', () => {
        installWorkContextHeader();

        expect(before()).toBeUndefined();

        syncWorkContext(higher, '/superior', vi.fn());
        expect(before({ Accept: 'x' })).toEqual({ Accept: 'x', [WORK_CONTEXT_HEADER]: 'higher' });
    });

    it('uma página comum desenhada noutro contexto recarrega UMA vez, e não entra em ciclo', () => {
        const reload = vi.fn();
        syncWorkContext(higher, '/superior', reload);

        // A sessão dizia «escola» (o outro separador): recarrega, agora com o cabeçalho.
        expect(syncWorkContext(commonAsSchool, '/settings/profile', reload)).toBe(true);
        // Se o servidor insistir, não recarrega outra vez a mesma página.
        expect(syncWorkContext(commonAsSchool, '/settings/profile', reload)).toBe(false);
        expect(reload).toHaveBeenCalledTimes(1);
        // A página comum não muda o contexto do separador.
        expect(storedWorkContext()).toBe('higher');
    });

    it('uma página comum já no contexto certo não recarrega', () => {
        const reload = vi.fn();
        syncWorkContext(higher, '/superior', reload);

        expect(syncWorkContext(commonAsHigher, '/help', reload)).toBe(false);
        expect(reload).not.toHaveBeenCalled();
    });

    it('num separador novo (sem contexto guardado) uma página comum não recarrega', () => {
        const reload = vi.fn();

        expect(syncWorkContext(commonAsHigher, '/settings/profile', reload)).toBe(false);
        expect(reload).not.toHaveBeenCalled();
    });
});
