import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AppBanners from './AppBanners.vue';

const mocks = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { post: mocks.post, on: () => () => undefined },
    usePage: () => ({ props: { impersonating: { name: 'Maria' } } }),
}));

vi.mock('@/components/ClosureBanners.vue', () => ({ default: defineComponent({ setup: () => () => h('span') }) }));
vi.mock('@/components/PrivacyNotice.vue', () => ({ default: defineComponent({ setup: () => () => h('span') }) }));
vi.mock('@/components/SupportReplyBanner.vue', () => ({ default: defineComponent({ setup: () => () => h('span') }) }));

describe('AppBanners — fim do acesso técnico', () => {
    afterEach(() => window.sessionStorage.clear());

    it('apaga os rascunhos dos comentários antes de terminar a personificação', async () => {
        const key = 'lapis:comment-draft:/instruments/i/students/e/comment';
        window.sessionStorage.setItem(key, '{"owner":"1:A","text":"x","savedAt":""}');

        const wrapper = mount(AppBanners);

        await wrapper.find('button').trigger('click');

        expect(window.sessionStorage.getItem(key)).toBeNull();
        expect(mocks.post).toHaveBeenCalledWith('/impersonate/stop');
    });
});
