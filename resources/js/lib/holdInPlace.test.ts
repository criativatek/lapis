import { afterEach, describe, expect, it, vi } from 'vitest';
import { holdInPlace } from './holdInPlace';

/** Um contentor que rola, com a lista a `top` píxeis do topo do ecrã. */
function page() {
    const scroller = document.createElement('main');
    const list = document.createElement('div');
    scroller.style.overflowY = 'auto';
    scroller.append(list);
    document.body.append(scroller);
    Object.defineProperty(scroller, 'scrollHeight', { value: 2000 });
    Object.defineProperty(scroller, 'clientHeight', { value: 800 });
    scroller.scrollTop = 300;

    const state = { top: 200 };
    vi.spyOn(list, 'getBoundingClientRect').mockImplementation(() => ({ top: state.top }) as DOMRect);

    return { scroller, list, state };
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('holdInPlace', () => {
    it('compensa o que cresceu e o que encolheu por cima', async () => {
        const { scroller, list, state } = page();

        await holdInPlace(list, () => (state.top = 291));
        expect(scroller.scrollTop).toBe(391);

        await holdInPlace(list, () => (state.top = 200));
        expect(scroller.scrollTop).toBe(300);
    });

    it('não mexe no scroll quando nada se deslocou', async () => {
        const { scroller, list } = page();

        await holdInPlace(list, () => undefined);

        expect(scroller.scrollTop).toBe(300);
    });

    it('faz a alteração mesmo sem elemento', async () => {
        const change = vi.fn();

        await holdInPlace(null, change);

        expect(change).toHaveBeenCalledOnce();
    });
});
