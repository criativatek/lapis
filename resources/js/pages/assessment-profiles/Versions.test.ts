import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Versions from './Versions.vue';

const mocks = vi.hoisted(() => ({
    delete: vi.fn(),
    post: vi.fn(),
    errors: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: { delete: mocks.delete, post: mocks.post },
    usePage: () => ({ props: { errors: mocks.errors } }),
}));

const stubs = {
    Dialog: defineComponent({
        props: { open: Boolean },
        setup:
            (props, { slots }) =>
            () =>
                props.open ? h('div', slots.default?.()) : null,
    }),
    DialogContent: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    DialogHeader: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    DialogTitle: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('h2', slots.default?.()),
    }),
    DialogDescription: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('p', slots.default?.()),
    }),
    DialogFooter: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
};

type Row = {
    ulid: string;
    number: number;
    status: 'draft' | 'active' | 'superseded' | 'retired';
    status_label: string;
    is_current: boolean;
    created_at: string | null;
    activated_at: string | null;
    superseded_at: string | null;
    superseded_by_number: number | null;
    activated_by: string | null;
    change_note: string | null;
    scale: string | null;
    domain_count: number;
    class_count: number;
};

function version(overrides: Partial<Row>): Row {
    return {
        ulid: 'v',
        number: 1,
        status: 'superseded',
        status_label: 'Arquivada',
        is_current: false,
        created_at: '01/09/2026',
        activated_at: '02/09/2026',
        superseded_at: '10/12/2026',
        superseded_by_number: 2,
        activated_by: 'Ana Martins',
        change_note: null,
        scale: 'Escala 1 a 5',
        domain_count: 2,
        class_count: 0,
        ...overrides,
    };
}

function mountPage(overrides: Record<string, unknown> = {}) {
    return mount(Versions, {
        props: {
            profile: {
                ulid: 'p1',
                name: 'Português 7.º',
                subject: 'Português',
                academic_year: '2026/2027',
                grade_levels_label: '7.º',
                is_available: true,
            },
            versions: [
                version({
                    ulid: 'v3',
                    number: 3,
                    status: 'draft',
                    status_label: 'Em preparação',
                    activated_at: null,
                    superseded_at: null,
                    superseded_by_number: null,
                    activated_by: null,
                    change_note: 'Mais peso à leitura.',
                }),
                version({
                    ulid: 'v2',
                    number: 2,
                    status: 'active',
                    status_label: 'Disponível',
                    is_current: true,
                    superseded_at: null,
                    superseded_by_number: null,
                    class_count: 1,
                }),
                version({ ulid: 'v1', number: 1, class_count: 2 }),
            ],
            classes: [
                {
                    ulid: 'c1',
                    label: '7.º A',
                    version_number: 1,
                    archived: false,
                    review_url: '/classes/c1/profile-migration?to=v2',
                    available_version_number: 2,
                },
            ],
            hidden_class_count: 1,
            canManage: true,
            canActivate: true,
            canDiscard: true,
            canDuplicate: true,
            hasDraft: true,
            ...overrides,
        },
        global: { stubs },
    });
}

