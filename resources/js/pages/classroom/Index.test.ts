import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { storageKey } from '@/classroom/preferences';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
}));

const context = {
    lesson_ulid: '01JTEST',
    class_label: '7.º B',
    subject: 'Português',
    lesson_number: 42,
    date_label: 'hoje',
    ends_at: null,
    summary: 'Leitura orientada.',
    homework: null,
    lesson_url: '/lessons/01JTEST',
};

beforeEach(() => localStorage.clear());
afterEach(() => {
    document.body.innerHTML = '';
});

describe('classroom/Index', () => {
    it('shows the lesson context and the summary only with a context', async () => {
        const withContext = mount(Index, {
            props: { context, storage_scope: 'scope' },
            attachTo: document.body,
        });

        await nextTick();
        expect(withContext.find('[data-test="classroom-context"]').text()).toBe(
            '7.º B · Português · Aula n.º 42 · hoje',
        );
        expect(
            withContext
                .find('[data-test="classroom-project-summary"]')
                .exists(),
        ).toBe(true);
        withContext.unmount();

        const without = mount(Index, {
            props: { context: null, storage_scope: 'scope' },
            attachTo: document.body,
        });

        await nextTick();
        expect(without.find('[data-test="classroom-context"]').exists()).toBe(
            false,
        );
        expect(
            without.find('[data-test="classroom-project-summary"]').exists(),
        ).toBe(false);
        without.unmount();
    });

    it('starts a timer from the hub and persists it in the scoped key', async () => {
        const wrapper = mount(Index, {
            props: { context: null, storage_scope: 'scope-x' },
            attachTo: document.body,
        });

        await nextTick();
        await wrapper.find('[data-test="classroom-quick-5"]').trigger('click');
        await nextTick();

        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        expect(localStorage.getItem(storageKey('scope-x'))).toContain('"run"');
        wrapper.unmount();
    });
});
