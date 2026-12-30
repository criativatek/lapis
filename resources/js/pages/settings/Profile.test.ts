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
            emailChangeNeedsPassword: true,
            hasPasskeys: false,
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

    it('só pede a palavra-passe atual quando o email escrito é outro', async () => {
        const page = mountProfile();
        const password = '[data-test="email-change-password"]';

        expect(page.find(password).exists()).toBe(false);

        await page.get('#email').setValue('outro@example.test');
        expect(page.find(password).exists()).toBe(true);
        expect(page.find('[data-test="email-change-passkey"]').exists()).toBe(
            false,
        );

        await page.get('#email').setValue('professora@example.test');
        expect(page.find(password).exists()).toBe(false);
    });

    it('com chave de acesso, oferece confirmar com ela', async () => {
        state.props.hasPasskeys = true;
        const page = mountProfile();

        await page.get('#email').setValue('outro@example.test');

        expect(page.find('[data-test="email-change-passkey"]').exists()).toBe(
            true,
        );
    });

    it('com uma confirmação recente, não volta a pedir a palavra-passe', async () => {
        state.props.emailChangeNeedsPassword = false;
        const page = mountProfile();

        await page.get('#email').setValue('outro@example.test');

        expect(page.find('[data-test="email-change-password"]').exists()).toBe(
            false,
        );
    });
});
