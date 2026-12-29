import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import type { InstrumentSharing } from './ShareInstrumentDialog.vue';
import ShareInstrumentDialog from './ShareInstrumentDialog.vue';

const inertia = vi.hoisted(() => ({ post: vi.fn(), delete: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { post: inertia.post, delete: inertia.delete },
}));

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
    sharing: InstrumentSharing;
}) {
    const wrapper = mount(ShareInstrumentDialog, {
        props,
        attachTo: document.body,
    });
    await wrapper.get('[data-testid="share-instrument"]').trigger('click');
    await nextTick();

    return wrapper;
}

afterEach(() => {
    inertia.post.mockReset();
    inertia.delete.mockReset();
    document.body.innerHTML = '';
});

describe('ShareInstrumentDialog', () => {
    it('diz, antes de partilhar, que só a estrutura é partilhada', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
        });

        expect(
            body().querySelector('[data-testid="share-notice"]')?.textContent,
        ).toBe('Só a estrutura é partilhada; nenhum dado de alunos.');
        expect(
            body().querySelectorAll('[data-testid="share-colleague"]'),
        ).toHaveLength(2);
        expect(
            (
                body().querySelector(
                    '[data-testid="share-submit"]',
                ) as HTMLButtonElement
            ).disabled,
        ).toBe(true);
        wrapper.unmount();
    });

    it('cada colega é uma caixa com nome acessível e alvo de 44 px', async () => {
        const wrapper = await openDialog({
            instrumentUlid: 'ins-1',
            sharing: sharing(),
        });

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
            (
                _url: string,
                _data: unknown,
                options: {
                    onError: (errors: Record<string, string>) => void;
                    onFinish: () => void;
                },
            ) => {
                options.onError({
                    recipients:
                        'Só é possível partilhar com colegas desta escola.',
                });
                options.onFinish();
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
        expect(error?.textContent).toBe(
            'Só é possível partilhar com colegas desta escola.',
        );
        expect(error?.getAttribute('role')).toBe('alert');
        wrapper.unmount();
    });

    it('lista as partilhas, tira-as da escolha e retira sem confirmação', async () => {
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
        expect(inertia.delete).toHaveBeenCalledWith(
            '/instruments/ins-1/partilhas/share-1',
            expect.objectContaining({ preserveScroll: true }),
        );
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
});
