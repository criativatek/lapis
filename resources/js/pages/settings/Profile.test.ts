import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Profile from './Profile.vue';

const state = vi.hoisted(() => ({
    props: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: [String, Object], default: '' } },
        setup:
            (_props, { slots }) =>
            () =>
                h('a', {}, slots.default?.()),
    }),
    Form: defineComponent({
        setup:
            (_props, { slots }) =>
            () =>
                h(
                    'form',
                    { 'data-test': 'profile-form' },
                    slots.default?.({ errors: {}, processing: false }),
                ),
    }),
    usePage: () => ({ url: '/settings/profile', props: state.props }),
}));

vi.mock('@/routes/profile', () => ({
    edit: () => ({ url: '/settings/profile', method: 'get' }),
}));

vi.mock('@/routes/verification', () => ({
    send: () => ({ url: '/email/verification-notification', method: 'post' }),
}));

vi.mock('@/actions/App/Http/Controllers/Settings/ProfileController', () => ({
    default: {
        update: {
            form: () => ({ action: '/settings/profile', method: 'post' }),
        },
    },
}));

function mountProfile() {
    return mount(Profile, {
        global: {
            stubs: {
                AccountClosure: { template: '<div data-test="closure" />' },
                OrganizationMembership: true,
                UsageMetricsPreference: true,
            },
        },
    });
}

describe('Configurações › Perfil', () => {
    beforeEach(() => {
        state.props = {
            auth: {
                user: {
                    name: 'Professora Fictícia',
                    email: 'professora@example.test',
                    email_verified_at: '2026-12-01T00:00:00Z',
                },
            },
            modules: [],
            mustVerifyEmail: true,
            impersonating: null,
        };
    });

    it('fora do acesso técnico mostra o formulário e o encerramento', () => {
        const page = mountProfile();

        expect(page.find('[data-test="profile-form"]').exists()).toBe(true);
        expect(page.find('[data-test="closure"]').exists()).toBe(true);
        expect(
            page.find('[data-test="profile-support-session"]').exists(),
        ).toBe(false);
    });

    it('em acesso técnico só mostra os dados, com a frase que diz porquê', () => {
        state.props.impersonating = { name: 'Professora Fictícia' };
        const page = mountProfile();

        const notice = page.get('[data-test="profile-support-session"]');
        expect(notice.text()).toContain(
            'Em acesso técnico só se pode consultar',
        );
        expect(notice.text()).toContain('professora@example.test');
        expect(page.find('[data-test="profile-form"]').exists()).toBe(false);
        expect(page.find('[data-test="closure"]').exists()).toBe(false);
    });
});
