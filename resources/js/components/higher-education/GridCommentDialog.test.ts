import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import GridCommentDialog from './GridCommentDialog.vue';

/** O comentário: nunca se perde o que foi escrito, nem se substitui o mais recente sem decidir. */
const stubs = {
    Dialog: {
        props: ['open'],
        template: '<div v-if="open"><slot /></div>',
    },
    DialogContent: { template: '<div><slot /></div>' },
    DialogHeader: { template: '<div><slot /></div>' },
    DialogFooter: { template: '<div><slot /></div>' },
    DialogTitle: { template: '<h2><slot /></h2>' },
    DialogDescription: { template: '<p><slot /></p>' },
};

const open = () =>
    mount(GridCommentDialog, {
        props: {
            url: '/superior/grelhas/g1/comentario',
            enrollment: 'e1',
            name: 'Ana Fictícia',
            comments: {},
            canEdit: true,
        },
        global: { stubs },
    });

afterEach(() => {
    vi.unstubAllGlobals();
    resetUnsavedFormsForTests();
});

describe('GridCommentDialog', () => {
    it('guarda sobre a versão vista e fecha', async () => {
        const fetch = vi.fn<
            (url: string, init: RequestInit) => Promise<object>
        >(async () => ({
            ok: true,
            status: 200,
            json: async () => ({ comment: 'Rever a Q2.', version: 1 }),
        }));
        vi.stubGlobal('fetch', fetch);
        const wrapper = open();

        await wrapper.get('textarea').setValue('Rever a Q2.');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        expect(JSON.parse(String(fetch.mock.calls[0][1].body))).toEqual({
            enrollment: 'e1',
            comment: 'Rever a Q2.',
            version: 0,
        });
        expect(wrapper.emitted('saved')).toEqual([
            ['e1', { comment: 'Rever a Q2.', version: 1 }],
        ]);
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('sem ligação o texto fica, mesmo depois de fechar e reabrir', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new Error('offline');
            }),
        );
        const wrapper = open();

        await wrapper.get('textarea').setValue('Por guardar');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('Sem ligação');
        expect(wrapper.emitted('close')).toBeUndefined();

        await wrapper.setProps({ enrollment: null });
        await wrapper.setProps({ enrollment: 'e1' });

        expect(wrapper.get('textarea').element.value).toBe('Por guardar');
    });

    it('não propõe restaurar um texto apagado', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => ({
            ok: false, status: 409, json: async () => ({ comment: null, version: 5 }),
        })));
        const wrapper = open();
        await wrapper.get('textarea').setValue('Anterior');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-test="comment-replace"]').exists()).toBe(false);
        expect(wrapper.get('[data-test="comment-conflict"]').text()).toContain('apagado');
        expect(wrapper.get('[data-test="comment-keep"]').text()).toBe('Descartar o meu rascunho');
    });

    it('num conflito mostra o guardado e não apaga o que se escreveu', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 409,
                json: async () => ({ comment: 'De outra janela', version: 4 }),
            })),
        );
        const wrapper = open();

        await wrapper.get('textarea').setValue('O meu');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-test="comment-conflict"]').text()).toContain(
            'De outra janela',
        );
        expect(wrapper.get('textarea').element.value).toBe('O meu');
    });

    it('depois de um conflito só substitui quando se diz, e o aviso é só desse estudante', async () => {
        const fetch = vi.fn<
            (url: string, init: RequestInit) => Promise<object>
        >(async () => ({
            ok: false,
            status: 409,
            json: async () => ({ comment: 'De outra janela', version: 4 }),
        }));
        vi.stubGlobal('fetch', fetch);
        const wrapper = open();

        await wrapper.get('textarea').setValue('O meu');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        expect(
            wrapper.get('[data-test="comment-save"]').attributes('disabled'),
        ).toBeDefined();
        await wrapper.setProps({ enrollment: 'e2' });
        expect(wrapper.find('[data-test="comment-conflict"]').exists()).toBe(
            false,
        );

        await wrapper.setProps({ enrollment: 'e1' });
        await wrapper.get('[data-test="comment-replace"]').trigger('click');
        await flushPromises();
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('uma resposta atrasada não fecha o diálogo de outro estudante', async () => {
        let answer: (value: object) => void = () => undefined;
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<object>((resolve) => (answer = resolve))),
        );
        const wrapper = open();

        await wrapper.get('textarea').setValue('Texto');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await wrapper.setProps({ enrollment: 'e2' });
        answer({
            ok: true,
            status: 200,
            json: async () => ({ comment: 'Texto', version: 1 }),
        });
        await flushPromises();

        expect(wrapper.emitted('close')).toBeUndefined();
    });
});
