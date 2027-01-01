import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import ClassAccessNotice from './ClassAccessNotice.vue';

const mocks = vi.hoisted(() => ({
    router: { delete: vi.fn() },
    page: { props: {} as Record<string, unknown> },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: mocks.router,
    usePage: () => mocks.page,
}));

function access(overrides: Record<string, unknown> = {}) {
    return {
        ulid: 'class-1',
        observer: false,
        archived: false,
        canUpdate: true,
        canManageRoster: true,
        canAssess: true,
        canWriteRecords: true,
        canRestore: true,
        ...overrides,
    };
}

function mountNotice(classAccess: Record<string, unknown> | null) {
    mocks.page.props = reactive({ classAccess });

    return mount(ClassAccessNotice);
}

afterEach(() => {
    mocks.router.delete.mockReset();
    mocks.page.props = {};
    window.localStorage.clear();
});

function returnNotice(overrides: Record<string, unknown> = {}) {
    return {
        substitution: '01JSUB',
        name: 'Sílvio Substituto',
        from: '2027-01-11',
        to: '2027-01-20',
        lessons: 8,
        href: '/classes/class-1/trabalho-de-outros?substituicao=01JSUB',
        dismiss_key: 'lapispro:ausencia:2:01JSUB',
        ...overrides,
    };
}

