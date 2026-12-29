import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import type { InstrumentSharing } from './ShareInstrumentDialog.vue';
import ShareInstrumentDialog from './ShareInstrumentDialog.vue';

const inertia = vi.hoisted(() => ({
    post: vi.fn(),
    delete: vi.fn(),
    reload: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: inertia.post,
        delete: inertia.delete,
        reload: inertia.reload,
    },
}));

type Options = {
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const sharing = (
    overrides: Partial<InstrumentSharing> = {},
): InstrumentSharing => ({
    colleagues: [
        { id: 11, name: 'Colega Fictícia' },
        { id: 12, name: 'Outro Colega' },
    ],
    shares: [],
    ...overrides,
});

function body(): HTMLElement {
    return document.body;
}

async function openDialog(props: {
    instrumentUlid: string;
    summary?: { count: number };
    sharing?: InstrumentSharing | null;
    schedule?: (write: (done: () => void) => void) => void;
}) {
    const wrapper = mount(ShareInstrumentDialog, {
        props: {
            summary: { count: props.sharing?.shares.length ?? 0 },
            ...props,
        },
        attachTo: document.body,
    });
    await wrapper.get('[data-testid="share-instrument"]').trigger('click');
    await nextTick();

    return wrapper;
}

/** Uma fila como a da grelha: um pedido de cada vez, o seguinte só depois do `done()`. */
function queue() {
    const waiting: Array<(done: () => void) => void> = [];
    let busy = false;
    const next = (): void => {
        if (busy || waiting.length === 0) {
            return;
        }

        busy = true;
        const write = waiting.shift()!;
        write(() => {
            busy = false;
            next();
        });
    };

    return {
        schedule: (write: (done: () => void) => void): void => {
            waiting.push(write);
            next();
        },
        // Uma gravação da grelha que ainda não terminou: devolve a função que a termina.
        hold: (): (() => void) => {
            let finish: () => void = () => {};
            waiting.push((done) => {
                finish = done;
            });
            next();

            return () => finish();
        },
    };
}

afterEach(() => {
    inertia.post.mockReset();
    inertia.delete.mockReset();
    inertia.reload.mockReset();
    document.body.innerHTML = '';
});

describe('ShareInstrumentDialog', () => {
    it('a página só traz a contagem; ao abrir, a lista lê-se do servidor', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            summary: { count: 2 },
        });

        expect(wrapper.get('[data-testid="share-instrument"]').text()).toBe(
            'Partilhado com 2 colegas',
        );
        expect(inertia.reload).toHaveBeenCalledWith(
            expect.objectContaining({ only: ['sharing'] }),
        );
        expect(
            body().querySelector('[data-testid="share-loading"]')?.textContent,
        ).toContain('A carregar');
        expect(body().querySelector('[data-testid="share-submit"]')).toBeNull();

        await wrapper.setProps({ sharing: sharing() });
        expect(
            body().querySelectorAll('[data-testid="share-colleague"]'),
        ).toHaveLength(2);
        wrapper.unmount();
    });

    it('diz, antes de partilhar, que só a estrutura é partilhada e pede para confirmar que não refere alunos', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
        });

        expect(
            body().querySelector('[data-testid="share-notice"]')?.textContent,
        ).toBe('Só a estrutura é partilhada; nenhum dado de alunos.');
        const description =
            body().querySelector('[data-testid="share-notice"]')?.parentElement
                ?.textContent ?? '';
        expect(description).toContain(
            'Confirme que o título, os conteúdos e os critérios não referem alunos.',
        );
        expect(description).toContain('vê a versão atual');
        expect(
            (
                body().querySelector(
                    '[data-testid="share-submit"]',
                ) as HTMLButtonElement
            ).disabled,
        ).toBe(true);
        wrapper.unmount();
    });

    it('as caixas estão num grupo com legenda, cada uma com nome acessível e alvo de 44 px', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
        });

        const group = body().querySelector(
            '[data-testid="share-colleagues-group"]',
        ) as HTMLFieldSetElement;
        expect(group.tagName).toBe('FIELDSET');
        expect(group.querySelector('legend')?.textContent?.trim()).toBe(
            'Colegas da escola',
        );
        const box = body().querySelector(
            '[data-testid="share-colleague"]',
        ) as HTMLInputElement;
        const label = box.closest('label') as HTMLLabelElement;
        expect(label.textContent?.trim()).toBe('Colega Fictícia');
        expect(label.className).toContain('min-h-11');
        wrapper.unmount();
    });

    it('partilha com os colegas escolhidos', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
        });

        const boxes = body().querySelectorAll<HTMLInputElement>(
            '[data-testid="share-colleague"]',
        );
        boxes[0].click();
        await nextTick();
        boxes[1].click();
        await nextTick();
        const submit = body().querySelector(
            '[data-testid="share-submit"]',
        ) as HTMLButtonElement;
        expect(submit.textContent?.trim()).toBe('Partilhar com 2 colegas');
        submit.click();

        expect(inertia.post).toHaveBeenCalledTimes(1);
        expect(inertia.post.mock.calls[0][0]).toBe(
            '/instruments/ins-1/partilhas',
        );
        expect(inertia.post.mock.calls[0][1]).toEqual({ recipients: [11, 12] });
        wrapper.unmount();
    });

    it('mostra o erro do servidor', async () => {
        inertia.post.mockImplementation(
            (_url: string, _data: unknown, options: Options) => {
                options.onError?.({
                    recipients:
                        'Só é possível partilhar com colegas desta escola.',
                });
                options.onFinish?.();
            },
        );
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
        });

        (
            body().querySelector(
                '[data-testid="share-colleague"]',
            ) as HTMLInputElement
        ).click();
        await nextTick();
        (
            body().querySelector(
                '[data-testid="share-submit"]',
            ) as HTMLButtonElement
        ).click();
        await nextTick();

        const error = body().querySelector('[data-testid="share-error"]');
        expect(error?.textContent?.trim()).toBe(
            'Só é possível partilhar com colegas desta escola.',
        );
        expect(error?.getAttribute('role')).toBe('alert');
        wrapper.unmount();
    });

    it('lista as partilhas, tira-as da escolha, retira sem confirmação e põe o foco no título', async () => {
        inertia.delete.mockImplementation((_url: string, options: Options) => {
            options.onSuccess?.();
            options.onFinish?.();
        });
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing({
                shares: [
                    {
                        ulid: 'share-1',
                        recipient_id: 11,
                        recipient_name: 'Colega Fictícia',
                        shared_on: '2026-10-15',
                    },
                ],
            }),
        });

        expect(wrapper.get('[data-testid="share-instrument"]').text()).toBe(
            'Partilhado com 1 colega',
        );
        expect(
            body().querySelector('[data-testid="share-list"]')?.textContent,
        ).toContain('Colega Fictícia');
        expect(
            body().querySelector('[data-testid="share-list"]')?.textContent,
        ).toContain('desde 15/10/2026');
        const choices = Array.from(
            body().querySelectorAll('[data-testid="share-colleague"]'),
        ).map((box) => box.closest('label')?.textContent?.trim());
        expect(choices).toEqual(['Outro Colega']);

        const revoke = body().querySelector(
            '[data-testid="share-revoke"]',
        ) as HTMLButtonElement;
        expect(revoke.getAttribute('aria-label')).toBe(
            'Retirar a partilha com Colega Fictícia',
        );
        revoke.click();
        await nextTick();
        await nextTick();

        expect(inertia.delete).toHaveBeenCalledWith(
            '/instruments/ins-1/partilhas/share-1',
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(body().querySelector('[data-testid="share-list"]')).toBeNull();
        expect(document.activeElement?.getAttribute('data-testid')).toBe(
            'share-title',
        );
        // A lista volta a ler-se depois de retirar.
        expect(inertia.reload).toHaveBeenCalledTimes(2);
        wrapper.unmount();
    });

    it('partilhar espera pela gravação da grelha em curso, e a gravação seguinte espera pela partilha', async () => {
        const fila = queue();
        let finishShare: () => void = () => {};
        inertia.reload.mockImplementation((options: Options) =>
            options.onFinish?.(),
        );
        inertia.post.mockImplementation(
            (_url: string, _data: unknown, options: Options) => {
                finishShare = () => options.onFinish?.();
            },
        );
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
            schedule: fila.schedule,
        });

        const finishGridSave = fila.hold();
        (
            body().querySelector(
                '[data-testid="share-colleague"]',
            ) as HTMLInputElement
        ).click();
        await nextTick();
        (
            body().querySelector(
                '[data-testid="share-submit"]',
            ) as HTMLButtonElement
        ).click();
        expect(inertia.post).not.toHaveBeenCalled();

        finishGridSave();
        expect(inertia.post).toHaveBeenCalledTimes(1);

        const nextGridSave = vi.fn();
        fila.schedule(nextGridSave);
        expect(nextGridSave).not.toHaveBeenCalled();
        finishShare();
        expect(nextGridSave).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it('retirar também espera pela gravação em curso', async () => {
        const fila = queue();
        inertia.reload.mockImplementation((options: Options) =>
            options.onFinish?.(),
        );
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing({
                shares: [
                    {
                        ulid: 'share-1',
                        recipient_id: 11,
                        recipient_name: 'Colega Fictícia',
                        shared_on: '2026-10-15',
                    },
                ],
            }),
            schedule: fila.schedule,
        });

        const finishGridSave = fila.hold();
        (
            body().querySelector(
                '[data-testid="share-revoke"]',
            ) as HTMLButtonElement
        ).click();
        expect(inertia.delete).not.toHaveBeenCalled();
        finishGridSave();
        expect(inertia.delete).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it('com todos já partilhados, não oferece «Partilhar»', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing({
                colleagues: [{ id: 11, name: 'Colega Fictícia' }],
                shares: [
                    {
                        ulid: 'share-1',
                        recipient_id: 11,
                        recipient_name: 'Colega Fictícia',
                        shared_on: '2026-10-15',
                    },
                ],
            }),
        });

        expect(
            body().querySelector('[data-testid="share-all-done"]'),
        ).not.toBeNull();
        expect(body().querySelector('[data-testid="share-submit"]')).toBeNull();
        wrapper.unmount();
    });

    it('procura colegas quando a escola tem muitos', async () => {
        const many = Array.from({ length: 10 }, (_, index) => ({
            id: 100 + index,
            name: `Docente ${index}`,
        }));
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing({
                colleagues: [...many, { id: 200, name: 'Beatriz Exemplo' }],
            }),
        });

        const filter = body().querySelector(
            '[data-testid="share-filter"]',
        ) as HTMLInputElement;
        filter.value = 'beatriz';
        filter.dispatchEvent(new Event('input'));
        await nextTick();

        expect(
            body().querySelectorAll('[data-testid="share-colleague"]'),
        ).toHaveLength(1);
        wrapper.unmount();
    });
    it('uma leitura da lista que não termina em sucesso diz porquê e deixa tentar de novo', async () => {
        // Erro do servidor, rede ou pedido cancelado: o Inertia termina sem onSuccess.
        inertia.reload.mockImplementation((options: Options) =>
            options.onFinish?.(),
        );
        const wrapper = await openDialog({ instrumentUlid: 'ins-1' });

        const failed = body().querySelector(
            '[data-testid="share-load-failed"]',
        );
        expect(failed?.getAttribute('role')).toBe('alert');
        expect(failed?.textContent).toContain(
            'Não foi possível ler os colegas da escola.',
        );
        expect(
            body().querySelector('[data-testid="share-loading"]'),
        ).toBeNull();

        inertia.reload.mockImplementation((options: Options) => {
            options.onSuccess?.();
            options.onFinish?.();
        });
        (
            Array.from(failed!.querySelectorAll('button')).find((button) =>
                button.textContent?.includes('Tentar de novo'),
            ) as HTMLButtonElement
        ).click();
        await nextTick();

        expect(inertia.reload).toHaveBeenCalledTimes(2);
        expect(
            body().querySelector('[data-testid="share-load-failed"]'),
        ).toBeNull();
        wrapper.unmount();
    });
});
