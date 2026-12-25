import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import EducationLevels from './EducationLevels.vue';

const state = vi.hoisted(() => ({ active: false, post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { post: state.post },
    usePage: () => ({
        url: '/settings/education-levels',
        props: {
            higherEducation: { active: state.active, href: '/superior' },
        },
    }),
}));

describe('Configurações › Níveis de ensino', () => {
    beforeEach(() => state.post.mockClear());

    it('na escola, leva ao Ensino Superior', () => {
        state.active = false;
        const page = mount(EducationLevels);

        expect(page.get('[data-test="go-higher"]').attributes('href')).toBe(
            '/superior',
        );
        expect(page.find('[data-test="go-school"]').exists()).toBe(false);
    });

    it('no superior, sai pela mesma porta do menu da conta', async () => {
        state.active = true;
        const page = mount(EducationLevels);

        await page.get('[data-test="go-school"]').trigger('click');

        expect(state.post).toHaveBeenCalledWith(
            '/academic-years/contexto/escola',
        );
        expect(page.find('[data-test="go-higher"]').exists()).toBe(false);
    });
});
