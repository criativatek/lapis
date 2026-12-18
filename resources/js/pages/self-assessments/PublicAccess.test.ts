import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import PublicAccess from './PublicAccess.vue';

const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    useForm: <T extends object>(data: T) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: (url: string, options: object) => post(url, (form as unknown as { code: string }).code, options) });

        return form;
    },
}));

vi.mock('@/layouts/auth/AuthSimpleLayout.vue', () => ({ default: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }) }));

describe('self-assessments/PublicAccess', () => {
    afterEach(() => {
        post.mockClear();
        window.location.hash = '';
        delete window.__selfAssessmentCode;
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
        // Replacing the history entry: «Atrás» must not find the address with the code.
        expect(post).toHaveBeenCalledWith('/auto', 'ABCD2345', { replace: true });
        wrapper.unmount();
    });

    it('sends the code the head script already took off the address bar, and does not keep it', () => {
        window.__selfAssessmentCode = 'WXYZ9876';

        const wrapper = mount(PublicAccess);

        expect(post).toHaveBeenCalledWith('/auto', 'WXYZ9876', { replace: true });
        expect(window.__selfAssessmentCode).toBeUndefined();
        wrapper.unmount();
    });

    it('keeps the history entry when the code is typed', async () => {
        const wrapper = mount(PublicAccess);

        await wrapper.get('input').setValue('ABCD-2345');
        await wrapper.get('form').trigger('submit');

        expect(post).toHaveBeenCalledWith('/auto', 'ABCD-2345', { replace: false });
        wrapper.unmount();
    });
});
