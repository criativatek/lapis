import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ShareInstrumentDialog from './ShareInstrumentDialog.vue';
import ShareWithAccountForm from './ShareWithAccountForm.vue';

const inertia = vi.hoisted(() => ({
    post: vi.fn(),
    delete: vi.fn(),
    reload: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: inertia.post,
        delete: inertia.delete,
        reload: inertia.reload,
    },
}));

type Options = {
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const preview = {
    content: {
        title: 'Ficha fictícia',
        subject_label: 'Português',
        total_points: 20,
        allow_bonus: false,
        items: [
            {
                code: 'Q1',
                label: 'Leitura',
                points_possible: 20,
                is_bonus: false,
                criterion_note: 'Critério fictício',
                domains: [{ name: 'Leitura', allocation_percent: 100 }],
            },
        ],
    },
    warnings: [
        'Possível referência a um aluno: a palavra «Fictícia», no critério de correção da questão Q1, pode identificar um aluno da sua turma.',
        'Possível contacto (e-mail, telefone ou ligação) na mensagem.',
    ],
    snapshot_hash: 'a'.repeat(64),
};

function mockFetch(ok = true): void {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({
            ok,
            status: ok ? 200 : 500,
            json: async () => preview,
        })),
    );
}

afterEach(() => {
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    document.body.innerHTML = '';
});

describe('ShareWithAccountForm', () => {
    it('says the person receives a snapshot of this moment', () => {
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
        });

        expect(
            wrapper.get('[data-testid="account-share-what"]').text(),
        ).toContain('fotografia deste elemento tal como está agora');
        expect(wrapper.text()).toContain(
            'Nunca vê a sua escola, as suas turmas nem os seus alunos.',
        );
    });

    it('previews what the person will read, with the warnings and the confirmation notice, before sending', async () => {
        mockFetch();
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-message"]')
            .setValue('Olá');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenCalledWith(
            '/instruments/INS/partilhas-externas/pre-visualizacao',
            expect.objectContaining({
                method: 'POST',
                body: JSON.stringify({
                    email: 'colega@example.test',
                    message: 'Olá',
                }),
            }),
        );
        expect(
            wrapper.get('[data-testid="account-share-preview-content"]').text(),
        ).toContain('Leitura 100 %');
        expect(
            wrapper.get('[data-testid="account-share-preview-content"]').text(),
        ).toContain('Ficha fictícia');
        expect(
            wrapper.get('[data-testid="account-share-preview-content"]').text(),
        ).toContain('Critério fictício');
        const warningsBox = wrapper.get(
            '[data-testid="account-share-warnings"]',
        );
        expect(warningsBox.findAll('li').map((item) => item.text())).toEqual(
            preview.warnings,
        );
        // «Reveja…» uma só vez, no fim da caixa, e não em cada aviso.
        expect(
            warningsBox
                .get('[data-testid="account-share-warnings-review"]')
                .text(),
        ).toBe('Reveja o conteúdo antes de o partilhar.');
        expect(
            warningsBox.text().split('Reveja o conteúdo antes de o partilhar.'),
        ).toHaveLength(2);
        expect(
            wrapper.get('[data-testid="account-share-confirm-notice"]').text(),
        ).toBe(
            'Confirme que o título, os conteúdos e os critérios não referem alunos.',
        );
        expect(
            wrapper.get('[data-testid="account-share-responsibility"]').text(),
        ).toContain('é responsável pelo conteúdo');
        expect(inertia.post).not.toHaveBeenCalled();

        await wrapper
            .get('[data-testid="account-share-send"]')
            .trigger('click');

        expect(inertia.post).toHaveBeenCalledWith(
            '/instruments/INS/partilhas-externas',
            {
                email: 'colega@example.test',
                message: 'Olá',
                snapshot_hash: 'a'.repeat(64),
            },
            expect.anything(),
        );
        (inertia.post.mock.calls[0][2] as Options).onSuccess?.();
        expect(wrapper.emitted('sent')).toHaveLength(1);
    });

    it('does not preview an invalid address and shows the server error back in the form', async () => {
        mockFetch();
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('sem-arroba');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();

        expect(fetch).not.toHaveBeenCalled();
        expect(
            wrapper.get('[data-testid="account-share-email-error"]').text(),
        ).toBe('Indique um endereço de e-mail válido.');
        expect(wrapper.find('label').text()).toBe(
            'E-mail da pessoa, com conta no Lapispro',
        );

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();
        await wrapper
            .get('[data-testid="account-share-send"]')
            .trigger('click');
        (inertia.post.mock.calls[0][2] as Options).onError?.({
            email: 'Tem de esperar.',
        });
        await flushPromises();

        expect(
            wrapper.get('[data-testid="account-share-email-error"]').text(),
        ).toBe('Tem de esperar.');
    });

    it('lists the shares of this element and revokes one', async () => {
        const wrapper = mount(ShareWithAccountForm, {
            props: {
                instrumentUlid: 'INS',
                accountSharing: {
                    message_max: 500,
                    shares: [
                        {
                            ulid: 'S1',
                            title: 'Ficha',
                            status: 'pending',
                            status_label: 'À espera de resposta',
                            recipient: 'colega@example.test',
                            sent_on: '2026-10-15',
                            can_revoke: true,
                            waiting_until: '2026-10-29',
                            revoke_repeat_from: '2026-11-28',
                        },
                    ],
                },
            },
            attachTo: document.body,
        });

        expect(
            wrapper.get('[data-testid="account-share-list"]').text(),
        ).toContain('À espera de resposta até 29/10/2026');
        await wrapper
            .get('[data-testid="account-share-revoke"]')
            .trigger('click');
        await flushPromises();

        // Retirar pede confirmação, com a data a partir da qual se pode voltar a enviar.
        expect(inertia.post).not.toHaveBeenCalled();
        expect(
            document.body.querySelector(
                '[data-testid="account-share-revoke-confirm-consequences"]',
            )?.textContent,
        ).toContain('a partir de 28/11/2026');
        (
            document.body.querySelector(
                '[data-testid="account-share-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();

        expect(inertia.post).toHaveBeenCalledWith(
            '/instruments/INS/partilhas-externas/S1/retirar',
            {},
            expect.anything(),
        );
    });
});

