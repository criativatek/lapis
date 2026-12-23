import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { pendingTask } from '@/lib/profileRequirement';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import ProfileRequirementResolver from './ProfileRequirementResolver.vue';

const inertia = vi.hoisted(() => ({
    put: vi.fn(),
    visit: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { put: inertia.put, visit: inertia.visit },
}));

function requirement(
    overrides: Partial<ProfileRequirement> = {},
): ProfileRequirement {
    return {
        class: { ulid: 'class-b', label: '7.º B' },
        has_profile: false,
        state: 'compatible',
        can_associate: true,
        can_manage_profiles: true,
        associate_url: '/classes/class-b/profile',
        profiles_url: '/assessment-profiles',
        create_profile_url: '/assessment-profiles/create',
        return_url: '/classes/class-b/instruments/create',
        profiles: [{ version_id: 42, name: 'Matemática 7.º' }],
        sole_profile: { version_id: 42, name: 'Matemática 7.º' },
        drafts: [],
        who_can_associate: null,
        who_can_manage: null,
        ...overrides,
    };
}

function mountResolver(props: Record<string, unknown>) {
    return mount(ProfileRequirementResolver, {
        props: {
            consequence: 'não há domínios para escolher',
            returnLabel: 'Voltar a criar o elemento de avaliação de 7.º B',
            ...props,
        },
    });
}

beforeEach(() => {
    inertia.put.mockReset();
    inertia.visit.mockReset();
    window.sessionStorage.clear();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('ProfileRequirementResolver', () => {
    it('diz o que falta e porquê, e oferece associar o único perfil compatível', async () => {
        const wrapper = mountResolver({
            requirement: requirement(),
            preservesInput: true,
        });

        expect(wrapper.text()).toContain(
            '7.º B ainda não tem perfil de avaliação',
        );
        expect(wrapper.text()).toContain(
            'Os domínios vêm do perfil de avaliação',
        );
        expect(wrapper.text()).toContain(
            'O que já escreveu aqui fica guardado.',
        );

        const button = wrapper.get(
            '[data-test="profile-requirement-associate"]',
        );
        expect(button.text()).toBe(
            'Associar «Matemática 7.º» a esta turma e continuar',
        );

        await button.trigger('click');

        expect(inertia.put).toHaveBeenCalledWith(
            '/classes/class-b/profile',
            { assessment_profile_version_id: 42 },
            expect.objectContaining({
                preserveState: true,
                preserveScroll: true,
            }),
        );
        // Associar acontece aqui: nada de sair da página.
        expect(inertia.visit).not.toHaveBeenCalled();
    });

    it('mostra a recusa do servidor sem fingir que associou', async () => {
        inertia.put.mockImplementation((_url, _data, options) => {
            options.onError({
                assessment_profile_version_id:
                    'Só um perfil ativo pode ser associado a uma turma.',
            });
            options.onFinish();
        });
        const wrapper = mountResolver({ requirement: requirement() });

        await wrapper
            .get('[data-test="profile-requirement-associate"]')
            .trigger('click');

        expect(wrapper.get('[role="alert"]').text()).toBe(
            'Só um perfil ativo pode ser associado a uma turma.',
        );
    });

    it('a quem não pode associar diz quem pode, sem botões', () => {
        const wrapper = mountResolver({
            requirement: requirement({
                can_associate: false,
                can_manage_profiles: false,
                who_can_associate:
                    'Só o professor titular da turma, Ana Titular, pode associar o perfil de avaliação. Peça-lhe que o faça.',
            }),
        });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="profile-requirement-who"]').text(),
        ).toContain('Ana Titular');
    });

    it('sem perfil, leva a criá-lo e guarda a tarefa a retomar', async () => {
        const wrapper = mountResolver({
            requirement: requirement({
                state: 'none',
                profiles: [],
                sole_profile: null,
            }),
            preservesInput: true,
        });

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(wrapper.emitted('leaving')).toHaveLength(1);
        expect(inertia.visit).toHaveBeenCalledWith(
            '/assessment-profiles/create',
        );
        expect(pendingTask()).toEqual({
            class_ulid: 'class-b',
            class_label: '7.º B',
            return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
            return_url: '/classes/class-b/instruments/create',
            has_draft: true,
        });
    });

    it('com um perfil em preparação, leva a torná-lo disponível', async () => {
        const wrapper = mountResolver({
            requirement: requirement({
                state: 'in_preparation',
                profiles: [],
                sole_profile: null,
                drafts: [{ ulid: 'p1', name: 'Rascunho' }],
            }),
        });

        expect(wrapper.text()).toContain(
            'O perfil «Rascunho» ainda está em preparação.',
        );

        await wrapper
            .get('[data-test="profile-requirement-drafts"]')
            .trigger('click');

        expect(inertia.visit).toHaveBeenCalledWith('/assessment-profiles');
    });

    it('nas faixas, pede a descrição ao servidor pela turma', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            json: async () => requirement({ return_url: null }),
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountResolver({
            classUlid: 'class-b',
            classLabel: '7.º B',
            consequence: 'não há pauta a mostrar',
            returnLabel: 'Voltar à pauta de 7.º B',
        });
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/classes/class-b/profile-requirement',
            expect.objectContaining({ credentials: 'same-origin' }),
        );
        expect(wrapper.text()).toContain('Sem perfil, não há pauta a mostrar.');
        expect(
            wrapper
                .find('[data-test="profile-requirement-associate"]')
                .exists(),
        ).toBe(true);
    });

    it('se o servidor não responder, mantém o aviso e aponta para a turma', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({ ok: false, status: 500 }),
        );

        const wrapper = mountResolver({
            classUlid: 'class-b',
            classLabel: '7.º B',
        });
        await flushPromises();

        expect(wrapper.text()).toContain(
            '7.º B ainda não tem perfil de avaliação',
        );
        expect(wrapper.get('a').attributes('href')).toBe('/classes/class-b');
    });
});
