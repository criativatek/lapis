import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import OrganizationMembership from './OrganizationMembership.vue';

const mocks = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: mocks.props }),
    useForm: () => ({ processing: false, post: vi.fn() }),
}));

function mountAsMember(impersonating: unknown) {
    mocks.props = {
        impersonating,
        auth: {
            organization: {
                type: 'institutional',
                name: 'Agrupamento Fictício',
                is_owner: false,
            },
        },
    };

    return mount(OrganizationMembership);
}

describe('OrganizationMembership', () => {
    it('a member can leave the organization', () => {
        const wrapper = mountAsMember(null);

        expect(wrapper.text()).toContain('Sair da organização');
        expect(
            wrapper.find('[data-test="leave-organization-disabled"]').exists(),
        ).toBe(false);
    });

    it('in a support session the button is disabled, with the reason', () => {
        const wrapper = mountAsMember({ name: 'Professora Fictícia' });

        expect(
            wrapper
                .get('[data-test="leave-organization-disabled"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(wrapper.text()).toContain(
            'Em acesso técnico só se pode consultar.',
        );
    });
});
