import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import Profile from './Profile.vue';

const state = vi.hoisted(() => ({
    props: {} as Record<string, unknown>,
    passkeySuccess: null as null | (() => void),
    formErrors: {} as Record<string, string>,
    verify: vi.fn(),
}));

vi.mock('@laravel/passkeys/vue', () => ({
    usePasskeyVerify: (options: { onSuccess?: () => void }) => {
        state.passkeySuccess = options.onSuccess ?? null;

        return {
            verify: state.verify,
            isLoading: ref(false),
            error: ref(null),
            isSupported: ref(true),
        };
    },
}));

vi.mock(
    '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController',
    () => ({
        index: () => ({ url: '/passkeys/confirm/options', method: 'get' }),
        store: () => ({ url: '/passkeys/confirm', method: 'post' }),
    }),
);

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
                    slots.default?.({
                        errors: state.formErrors,
                        processing: false,
                    }),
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
            closure: null,
            errors: {},
        };
        state.verify.mockReset();
        state.formErrors = {};
        state.passkeySuccess = null;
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
        expect(
            page.get('[data-test="profile-support-verification"]').text(),
        ).toBe('Endereço verificado');
        expect(
            page.find('[data-test="profile-support-closure"]').exists(),
        ).toBe(false);
        expect(page.text()).toContain('Nome e endereço de email');
        expect(page.text()).not.toContain('Alterar o seu nome');
        expect(page.find('[data-test="profile-form"]').exists()).toBe(false);
        expect(page.find('[data-test="closure"]').exists()).toBe(false);
    });

    it('em acesso técnico mostra um encerramento pendente, só de leitura', () => {
        state.props.impersonating = { name: 'Professora Fictícia' };
        state.props.closure = {
            requested_at: '2026-12-01T10:00:00Z',
            scheduled_deletion_at: '2027-01-30T10:00:00Z',
            days_remaining: 30,
            recoverable: true,
        };
        const page = mountProfile();

        expect(page.get('[data-test="profile-support-closure"]').text()).toBe(
            'Pedido em 01/12/2026; prazo até 30/01/2027.',
        );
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

    it('com chave de acesso, confirma no próprio perfil e mantém o email escrito', async () => {
        state.props.hasPasskeys = true;
        const page = mountProfile();

        await page.get('#email').setValue('outro@example.test');
        await page.get('[data-test="email-change-passkey"]').trigger('click');
        expect(state.verify).toHaveBeenCalledTimes(1);

        state.passkeySuccess?.();
        await page.vm.$nextTick();

        expect((page.get('#email').element as HTMLInputElement).value).toBe(
            'outro@example.test',
        );
        expect(page.find('[data-test="email-change-password"]').exists()).toBe(
            false,
        );
        expect(page.get('[data-test="email-change-confirmed"]').text()).toBe(
            'Identidade confirmada. Pode guardar o novo email.',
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

    it('ao escrever outro email, diz que a ligação vai para o novo endereço', async () => {
        const page = mountProfile();
        const hint = '[data-test="email-change-verification-hint"]';

        expect(page.find(hint).exists()).toBe(false);
        await page.get('#email').setValue('outro@example.test');
        expect(page.get(hint).text()).toContain(
            'Vamos enviar uma ligação para o novo endereço.',
        );
    });

    it('o erro da palavra-passe não convive com a identidade confirmada, e voltar ao email original tira o campo', async () => {
        state.props.hasPasskeys = true;
        state.props.errors = {
            current_password: 'A palavra-passe está incorreta.',
        };
        state.formErrors = {
            current_password: 'A palavra-passe está incorreta.',
        };
        const page = mountProfile();

        await page.get('#email').setValue('outro@example.test');
        expect(page.text()).toContain('A palavra-passe está incorreta.');

        state.passkeySuccess?.();
        await page.vm.$nextTick();
        expect(page.text()).not.toContain('A palavra-passe está incorreta.');
        expect(page.find('[data-test="email-change-confirmed"]').exists()).toBe(
            true,
        );

        await page.get('#email').setValue('professora@example.test');
        expect(page.find('[data-test="email-change-password"]').exists()).toBe(
            false,
        );
        expect(page.text()).not.toContain('A palavra-passe está incorreta.');
    });

    it('em acesso técnico, exportar os dados aparece desativado com a frase', () => {
        state.props.impersonating = { name: 'Professora Fictícia' };
        const page = mountProfile();

        const card = page.get('[data-test="data-export-disabled"]');
        expect(card.attributes('aria-disabled')).toBe('true');
        expect(page.text()).toContain(
            'Em acesso técnico só se pode consultar.',
        );
    });
});
