import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { Props } from './Material.vue';
import Material from './Material.vue';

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
    it('answers a share waiting for a reply, with the option to block', async () => {
        const wrapper = mount(Material, { props: props() });

        await wrapper.get('[data-testid="material-block"]').setValue(true);
        await wrapper.get('[data-testid="material-decline"]').trigger('click');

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
});
