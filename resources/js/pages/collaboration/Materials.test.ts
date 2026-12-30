import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { Props } from './Materials.vue';
import Materials from './Materials.vue';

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
                    },
                ],
            }),
        });

        expect(wrapper.get('[data-testid="materials-sent"]').text()).toContain(
            'À espera de resposta',
        );
        await wrapper.get('[data-testid="materials-revoke"]').trigger('click');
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
        ).toContain('confirme primeiro o seu endereço de email');
        expect(
            wrapper
                .get('[data-testid="materials-open-sent"]')
                .attributes('href'),
        ).toBe('/colaboracao/materiais/S9');
    });
});
