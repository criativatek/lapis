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

    it('sem a autenticação em dois passos diz o motivo e leva à Segurança, sem «tente de novo»', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 403,
                json: async () => ({
                    reason: 'higher_education_conditions',
                    message:
                        'Para alterar dados do ensino superior é preciso ter a autenticação em dois passos ativa (Configurações › Segurança). Nada foi gravado.',
                    action: {
                        label: 'Ativar a autenticação de dois fatores',
                        href: '/settings/security',
                    },
                }),
            })),
        );
        const wrapper = open();

        await wrapper.get('textarea').setValue('Por guardar');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('O texto continua aqui.');
        expect(wrapper.text()).not.toContain('tente de novo');
        const link = wrapper.get('[data-test="comment-refusal-link"]');
        expect(link.attributes('href')).toBe('/settings/security');
        expect(link.attributes('target')).toBe('_blank');
        expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('com a identificação retirada não propõe substituir e o texto fica para copiar', async () => {
        const fetch = vi.fn(async () => ({
            ok: false,
            status: 409,
            json: async () => ({
                result: 'conflict',
                reason: 'identification_removed',
                comment: null,
                version: 5,
            }),
        }));
        vi.stubGlobal('fetch', fetch);
        const wrapper = open();

        await wrapper.get('textarea').setValue('O meu texto');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        const conflict = wrapper.get('[data-test="comment-conflict"]');
        expect(conflict.text()).toContain(
            'A identificação deste estudante foi retirada. Não é possível guardar comentários sobre ele. O seu texto continua aqui para o poder copiar.',
        );
        expect(conflict.text()).not.toContain('(sem comentário)');
        expect(wrapper.find('[data-test="comment-replace"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.get('[data-test="comment-save"]').attributes('disabled'),
        ).toBeDefined();
        // O rascunho não se apaga: nem pela recusa, nem ao fechar e reabrir.
        expect(wrapper.get('textarea').element.value).toBe('O meu texto');
        expect(wrapper.emitted('saved')).toEqual([
            ['e1', { comment: null, version: 5 }],
        ]);
        await wrapper.setProps({ enrollment: null });
        await wrapper.setProps({ enrollment: 'e1' });
        expect(wrapper.get('textarea').element.value).toBe('O meu texto');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('com a identificação retirada o texto fica só de leitura e copia-se com um botão', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 409,
                json: async () => ({
                    result: 'conflict',
                    reason: 'identification_removed',
                    comment: null,
                    version: 2,
                }),
            })),
        );
        const writeText = vi.fn(async () => undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const wrapper = open();

        await wrapper.get('textarea').setValue('Para guardar noutro sítio');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('textarea').attributes('readonly')).toBeDefined();
        await wrapper.get('[data-test="comment-copy"]').trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenCalledWith('Para guardar noutro sítio');
        expect(wrapper.get('textarea').element.value).toBe(
            'Para guardar noutro sítio',
        );
    });

    it('um comentário limpo noutra janela é um conflito normal e pode ser substituído', async () => {
        const fetch = vi.fn<
            (url: string, init: RequestInit) => Promise<object>
        >(async () => ({
            ok: false,
            status: 409,
            json: async () => ({ comment: null, version: 3 }),
        }));
        vi.stubGlobal('fetch', fetch);
        const wrapper = open();

        await wrapper.get('textarea').setValue('O meu');
        await wrapper.get('[data-test="comment-save"]').trigger('click');
        await flushPromises();

        const conflict = wrapper.get('[data-test="comment-conflict"]');
        expect(conflict.text()).toContain('alterado noutra janela');
        expect(conflict.text()).toContain('(sem comentário)');
        expect(conflict.text()).not.toContain('identificação');
        expect(wrapper.get('[data-test="comment-keep"]').text()).toBe(
            'Manter o guardado',
        );
        expect(wrapper.find('[data-test="comment-copy"]').exists()).toBe(false);
        expect(wrapper.get('textarea').attributes('readonly')).toBeUndefined();
        expect(wrapper.get('textarea').element.value).toBe('O meu');

        fetch.mockImplementationOnce(async () => ({
            ok: true,
            status: 200,
            json: async () => ({ comment: 'O meu', version: 4 }),
        }));
        await wrapper.setProps({
            comments: { e1: { comment: null, version: 3 } },
        });
        await wrapper.get('[data-test="comment-replace"]').trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(2);
        expect(JSON.parse(String(fetch.mock.calls[1][1].body))).toEqual({
            enrollment: 'e1',
            comment: 'O meu',
            version: 3,
        });
        expect(wrapper.emitted('close')).toHaveLength(1);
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
