// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ClosureIncidents from './ClosureIncidents.vue';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { get: vi.fn(), post },
    usePage: () => ({ props: { errors: {} } }),
}));

// Dados fictícios.
const base = {
    ulid: '01JTESTE00000000000000000A',
    status: 'pending' as 'pending' | 'resolved' | 'confirmed',
    statusLabel: 'Pendente',
    accountReference: 'Conta n.º 42',
    accountUlid: '01JTESTE00000000000000000B',
    anonymised: false,
    cause: 'Ficheiro não eliminado: permissão negada',
    filesSummary: '1 fotografia de aluno',
    references: [
        {
            kind: 'Fotografia de aluno',
            reference: 'student_identities #7 · disco local',
            reason: 'permissão negada',
            errorClass: null,
        },
    ],
    referencesTruncated: false,
    attempts: 2,
    firstFailedAt: '30/12/2026 03:40',
    lastFailedAt: '31/12/2026 03:40',
    lastAttemptAt: '31/12/2026 03:40',
    resolvedAt: null as string | null,
    confirmedAt: null as string | null,
    confirmerName: null as string | null,
    canRetry: true,
    canConfirm: false,
};

function mountWith(
    rows: (typeof base)[],
    counts = { pending: 1, resolved: 0 },
) {
    return mount(ClosureIncidents, {
        props: {
            incidents: { data: rows, links: [], total: rows.length },
            filters: { status: 'open' },
            counts,
        },
    });
}

afterEach(() => {
    post.mockReset();
    vi.restoreAllMocks();
});

describe('Encerramentos — o que pede atenção', () => {
    it('shows the cause, the attempts and only the retry action on a pending closure', () => {
        const wrapper = mountWith([base]);

        expect(wrapper.find('[data-test="cause"]').text()).toBe(
            'Ficheiro não eliminado: permissão negada',
        );
        expect(wrapper.find('[data-test="attempts"]').text()).toBe('2');
        expect(wrapper.find('[data-test="retry"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="confirm"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Por eliminar: 1 fotografia de aluno');
        // A primeira falha difere da última; a última tentativa é a da última falha.
        expect(wrapper.text()).toContain('Primeira falha:');
        expect(wrapper.text()).not.toContain('Última tentativa:');
    });

    it('asks before retrying, and sends the attempts it saw', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mountWith([base]);

        await wrapper.find('[data-test="retry"]').trigger('click');

        expect(post).toHaveBeenCalledWith(
            '/admin/closures/01JTESTE00000000000000000A/retry',
            { expected_attempts: 2 },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('does nothing when the retry is not confirmed', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(false);

        await mountWith([base]).find('[data-test="retry"]').trigger('click');

        expect(post).not.toHaveBeenCalled();
    });

    it('offers only «Confirmar resolução» on a resolved closure', async () => {
        const wrapper = mountWith(
            [
                {
                    ...base,
                    status: 'resolved',
                    statusLabel: 'Resolvido, por confirmar',
                    anonymised: true,
                    resolvedAt: '31/12/2026 10:00',
                    canRetry: false,
                    canConfirm: true,
                },
            ],
            { pending: 0, resolved: 1 },
        );

        expect(wrapper.find('[data-test="retry"]').exists()).toBe(false);
        await wrapper.find('[data-test="confirm"]').trigger('click');

        expect(post).toHaveBeenCalledWith(
            '/admin/closures/01JTESTE00000000000000000A/confirm',
            {},
            expect.anything(),
        );
    });

    it('says so when nothing needs attention', () => {
        expect(
            mountWith([], { pending: 0, resolved: 0 })
                .find('[data-test="empty"]')
                .text(),
        ).toContain('Nada pede atenção');
    });
});
