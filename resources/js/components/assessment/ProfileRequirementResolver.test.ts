import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { pendingTask, storageOwner } from '@/lib/profileRequirement';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import ProfileRequirementResolver from './ProfileRequirementResolver.vue';

const OWNER = storageOwner({
    user: { id: 7 },
    organization: { ulid: 'org-a' },
});

const inertia = vi.hoisted(() => ({
    put: vi.fn(),
    visit: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { put: inertia.put, visit: inertia.visit },
    usePage: () => ({
        props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } },
    }),
}));

function requirement(
    overrides: Partial<ProfileRequirement> = {},
): ProfileRequirement {
    return {
        class: { ulid: 'class-b', label: '7.º B' },
        has_profile: false,
        archived: false,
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

const NONE = { state: 'none' as const, profiles: [], sole_profile: null };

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
    // Por omissão, a visita arranca (o guarda «before» deixou-a passar).
    inertia.visit.mockImplementation((_url, options) => options?.onStart?.());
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

    it('a quem não pode associar diz quem pode, sem botões nem a promessa de guardar', () => {
        const wrapper = mountResolver({
            requirement: requirement({
                can_associate: false,
                can_manage_profiles: false,
                who_can_associate:
                    'Só o professor titular da turma, Ana Titular, pode associar o perfil de avaliação. Peça-lhe que o faça.',
            }),
            preservesInput: true,
        });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="profile-requirement-who"]').text(),
        ).toContain('Ana Titular');
        expect(wrapper.text()).not.toContain('fica guardado');
    });

    it('numa turma arquivada diz porquê e não oferece nada', () => {
        const wrapper = mountResolver({
            requirement: requirement({
                archived: true,
                can_associate: false,
                who_can_associate:
                    'Esta turma está arquivada: está disponível só para consulta e não recebe um perfil de avaliação novo. Reative-a primeiro para a avaliar.',
            }),
            preservesInput: true,
        });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="profile-requirement-who"]').text(),
        ).toContain('arquivada');
        expect(wrapper.text()).not.toContain('fica guardado');
    });

    it('sem perfil, guarda o rascunho e a tarefa (do dono atual) e leva a criá-lo', async () => {
        const stash = vi.fn(() => true);
        const wrapper = mountResolver({
            requirement: requirement(NONE),
            preservesInput: true,
            stash,
        });

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(stash).toHaveBeenCalledOnce();
        expect(inertia.visit).toHaveBeenCalledWith(
            '/assessment-profiles/create',
            expect.any(Object),
        );
        expect(pendingTask(OWNER)).toEqual({
            class_ulid: 'class-b',
            class_label: '7.º B',
            return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
            return_url: '/classes/class-b/instruments/create',
            has_draft: true,
        });
        expect(
            wrapper
                .find('[data-test="profile-requirement-draft-not-saved"]')
                .exists(),
        ).toBe(false);
        // Outra conta no mesmo separador não a vê (e a leitura descarta-a).
        expect(pendingTask(storageOwner({ user: { id: 8 } }))).toBeNull();
    });

    it('se o rascunho não ficar guardado, avisa e não promete o regresso com ele', async () => {
        const wrapper = mountResolver({
            requirement: requirement(NONE),
            preservesInput: true,
            stash: () => false,
        });

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(
            wrapper
                .get('[data-test="profile-requirement-draft-not-saved"]')
                .text(),
        ).toContain('Não foi possível guardar');
        expect(pendingTask(OWNER)?.has_draft).toBe(false);
    });

    it('se o guarda recusar a saída, nada fica em espera', async () => {
        // «Sair sem guardar?» → não: a visita nem arranca.
        inertia.visit.mockImplementation((_url, options) => {
            options.onCancel?.();
            options.onFinish?.();
        });
        const wrapper = mountResolver({
            requirement: requirement(NONE),
            preservesInput: true,
            stash: () => false,
        });

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(pendingTask(OWNER)).toBeNull();
        expect(window.sessionStorage.length).toBe(0);
        expect(wrapper.emitted('leave-ended')).toHaveLength(1);
    });

    it('se a visita falhar (403, rede) e se ficar aqui, a tarefa é esquecida', async () => {
        inertia.visit.mockImplementation((_url, options) => {
            options.onStart();
            options.onFinish();
        });
        const wrapper = mountResolver({
            requirement: requirement(NONE),
            preservesInput: true,
            stash: () => true,
        });

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(pendingTask(OWNER)).toBeNull();
        expect(wrapper.emitted('leave-started')).toHaveLength(1);
        // Ficou-se aqui: o formulário sabe que o rascunho já não é de uma tarefa.
        expect(wrapper.emitted('leave-ended')).toEqual([[false]]);
    });

    it('se a visita chegar ao destino, a tarefa fica em espera', async () => {
        inertia.visit.mockImplementation((_url, options) => {
            options.onStart();
            options.onSuccess();
            options.onFinish();
        });
        const wrapper = mountResolver({
            requirement: requirement(NONE),
            preservesInput: true,
            stash: () => true,
        });

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(pendingTask(OWNER)?.class_ulid).toBe('class-b');
        expect(wrapper.emitted('leave-ended')).toEqual([[true]]);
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

        expect(inertia.visit).toHaveBeenCalledWith(
            '/assessment-profiles',
            expect.any(Object),
        );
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
