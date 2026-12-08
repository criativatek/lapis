import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

const mocks = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: { delete: vi.fn() },
    useForm: () => ({ post: mocks.post }),
}));

const stubs = {
    Dialog: defineComponent({
        props: { open: Boolean },
        setup:
            (props, { slots }) =>
            () =>
                props.open ? h('div', slots.default?.()) : null,
    }),
    DialogContent: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    DialogHeader: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    DialogTitle: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('h2', slots.default?.()),
    }),
    DialogDescription: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('p', slots.default?.()),
    }),
    DialogFooter: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
};

const profile = {
    ulid: 'p1',
    name: 'Português 7.º',
    subject: 'Português',
    academic_year: '2026/2027',
    grade_levels: ['7.º'],
    grade_levels_label: '7.º',
    is_active: true,
    status_label: 'Disponível',
    current_version_number: 1,
    has_draft: true,
};

function mountIndex(canManage: boolean) {
    return mount(Index, {
        props: { profiles: [profile], canManage },
        global: { stubs },
    });
}

describe('Perfis de avaliação — lista', () => {
    it('shows the state and the versions link in the row, without a table to scroll', () => {
        const wrapper = mountIndex(true);

        expect(wrapper.find('table').exists()).toBe(false);
        expect(wrapper.get('[data-test="profile-status"]').text()).toContain(
            'Disponível · versão 1',
        );
        expect(wrapper.get('[data-test="profile-draft"]').text()).toContain(
            'Nova versão em preparação',
        );
        expect(
            wrapper.get('[data-test="versions-link"]').attributes('href'),
        ).toBe('/assessment-profiles/p1/versions');
    });

    it('asks before making the draft available and says no class changes', async () => {
        mocks.post.mockClear();
        const wrapper = mountIndex(true);

        expect(wrapper.get('[data-test="make-available"]').text()).toContain(
            'Tornar disponível',
        );
        await wrapper.get('[data-test="make-available"]').trigger('click');
        expect(wrapper.text()).toContain('Nenhuma turma é alterada');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper
            .get('[data-test="confirm-make-available"]')
            .trigger('click');
        expect(mocks.post).toHaveBeenCalledWith(
            '/assessment-profiles/p1/activate',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('says «Ver» instead of «Editar» for someone who only consults', () => {
        const wrapper = mountIndex(false);

        expect(wrapper.get('[data-test="open-profile"]').text()).toBe('Ver');
        expect(wrapper.find('[data-test="make-available"]').exists()).toBe(
            false,
        );
    });
});
