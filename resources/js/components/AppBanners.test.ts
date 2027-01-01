import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import {
    remainingStorageKeys,
    seedTeacherStorage,
} from '@/testing/teacherStorage';
import AppBanners from './AppBanners.vue';

const mocks = vi.hoisted(() => ({
    post: vi.fn(),
    started: [] as Array<(event: unknown) => void>,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: mocks.post,
        on: (event: string, listener: (event: unknown) => void) => {
            if (event === 'start') {
                mocks.started.push(listener);
            }

            return () => undefined;
        },
    },
    usePage: () => ({ props: { impersonating: { name: 'Maria' } } }),
}));

vi.mock('@/components/ClosureBanners.vue', () => ({
    default: defineComponent({ setup: () => () => h('span') }),
}));
vi.mock('@/components/PrivacyNotice.vue', () => ({
    default: defineComponent({
        setup: () => () => h('span', { 'data-test': 'privacy-notice-mock' }),
    }),
}));
vi.mock('@/components/SupportReplyBanner.vue', () => ({
    default: defineComponent({ setup: () => () => h('span') }),
}));

describe('AppBanners — fim do acesso técnico', () => {
    afterEach(() => window.sessionStorage.clear());

    it('apaga os rascunhos dos comentários antes de terminar a personificação', async () => {
        const key = 'lapis:comment-draft:/instruments/i/students/e/comment';
        window.sessionStorage.setItem(
            key,
            '{"owner":"1:A","text":"x","savedAt":""}',
        );

        const wrapper = mount(AppBanners);

        await wrapper.find('button').trigger('click');
        expect(window.sessionStorage.getItem(key)).not.toBeNull();

        mocks.started.forEach((listener) =>
            listener({
                detail: {
                    visit: {
                        url: new URL(
                            '/impersonate/stop',
                            window.location.origin,
                        ),
                    },
                },
            }),
        );

        expect(window.sessionStorage.getItem(key)).toBeNull();
        expect(mocks.post).toHaveBeenCalledWith('/impersonate/stop');
    });

    it('apaga tudo o que o professor deixou no separador, só quando a visita arranca', async () => {
        mocks.started.length = 0;
        seedTeacherStorage();

        await mount(AppBanners).find('button').trigger('click');
        expect(remainingStorageKeys()).toContain('lapis.lessons.search.last');

        mocks.started.forEach((listener) =>
            listener({
                detail: {
                    visit: {
                        url: new URL(
                            '/impersonate/stop',
                            window.location.origin,
                        ),
                    },
                },
            }),
        );

        expect(remainingStorageKeys()).toEqual(['outra-coisa']);
    });
});

describe('AppBanners — condições de utilização por aceitar', () => {
    it('mostra só a faixa da aceitação pendente, com «Rever e aceitar» num separador novo', async () => {
        vi.resetModules();
        vi.doMock('@inertiajs/vue3', () => ({
            router: { post: vi.fn(), on: () => () => undefined },
            usePage: () => ({
                props: {
                    impersonating: null,
                    legalAcceptancePending: true,
                },
            }),
        }));
        const { default: Banners } = await import('./AppBanners.vue');
        const wrapper = mount(Banners);

        const banner = wrapper.get('[data-test="legal-acceptance-banner"]');
        expect(banner.text()).toContain(
            'consultar, exportar, apagar e as opções de privacidade continuam disponíveis',
        );
        expect(banner.get('a').attributes('target')).toBe('_blank');
        // A faixa da privacidade não se monta enquanto houver aceitação pendente.
        expect(wrapper.find('[data-test="privacy-notice-mock"]').exists()).toBe(
            false,
        );
        vi.doUnmock('@inertiajs/vue3');
    });
});
