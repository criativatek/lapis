import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { defineComponent, h } from 'vue';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Dialog, DialogContent, DialogTitle } from './index';

/**
 * O «X» que fecha um diálogo ou uma folha tem um alvo de toque de 44 px no
 * telemóvel (uma área invisível à volta do ícone) e mantém o desenho no
 * computador (`sm:` desliga a área). O ícone não muda de tamanho nem de lugar.
 */
const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    document.body.innerHTML = '';
});

async function closeButtonOf(component: ReturnType<typeof defineComponent>, selector: string): Promise<HTMLElement> {
    wrappers.push(mount(component, { attachTo: document.body }));
    await flushPromises();

    const button = document.body.querySelector<HTMLElement>(selector);
    expect(button).not.toBeNull();

    return button as HTMLElement;
}

describe('botão de fechar dos diálogos', () => {
    it('DialogContent: área de toque de 44 px no telemóvel, ícone e posição de sempre', async () => {
        const button = await closeButtonOf(
            defineComponent({
                setup: () => () => h(Dialog, { open: true }, () => h(DialogContent, null, () => h(DialogTitle, null, () => 'Título'))),
            }),
            '[data-slot="dialog-close"]',
        );

        // 16 px de ícone + 2 × 14 px (inset-3.5) = 44 px.
        expect(button.className).toContain('after:absolute');
        expect(button.className).toContain('after:-inset-3.5');
        expect(button.className).toContain('sm:after:hidden');
        // O desenho visível não mudou.
        expect(button.className).toContain('top-4');
        expect(button.className).toContain('right-4');
        expect(button.className).not.toMatch(/(^|\s)size-11(\s|$)/);
        expect(button.textContent).toContain('Fechar');
    });

    it('SheetContent: o mesmo alvo de toque', async () => {
        const button = await closeButtonOf(
            defineComponent({
                setup: () => () => h(Sheet, { open: true }, () => h(SheetContent, null, () => h(SheetTitle, null, () => 'Menu'))),
            }),
            '[data-slot="sheet-close"]',
        );

        expect(button.className).toContain('after:-inset-3.5');
        expect(button.className).toContain('sm:after:hidden');
        expect(button.className).toContain('top-4');
    });
});
