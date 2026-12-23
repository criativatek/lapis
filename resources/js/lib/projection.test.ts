import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    deferWhileProjecting,
    projectionForTests,
    reportProjectionNotice,
    resetProjectionForTests,
    useProjectionMode,
    useProjectionNotice,
} from './projection';

afterEach(() => {
    resetProjectionForTests();
    vi.useRealTimers();
});

describe('projection — o que é só do professor espera enquanto se projeta', () => {
    it('fora do modo, nada é adiado', () => {
        const show = vi.fn();

        expect(deferWhileProjecting(show)).toBe(false);
        expect(show).not.toHaveBeenCalled();
    });

    it('no modo, adia; ao sair, mostra pela ordem', () => {
        vi.useFakeTimers();
        const order: string[] = [];

        projectionForTests.enter();
        expect(useProjectionMode().active.value).toBe(true);
        expect(deferWhileProjecting(() => order.push('a'))).toBe(true);
        expect(deferWhileProjecting(() => order.push('b'))).toBe(true);
        expect(order).toEqual([]);

        projectionForTests.leave();
        expect(useProjectionMode().active.value).toBe(false);
        vi.runAllTimers();
        expect(order).toEqual(['a', 'b']);
    });

    it('guarda no máximo dez, os mais recentes', () => {
        vi.useFakeTimers();
        const shown: number[] = [];

        projectionForTests.enter();

        for (let index = 0; index < 15; index++) {
            deferWhileProjecting(() => shown.push(index));
        }

        projectionForTests.leave();
        vi.runAllTimers();
        expect(shown).toEqual([5, 6, 7, 8, 9, 10, 11, 12, 13, 14]);
    });

    it('a linha neutra só existe no modo e desaparece ao sair', () => {
        const { notice, dismiss } = useProjectionNotice();

        reportProjectionNotice('fora');
        expect(notice.value).toBeNull();

        projectionForTests.enter();
        reportProjectionNotice('Ligação interrompida.');
        expect(notice.value).toBe('Ligação interrompida.');
        dismiss();
        expect(notice.value).toBeNull();

        reportProjectionNotice('outra');
        projectionForTests.leave();
        expect(notice.value).toBeNull();
    });

    it('o estado lido é só de leitura', () => {
        const { active } = useProjectionMode();

        // @ts-expect-error — os consumidores só leem.
        active.value = true;
        expect(useProjectionMode().active.value).toBe(false);
    });
});
