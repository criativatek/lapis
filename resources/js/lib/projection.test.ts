import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import { toast } from 'vue-sonner';
import {
    deferWhileProjecting,
    projectionForTests,
    reportProjectionNotice,
    resetProjectionForTests,
    useProjectionMode,
    useProjectionNotice,
    useProjectionScope,
} from './projection';

vi.mock('vue-sonner', () => ({ toast: { info: vi.fn() } }));

type InfoOptions = { action: { label: string; onClick: () => void } };
const lastNotice = () => {
    const calls = vi.mocked(toast.info).mock.calls;
    const [message, options] = calls[calls.length - 1];

    return { message: message as string, options: options as InfoOptions };
};

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
});

afterEach(() => {
    resetProjectionForTests();
    vi.useRealTimers();
});

describe('projection — o que é só do professor espera enquanto se projeta', () => {
    it('fora do modo, nada é adiado', () => {
        const show = vi.fn();

        expect(deferWhileProjecting(show)).toBe(false);
        expect(show).not.toHaveBeenCalled();
    });

    it('sair NÃO mostra o que esperou: um só aviso neutro, e só «Ver» o mostra', () => {
        const order: string[] = [];

        projectionForTests.enter();
        expect(useProjectionMode().active.value).toBe(true);
        deferWhileProjecting(() => order.push('a'));
        deferWhileProjecting(() => order.push('b'), 'error');
        projectionForTests.leave();
        expect(useProjectionMode().active.value).toBe(false);
        vi.runAllTimers();

        expect(order).toEqual([]);
        const { message, options } = lastNotice();

        expect(message).toBe('Há 2 avisos da Sala de Aula.');
        expect(options.action.label).toBe('Ver');
        options.action.onClick();
        expect(order).toEqual(['a', 'b']);
    });

    it('sem nada adiado, sair não diz nada', () => {
        projectionForTests.enter();
        projectionForTests.leave();
        vi.runAllTimers();
        expect(toast.info).not.toHaveBeenCalled();
    });

    it('a fila cheia descarta primeiro os toasts, nunca um erro, e diz quantos se perderam', () => {
        const shown: string[] = [];

        projectionForTests.enter();
        deferWhileProjecting(() => shown.push('erro-1'), 'error');

        for (let index = 0; index < 12; index++) {
            deferWhileProjecting(() => shown.push(`toast-${index}`));
        }

        deferWhileProjecting(() => shown.push('erro-2'), 'error');
        projectionForTests.leave();
        vi.runAllTimers();

        const { message, options } = lastNotice();

        expect(message).toBe(
            'Há 14 avisos da Sala de Aula (4 já não se podem ver).',
        );
        options.action.onClick();
        expect(shown).toContain('erro-1');
        expect(shown).toContain('erro-2');
        expect(shown).toHaveLength(10);
    });

    it('a linha neutra só existe no modo e desaparece ao sair', () => {
        const { notice, dismiss } = useProjectionNotice();

        reportProjectionNotice('fora');
        expect(notice.value).toBeNull();

        projectionForTests.enter();
        reportProjectionNotice('Ligação interrompida.');
        expect(notice.value).toBe('Ligação interrompida.');
        dismiss();
        expect(notice.value).toBeNull();

        reportProjectionNotice('outra');
        projectionForTests.leave();
        expect(notice.value).toBeNull();
    });

    it('o estado lido é só de leitura', () => {
        const { active } = useProjectionMode();

        // @ts-expect-error — os consumidores só leem.
        active.value = true;
        expect(useProjectionMode().active.value).toBe(false);
    });

    it('trocar de página dentro do mesmo layout não desliga nem esvazia a fila', async () => {
        const Layout = defineComponent({
            setup: (_, { slots }) => {
                useProjectionScope();

                return () => h('div', slots.default?.());
            },
        });
        const page = ref('a');
        const App = defineComponent({
            setup: () => () =>
                h(Layout, null, {
                    default: () => h('p', { key: page.value }, page.value),
                }),
        });
        const wrapper = mount(App);
        const shown = vi.fn();

        expect(useProjectionMode().active.value).toBe(true);
        deferWhileProjecting(shown);
        page.value = 'b';
        await wrapper.vm.$nextTick();
        vi.runAllTimers();

        expect(useProjectionMode().active.value).toBe(true);
        expect(toast.info).not.toHaveBeenCalled();
        expect(shown).not.toHaveBeenCalled();
        wrapper.unmount();
    });
});
