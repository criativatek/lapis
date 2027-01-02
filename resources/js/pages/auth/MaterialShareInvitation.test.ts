import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import MaterialShareInvitation from './MaterialShareInvitation.vue';

const { passthrough, posted } = vi.hoisted(() => ({
    passthrough: (tag: string) =>
        defineComponent({
            inheritAttrs: false,
            setup:
                (_, { attrs, slots }) =>
                () =>
                    h(tag, attrs, slots.default?.()),
        }),
    posted: [] as Array<{ url: string; optOut: boolean; share?: unknown }>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: passthrough('a'),
    router: { flushAll: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        const state: Record<string, unknown> = reactive({
            ...data,
            processing: false,
            post: (url: string) => {
                posted.push({
                    url,
                    optOut: Boolean(state.opt_out),
                    share: state.share,
                });
            },
        });

        return state;
    },
}));

// O diálogo real é testado onde se usa dentro da aplicação; aqui basta o que mostra e o que emite.
vi.mock('@/components/collaboration/ConsequenceConfirmDialog.vue', () => ({
    default: defineComponent({
        props: ['open', 'consequences'],
        emits: ['confirm', 'cancel'],
        setup:
            (props, { emit }) =>
            () =>
                props.open
                    ? h('div', { 'data-testid': 'confirm-dialog' }, [
                          (props.consequences as string[]).join(' '),
                          h('button', {
                              'data-testid': 'confirm',
                              onClick: () => emit('confirm'),
                          }),
                      ])
                    : null,
    }),
}));
vi.mock('@/components/TextLink.vue', () => ({ default: passthrough('a') }));
vi.mock('@/lib/forgetTeacherWorkOnExit', () => ({
    forgetTeacherWorkOnExit: vi.fn(),
}));
vi.mock('@/routes', () => ({
    login: () => '/login',
    logout: () => '/logout',
    register: () => '/register',
}));
vi.mock('@/routes/legal', () => ({ privacy: () => '/privacidade' }));
vi.mock('@/routes/verification', () => ({
    send: () => '/email/verification-notification',
}));

const open = {
    state: 'open' as const,
    share: '01SHAREULID',
    senderName: 'Autora Fictícia',
    expiresOn: '29/10/2026',
    canJoin: true,
    viewer: 'guest' as const,
};

afterEach(() => {
    vi.clearAllMocks();
    posted.length = 0;
    window.location.hash = '';
    document.body.innerHTML = '';
});

async function settle(): Promise<void> {
    await new Promise((resolve) => setTimeout(resolve, 0));
}

function checked(element: Element): boolean {
    return (element as HTMLInputElement).checked;
}

