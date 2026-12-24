import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import InputError from './InputError.vue';

/**
 * Shared by every form in the app — a validation error that only changes the
 * DOM visually, with no `role`/`aria-live`, never reaches a screen reader
 * (the field itself gains no `aria-invalid`/`aria-describedby` either, so the
 * announcement is the only signal an assistive technology user gets).
 */
describe('InputError', () => {
    it('announces the message to assistive technology', () => {
        const wrapper = mount(InputError, { props: { message: 'Campo obrigatório.' } });

        const alert = wrapper.get('[role="alert"]');
        expect(alert.attributes('aria-live')).toBe('polite');
        expect(alert.text()).toBe('Campo obrigatório.');
    });

    it('usa o tom mínimo que passa 4,5:1 no papel e no branco, e mantém o do tema escuro', () => {
        const wrapper = mount(InputError, { props: { message: 'Campo obrigatório.' } });

        // red-700: 6,05:1 sobre o papel e 6,42:1 sobre o branco (red-600 dava 4,49:1 no papel).
        // dark:red-500: 4,88:1 e 4,57:1 sobre os fundos escuros.
        const classes = wrapper.get('[role="alert"]').classes();
        expect(classes).toContain('text-red-700');
        expect(classes).toContain('dark:text-red-500');
        expect(classes).not.toContain('text-red-600');
    });
});
