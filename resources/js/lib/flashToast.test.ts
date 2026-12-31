import { router } from '@inertiajs/vue3';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';
import { initializeFlashToast } from './flashToast';
import { projectionForTests, resetProjectionForTests } from './projection';

let listener: ((event: Event) => void) | null = null;

vi.mock('@inertiajs/vue3', () => ({
    router: {
        on: vi.fn((_name: string, callback: (event: Event) => void) => {
            listener = callback;
        }),
        visit: vi.fn(),
        post: vi.fn(),
    },
}));

vi.mock('vue-sonner', () => ({ toast: { success: vi.fn(), info: vi.fn(), warning: vi.fn(), error: vi.fn() } }));

function flash(toastData: unknown): void {
    listener?.(new CustomEvent('flash', { detail: { flash: { toast: toastData } } }));
}

describe('flashToast', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        initializeFlashToast();
    });

    it('mostra a mensagem como sempre, sem ação', () => {
        flash({ type: 'success', message: 'Guardado.' });

        expect(toast.success).toHaveBeenCalledWith('Guardado.', undefined);
    });

    it('com um identificador fixo, um aviso novo substitui o anterior em vez de se empilhar', () => {
        flash({ id: 'legal-acceptance-refusal', type: 'error', message: 'Aceite primeiro as condições.', persistent: true });
        flash({ id: 'legal-acceptance-refusal', type: 'error', message: 'Aceite primeiro as condições.', persistent: true });

        const calls = vi.mocked(toast.error).mock.calls;
        expect(calls).toHaveLength(2);
        calls.forEach(([, options]) => expect((options as { id?: string }).id).toBe('legal-acceptance-refusal'));
    });

    it('com ação, o aviso traz um botão que visita o destino', () => {
        flash({ type: 'success', message: 'Ano letivo guardado.', action: { label: 'Seguinte: disciplinas →', href: '/subjects' } });

        const options = vi.mocked(toast.success).mock.calls[0][1] as { action: { label: string; onClick: () => void } };
        expect(options.action.label).toBe('Seguinte: disciplinas →');

        options.action.onClick();
        expect(router.visit).toHaveBeenCalledWith('/subjects');
    });

    it('com um passo seguinte, o aviso fica o tempo de o ler e decidir', () => {
        flash({ type: 'success', message: 'Ano letivo guardado.', action: { label: 'Seguinte: disciplinas →', href: '/subjects' } });

        const options = vi.mocked(toast.success).mock.calls[0][1] as { duration?: number; closeButton?: boolean };
        expect(options.duration).toBe(12000);
        expect(options.closeButton).toBe(true);
    });

    it('«Desfazer» é um POST com os registos, e o aviso fica mais tempo', () => {
        flash({
            type: 'success',
            message: 'Registo guardado.',
            action: { label: 'Desfazer', href: '/classes/X/records/desfazer', method: 'post', data: { records: ['A'] } },
            secondaryAction: { label: 'Consultar', href: '/records?class=X' },
        });

        const options = vi.mocked(toast.success).mock.calls[0][1] as {
            action: { label: string; onClick: () => void };
            cancel: { label: string; onClick: () => void };
            duration: number;
        };

        expect(options.duration).toBe(8000);
        options.action.onClick();
        expect(router.post).toHaveBeenCalledWith('/classes/X/records/desfazer', { records: ['A'] }, { preserveScroll: true });

        expect(options.cancel.label).toBe('Consultar');
        options.cancel.onClick();
        expect(router.visit).toHaveBeenCalledWith('/records?class=X');
    });

    it('com a Sala de Aula a projetar, o aviso espera e aparece ao sair', () => {
        vi.useFakeTimers();
        projectionForTests.enter();
        flash({ type: 'success', message: 'Guardado.' });
        expect(toast.success).not.toHaveBeenCalled();

        projectionForTests.leave();
        vi.runAllTimers();
        // Ao sair, só um aviso neutro; o toast aparece com «Ver».
        expect(toast.success).not.toHaveBeenCalled();
        const options = vi.mocked(toast.info).mock.calls[0][1] as { action: { onClick: () => void } };
        options.action.onClick();
        expect(toast.success).toHaveBeenCalledWith('Guardado.', undefined);
        resetProjectionForTests();
        vi.useRealTimers();
    });
});
