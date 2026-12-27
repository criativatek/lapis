import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { toast } from 'vue-sonner';
import { initializeHttpErrorDialog } from './httpErrorDialog';
import { projectionForTests, resetProjectionForTests, useProjectionNotice } from './projection';
import { useUnsavedCheck } from './unsavedWork';

type Listener = (event: CustomEvent) => void;

const listeners = vi.hoisted(() => ({
    httpException: undefined as Listener | undefined,
    networkError: undefined as Listener | undefined,
    location: undefined as Listener | undefined,
}));

vi.mock('vue-sonner', () => ({ toast: { info: vi.fn(), warning: vi.fn(), dismiss: vi.fn() } }));

const stall = vi.hoisted(() => ({
    listener: undefined as (() => void) | undefined,
    cleared: undefined as (() => void) | undefined,
    dropped: undefined as ((paths: string[]) => void) | undefined,
}));

vi.mock('@/composables/teacherWrites', () => ({
    onStalledWrite: (listener: () => void) => (stall.listener = listener),
    onStallCleared: (listener: () => void) => (stall.cleared = listener),
    onDroppedWrites: (listener: (paths: string[]) => void) => (stall.dropped = listener),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        on: (name: 'httpException' | 'networkError' | 'location', listener: Listener) => {
            listeners[name] = listener;
        },
    },
}));

function errorPage(status: number, message = 'O seu plano não inclui &lt;b&gt;este&lt;/b&gt; módulo.'): string {
    return `<!DOCTYPE html><html><body><main data-lapispro-error="${status}"><h1>Acesso não permitido</h1>
        <p data-error-message>${message}</p><nav><a href="/dashboard">Ir para o Painel</a></nav></main></body></html>`;
}

function fail(status: number, data: unknown): CustomEvent {
    const event = new CustomEvent('inertia:httpException', { cancelable: true, detail: { response: { status, data, headers: {} } } });
    listeners.httpException!(event);

    return event;
}

const dialog = () => document.querySelector('dialog');
const buttons = () => [...dialog()!.querySelectorAll('a, button')].map((node) => node.textContent);

describe('httpErrorDialog', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        HTMLDialogElement.prototype.showModal = vi.fn();
        HTMLDialogElement.prototype.close = function () {
            this.dispatchEvent(new Event('close'));
        };
        initializeHttpErrorDialog();
    });

    it('diz a razão da página de erro num diálogo da aplicação, como texto', () => {
        const event = fail(403, errorPage(403));

        expect(event.defaultPrevented).toBe(true);
        expect(HTMLDialogElement.prototype.showModal).toHaveBeenCalledOnce();
        expect(dialog()!.querySelector('h2')!.textContent).toBe('Acesso não permitido');
        expect(dialog()!.textContent).toContain('O seu plano não inclui <b>este</b> módulo.');
        expect(dialog()!.querySelector('b')).toBeNull();
        expect(dialog()!.querySelector('a')!.getAttribute('href')).toBe('/dashboard');
        expect(buttons()).toEqual(['Ir para o Painel', 'Fechar']);
    });

    it('«Fechar» deixa a pessoa onde estava, e um segundo erro não acumula diálogos', () => {
        fail(403, errorPage(403));
        fail(404, errorPage(404));
        expect(document.querySelectorAll('dialog')).toHaveLength(1);

        dialog()!.querySelector('button')!.click();
        expect(dialog()).toBeNull();
    });

    it('numa página expirada oferece atualizar, e lembra o texto por guardar', () => {
        fail(419, errorPage(419, 'A página esteve aberta muito tempo.'));

        expect(buttons()).toEqual(['Fechar', 'Atualizar a página']);
        expect(dialog()!.textContent).toContain('copie-o antes de atualizar');
    });

    it('não esconde o resto: ecrã de exceção, página Inertia e JSON ficam para o Inertia', () => {
        for (const data of ['<html><body>RuntimeException</body></html>', { component: 'ModuleUnavailable' }, '{"message":"x"}', null]) {
            expect(fail(500, data).defaultPrevented).toBe(false);
        }

        expect(dialog()).toBeNull();
    });

    it('com a Sala de Aula a projetar, não abre o diálogo: fica uma linha neutra, e o diálogo aparece ao sair', () => {
        vi.useFakeTimers();
        projectionForTests.enter();
        const event = fail(403, errorPage(403));

        expect(event.defaultPrevented).toBe(true);
        expect(dialog()).toBeNull();
        const { notice } = useProjectionNotice();
        expect(notice.value).toContain('Não foi possível falar com a aplicação');
        expect(notice.value).not.toContain('plano');

        projectionForTests.leave();
        vi.runAllTimers();
        // Sair não abre o diálogo à turma: só o gesto «Ver» o mostra.
        expect(dialog()).toBeNull();
        const options = vi.mocked(toast.info).mock.calls[0][1] as { action: { onClick: () => void } };
        options.action.onClick();
        expect(dialog()).not.toBeNull();
        expect(dialog()!.textContent).toContain('Acesso não permitido');
        resetProjectionForTests();
        vi.useRealTimers();
    });
});

