import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    document.body.innerHTML = '';
});

function mountPage(classes: Record<string, unknown>[]) {
    const wrapper = mount(Index, {
        props: {
            classes,
            members: [{ id: 7, name: 'Beatriz Teste', email: 'beatriz@example.test' }],
        } as never,
    });
    wrappers.push(wrapper);

    return wrapper;
}

const baseClass = { ulid: 'class-1', label: '7.º A', subject: 'Matemática', academic_year: '2026/2027' };

describe('classes/reassignment/Index — turmas a reatribuir', () => {
    it('shows who taught the class last, and until when', () => {
        const wrapper = mountPage([{ ...baseClass, previous_teachers: [{ name: 'Rui Teste', until: '2027-01-12' }] }]);

        const lines = wrapper.findAll('[data-testid="previous-teacher"]');

        expect(lines).toHaveLength(1);
        expect(lines[0].text()).toBe('Lecionada por Rui Teste até 12/01/2027');
    });

    it('does not name a teacher who can no longer be identified', () => {
        const wrapper = mountPage([{ ...baseClass, previous_teachers: [{ name: null, until: '2027-01-12' }] }]);

        expect(wrapper.get('[data-testid="previous-teacher"]').text()).toBe(
            'Lecionada por um professor que já não está na organização até 12/01/2027',
        );
    });

    it('says nothing about a previous teacher when there is no history', () => {
        const withEmpty = mountPage([{ ...baseClass, previous_teachers: [] }]);
        const withoutKey = mountPage([baseClass]);

        expect(withEmpty.find('[data-testid="previous-teacher"]').exists()).toBe(false);
        expect(withoutKey.find('[data-testid="previous-teacher"]').exists()).toBe(false);
        expect(withEmpty.text()).toContain('7.º A');
    });

    it('keeps the empty state when no class needs reassignment', () => {
        const wrapper = mountPage([]);

        expect(wrapper.text()).toContain('Sem turmas por reatribuir.');
    });
});
