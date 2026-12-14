import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import DuplicateStudentsLink from './DuplicateStudentsLink.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
}));

describe('DuplicateStudentsLink', () => {
    it('does not exist for who cannot merge', () => {
        const wrapper = mount(DuplicateStudentsLink, {
            props: {
                canMerge: false,
                duplicates: { count: 3, truncated: false },
            },
        });

        expect(wrapper.find('[data-testid="duplicates-link"]').exists()).toBe(
            false,
        );
    });

    it('is discreet until the deferred count arrives', () => {
        const wrapper = mount(DuplicateStudentsLink, {
            props: { canMerge: true },
        });

        expect(wrapper.get('a').text()).toBe('Possíveis alunos duplicados');
        expect(wrapper.get('a').attributes('href')).toBe('/alunos-duplicados');
    });

    it('says how many pairs there are, and that there may be more', () => {
        expect(
            mount(DuplicateStudentsLink, {
                props: {
                    canMerge: true,
                    duplicates: { count: 0, truncated: false },
                },
            }).text(),
        ).not.toContain('(');
        expect(
            mount(DuplicateStudentsLink, {
                props: {
                    canMerge: true,
                    duplicates: { count: 2, truncated: false },
                },
            }).text(),
        ).toContain('(2)');
        expect(
            mount(DuplicateStudentsLink, {
                props: {
                    canMerge: true,
                    duplicates: { count: 100, truncated: true },
                },
            }).text(),
        ).toContain('(100+)');
    });
});
