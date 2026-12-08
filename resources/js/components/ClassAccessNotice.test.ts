import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import ClassAccessNotice from './ClassAccessNotice.vue';

const mocks = vi.hoisted(() => ({
    router: { delete: vi.fn() },
    page: { props: {} as Record<string, unknown> },
}));

vi.mock('@inertiajs/vue3', () => ({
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
});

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

        expect(mocks.router.delete).toHaveBeenCalledWith('/classes/class-1/archive', { preserveScroll: true });
    });

    it('não oferece reativar a um observador de uma turma arquivada', () => {
        const wrapper = mountNotice(access({ archived: true, observer: true, canRestore: false }));

        expect(wrapper.text()).toContain('Turma arquivada — disponível só para consulta.');
        expect(wrapper.text()).toContain('como observador');
        expect(wrapper.find('[data-test="class-access-restore"]').exists()).toBe(false);
    });
});
