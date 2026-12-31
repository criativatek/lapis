// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ReservedContentNote from './ReservedContentNote.vue';

const props = vi.hoisted(() => ({
    value: { impersonating: false } as Record<string, unknown>,
}));
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: props.value }),
}));

describe('ReservedContentNote', () => {
    it('em acesso técnico, diz, sem afirmar que houve alguma coisa, que o conteúdo reservado não é mostrado', () => {
        props.value = { impersonating: true };

        expect(mount(ReservedContentNote).text()).toBe(
            'Em acesso técnico, o conteúdo reservado não é mostrado.',
        );
    });

    it('fora do acesso técnico, não aparece', () => {
        props.value = { impersonating: false };

        expect(
            mount(ReservedContentNote)
                .find('[data-test="reserved-content-note"]')
                .exists(),
        ).toBe(false);
    });
});
