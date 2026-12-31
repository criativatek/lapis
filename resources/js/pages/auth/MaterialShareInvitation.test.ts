import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import MaterialShareInvitation from './MaterialShareInvitation.vue';

const { passthrough, form } = vi.hoisted(() => ({
    passthrough: (tag: string) =>
        defineComponent({
            inheritAttrs: false,
            setup:
                (_, { attrs, slots }) =>
                () =>
                    h(tag, attrs, slots.default?.()),
        }),
    form: { post: vi.fn() },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: passthrough('a'),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, processing: false, post: form.post }),
}));

vi.mock('@/components/TextLink.vue', () => ({ default: passthrough('a') }));
vi.mock('@/routes', () => ({
    login: () => '/login',
    register: () => '/register',
}));
vi.mock('@/routes/legal', () => ({ privacy: () => '/privacidade' }));

const open = {
    state: 'open' as const,
    senderName: 'Autora Fictícia',
    expiresOn: '29/10/2026',
    canJoin: true,
    signedIn: false,
    declineUrl: '/partilhas/convite/TOKEN/recusar',
};

afterEach(() => {
    vi.clearAllMocks();
    window.location.hash = '';
});

/**
 * O convite de partilha a quem não tem conta: quem convida, a validade, criar conta no plano Base ou
 * entrar, e recusar (com o pedido para não receber mais). Nunca o título nem a mensagem.
 */
describe('auth/MaterialShareInvitation', () => {
    it('says who invites and until when, and offers to create an account or sign in', () => {
        const wrapper = mount(MaterialShareInvitation, { props: open });

        expect(
            wrapper.get('[data-testid="invitation-sender"]').text(),
        ).toContain(
            'Autora Fictícia partilhou consigo um material pedagógico no Lapispro. O convite é válido até 29/10/2026.',
        );
        expect(wrapper.get('[data-testid="invitation-join"]').text()).toContain(
            'A conta é criada no plano Base, gratuito, sem período experimental.',
        );
        expect(
            wrapper
                .get('[data-testid="invitation-register"]')
                .attributes('href'),
        ).toBe('/register');
        expect(
            wrapper.get('[data-testid="invitation-login"]').attributes('href'),
        ).toBe('/login');
    });

    it('declines with or without the opt-out, through the form of the page', async () => {
        const wrapper = mount(MaterialShareInvitation, { props: open });

        await wrapper.get('[data-testid="invitation-opt-out"]').setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(form.post).toHaveBeenCalledWith(
            '/partilhas/convite/TOKEN/recusar',
            expect.anything(),
        );
        expect(
            wrapper.get('[data-testid="invitation-decline"]').classes(),
        ).toContain('min-h-11');
    });

    it('focuses the decline section when opened from the email link', async () => {
        window.location.hash = '#recusar';
        const wrapper = mount(MaterialShareInvitation, {
            props: open,
            attachTo: document.body,
        });
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(document.activeElement?.textContent?.trim()).toBe(
            'Recusar o convite',
        );
        wrapper.unmount();
    });

    it('signed in with another account: no register, only the explanation and the refusal', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { ...open, signedIn: true },
        });

        expect(
            wrapper.find('[data-testid="invitation-register"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-testid="invitation-other-account"]').text(),
        ).toContain('O material só aparece na conta com esse endereço');
        expect(
            wrapper.find('[data-testid="invitation-decline"]').exists(),
        ).toBe(true);
    });

    it('says the refusal was registered, and the opt-out when asked', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'declined', optedOut: true },
        });

        expect(
            wrapper.get('[data-testid="invitation-declined"]').text(),
        ).toContain('Recusou o convite. Quem o enviou não é informado.');
        expect(
            wrapper.get('[data-testid="invitation-opted-out"]').text(),
        ).toContain('Não voltamos a enviar convites');
    });

    it('a token that no longer serves gets one page for every case', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'invalid' },
        });

        expect(
            wrapper.get('[data-testid="invitation-invalid"]').text(),
        ).toContain('Este convite já não está disponível');
        expect(wrapper.find('form').exists()).toBe(false);
    });
});
