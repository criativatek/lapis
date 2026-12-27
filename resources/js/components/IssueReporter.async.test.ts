import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import { useUnsavedCheck } from '@/lib/unsavedWork';
import IssueReporter from './IssueReporter.vue';

/** Com uma gravação pendurada, o pedido de suporte não pode ficar na fila (teacherWrites.router.test cobre o efeito). */
const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { user: { id: 1 } } }, component: 'Teste' }),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post, reset: vi.fn(), clearErrors: vi.fn() }),
}));
vi.mock('@/lib/screenshot', () => ({ capture: vi.fn().mockResolvedValue(null) }));
vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: passthrough,
        DialogClose: passthrough,
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

describe('IssueReporter', () => {
    it('envia o problema fora da fila de gravações', async () => {
        const wrapper = mount(IssueReporter);

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(post).toHaveBeenCalledWith('/issues', expect.objectContaining({ async: true }));
        wrapper.unmount();
    });

    it('com trabalho por guardar na página, pergunta antes de enviar (enviar leva a outra página)', async () => {
        post.mockClear();
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const wrapper = mount(defineComponent({ setup: () => (useUnsavedCheck(() => true), () => h(IssueReporter)) }));

        await wrapper.get('form').trigger('submit');

        expect(confirm).toHaveBeenCalledOnce();
        expect(post).not.toHaveBeenCalled();

        confirm.mockReturnValue(true);
        await wrapper.get('form').trigger('submit');
        expect(post).toHaveBeenCalledOnce();
        confirm.mockRestore();
        wrapper.unmount();
    });
});