describe('ShareInstrumentDialog with both modes', () => {
    it('offers the two modes and says what each one shows', async () => {
        const wrapper = mount(ShareInstrumentDialog, {
            props: {
                instrumentUlid: 'INS',
                summary: { count: 0 },
                accountSummary: { count: 0 },
                sharing: {
                    colleagues: [{ id: 1, name: 'Colega' }],
                    shares: [],
                },
            },
            attachTo: document.body,
        });

        expect(wrapper.get('[data-testid="share-instrument"]').text()).toBe(
            'Partilhar',
        );
        await wrapper.get('[data-testid="share-instrument"]').trigger('click');
        await flushPromises();

        const body = document.body;
        expect(body.querySelector('[data-testid="share-mode"]')).not.toBeNull();
        expect(body.textContent).toContain(
            'O colega vê a versão atual deste elemento',
        );

        (
            body.querySelector(
                '[data-testid="share-mode-account"]',
            ) as HTMLInputElement
        ).click();
        await flushPromises();

        expect(
            body.querySelector('[data-testid="account-share-form"]'),
        ).not.toBeNull();
        expect(body.textContent).toContain(
            'fotografia deste elemento tal como está agora',
        );
        expect(inertia.reload).toHaveBeenLastCalledWith(
            expect.objectContaining({ only: ['accountSharing'] }),
        );
    });

    it('shows only the account mode in a personal account', async () => {
        const wrapper = mount(ShareInstrumentDialog, {
            props: { instrumentUlid: 'INS', accountSummary: { count: 2 } },
            attachTo: document.body,
        });

        expect(wrapper.get('[data-testid="share-instrument"]').text()).toBe(
            'Partilhado com 2 pessoas',
        );
        await wrapper.get('[data-testid="share-instrument"]').trigger('click');
        await flushPromises();

        expect(
            document.body.querySelector('[data-testid="share-mode"]'),
        ).toBeNull();
        expect(
            document.body.querySelector('[data-testid="account-share-form"]'),
        ).not.toBeNull();
        expect(
            document.body.querySelector('[data-testid="share-submit"]'),
        ).toBeNull();
    });
});

