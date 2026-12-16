import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import PublicAccess from './PublicAccess.vue';

const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    useForm: <T extends object>(data: T) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: (url: string) => post(url, (form as unknown as { code: string }).code) });

        return form;
    },
}));

vi.mock('@/layouts/auth/AuthSimpleLayout.vue', () => ({ default: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }) }));

describe('self-assessments/PublicAccess', () => {
    afterEach(() => {
        post.mockClear();
        window.location.hash = '';
    });

    it('waits for a code when the address carries none', () => {
        const wrapper = mount(PublicAccess);

        expect(post).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('takes the code of the QR off the address bar and sends it', () => {
        window.history.replaceState(null, '', '/auto#ABCD2345');

        const wrapper = mount(PublicAccess);

        expect(window.location.hash).toBe('');
        expect(post).toHaveBeenCalledWith('/auto', 'ABCD2345');
        wrapper.unmount();
    });
});
