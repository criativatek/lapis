import { http, router } from '@inertiajs/core';
import type { HttpRequestConfig } from '@inertiajs/core';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { installWriteOrdering, onDroppedWrites, queueWrite, resetTeacherWritesForTests, STALLED_AFTER_MS } from './teacherWrites';

/**
 * Com o `router` REAL do Inertia (só o cliente HTTP é falso): é ele que interrompe o pedido em
 * curso quando se navega, e é nesse instante que a fila não pode enviar o que tinha à espera.
 */
type Sent = { method: string; path: string };

const sent: Sent[] = [];
const path = (url: string) => new URL(url, window.location.origin).pathname;

beforeAll(() => {
    const page = { component: 'P', props: { errors: {} }, url: '/p', version: '1', flash: {} };
    router.init({ initialPage: page as never, resolveComponent: () => Promise.resolve({}), swapComponent: () => Promise.resolve() });
    http.setClient({
        request: (config: HttpRequestConfig) =>
            // O servidor nunca responde: só a interrupção acaba o pedido.
            new Promise(() => void sent.push({ method: config.method, path: path(config.url) })),
    } as never);
    installWriteOrdering(router);
});

beforeEach(() => sent.splice(0));

afterEach(() => {
    vi.useRealTimers();
    resetTeacherWritesForTests();
});

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const write = (url: string) => queueWrite((track) => router.put(url, {}, track({})));
const paths = () => sent.map((request) => request.path);

describe('a fila com o router real', () => {
    it('navegar interrompe o que vai a caminho e NÃO envia o que estava à espera', async () => {
        const first = write('/a');
        const second = write('/b');
        await tick();

        router.visit('/outra');
        await tick();

        expect(paths()).toEqual(['/a', '/outra']);
        await expect(first).resolves.toBe(false);
        await expect(second).resolves.toBe(false);
    });

    it('terminar sessão com a fila pendurada não leva consigo as escritas em espera', async () => {
        vi.useFakeTimers();
        void write('/a');
        const finished = vi.fn();
        router.delete('/registo', { onFinish: finished });
        void write('/c');
        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);

        router.post('/logout');
        await vi.advanceTimersByTimeAsync(0);

        expect(paths()).toEqual(['/a', '/logout']);
        expect(finished).toHaveBeenCalledOnce();
    });

    it('o que a navegação deixa por enviar é dito, com o caminho a que ia', async () => {
        const dropped = vi.fn();
        onDroppedWrites(dropped);
        void write('/a');
        router.patch('/lessons/x/attendance/y', { status: 'absent' });
        await tick();

        router.visit('/outra');
        await tick();

        expect(dropped).toHaveBeenCalledExactlyOnceWith(['/lessons/x/attendance/y']);
    });

    it('recarregar um bocado da própria página não interrompe a gravação nem descarta a fila', async () => {
        const dropped = vi.fn();
        onDroppedWrites(dropped);
        let finished = false;
        void write('/a').then(() => (finished = true));
        void write('/b');
        await tick();

        router.get('/p', { periodo: 2 }, { only: ['recordIndicators'], preserveState: true });
        await tick();

        expect(paths()).toEqual(['/a', '/p']);
        expect(finished).toBe(false);
        expect(dropped).not.toHaveBeenCalled();
    });

    it('um pedido de suporte assíncrono não espera pela fila nem é descartado', async () => {
        void write('/a');
        await tick();

        router.post('/issues', {}, { async: true });
        await tick();

        expect(paths()).toEqual(['/a', '/issues']);
    });
});