describe('ShareWithAccountForm, review fixes', () => {
    it('previews through the page write queue and puts the warnings first', async () => {
        mockFetch();
        const writes: Array<(done: () => void) => void> = [];
        const wrapper = mount(ShareWithAccountForm, {
            props: {
                instrumentUlid: 'INS',
                schedule: (write: (done: () => void) => void) =>
                    writes.push(write),
            },
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        expect(fetch).not.toHaveBeenCalled();

        writes.shift()?.(() => {});
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
        const html = wrapper.html();
        expect(html.indexOf('account-share-warnings')).toBeLessThan(
            html.indexOf('account-share-preview-content'),
        );
    });

    it('asks to preview again when the element changed', async () => {
        mockFetch();
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();
        await wrapper
            .get('[data-testid="account-share-send"]')
            .trigger('click');
        (inertia.post.mock.calls[0][2] as Options).onError?.({
            snapshot_hash:
                'O elemento mudou desde a pré-visualização. Pré-visualize de novo.',
        });
        await flushPromises();

        expect(
            wrapper
                .find('[data-testid="account-share-preview-content"]')
                .exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-testid="account-share-changed"]').text(),
        ).toContain('Pré-visualize de novo');
    });

    it('says in the preview what the send would refuse, and stays on the address', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 422,
                json: async () => ({
                    errors: {
                        email: [
                            'Só pode voltar a partilhar este elemento com este endereço a partir de 28/11/2026.',
                        ],
                    },
                }),
            })),
        );
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('a partir de 28/11/2026');
        expect(
            wrapper
                .find('[data-testid="account-share-preview-content"]')
                .exists(),
        ).toBe(false);
        expect(wrapper.text()).not.toContain(
            'Não foi possível preparar a pré-visualização',
        );
    });

    it('after revoking, the focus goes to the visible list heading, or to the email field when the list is gone', async () => {
        const row = {
            ulid: 'S1',
            title: 'Ficha',
            status: 'pending' as const,
            status_label: 'À espera de resposta',
            recipient: 'colega@example.test',
            sent_on: '2026-10-15',
            can_revoke: true,
        };
        const wrapper = mount(ShareWithAccountForm, {
            props: {
                instrumentUlid: 'INS',
                accountSharing: {
                    message_max: 500,
                    shares: [
                        row,
                        { ...row, ulid: 'S2', recipient: 'outra@example.test' },
                    ],
                },
            },
            attachTo: document.body,
        });
        let emptyList = false;
        inertia.post.mockImplementation(
            async (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void; onFinish?: () => void },
            ) => {
                if (emptyList) {
                    await wrapper.setProps({
                        accountSharing: { message_max: 500, shares: [] },
                    });
                }

                options.onSuccess?.();
                options.onFinish?.();
            },
        );

        const revokeAndConfirm = async (): Promise<void> => {
            await wrapper
                .get('[data-testid="account-share-revoke"]')
                .trigger('click');
            await flushPromises();
            (
                document.body.querySelector(
                    '[data-testid="account-share-revoke-confirm-confirm"]',
                ) as HTMLButtonElement
            ).click();
            await flushPromises();
            await new Promise((resolve) => setTimeout(resolve, 50));
            await flushPromises();
        };

        await revokeAndConfirm();
        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="account-share-list-heading"]').element,
        );

        emptyList = true;
        await revokeAndConfirm();
        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="account-share-email"]').element,
        );
        inertia.post.mockReset();
    });

    it('revoking the only share sends the focus to the email field, even though the list comes back after the success', async () => {
        const row = {
            ulid: 'S1',
            title: 'Ficha',
            status: 'pending' as const,
            status_label: 'À espera de resposta',
            recipient: 'colega@example.test',
            sent_on: '2026-10-15',
            can_revoke: true,
        };
        const wrapper = mount(ShareWithAccountForm, {
            props: {
                instrumentUlid: 'INS',
                accountSharing: { message_max: 500, shares: [row] },
            },
            attachTo: document.body,
        });
        // A ordem real: o sucesso chega com a lista antiga, e o diálogo só depois a recarrega.
        inertia.post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void; onFinish?: () => void },
            ) => {
                options.onSuccess?.();
                options.onFinish?.();
            },
        );

        await wrapper
            .get('[data-testid="account-share-revoke"]')
            .trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="account-share-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 50));
        await flushPromises();

        expect(wrapper.emitted('revoked')).toHaveLength(1);
        const email = wrapper.get(
            '[data-testid="account-share-email"]',
        ).element;
        expect(document.activeElement).toBe(email);

        // A recarga chega: a lista sai, e o foco não cai no corpo da página.
        await wrapper.setProps({
            accountSharing: { message_max: 500, shares: [] },
        });
        await flushPromises();

        expect(
            wrapper.find('[data-testid="account-share-list-heading"]').exists(),
        ).toBe(false);
        expect(document.activeElement).toBe(email);
        expect(document.activeElement).not.toBe(document.body);
        inertia.post.mockReset();
    });

    it('moving to the preview focuses its heading, and going back focuses the email field', async () => {
        mockFetch();
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
            attachTo: document.body,
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();

        const heading = wrapper.get(
            '[data-testid="account-share-preview-heading"]',
        );
        expect(document.activeElement).toBe(heading.element);
        // O título com o foco anuncia os avisos que ficam acima dele.
        expect(heading.attributes('aria-describedby')).toBe(
            wrapper
                .get('[data-testid="account-share-warnings"]')
                .attributes('id'),
        );

        await wrapper
            .get('[data-testid="account-share-back"]')
            .trigger('click');
        await flushPromises();

        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="account-share-email"]').element,
        );
    });

    it('when the reloaded list arrives, it does not take the focus from someone who already moved on', async () => {
        const row = {
            ulid: 'S1',
            title: 'Ficha',
            status: 'pending' as const,
            status_label: 'À espera de resposta',
            recipient: 'colega@example.test',
            sent_on: '2026-10-15',
            can_revoke: true,
        };
        const wrapper = mount(ShareWithAccountForm, {
            props: {
                instrumentUlid: 'INS',
                accountSharing: {
                    message_max: 500,
                    shares: [
                        row,
                        { ...row, ulid: 'S2', recipient: 'outra@example.test' },
                    ],
                },
            },
            attachTo: document.body,
        });
        inertia.post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void; onFinish?: () => void },
            ) => {
                options.onSuccess?.();
                options.onFinish?.();
            },
        );

        await wrapper
            .get('[data-testid="account-share-revoke"]')
            .trigger('click');
        await flushPromises();
        (
            document.body.querySelector(
                '[data-testid="account-share-revoke-confirm-confirm"]',
            ) as HTMLButtonElement
        ).click();
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 50));
        await flushPromises();

        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="account-share-list-heading"]').element,
        );

        // Antes de a lista chegar, a pessoa passa à mensagem.
        const messageField = wrapper.get(
            '[data-testid="account-share-message"]',
        ).element as HTMLTextAreaElement;
        messageField.focus();

        await wrapper.setProps({
            accountSharing: { message_max: 500, shares: [row] },
        });
        await flushPromises();

        expect(document.activeElement).toBe(messageField);
        inertia.post.mockReset();
    });

    it('the preview heading points at the warnings above it and keeps a visible focus', async () => {
        mockFetch();
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
            attachTo: document.body,
        });

        await wrapper
            .get('[data-testid="account-share-email"]')
            .setValue('colega@example.test');
        await wrapper
            .get('[data-testid="account-share-preview"]')
            .trigger('click');
        await flushPromises();

        const heading = wrapper.get(
            '[data-testid="account-share-preview-heading"]',
        );
        const warnings = wrapper.get('[data-testid="account-share-warnings"]');

        expect(warnings.attributes('id')).toBeTruthy();
        expect(heading.attributes('aria-describedby')).toBe(
            warnings.attributes('id'),
        );
        expect(heading.classes()).not.toContain('outline-none');
    });
});

