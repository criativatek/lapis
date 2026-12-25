import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import DomainAssignmentCallout from './DomainAssignmentCallout.vue';

vi.mock('@inertiajs/vue3', () => ({ useForm: () => ({ assignments: [], errors: {}, processing: false, post: vi.fn() }) }));

const assignment = {
    needed: true,
    can_assign: true,
    items_without_domain: 1,
    groups: [],
    domains: [{ id: 1, name: 'Leitura' }],
};

describe('DomainAssignmentCallout', () => {
    it('R7: numa correção fechada explica porquê e não oferece «Associar domínios»', () => {
        const wrapper = mount(DomainAssignmentCallout, {
            props: { postUrl: '/x', canEdit: true, assignment: { ...assignment, locked_reason: 'A correção está concluída: use «Reabrir correção».' } },
        });

        expect(wrapper.text()).toContain('Reabrir correção');
        expect(wrapper.find('[data-testid="domain-assignment-open"]').exists()).toBe(false);
    });

    it('sem fecho, continua a oferecer o passo', () => {
        const wrapper = mount(DomainAssignmentCallout, { props: { postUrl: '/x', canEdit: true, assignment: { ...assignment, locked_reason: null } } });

        expect(wrapper.find('[data-testid="domain-assignment-open"]').exists()).toBe(true);
    });
});