describe('ClassAccessNotice', () => {
    it('não diz nada fora de uma turma nem a quem a pode alterar', () => {
        expect(mountNotice(null).find('[data-test="class-access-notice"]').exists()).toBe(false);
        expect(mountNotice(access()).find('[data-test="class-access-notice"]').exists()).toBe(false);
    });

    it('diz ao observador que só consulta, como estado legível', () => {
        const wrapper = mountNotice(access({ observer: true, canUpdate: false, canRestore: false }));
        const notice = wrapper.get('[data-test="class-access-notice"]');

        expect(notice.attributes('role')).toBe('status');
        expect(notice.text()).toContain('Está a consultar esta turma como observador. Não pode alterar os dados da turma.');
        expect(wrapper.find('[data-test="class-access-restore"]').exists()).toBe(false);
    });

    it('diz que a turma arquivada é só de consulta e oferece «Reativar turma» a quem pode', async () => {
        const wrapper = mountNotice(access({ archived: true }));

        expect(wrapper.text()).toContain('Turma arquivada — disponível só para consulta.');

        const restore = wrapper.get('[data-test="class-access-restore"]');
        expect(restore.text()).toBe('Reativar turma');
        // Alvo táctil de 44 px no telemóvel.
        expect(restore.classes()).toContain('min-h-11');

        await restore.trigger('click');

        expect(mocks.router.delete).toHaveBeenCalledWith('/classes/class-1/archive', expect.objectContaining({ preserveScroll: true }));
    });

    it('diz na faixa porque é que a turma não foi reativada', async () => {
        const message = 'Não é possível reativar a turma «7.º R»: o plano permite 8 turmas.';
        mocks.router.delete.mockImplementation((_url: string, options?: { onError?: (errors: Record<string, string>) => void }) => {
            options?.onError?.({ limit: message });
        });
        const wrapper = mountNotice(access({ archived: true }));

        expect(wrapper.find('[data-test="restore-refusal"]').exists()).toBe(false);

        await wrapper.get('[data-test="class-access-restore"]').trigger('click');
        await nextTick();

        expect(wrapper.get('[data-test="restore-refusal"]').text()).toBe(message);
    });

    it('não oferece reativar a um observador de uma turma arquivada', () => {
        const wrapper = mountNotice(access({ archived: true, observer: true, canRestore: false }));

        expect(wrapper.text()).toContain('Turma arquivada — disponível só para consulta.');
        expect(wrapper.text()).toContain('como observador');
        expect(wrapper.find('[data-test="class-access-restore"]').exists()).toBe(false);
    });

    it('diz ao substituto quem substitui e até quando, e mostra os professores com o papel', async () => {
        const team = [
            { name: 'Teresa Titular', role: 'Titular', self: false },
            { name: 'Sílvio Substituto', role: 'Substituto(a)', self: true },
        ];
        const wrapper = mountNotice(
            access({ substitution: { mine: { kind: 'temporary', titular: 'Teresa Titular', expected_end_on: '2027-02-05', ends_on: null }, team } }),
        );

        expect(wrapper.get('[data-test="class-access-substitute"]').text()).toBe('Está a substituir Teresa Titular, com fim previsto a 05/02/2027.');
        expect(wrapper.get('[data-test="class-access-team"]').text()).toBe(
            'Professores desta turma: Teresa Titular (Titular) · Sílvio Substituto (Substituto(a))',
        );
        // Não é um aviso de restrição: o substituto leciona a turma.
        expect(wrapper.find('[data-test="class-access-observer"]').exists()).toBe(false);

        const withdraw = wrapper.get('[data-test="class-access-withdraw"]');
        expect(withdraw.text()).toBe('Terminar a minha substituição');
        expect(withdraw.classes()).toContain('min-h-11');

        const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
        await withdraw.trigger('click');
        expect(mocks.router.delete).not.toHaveBeenCalled();
        await withdraw.trigger('click');
        expect(mocks.router.delete).toHaveBeenCalledWith('/classes/class-1/substitution');
        confirm.mockRestore();
    });

    it('prefere o fim efetivo ao previsto e não nomeia um titular que não é identificável', () => {
        const effective = mountNotice(
            access({ substitution: { mine: { kind: 'temporary', titular: 'Teresa Titular', expected_end_on: '2027-02-05', ends_on: '2027-02-12' }, team: [] } }),
        );
        const unnamed = mountNotice(
            access({ substitution: { mine: { kind: 'temporary', titular: null, expected_end_on: null, ends_on: null }, team: [] } }),
        );

        expect(effective.get('[data-test="class-access-substitute"]').text()).toBe('Está a substituir Teresa Titular até 12/02/2027.');
        expect(unnamed.get('[data-test="class-access-substitute"]').text()).toBe('Está a lecionar esta turma em substituição.');
    });

    it('mostra aos professores da turma que há um substituto, sem lhes oferecer sair', () => {
        const wrapper = mountNotice(
            access({
                substitution: {
                    mine: null,
                    team: [
                        { name: 'Teresa Titular', role: 'Titular', self: true },
                        { name: null, role: 'Substituto(a)', self: false },
                    ],
                },
            }),
        );

        expect(wrapper.get('[data-test="class-access-team"]').text()).toBe('Professores desta turma: Teresa Titular (Titular) · Um professor (Substituto(a))');
        expect(wrapper.find('[data-test="class-access-substitute"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="class-access-withdraw"]').exists()).toBe(false);
    });

    it('diz a quem está em passagem de testemunho até quando consulta a turma', () => {
        const wrapper = mountNotice(
            access({
                observer: true,
                canUpdate: false,
                canRestore: false,
                substitution: { mine: { kind: 'handover', titular: 'Nuno Novo', expected_end_on: null, ends_on: '2027-01-25' }, team: [] },
            }),
        );

        expect(wrapper.get('[data-test="class-access-handover"]').text()).toBe(
            'Tem acesso de consulta a esta turma até 25/01/2027, para a passagem de testemunho.',
        );
        expect(wrapper.get('[data-test="class-access-withdraw"]').text()).toBe('Deixar de consultar');
    });
    it('ao titular que volta, diz o que foi feito na substituição e leva à vista', () => {
        const wrapper = mountNotice(access({ returnNotice: returnNotice() }));

        expect(wrapper.get('[data-test="class-access-return"]').text()).toBe(
            'Durante a substituição de 11/01/2027 a 20/01/2027 (Sílvio Substituto), foram registadas 8 aulas por outros professores.',
        );
        expect(wrapper.get('[data-test="class-access-return-link"]').attributes('href')).toBe('/classes/class-1/trabalho-de-outros?substituicao=01JSUB');
        expect(wrapper.find('[data-test="class-access-team"]').exists()).toBe(false);
    });

    it('diz quando não houve aulas registadas, e no singular quando houve uma', () => {
        expect(mountNotice(access({ returnNotice: returnNotice({ lessons: 0, name: null }) })).get('[data-test="class-access-return"]').text()).toBe(
            'Durante a substituição de 11/01/2027 a 20/01/2027, não foram registadas aulas por outros professores.',
        );
        expect(mountNotice(access({ returnNotice: returnNotice({ lessons: 1 }) })).get('[data-test="class-access-return"]').text()).toContain(
            'foi registada 1 aula por outros professores',
        );
    });

    it('dispensada, a linha desaparece e não volta para a mesma pessoa e substituição', async () => {
        const wrapper = mountNotice(access({ returnNotice: returnNotice() }));

        await wrapper.get('[data-test="class-access-return-dismiss"]').trigger('click');

        expect(wrapper.find('[data-test="class-access-notice"]').exists()).toBe(false);
        expect(window.localStorage.getItem('lapispro:ausencia:2:01JSUB')).not.toBeNull();
        expect(mountNotice(access({ returnNotice: returnNotice() })).find('[data-test="class-access-return"]').exists()).toBe(false);
        // Outra substituição volta a mostrar a linha.
        expect(
            mountNotice(access({ returnNotice: returnNotice({ substitution: '01JOUTRA', dismiss_key: 'lapispro:ausencia:2:01JOUTRA' }) })).find(
                '[data-test="class-access-return"]',
            ).exists(),
        ).toBe(true);
    });
});
