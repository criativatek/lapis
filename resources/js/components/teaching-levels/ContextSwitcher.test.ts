// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ContextSwitcher from './ContextSwitcher.vue';

const router = vi.hoisted(() => ({ visit: vi.fn(), post: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router }));

describe('ContextSwitcher', () => {
    beforeEach(() => {
        router.visit.mockReset();
        router.post.mockReset();
    });

    it('diz qual é o contexto em uso e não recarrega o que já está aberto', async () => {
        const wrapper = mount(ContextSwitcher, { props: { active: 'school' } });
        const current = wrapper.find('[aria-current="true"]');

        expect(wrapper.find('nav').attributes('aria-label')).toBe(
            'Nível de ensino',
        );
        expect(current.text()).toBe('Escola');
        await current.trigger('click');

        expect(router.visit).not.toHaveBeenCalled();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('muda por uma visita do Inertia, que as guardas de trabalho intercetam', async () => {
        await mount(ContextSwitcher, { props: { active: 'school' } })
            .find('[data-test="context-higher"]')
            .trigger('click');
        expect(router.visit).toHaveBeenCalledWith('/superior');

        await mount(ContextSwitcher, { props: { active: 'higher' } })
            .find('[data-test="context-school"]')
            .trigger('click');
        expect(router.post).toHaveBeenCalledWith(
            '/academic-years/contexto/escola',
        );
    });
});
