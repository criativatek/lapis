import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Create from './Create.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            processing: false,
            errors: {},
            post: vi.fn(),
            reset: vi.fn(),
        }),
}));

function choose(
    wrapper: ReturnType<typeof mount>,
    size: number,
): Promise<void> {
    const input = wrapper.find('#import-file');
    const file = new File(['x'], 'copia.zip', { type: 'application/zip' });
    Object.defineProperty(file, 'size', { value: size });
    Object.defineProperty(input.element, 'files', {
        value: [file],
        configurable: true,
    });

    return input.trigger('change').then(() => nextTick());
}

describe('Importar dados — o limite do servidor', () => {
    it('diz o limite e recusa, antes de enviar, uma cópia maior', async () => {
        const wrapper = mount(Create, {
            props: { maxUploadBytes: 1024 * 1024, maxUploadLabel: '1 MB' },
        });

        expect(wrapper.text()).toContain('Neste servidor, até 1 MB.');

        await choose(wrapper, 2 * 1024 * 1024);

        expect(wrapper.find('[data-test="import-too-large"]').text()).toContain(
            'exporte-a de novo sem fotografias',
        );
        expect(
            wrapper.find('button[type="submit"]').attributes('disabled'),
        ).toBeDefined();

        await choose(wrapper, 1024);
        expect(wrapper.find('[data-test="import-too-large"]').exists()).toBe(
            false,
        );
    });

    it('mostra a explicação de um pedido que o servidor recusou por ser grande', () => {
        const wrapper = mount(Create, {
            props: {
                maxUploadBytes: 1024,
                maxUploadLabel: '1 KB',
                tooLarge:
                    'Esta cópia é maior do que o que este servidor aceita.',
            },
        });

        expect(wrapper.find('[data-test="import-too-large"]').text()).toBe(
            'Esta cópia é maior do que o que este servidor aceita.',
        );
    });
});
