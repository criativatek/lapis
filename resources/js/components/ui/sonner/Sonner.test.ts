import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Sonner from './Sonner.vue';

vi.mock('vue-sonner', () => ({ Toaster: defineComponent({ setup: () => () => h('button', 'Recarregar a página') }) }));

describe('Sonner', () => {
    it('tocar num aviso não conta como clique fora do diálogo que está por baixo', async () => {
        const outside = vi.fn();
        document.addEventListener('pointerdown', outside);
        const wrapper = mount(Sonner, { attachTo: document.body });

        await wrapper.get('button').trigger('pointerdown');

        expect(outside).not.toHaveBeenCalled();
        expect(wrapper.get('button').classes()).toContain('pointer-events-auto');
        document.removeEventListener('pointerdown', outside);
        wrapper.unmount();
    });
});
