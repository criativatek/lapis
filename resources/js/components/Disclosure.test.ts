import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { h } from 'vue';
import Disclosure from './Disclosure.vue';

function render(variant?: 'menu' | 'note') {
    return mount(Disclosure, {
        props: { label: 'Exportar e imprimir', variant },
        slots: { default: () => h('a', { href: '/x' }, 'Exportar Excel') },
        attachTo: document.body,
    });
}

const press = async () => {
    await new Promise((resolve) => setTimeout(resolve, 10));
    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }));
    document.body.click();
    await new Promise((resolve) => setTimeout(resolve, 10));
};

describe('Disclosure', () => {
    it('o conteúdo está sempre no DOM e o botão diz se está aberto', async () => {
        const wrapper = render();

        expect(wrapper.find('a').exists()).toBe(true);
        expect(wrapper.get('button').attributes('aria-expanded')).toBe('false');
        await wrapper.get('button').trigger('click');
        expect(wrapper.get('button').attributes('aria-expanded')).toBe('true');
        wrapper.unmount();
    });

    it('um menu fecha-se ao tocar fora; uma explicação fica aberta', async () => {
        for (const [variant, expected] of [
            [undefined, 'false'],
            ['note', 'true'],
        ] as const) {
            const wrapper = render(variant);
            await wrapper.get('button').trigger('click');
            await press();
            expect(wrapper.get('button').attributes('aria-expanded')).toBe(
                expected,
            );
            wrapper.unmount();
        }
    });
});
