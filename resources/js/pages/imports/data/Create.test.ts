import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Create from './Create.vue';

type PostOptions = {
    onHttpException?: (response?: { status?: number }) => boolean | void;
    onSuccess?: (page: { props: Record<string, unknown> }) => void;
};

const state = vi.hoisted(() => ({
    form: null as null | {
        errors: Record<string, string>;
        secret: string;
        post: ReturnType<typeof vi.fn>;
        reset: ReturnType<typeof vi.fn>;
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('a', slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            secret: '',
            ...data,
            processing: false,
            errors: {} as Record<string, string>,
            post: vi.fn(),
            reset: vi.fn(),
        });
        state.form = form;

        return form;
    },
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

    it('esquece a explicação anterior quando se escolhe outro ficheiro, e cede ao erro do envio', async () => {
        const wrapper = mount(Create, {
            props: {
                maxUploadBytes: 1024 * 1024,
                maxUploadLabel: '1 MB',
                tooLarge:
                    'Esta cópia é maior do que o que este servidor aceita.',
            },
        });

        state.form!.errors = {
            file: 'O ficheiro não contém backup-lapis.json.',
        };
        await nextTick();
        expect(wrapper.find('[data-test="import-too-large"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain(
            'O ficheiro não contém backup-lapis.json.',
        );

        state.form!.errors = {};
        await choose(wrapper, 1024);
        expect(wrapper.find('[data-test="import-too-large"]').exists()).toBe(
            false,
        );
    });

    it('explica em português um 413 do servidor web, sem a página de erro dele', async () => {
        const wrapper = mount(Create, {
            props: { maxUploadBytes: 1024 * 1024, maxUploadLabel: '1 MB' },
        });

        await choose(wrapper, 1024);
        await wrapper.find('form').trigger('submit');

        const options = state.form!.post.mock.calls[0][1] as PostOptions;
        expect(options.onHttpException?.({ status: 413 })).toBe(false);
        await nextTick();
        expect(wrapper.find('[data-test="import-too-large"]').text()).toContain(
            'exporte-a de novo sem fotografias',
        );

        expect(options.onHttpException?.({ status: 500 })).toBe(true);
    });

    it('mostra a explicação que chega depois do envio, com a página preservada', async () => {
        const wrapper = mount(Create, {
            props: { maxUploadBytes: 1024 * 1024, maxUploadLabel: '1 MB' },
        });

        await choose(wrapper, 1024);
        await wrapper.find('form').trigger('submit');

        const options = state.form!.post.mock.calls.at(-1)![1] as PostOptions;
        options.onSuccess?.({
            props: {
                tooLarge:
                    'Esta cópia é maior do que o que este servidor aceita.',
            },
        });
        await nextTick();
        expect(wrapper.find('[data-test="import-too-large"]').text()).toBe(
            'Esta cópia é maior do que o que este servidor aceita.',
        );
    });

    it('esvazia o campo da palavra-passe depois do envio, também quando a página fica', async () => {
        const wrapper = mount(Create, {
            props: { maxUploadBytes: 1024 * 1024, maxUploadLabel: '1 MB' },
        });

        await choose(wrapper, 1024);
        state.form!.secret = 'frase longa e secreta';
        await wrapper.find('form').trigger('submit');

        const options = state.form!.post.mock.calls.at(-1)![1] as {
            onFinish?: () => void;
        };
        options.onFinish?.();
        expect(state.form!.secret).toBe('');
        expect(state.form!.reset).not.toHaveBeenCalled();
    });
});
