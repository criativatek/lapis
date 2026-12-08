import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Show from './Show.vue';

/**
 * A página da turma para quem só a consulta (product-direction §9.1 e §9.2): o
 * servidor diz o que a pessoa pode fazer (`classAccess`, partilhado) e a página
 * não oferece o resto. A regra é do servidor; isto só prova que a interface não
 * mostra o que ele recusaria.
 */
const mocks = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown> },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), get: vi.fn() },
    usePage: () => mocks.page,
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            recentlySuccessful: false,
            post: vi.fn(),
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
            transform: vi.fn(function (this: unknown) {
                return this;
            }),
        }),
}));

const wrappers: VueWrapper[] = [];

function classAccess(overrides: Record<string, unknown> = {}) {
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

function mountPage(access: Record<string, unknown> | null, schoolClass: Record<string, unknown> = {}) {
    mocks.page.props = { modules: [], readOnlyModules: [], classAccess: access };

    const wrapper = mount(Show, {
        props: {
            schoolClass: {
                id: 1,
                ulid: 'class-1',
                label: '7.º A',
                is_support_class: false,
                subject: 'Matemática',
                academic_year: '2026/2027',
                grade_level: '7.º',
                status: 'active',
                status_label: 'Ativa',
                profile_name: 'Perfil Teste',
                archived: false,
                archived_at: null,
                eligible_for_deletion_at: null,
                is_eligible_for_deletion: false,
                retention_elapsed: false,
                can_delete_in_preparation: false,
                ...schoolClass,
            },
            students: [
                {
                    ulid: 'student-1',
                    name: 'Ana Marques',
                    pseudonym: 'Cravo',
                    class_number: 1,
                    enrolled_on: '2026-09-14',
                    photo_url: null,
                    can_be_removed: true,
                    removal_discards: [],
                    status: 'active',
                },
            ],
            former_students: [],
            availableProfiles: [],
            recurringLessonSlots: null,
            classGroups: null,
            classGroupsDefaultDate: null,
            subjectParticipationReasons: [],
            canManageSubjectParticipation: false,
        } as never,
    });

    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('classes/Show — o que se oferece a quem só consulta', () => {
    it('quem pode escrever vê inscrever, editar e arquivar', () => {
        const wrapper = mountPage(classAccess());

        expect(wrapper.find('[data-test="add-students-section"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Editar turma');
        expect(wrapper.text()).toContain('Arquivar turma');
        expect(wrapper.find('[aria-label="Editar dados de Ana Marques"]').exists()).toBe(true);
        expect(wrapper.find('[aria-label="Remover Ana Marques da turma"]').exists()).toBe(true);
    });

    it('o observador vê a turma e os alunos, mas nenhuma ação de escrita', () => {
        const wrapper = mountPage(classAccess({ observer: true, canUpdate: false, canManageRoster: false, canAssess: false, canRestore: false }));

        expect(wrapper.text()).toContain('Ana Marques');
        expect(wrapper.find('[data-test="add-students-section"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Editar turma');
        expect(wrapper.text()).not.toContain('Arquivar turma');
        expect(wrapper.find('[aria-label="Editar dados de Ana Marques"]').exists()).toBe(false);
        expect(wrapper.find('[aria-label="Remover Ana Marques da turma"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Guardar N.º de processo');
    });

    it('numa turma arquivada o titular vê «Restaurar turma» e um observador não', () => {
        const archived = { archived: true, archived_at: '2026-12-01' };

        const titular = mountPage(classAccess({ archived: true, canManageRoster: false, canAssess: false }), archived);
        expect(titular.text()).toContain('Restaurar turma');
        expect(titular.find('[data-test="add-students-section"]').exists()).toBe(false);

        const observer = mountPage(classAccess({ archived: true, observer: true, canUpdate: false, canManageRoster: false, canAssess: false, canRestore: false }), archived);
        expect(observer.text()).not.toContain('Restaurar turma');
    });

    it('sem `classAccess` (página sem turma em vista) nada se esconde', () => {
        const wrapper = mountPage(null);

        expect(wrapper.find('[data-test="add-students-section"]').exists()).toBe(true);
    });
});
