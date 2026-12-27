import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { h } from 'vue';
import Button from './Button.vue';

describe('Button', () => {
    it('a carregar: aria-busy, desativado e com o indicador no lugar do ícone', () => {
        const button = mount(Button, { props: { loading: true }, slots: { default: 'Guardar' } });

        expect(button.attributes('aria-busy')).toBe('true');
        expect(button.attributes('disabled')).toBeDefined();
        expect(button.find('[data-slot="button-spinner"]').exists()).toBe(true);
        expect(button.text()).toBe('Guardar');
    });

    it('em repouso não acrescenta atributos nem ícones', () => {
        const button = mount(Button, { slots: { default: 'Guardar' } });

        expect(button.attributes('aria-busy')).toBeUndefined();
        expect(button.attributes('disabled')).toBeUndefined();
        expect(button.find('svg').exists()).toBe(false);
    });

    it('respeita o disabled de quem o usa, e o sucesso mostra o visto', () => {
        expect(mount(Button, { props: { disabled: true } }).attributes('disabled')).toBeDefined();

        const done = mount(Button, { props: { success: true }, slots: { default: 'Guardado' } });
        expect(done.find('[data-slot="button-success"]').exists()).toBe(true);
    });

    it('com as-child o elemento filho continua a ser o único nó', () => {
        const link = mount(Button, {
            props: { asChild: true, variant: 'outline' },
            slots: { default: () => h('a', { href: '/turmas' }, 'Turmas') },
        });

        expect(link.element.tagName).toBe('A');
        expect(link.attributes('data-variant')).toBe('outline');
        expect(link.attributes('disabled')).toBeUndefined();
    });
});
