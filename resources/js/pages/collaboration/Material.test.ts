import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Props } from './Material.vue';
import Material from './Material.vue';

enableAutoUnmount(afterEach);

const inertia = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { post: inertia.post },
    useForm: () => ({
        note: '',
        errors: {},
        processing: false,
        post: vi.fn(),
        reset: vi.fn(),
    }),
}));

const content = {
    title: 'Ficha fictícia',
    subject_label: 'Português',
    total_points: 20,
    allow_bonus: false,
    items: [
        {
            code: 'Q1',
            label: 'Leitura',
            points_possible: 20,
            is_bonus: false,
            criterion_note: null,
            domains: [{ name: 'Leitura', allocation_percent: 100 }],
        },
    ],
};

function props(
    overrides: Partial<Props['share']> = {},
    classes: Props['classes'] = [],
): Props {
    return {
        share: {
            ulid: 'S1',
            role: 'recipient',
            state: 'pending',
            status_label: null,
            shared_by_name: 'Autora Fictícia',
            recipient: null,
            sent_on: '2026-10-15',
            expires_on: '2026-10-29',
            message: 'Olá',
            content,
            can_accept: true,
            ...overrides,
        },
        classes,
    };
}

describe('Material', () => {
    it('answers a share waiting for a reply, with the option to block, after a confirmation that says what it costs', async () => {
        inertia.post.mockClear();
        const wrapper = mount(Material, {
            props: props({ decline_repeat_from: '2026-11-28' }),
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="material-block"]').setValue(true);
        await wrapper.get('[data-testid="material-decline"]').trigger('click');
        await flushPromises();

        // Nada sai antes de confirmar.
        expect(inertia.post).not.toHaveBeenCalled();
        const consequences = document.body.querySelector(
            '[data-testid="material-decline-confirm-consequences"]',
        );
        expect(consequences?.textContent).toContain(
            'só poderá voltar a enviar-lhe este elemento a partir de 28/11/2026',
        );
        expect(consequences?.textContent).toContain('Pessoas bloqueadas');

        (
            document.body.querySelector(
                '[data-testid="material-decline-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();

        expect(inertia.post).toHaveBeenCalledWith(
            '/colaboracao/materiais/S1/resposta',
            { decision: 'decline', block: true },
            expect.anything(),
        );
    });

    it('offers no «Aceitar» when the share can only be declined', () => {
        const wrapper = mount(Material, {
            props: props({ can_accept: false }),
        });

        expect(wrapper.find('[data-testid="material-accept"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-testid="material-decline"]').exists()).toBe(
            true,
        );
    });

    it('after accepting on the same page, copies to the first class that now arrives', async () => {
        const wrapper = mount(Material, { props: props() });

        await wrapper.setProps(
            props({ state: 'accepted', expires_on: null }, [
                { ulid: 'C1', label: '7.º B' },
            ]),
        );

        expect(
            wrapper
                .get('[data-testid="material-copy-link"]')
                .attributes('href'),
        ).toBe('/classes/C1/instruments/create?partilha=S1');
    });

    it('cancels a decline without sending anything', async () => {
        inertia.post.mockClear();
        const wrapper = mount(Material, {
            props: props(),
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="material-decline"]').trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="material-decline-confirm-cancel"]',
            ) as HTMLButtonElement
        ).click();
        await flushPromises();

        expect(inertia.post).not.toHaveBeenCalled();
        expect(
            document.body.querySelector(
                '[data-testid="material-decline-confirm"]',
            ),
        ).toBeNull();
    });

    it('offers «Recusar e bloquear» next to the report, with the block already chosen', async () => {
        inertia.post.mockClear();
        const wrapper = mount(Material, {
            props: props(),
            attachTo: document.body,
        });

        await wrapper
            .get('[data-testid="material-decline-block"]')
            .trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="material-decline-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();

        expect(inertia.post).toHaveBeenCalledWith(
            '/colaboracao/materiais/S1/resposta',
            { decision: 'decline', block: true },
            expect.anything(),
        );
    });

    it('confirms a retraction with the date from which the same address can be used again', async () => {
        inertia.post.mockClear();
        const wrapper = mount(Material, {
            props: props({
                role: 'sender',
                state: 'pending',
                status_label: 'À espera de resposta',
                shared_by_name: null,
                recipient: 'colega@example.test',
                waiting_until: '2026-10-29',
                revoke_repeat_from: '2026-11-28',
            }),
            attachTo: document.body,
        });

        expect(wrapper.text()).toContain('À espera de resposta até 29/10/2026');

        await wrapper.get('[data-testid="material-revoke"]').trigger('click');
        await flushPromises();
        expect(inertia.post).not.toHaveBeenCalled();
        expect(
            document.body.querySelector(
                '[data-testid="material-revoke-confirm-consequences"]',
            )?.textContent,
        ).toContain(
            'Só poderá voltar a partilhar este elemento com este endereço a partir de 28/11/2026.',
        );

        (
            document.body.querySelector(
                '[data-testid="material-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        expect(inertia.post).toHaveBeenCalledWith(
            '/colaboracao/materiais/S1/retirar',
            { to_list: true },
            expect.anything(),
        );
    });

    it('cancelling «Recusar e bloquear» leaves the block box as it was', async () => {
        inertia.post.mockClear();
        const wrapper = mount(Material, {
            props: props(),
            attachTo: document.body,
        });

        await wrapper
            .get('[data-testid="material-decline-block"]')
            .trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="material-decline-confirm-cancel"]',
            ) as HTMLButtonElement
        ).click();
        await flushPromises();

        expect(
            (
                wrapper.get('[data-testid="material-block"]')
                    .element as HTMLInputElement
            ).checked,
        ).toBe(false);

        // E «Recusar» a seguir recusa sem bloquear.
        await wrapper.get('[data-testid="material-decline"]').trigger('click');
        await flushPromises();
        expect(
            document.body.querySelector(
                '[data-testid="material-decline-confirm-consequences"]',
            )?.textContent,
        ).not.toContain('Pessoas bloqueadas');
        (
            document.body.querySelector(
                '[data-testid="material-decline-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        expect(inertia.post).toHaveBeenCalledWith(
            '/colaboracao/materiais/S1/resposta',
            { decision: 'decline', block: false },
            expect.anything(),
        );
    });
});

describe('Material, conta nova sem turmas', () => {
    it('says the accepted share is kept in «Partilhados comigo» and links to creating the first class', () => {
        const wrapper = mount(Material, {
            props: props({ state: 'accepted', expires_on: null }, []),
        });

        const empty = wrapper.get('[data-testid="material-no-classes"]');
        expect(empty.text()).toContain(
            'A partilha fica guardada em «Partilhados comigo»: quando tiver uma turma, copie-a daí.',
        );
        expect(
            wrapper
                .get('[data-testid="material-create-class"]')
                .attributes('href'),
        ).toBe('/classes/create');
        expect(
            wrapper.find('[data-testid="material-copy-link"]').exists(),
        ).toBe(false);
    });
});
