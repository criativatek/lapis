import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Props } from './Materials.vue';
import Materials from './Materials.vue';

enableAutoUnmount(afterEach);

const inertia = vi.hoisted(() => ({
    post: vi.fn(),
    page: { props: {} as Record<string, unknown> },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { post: inertia.post },
    usePage: () => inertia.page,
}));

const row = {
    ulid: 'S1',
    title: 'Ficha fictícia',
    subject_label: 'Português',
    items_count: 3,
    shared_by_name: 'Autora Fictícia',
    sent_on: '2026-10-15',
    accepted_on: null,
};

function props(overrides: Partial<Props> = {}): Props {
    return {
        tab: 'convites',
        invitations: [],
        received: [],
        sent: [],
        canInitiate: true,
        colleagues: false,
        ...overrides,
    };
}

describe('Materials', () => {
    it('lists the invitations with who shared and leads to the page to answer', () => {
        const wrapper = mount(Materials, {
            props: props({ invitations: [row] }),
        });

        expect(
            wrapper.get('[data-testid="materials-invitations"]').text(),
        ).toContain('De Autora Fictícia');
        expect(
            wrapper
                .get('[data-testid="materials-open-invitation"]')
                .attributes('href'),
        ).toBe('/colaboracao/materiais/S1');
    });

    it('lists what was shared by me with the status, and revokes', async () => {
        const wrapper = mount(Materials, {
            props: props({
                tab: 'por-mim',
                sent: [
                    {
                        ulid: 'S2',
                        title: 'Ficha',
                        status: 'pending',
                        status_label: 'À espera de resposta',
                        recipient: 'colega@example.test',
                        sent_on: '2026-10-15',
                        can_revoke: true,
                        waiting_until: '2026-10-29',
                        revoke_repeat_from: '2026-11-28',
                    },
                ],
            }),
            attachTo: document.body,
        });

        expect(wrapper.get('[data-testid="materials-sent"]').text()).toContain(
            'À espera de resposta até 29/10/2026',
        );
        inertia.post.mockClear();
        await wrapper.get('[data-testid="materials-revoke"]').trigger('click');
        await flushPromises();
        // Retirar pede confirmação, com a consequência e a data.
        expect(inertia.post).not.toHaveBeenCalled();
        expect(
            document.body.querySelector(
                '[data-testid="materials-revoke-confirm-consequences"]',
            )?.textContent,
        ).toContain(
            'A partilha é retirada e o conteúdo apagado.Só poderá voltar a partilhar este elemento com este endereço a partir de 28/11/2026.',
        );
        // O título nomeia a pessoa, como no diálogo do elemento.
        expect(
            document.body.querySelector(
                '[data-testid="materials-revoke-confirm"]',
            )?.textContent,
        ).toContain('Retirar a partilha com colega@example.test?');
        (
            document.body.querySelector(
                '[data-testid="materials-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        expect(inertia.post).toHaveBeenCalledWith(
            '/colaboracao/materiais/S2/retirar',
            {},
            expect.anything(),
        );
    });

    it('with the feature off, shows only what can still be declined or revoked', () => {
        const wrapper = mount(Materials, {
            props: props({
                tab: 'por-mim',
                limited: true,
                canInitiate: false,
            }),
        });

        expect(
            wrapper.get('[data-testid="materials-tabs"]').text(),
        ).not.toContain('Partilhados comigo');
        expect(
            wrapper.find('[data-testid="materials-only-sent"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-testid="collaboration-sections"]').exists(),
        ).toBe(false);
    });

    it('says why sharing is not available, and links to what was sent', () => {
        const wrapper = mount(Materials, {
            props: props({
                tab: 'por-mim',
                canInitiate: false,
                initiateBlocked: 'unverified',
                sent: [
                    {
                        ulid: 'S9',
                        title: 'Ficha',
                        status: 'accepted',
                        status_label: 'Aceite',
                        recipient: 'Colega',
                        sent_on: '2026-10-15',
                        can_revoke: true,
                        can_open: true,
                    },
                    {
                        ulid: 'S8',
                        title: 'Ficha retirada',
                        status: 'ended',
                        status_label: 'Retirada',
                        recipient: null,
                        sent_on: '2026-10-14',
                        can_revoke: false,
                        can_open: false,
                    },
                ],
            }),
        });

        expect(
            wrapper.findAll('[data-testid="materials-open-sent"]'),
        ).toHaveLength(1);
        expect(
            wrapper.get('[data-testid="materials-initiate-blocked"]').text(),
        ).toContain('confirme primeiro o seu endereço de e-mail');
        expect(
            wrapper
                .get('[data-testid="materials-open-sent"]')
                .attributes('href'),
        ).toBe('/colaboracao/materiais/S9');
    });

    it('hides «Partilhados por mim» from who cannot share and never did, and drops the impossible instruction', () => {
        const hidden = mount(Materials, {
            props: props({
                tab: 'comigo',
                canInitiate: false,
                initiateBlocked: 'plan',
                sentTab: false,
            }),
        });
        expect(
            hidden.get('[data-testid="materials-tabs"]').text(),
        ).not.toContain('Partilhados por mim');

        // Com partilhas antigas, a lista fica, com a frase do plano e sem «abra um elemento…».
        const withOld = mount(Materials, {
            props: props({
                tab: 'por-mim',
                canInitiate: false,
                initiateBlocked: 'plan',
                sentTab: true,
                sent: [
                    {
                        ulid: 'S3',
                        title: 'Antiga',
                        status: 'accepted',
                        status_label: 'Aceite',
                        recipient: 'Colega',
                        sent_on: '2026-10-10',
                        can_revoke: true,
                    },
                ],
            }),
        });
        expect(
            withOld.get('[data-testid="materials-initiate-blocked"]').text(),
        ).toContain('plano Pro');
        expect(
            withOld.find('[data-testid="materials-how-to-share"]').exists(),
        ).toBe(false);
        expect(withOld.get('[data-testid="materials-sent"]').text()).toContain(
            'Aceite · enviada a 10/10/2026',
        );
    });

    it('after revoking, the focus goes to the list heading, not to the body', async () => {
        inertia.post.mockReset();
        inertia.post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void; onFinish?: () => void },
            ) => {
                options.onSuccess?.();
                options.onFinish?.();
            },
        );
        const wrapper = mount(Materials, {
            props: props({
                tab: 'por-mim',
                sent: [
                    {
                        ulid: 'S4',
                        title: 'Ficha',
                        status: 'accepted',
                        status_label: 'Aceite',
                        recipient: 'Colega',
                        sent_on: '2026-10-15',
                        can_revoke: true,
                    },
                ],
            }),
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="materials-revoke"]').trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="materials-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 50));
        await flushPromises();

        // Um controlo visível: o separador atual.
        expect(document.activeElement).toBe(
            wrapper.get('a[href="/colaboracao/materiais?separador=por-mim"]')
                .element,
        );
        expect(document.activeElement?.getAttribute('aria-current')).toBe(
            'page',
        );
        inertia.post.mockReset();
    });

    it('a Base account that revokes its last share: the tab goes away and the focus lands on the tab that is now current', async () => {
        const wrapper = mount(Materials, {
            props: props({
                tab: 'por-mim',
                canInitiate: false,
                initiateBlocked: 'plan',
                sentTab: true,
                sent: [
                    {
                        ulid: 'S5',
                        title: 'Antiga',
                        status: 'accepted',
                        status_label: 'Aceite',
                        recipient: 'Colega',
                        sent_on: '2026-10-10',
                        can_revoke: true,
                    },
                ],
            }),
            attachTo: document.body,
        });
        inertia.post.mockReset();
        inertia.post.mockImplementation(
            async (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void; onFinish?: () => void },
            ) => {
                // O servidor responde com o separador escondido e «Partilhados comigo» atual.
                await wrapper.setProps({
                    tab: 'comigo',
                    sentTab: false,
                    sent: [],
                });
                options.onSuccess?.();
                options.onFinish?.();
            },
        );

        await wrapper.get('[data-testid="materials-revoke"]').trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="materials-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 50));
        await flushPromises();

        expect(
            wrapper
                .find('a[href="/colaboracao/materiais?separador=por-mim"]')
                .exists(),
        ).toBe(false);
        expect(document.activeElement).toBe(
            wrapper.get('a[href="/colaboracao/materiais?separador=comigo"]')
                .element,
        );
        inertia.post.mockReset();
    });
});