function accountDescription(): string | undefined {
    return [...document.body.querySelectorAll('p')]
        .find((element) =>
            element.textContent?.includes('Só a estrutura é partilhada'),
        )
        ?.textContent?.trim();
}

describe('ShareWithAccountForm, convites a quem não tem conta', () => {
    it('keeps the dialog description exactly as before while the invitations are off', async () => {
        const wrapper = mount(ShareInstrumentDialog, {
            props: { instrumentUlid: 'INS', accountSummary: { count: 0 } },
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="share-instrument"]').trigger('click');
        await flushPromises();

        // O texto da main, com o espaço depois do ponto («alunos. Com»).
        expect(accountDescription()).toBe(
            'Só a estrutura é partilhada; nenhum dado de alunos. Com qualquer professor com conta no Lapispro, de qualquer escola.',
        );
    });

    it('keeps the account wording while the invitations are off', () => {
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS' },
        });

        expect(wrapper.find('label').text()).toBe(
            'E-mail da pessoa, com conta no Lapispro',
        );
        expect(
            wrapper.find('[data-testid="account-share-email-hint"]').exists(),
        ).toBe(false);
        expect(
            wrapper
                .get('[data-testid="account-share-email"]')
                .attributes('aria-describedby'),
        ).toBeUndefined();
    });

    it('says the person may get an invitation without the message or the title', () => {
        const wrapper = mount(ShareWithAccountForm, {
            props: { instrumentUlid: 'INS', invitesWithoutAccount: true },
        });

        expect(wrapper.find('label').text()).toBe('E-mail da pessoa');
        const hint = wrapper.get('[data-testid="account-share-email-hint"]');
        expect(hint.text()).toContain(
            'Se a pessoa ainda não tiver conta, pode receber por e-mail um convite para a criar.',
        );
        expect(hint.text()).toContain(
            'O convite não leva a mensagem nem o título.',
        );
        expect(
            wrapper
                .get('[data-testid="account-share-email"]')
                .attributes('aria-describedby'),
        ).toBe(hint.attributes('id'));
    });

    it('says in the dialog that the person may not have an account yet', async () => {
        const wrapper = mount(ShareInstrumentDialog, {
            props: {
                instrumentUlid: 'INS',
                accountSummary: { count: 0, invites_without_account: true },
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="share-instrument"]').trigger('click');
        await flushPromises();

        expect(accountDescription()).toBe(
            'Só a estrutura é partilhada; nenhum dado de alunos. Com qualquer professor, de qualquer escola, com ou sem conta no Lapispro.',
        );
        expect(
            document.body.querySelector(
                '[data-testid="account-share-email-hint"]',
            ),
        ).not.toBeNull();
    });
});