describe('httpErrorDialog — o que está escrito não se perde', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        HTMLDialogElement.prototype.showModal = vi.fn();
        initializeHttpErrorDialog();
    });

    const event = (name: 'networkError' | 'location', detail: Record<string, unknown>) => {
        const fired = new CustomEvent(name, { cancelable: true, detail });
        listeners[name]!(fired);

        return fired;
    };

    it('sessão terminada a gravar: diz que nada foi guardado e abre a entrada num separador novo', () => {
        fail(401, errorPage(401));

        expect(dialog()!.textContent).toContain('Nada foi guardado.');
        expect(dialog()!.querySelector('a')!.getAttribute('target')).toBe('_blank');
    });

    it('sem ligação: avisa em português e a página fica', () => {
        const fired = event('networkError', { error: Object.assign(new Error('offline'), { name: 'HttpNetworkError' }) });

        expect(fired.defaultPrevented).toBe(true);
        expect(dialog()!.textContent).toContain('Sem ligação');
    });

    it('um erro de JavaScript a tratar a resposta não é dado como falta de rede', () => {
        expect(event('networkError', { error: new TypeError('x is undefined') }).defaultPrevented).toBe(false);
        expect(dialog()).toBeNull();
    });

    it('uma gravação demorada avisa sem abrir outra janela modal, até o problema passar', () => {
        vi.mocked(toast.warning).mockClear();
        stall.listener!();

        const [title, options] = vi.mocked(toast.warning).mock.calls[0] as unknown as [string, Record<string, unknown>];
        expect(title).toBe('A gravação está a demorar.');
        expect(options.description).toBe('Pode já ter ficado feita: confirme antes de repetir. Até lá, nada mais é guardado.');
        expect(options.duration).toBe(Number.POSITIVE_INFINITY);
        expect(options.position).toBe('top-center');
        expect((options.action as { label: string }).label).toBe('Recarregar a página');
        expect(dialog()).toBeNull();

        stall.cleared!();
        expect(toast.dismiss).toHaveBeenCalledWith('stalled-write');
    });

    it('o que ficou por enviar é dito num aviso que fica, com o nome do que era', () => {
        vi.mocked(toast.warning).mockClear();
        stall.dropped!(['/lessons/x/attendance/y', '/lessons/x/attendance/z', '/classes/c/records']);

        const [title, options] = vi.mocked(toast.warning).mock.calls[0] as unknown as [string, Record<string, unknown>];
        expect(title).toBe('3 alterações não foram guardadas');
        expect(options.description).toBe('Faltou guardar: presenças, registos. Confirme e repita.');
        expect(options.duration).toBe(Number.POSITIVE_INFINITY);
    });

    it('o diálogo continua clicável com outra janela aberta por baixo', () => {
        fail(403, errorPage(403));

        expect(dialog()!.classList.contains('pointer-events-auto')).toBe(true);
    });

    it('clicar no diálogo de erro não conta como clique fora do que está por baixo', () => {
        const outside = vi.fn();
        document.addEventListener('pointerdown', outside);
        document.addEventListener('focusin', outside);
        fail(403, errorPage(403));
        const button = dialog()!.querySelector('button')!;

        button.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        button.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));

        expect(outside).not.toHaveBeenCalled();
        document.removeEventListener('pointerdown', outside);
        document.removeEventListener('focusin', outside);
    });

    it('um 502 do servidor da frente não mostra a página em inglês', () => {
        expect(fail(502, '<html>Bad Gateway</html>').defaultPrevented).toBe(true);
        expect(dialog()!.textContent).toContain('indisponível');
    });

    it('versão nova com trabalho por guardar: não recarrega sozinha, e não acorda o fecho da página', () => {
        const unload = vi.fn();
        window.addEventListener('beforeunload', unload);
        const page = mount(defineComponent({ setup: () => (useUnsavedCheck(() => true), () => h('p')) }));

        const fired = event('location', { versionChange: true });

        expect(fired.defaultPrevented).toBe(true);
        expect(buttons()).toEqual(['Fechar', 'Atualizar a página']);
        expect(unload).not.toHaveBeenCalled();
        window.removeEventListener('beforeunload', unload);
        page.unmount();
    });

    it('versão nova sem nada por guardar, ou outra mudança de endereço, segue como sempre', () => {
        expect(event('location', { versionChange: true }).defaultPrevented).toBe(false);
        expect(event('location', { versionChange: false }).defaultPrevented).toBe(false);
        expect(dialog()).toBeNull();
    });
});