describe('Versions', () => {
    it('shows the user-facing state, the note, who made it available and how many classes use each version', () => {
        const wrapper = mountPage();

        expect(wrapper.get('[data-test="version-3"]').text()).toContain(
            'Em preparação',
        );
        expect(
            wrapper
                .get('[data-test="version-3"] [data-test="change-note"]')
                .text(),
        ).toContain('Mais peso à leitura.');
        expect(wrapper.get('[data-test="version-2"]').text()).toContain(
            'Disponível',
        );
        expect(
            wrapper
                .get('[data-test="version-2"] [data-test="version-classes"]')
                .text(),
        ).toBe('1 turma');
        expect(
            wrapper
                .get('[data-test="version-1"] [data-test="superseded-by"]')
                .text(),
        ).toContain('substituída pela versão 2');
        expect(wrapper.get('[data-test="version-1"]').text()).toContain(
            'Arquivada',
        );
        expect(
            wrapper
                .get('[data-test="version-1"] [data-test="version-classes"]')
                .text(),
        ).toBe('2 turmas');
        expect(wrapper.get('[data-test="version-1"]').text()).toContain(
            'Ana Martins',
        );
    });

    it('says plainly that making a version available changes no class, and links the impact preview', () => {
        const wrapper = mountPage();

        expect(
            wrapper.get('[data-test="no-class-change-notice"]').text(),
        ).toContain('não altera nenhuma turma');
        expect(
            wrapper.get('[data-test="review-impact"]').attributes('href'),
        ).toBe('/classes/c1/profile-migration?to=v2');
        expect(wrapper.get('[data-test="hidden-classes"]').text()).toContain(
            '1 turma',
        );
    });

    it('offers to compare with the available version, but not for the available version itself', () => {
        const wrapper = mountPage();

        expect(
            wrapper
                .get(
                    '[data-test="version-3"] [data-test="compare-with-available"]',
                )
                .attributes('href'),
        ).toBe('/assessment-profiles/p1/versions/compare?from=v2&to=v3');
        expect(
            wrapper
                .find(
                    '[data-test="version-2"] [data-test="compare-with-available"]',
                )
                .exists(),
        ).toBe(false);
    });

    it('discards the draft only after an express confirmation', async () => {
        const wrapper = mountPage();

        expect(wrapper.find('[data-test="confirm-discard"]').exists()).toBe(
            false,
        );
        await wrapper.get('[data-test="discard-draft"]').trigger('click');
        expect(mocks.delete).not.toHaveBeenCalled();

        await wrapper.get('[data-test="confirm-discard"]').trigger('click');
        expect(mocks.delete).toHaveBeenCalledWith(
            '/assessment-profiles/p1/draft',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('makes the draft available only after confirming that no class changes', async () => {
        mocks.post.mockClear();
        const wrapper = mountPage();

        await wrapper.get('[data-test="make-available"]').trigger('click');
        expect(wrapper.text()).toContain('Nenhuma turma é alterada');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper
            .get('[data-test="confirm-make-available"]')
            .trigger('click');
        expect(mocks.post).toHaveBeenCalledWith(
            '/assessment-profiles/p1/activate',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('archives the available version only after saying nothing is deleted and the classes keep it', async () => {
        mocks.post.mockClear();
        const wrapper = mountPage({ canArchiveVersion: true });

        expect(wrapper.get('[data-test="version-2"]').text()).toContain('Arquivar versão');
        expect(wrapper.get('[data-test="version-1"]').find('[data-test="archive-version"]').exists()).toBe(false);

        await wrapper.get('[data-test="archive-version"]').trigger('click');
        expect(wrapper.text()).toContain('Nada é eliminado');
        expect(wrapper.text()).toContain('mantêm-na');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper.get('[data-test="confirm-archive-version"]').trigger('click');
        expect(mocks.post).toHaveBeenCalledWith(
            '/assessment-profiles/p1/versions/archive',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('recovers a retired version after confirming, and says the profile has no available version', async () => {
        mocks.post.mockClear();
        const wrapper = mountPage({
            profile: {
                ulid: 'p1',
                name: 'Português 7.º',
                subject: 'Português',
                academic_year: '2026/2027',
                grade_levels_label: '7.º',
                is_available: false,
            },
            versions: [version({ ulid: 'v1', number: 1, status: 'retired', superseded_at: null, superseded_by_number: null })],
            classes: [],
            hidden_class_count: 0,
            canArchiveVersion: false,
            canRestoreVersion: true,
            canActivate: false,
            canDiscard: false,
            canDuplicate: false,
            hasDraft: false,
        });

        // Não parece «em preparação»: diz que não há versão disponível.
        expect(wrapper.get('[data-test="no-available-notice"]').text()).toContain('não tem nenhuma versão disponível');

        await wrapper.get('[data-test="restore-version"]').trigger('click');
        expect(wrapper.text()).toContain('volta a ser a versão disponível');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper.get('[data-test="confirm-restore-version"]').trigger('click');
        expect(mocks.post).toHaveBeenCalledWith(
            '/assessment-profiles/p1/versions/v1/restore',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('says an archived profile is not suggested but keeps the classes', () => {
        const wrapper = mountPage({
            profile: {
                ulid: 'p1',
                name: 'Português 7.º',
                subject: 'Português',
                academic_year: '2026/2027',
                grade_levels_label: '7.º',
                is_available: true,
                archived: true,
            },
        });

        expect(wrapper.get('[data-test="profile-archived-notice"]').text()).toContain('mantêm a versão e os resultados');
    });

    it('hides discard and duplicate from someone who cannot manage the profile', () => {
        const wrapper = mountPage({
            canManage: false,
            canActivate: false,
            canDiscard: false,
            canDuplicate: false,
        });

        expect(wrapper.find('[data-test="discard-draft"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="duplicate-link"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="make-available"]').exists()).toBe(
            false,
        );
    });
});
