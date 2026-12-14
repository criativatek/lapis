import { nextTick } from 'vue';

/** O ascendente que rola de facto (o `<main>` da aplicação), ou a página. */
function scrollerOf(element: HTMLElement): Element | null {
    for (let parent = element.parentElement; parent !== null; parent = parent.parentElement) {
        if (/auto|scroll/.test(getComputedStyle(parent).overflowY) && parent.scrollHeight > parent.clientHeight) {
            return parent;
        }
    }

    return document.scrollingElement;
}

/**
 * Faz uma alteração que muda a altura do que está ACIMA de `element` e deixa
 * `element` no mesmo sítio do ecrã.
 *
 * O «scroll anchoring» dos navegadores não chega: o Safari não o faz, e os
 * outros só o fazem quando o que cresce já saiu do ecrã.
 */
export async function holdInPlace(element: HTMLElement | null, change: () => void): Promise<void> {
    const before = element?.getBoundingClientRect().top;

    change();

    if (!element || before === undefined) {
        return;
    }

    await nextTick();

    const moved = element.getBoundingClientRect().top - before;
    const scroller = moved === 0 ? null : scrollerOf(element);

    if (scroller) {
        scroller.scrollTop += moved;
    }
}