/**
 * O convite de partilha a quem não tem conta: quem convida, a validade, criar conta no plano Base ou
 * entrar, recusar e opor-se. Nunca o título nem a mensagem; o endereço da página não tem o token.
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

    it('declines without the opt-out by default, through the tokenless address', async () => {
        const wrapper = mount(MaterialShareInvitation, { props: open });

        await wrapper.get('form').trigger('submit');

        // Nada é enviado antes da confirmação, que diz a consequência.
        expect(posted).toEqual([]);
        expect(wrapper.get('[data-testid="confirm-dialog"]').text()).toContain(
            'Deixa de poder ver este material',
        );
        await wrapper.get('[data-testid="confirm"]').trigger('click');

        expect(posted).toEqual([
            {
                url: '/partilhas/convite/recusar',
                optOut: false,
                share: '01SHAREULID',
            },
        ]);
        expect(
            wrapper.get('[data-testid="invitation-decline"]').classes(),
        ).toContain('min-h-11');
    });

    it('focuses the decline section when opened from the «recuse» link', async () => {
        window.location.hash = '#recusar';
        const wrapper = mount(MaterialShareInvitation, {
            props: open,
            attachTo: document.body,
        });
        await settle();

        expect(document.activeElement?.textContent?.trim()).toBe(
            'Recusar o convite',
        );
        expect(
            checked(wrapper.get('[data-testid="invitation-opt-out"]').element),
        ).toBe(false);
        wrapper.unmount();
    });

    it('pre-ticks the opt-out when opened from «não quero receber mais convites»', async () => {
        window.location.hash = '#nao-receber';
        const wrapper = mount(MaterialShareInvitation, {
            props: open,
            attachTo: document.body,
        });
        await settle();

        expect(
            checked(wrapper.get('[data-testid="invitation-opt-out"]').element),
        ).toBe(true);
        expect(document.activeElement?.textContent?.trim()).toBe(
            'Recusar o convite',
        );
        expect(wrapper.get('[data-testid="invitation-decline"]').text()).toBe(
            'Recusar e não receber mais convites',
        );
        await wrapper.get('form').trigger('submit');
        await wrapper.get('[data-testid="confirm"]').trigger('click');
        expect(posted).toEqual([
            {
                url: '/partilhas/convite/recusar',
                optOut: true,
                share: '01SHAREULID',
            },
        ]);
        wrapper.unmount();
    });

    it('signed in with another account: explains, and offers to sign out', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { ...open, viewer: 'other' },
        });

        expect(
            wrapper.find('[data-testid="invitation-register"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-testid="invitation-other-account"]').text(),
        ).toContain('termine esta sessão e abra de novo a ligação do convite');
        expect(
            wrapper.get('[data-testid="invitation-logout"]').attributes('href'),
        ).toBe('/logout');
        expect(
            wrapper.find('[data-testid="invitation-decline"]').exists(),
        ).toBe(true);
    });

    it('signed in with the address still to confirm: offers to resend the confirmation', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { ...open, viewer: 'unverified' },
        });

        expect(
            wrapper.get('[data-testid="invitation-resend"]').attributes('href'),
        ).toBe('/email/verification-notification');
        expect(wrapper.find('[data-testid="invitation-resent"]').exists()).toBe(
            false,
        );
    });

    it('confirms that a new confirmation link was sent', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { ...open, viewer: 'unverified', verificationSent: true },
        });

        expect(wrapper.get('[data-testid="invitation-resent"]').text()).toBe(
            'Enviámos uma nova ligação de confirmação para o endereço desta conta.',
        );
    });

    it('says where to unblock the sender, or to turn invitations back on', () => {
        expect(
            mount(MaterialShareInvitation, {
                props: { ...open, viewer: 'blocked' },
            })
                .get('[data-testid="invitation-blocked"]')
                .text(),
        ).toContain('Colaboração › Colegas › Pessoas bloqueadas');
        expect(
            mount(MaterialShareInvitation, {
                props: { ...open, viewer: 'not-accepting' },
            })
                .get('[data-testid="invitation-not-accepting"]')
                .text(),
        ).toContain('Receber convites de colaboração e partilhas de materiais');
    });

    it('after declining, still lets the person oppose until the end of the validity', async () => {
        window.location.hash = '#nao-receber';
        const wrapper = mount(MaterialShareInvitation, {
            props: {
                state: 'declined',
                share: '01SHAREULID',
                optedOut: false,
                canOptOut: true,
                expiresOn: '29/10/2026',
            },
            attachTo: document.body,
        });
        await settle();

        expect(
            wrapper.get('[data-testid="invitation-declined"]').text(),
        ).toContain(
            'Até 29/10/2026, pode ainda pedir para não voltar a receber convites',
        );
        expect(document.activeElement?.textContent?.trim()).toBe(
            'Não receber mais convites',
        );
        await wrapper
            .get('[data-testid="invitation-opt-out-only"]')
            .trigger('click');
        expect(posted).toEqual([
            {
                url: '/partilhas/convite/recusar',
                optOut: true,
                share: '01SHAREULID',
            },
        ]);
        wrapper.unmount();
    });

    it('says the refusal and the opt-out were registered', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'declined', optedOut: true, canOptOut: false },
        });

        expect(
            wrapper.get('[data-testid="invitation-declined"]').text(),
        ).toContain('Recusou o convite. Quem o enviou não é informado.');
        expect(
            wrapper.get('[data-testid="invitation-opted-out"]').text(),
        ).toContain('Não voltamos a enviar convites');
        expect(
            wrapper.find('[data-testid="invitation-opt-out-only"]').exists(),
        ).toBe(false);
    });

    it('without the invitation in the session, asks to open the email link again, never says it was declined', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'reopen' },
        });

        const text = wrapper.get('[data-testid="invitation-reopen"]').text();
        expect(text).toContain(
            'Abra de novo a ligação do convite que recebeu por e-mail.',
        );
        expect(text).not.toContain('recusado');
        expect(wrapper.find('form').exists()).toBe(false);
    });

    it('after «Recusar» without the invitation in the session, says nothing was declined', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'reopen', nothingDeclined: true },
        });

        expect(
            wrapper.get('[data-testid="invitation-nothing-declined"]').text(),
        ).toBe('Nada foi recusado.');
    });

    it('a token that no longer serves gets one page for every case, accepted included', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'invalid' },
        });

        const text = wrapper.get('[data-testid="invitation-invalid"]').text();
        expect(text).toContain('Este convite já não está disponível');
        expect(text).toContain(
            'ou já foi aceite: nesse caso, entre para o ver em «Partilhados comigo».',
        );
        expect(wrapper.find('form').exists()).toBe(false);
    });

    it('when the invitation no longer serves, says where to oppose further invitations', () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: {
                state: 'invalid',
                privacyEmail: 'privacidade@example.test',
                notRecorded: true,
            },
        });

        expect(
            wrapper.get('[data-testid="invitation-not-recorded"]').text(),
        ).toContain('não ficou registado');
        expect(
            wrapper.get('[data-testid="invitation-contact"]').text(),
        ).toContain('escreva para privacidade@example.test');
    });

    it('with a token that can still oppose, offers the opt-out on the page', async () => {
        const wrapper = mount(MaterialShareInvitation, {
            props: { state: 'invalid', share: '01SHAREULID', canOptOut: true },
        });

        await wrapper
            .get('[data-testid="invitation-opt-out-only"]')
            .trigger('click');

        expect(posted).toEqual([
            {
                url: '/partilhas/convite/recusar',
                optOut: true,
                share: '01SHAREULID',
            },
        ]);
    });
});
