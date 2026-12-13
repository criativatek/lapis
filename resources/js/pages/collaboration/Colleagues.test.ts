import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Colleagues from './Colleagues.vue';
import type { Props } from './Colleagues.vue';

/**
 * «Colegas»: convites recebidos (aceitar, recusar, bloquear), convidar só com o plano que o
 * permite, o código mostrado uma vez, a preferência institucional e as preferências.
 */
const mocks = vi.hoisted(() => ({
    forms: [] as Record<string, unknown>[],
    router: { post: vi.fn(), visit: vi.fn() },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: mocks.router,
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            reset: vi.fn(),
        });
        mocks.forms.push(form);

        return form;
    },
}));

const NOTICE =
    'Comunique apenas os dados necessários, a profissionais autorizados a intervir no percurso do aluno, e de acordo com as regras e instruções da sua escola.';

function props(overrides: Partial<Props> = {}): Props {
    return {
        dataNotice: NOTICE,
        canInvite: true,
        canAccept: true,
        verified: true,
        institution: null,
        received: [
            {
                ulid: 'inv-1',
                inviter: 'Colega Fictícia',
                introduction: 'Sou a professora de EE.',
                expires_on: '2026-10-29',
            },
        ],
        sent: [
            {
                ulid: 'inv-2',
                channel: 'email',
                label: 'outra@example.test',
                status_label: 'Sem resposta',
                expires_on: '2026-10-29',
                can_revoke: true,
            },
        ],
        relationships: [
            {
                ulid: 'rel-1',
                name: 'Professora Base Fictícia',
                since: '2026-10-01',
                closed_account: false,
                shared_institutions: [],
            },
        ],
        blocks: [],
        settings: { email_notices: true, accepts_invitations: true },
        limits: {
            invitation_days: 14,
            invitations_per_day: 10,
            pending_invitations: 20,
            repeat_after_days: 30,
            introduction_max: 140,
        },
        createdCode: null,
        ...overrides,
    };
}

describe('collaboration/Colleagues', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
        mocks.router.post.mockReset();
        vi.spyOn(window, 'confirm').mockReturnValue(true);
    });

    it('keeps the title generic and marks the «Colegas» section', () => {
        const wrapper = mount(Colleagues, { props: props() });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe(
            'Colaboração',
        );
        expect(
            wrapper
                .get(
                    '[data-testid="collaboration-sections"] [aria-current="page"]',
                )
                .text(),
        ).toBe('Colegas');
    });

    it('answers a received invitation with the three gestures', async () => {
        const wrapper = mount(Colleagues, { props: props() });

        expect(
            wrapper.get('[data-testid="received-invitation"]').text(),
        ).toContain('Colega Fictícia convida-o a colaborar.');
        await wrapper.get('[data-testid="invitation-accept"]').trigger('click');
        expect(mocks.router.post).toHaveBeenCalledWith(
            '/colaboracao/colegas/convites/inv-1/resposta',
            { response: 'accept' },
            expect.anything(),
        );

        await wrapper.get('[data-testid="invitation-block"]').trigger('click');
        expect(mocks.router.post).toHaveBeenLastCalledWith(
            '/colaboracao/colegas/convites/inv-1/resposta',
            { response: 'block' },
            expect.anything(),
        );
    });

    it('a Base account sees no invite form, and is told what its plan allows', () => {
        const wrapper = mount(Colleagues, {
            props: props({ canInvite: false }),
        });

        expect(wrapper.find('[data-testid="invite"]').exists()).toBe(false);
        expect(
            wrapper.find('[data-testid="relationship-new-request"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-testid="invite-unavailable"]').text(),
        ).toContain('propor alternativas');
        expect(wrapper.find('[data-testid="redeem-code"]').exists()).toBe(true);
    });

    it('a Pro account invites by address and starts a request from a relationship', async () => {
        const wrapper = mount(Colleagues, { props: props() });

        await wrapper
            .get('[data-testid="invite-email"]')
            .setValue('nova@example.test');
        await wrapper.get('[data-testid="invite"] form').trigger('submit');
        expect(mocks.forms[0].post).toHaveBeenCalledWith(
            '/colaboracao/colegas/convites',
            expect.anything(),
        );
        expect(
            wrapper
                .get('[data-testid="relationship-new-request"]')
                .attributes('href'),
        ).toBe('/colaboracao/diretos/novo?colega=rel-1');
        expect(
            wrapper
                .get('[data-testid="invite-introduction"]')
                .attributes('maxlength'),
        ).toBe('140');
    });

    it('shows a new code once, and the institutional preference where it applies', () => {
        const wrapper = mount(Colleagues, {
            props: props({
                createdCode: 'ABCD-EFGH-JKMN',
                institution: { name: 'Escola Fictícia' },
                relationships: [
                    {
                        ulid: 'rel-1',
                        name: 'Professora Base Fictícia',
                        since: '2026-10-01',
                        closed_account: false,
                        shared_institutions: [
                            { ulid: 'org-9', name: 'Escola Fictícia' },
                        ],
                    },
                ],
            }),
        });

        expect(wrapper.get('[data-testid="created-code"]').text()).toContain(
            'ABCD-EFGH-JKMN',
        );
        expect(
            wrapper.get('[data-testid="institution-preference"]').text(),
        ).toContain('prefira os pedidos da instituição');
        expect(
            wrapper
                .get('[data-testid="relationship-shared-institution"]')
                .text(),
        ).toContain('«Escola Fictícia»');
    });

    it('ends a relationship only after confirming', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(false);
        const wrapper = mount(Colleagues, { props: props() });

        await wrapper.get('[data-testid="relationship-end"]').trigger('click');
        expect(mocks.router.post).not.toHaveBeenCalled();
    });

    it('has 44 px touch targets on the gestures', () => {
        const wrapper = mount(Colleagues, { props: props() });

        for (const selector of [
            'invitation-accept',
            'invitation-decline',
            'relationship-end',
            'relationship-block',
            'invite-submit',
            'settings-submit',
        ]) {
            expect(
                wrapper.get(`[data-testid="${selector}"]`).classes(),
            ).toContain('min-h-11');
        }
    });

    it('shows the minimisation sentence in the help text and in the invitation, and lets a received invitation be reported', () => {
        const wrapper = mount(Colleagues, { props: props() });

        expect(
            wrapper
                .get('[data-testid="personal-collaboration-data-notice"]')
                .text(),
        ).toBe(NOTICE);
        expect(wrapper.get('[data-testid="invite-data-notice"]').text()).toBe(
            NOTICE,
        );

        const invitation = wrapper.get('[data-testid="received-invitation"]');
        expect(
            invitation.find('[data-testid="abuse-report-open"]').exists(),
        ).toBe(true);
        // Sem caixa de confirmação nova: convidar continua a ser um só gesto.
        expect(wrapper.find('[data-testid="invite"] input[type="checkbox"]').exists()).toBe(false);
    });

    it('keeps the help text for an account that cannot invite', () => {
        const wrapper = mount(Colleagues, {
            props: props({ canInvite: false }),
        });

        expect(
            wrapper
                .get('[data-testid="personal-collaboration-data-notice"]')
                .text(),
        ).toBe(NOTICE);
        expect(wrapper.find('[data-testid="invite-data-notice"]').exists()).toBe(
            false,
        );
    });
});
