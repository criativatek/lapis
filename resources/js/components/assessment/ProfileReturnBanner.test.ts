import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    instrumentDraft,
    pendingTask,
    rememberPendingTask,
    saveInstrumentDraft,
    storageOwner,
} from '@/lib/profileRequirement';
import ProfileReturnBanner from './ProfileReturnBanner.vue';

const OWNER = storageOwner({
    user: { id: 7 },
    organization: { ulid: 'org-a' },
});

const inertia = vi.hoisted(() => ({
    put: vi.fn(),
    visit: vi.fn(),
    handlers: {} as Record<string, Array<(event: unknown) => void>>,
    stops: [] as Array<ReturnType<typeof vi.fn>>,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        put: inertia.put,
        visit: inertia.visit,
        on: (event: string, handler: (event: unknown) => void) => {
            (inertia.handlers[event] ??= []).push(handler);
            const stop = vi.fn();
            inertia.stops.push(stop);

            return stop;
        },
    },
    usePage: () => ({
        props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } },
    }),
}));

const passthrough = { template: '<div><slot /></div>' };
const stubs = {
    Dialog: { props: ['open'], template: '<div v-if="open"><slot /></div>' },
    DialogContent: passthrough,
    DialogHeader: passthrough,
    DialogTitle: passthrough,
    DialogDescription: passthrough,
    DialogFooter: passthrough,
};

function mountBanner() {
    return mount(ProfileReturnBanner, { global: { stubs } });
}

const TASK = {
    class_ulid: 'class-b',
    class_label: '7.º B',
    return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
    return_url: '/classes/class-b/instruments/create',
    has_draft: true,
};

const BASE = {
    class: { ulid: 'class-b', label: '7.º B' },
    has_profile: false,
    archived: false,
    associate_url: '/classes/class-b/profile',
    profiles: [],
    sole_profile: null,
    drafts: [],
    can_associate: true,
};

const COMPATIBLE = {
    ...BASE,
    state: 'compatible',
    profiles: [{ version_id: 42, name: 'Matemática 7.º' }],
    sole_profile: { version_id: 42, name: 'Matemática 7.º' },
};

function serverSays(...bodies: Record<string, unknown>[]) {
    const fetchMock = vi.fn();
    bodies.forEach((body) =>
        fetchMock.mockResolvedValueOnce({ ok: true, json: async () => body }),
    );
    fetchMock.mockResolvedValue({
        ok: true,
        json: async () => bodies[bodies.length - 1],
    });
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

function fire(event: string, page: unknown = {}): void {
    (inertia.handlers[event] ?? []).forEach((handler) =>
        handler({ detail: { page } }),
    );
}

beforeEach(() => {
    inertia.put.mockReset();
    inertia.visit.mockReset();
    inertia.handlers = {};
    inertia.stops = [];
    window.sessionStorage.clear();
    window.history.replaceState({}, '', '/assessment-profiles');
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('ProfileReturnBanner', () => {
    it('sem tarefa em espera não mostra nada nem pergunta ao servidor', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountBanner();
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('enquanto o perfil não está disponível, diz para onde se volta e que o escrito está guardado', async () => {
        rememberPendingTask(TASK, OWNER);
        serverSays({ ...BASE, state: 'in_preparation' });

        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.text()).toContain(
            'Depois de tornar o perfil disponível, voltamos a criar o elemento de avaliação de 7.º B. O que escreveu está guardado.',
        );
        await wrapper.get('[data-test="profile-return-back"]').trigger('click');
        expect(inertia.visit).toHaveBeenCalledWith(TASK.return_url);
    });

    it('nomeia a página de destino quando se vem da pauta', async () => {
        rememberPendingTask(
            {
                ...TASK,
                return_label: 'Voltar à pauta de 8.º A',
                return_url: '/classes/class-b/pauta-avaliacao',
                has_draft: false,
            },
            OWNER,
        );
        serverSays({ ...BASE, state: 'none' });

        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.text()).toContain(
            'Depois de tornar o perfil disponível, voltamos à pauta de 8.º A.',
        );
    });

    it('depois de «Tornar disponível» (POST que volta à mesma lista) atualiza-se sem recarregar', async () => {
        rememberPendingTask(TASK, OWNER);
        const fetchMock = serverSays(
            { ...BASE, state: 'in_preparation' },
            COMPATIBLE,
        );

        const wrapper = mountBanner();
        await flushPromises();
        expect(
            wrapper.find('[data-test="profile-return-associate"]').exists(),
        ).toBe(false);

        // Um redirect para o mesmo URL não emite `navigate`, mas emite `success`.
        fire('success');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(
            wrapper.get('[data-test="profile-return-associate"]').text(),
        ).toBe(
            'Voltar a criar o elemento de avaliação de 7.º B — o que escreveu está guardado',
        );
    });

    it('com o único perfil compatível disponível, associa e regressa', async () => {
        rememberPendingTask(TASK, OWNER);
        serverSays(COMPATIBLE);
        inertia.put.mockImplementation((_url, _data, options) => {
            options.onSuccess({ url: '/assessment-profiles' });
            options.onFinish();
        });

        const wrapper = mountBanner();
        await flushPromises();

        await wrapper
            .get('[data-test="profile-return-associate"]')
            .trigger('click');

        expect(inertia.put).toHaveBeenCalledWith(
            '/classes/class-b/profile',
            {
                assessment_profile_version_id: 42,
                expected_profile_version: null,
            },
            expect.any(Object),
        );
        expect(inertia.visit).toHaveBeenCalledWith(TASK.return_url);
    });

    it('B2: um perfil de outro ano de escolaridade não se associa num gesto — volta-se ao formulário', async () => {
        rememberPendingTask(TASK, OWNER);
        const eighth = {
            version_id: 42,
            name: 'Matemática 8.º',
            grade_levels_label: '8.º',
            grade_level_mismatch: true,
        };
        serverSays({ ...COMPATIBLE, profiles: [eighth], sole_profile: eighth });

        const wrapper = mountBanner();
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-associate"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-test="profile-return-back"]').text(),
        ).toContain('Voltar a criar o elemento de avaliação de 7.º B');
    });

    it('B3: associado entretanto noutro separador — mostra a recusa e não regressa', async () => {
        rememberPendingTask(TASK, OWNER);
        serverSays(COMPATIBLE);
        inertia.put.mockImplementation((_url, _data, options) => {
            options.onError({
                expected_profile_version:
                    'Entretanto, esta turma passou a usar o perfil «Matemática A» (noutro separador ou por outra pessoa). Nada foi alterado.',
            });
            options.onFinish();
        });

        const wrapper = mountBanner();
        await flushPromises();

        await wrapper
            .get('[data-test="profile-return-associate"]')
            .trigger('click');

        expect(wrapper.get('[role="alert"]').text()).toContain(
            'Entretanto, esta turma passou a usar o perfil «Matemática A»',
        );
        expect(inertia.visit).not.toHaveBeenCalled();
    });

    it('B3: depois da recusa relê a turma, mantém a mensagem e deixa de repetir o pedido', async () => {
        rememberPendingTask(TASK, OWNER);
        serverSays(COMPATIBLE, { ...COMPATIBLE, has_profile: true });
        inertia.put.mockImplementation((_url, _data, options) => {
            options.onError({
                expected_profile_version: 'Entretanto, o perfil mudou. Nada foi alterado.',
            });
            options.onFinish();
        });

        const wrapper = mountBanner();
        await flushPromises();
        await wrapper.get('[data-test="profile-return-associate"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-test="profile-return-associate"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="profile-return-back"]').exists()).toBe(true);
        expect(wrapper.get('[role="alert"]').text()).toContain('Nada foi alterado');
    });

    it('R2: o ano de escolaridade mudou entre a descrição e o clique — mostra a razão e volta-se ao formulário', async () => {
        rememberPendingTask(TASK, OWNER);
        serverSays(COMPATIBLE);
        const message =
            'O perfil «Matemática 7.º» está definido para o 7.º ano de escolaridade, e esta turma é do 8.º ano. Confirme que pretende usá-lo nesta turma.';
        inertia.put.mockImplementation((_url, _data, options) => {
            options.onError({ grade_level_confirmed: message });
            options.onFinish();
        });

        const wrapper = mountBanner();
        await flushPromises();

        await wrapper
            .get('[data-test="profile-return-associate"]')
            .trigger('click');

        expect(wrapper.get('[role="alert"]').text()).toBe(message);
        expect(wrapper.text()).not.toContain(
            'Não foi possível associar o perfil',
        );
        // Repetir dava o mesmo erro: o gesto único desaparece e fica o regresso
        // ao formulário, onde se pede a escolha explícita.
        expect(
            wrapper.find('[data-test="profile-return-associate"]').exists(),
        ).toBe(false);
        await wrapper.get('[data-test="profile-return-back"]').trigger('click');
        expect(inertia.visit).toHaveBeenCalledWith(TASK.return_url);
        expect(inertia.put).toHaveBeenCalledOnce();
    });

    it('sem permissão para associar, só regressa (a resolução lá diz quem pode)', async () => {
        rememberPendingTask(TASK, OWNER);
        serverSays({ ...COMPATIBLE, can_associate: false });

        const wrapper = mountBanner();
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-associate"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-test="profile-return-back"]').text(),
        ).toContain('Voltar a criar o elemento de avaliação de 7.º B');
    });

    it('cancelar pede confirmação no diálogo da aplicação e só então esquece a tarefa e o rascunho', async () => {
        rememberPendingTask(TASK, OWNER);
        saveInstrumentDraft('class-b', { version: 1 }, OWNER);
        serverSays({ ...BASE, state: 'none' });

        const wrapper = mountBanner();
        await flushPromises();
        await wrapper
            .get('[data-test="profile-return-cancel"]')
            .trigger('click');

        expect(pendingTask(OWNER)).not.toBeNull();

        await wrapper
            .get('[data-test="profile-return-confirm-cancel"]')
            .trigger('click');

        expect(pendingTask(OWNER)).toBeNull();
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
    });

    it('a tarefa de outra conta no mesmo separador não aparece e é descartada', async () => {
        rememberPendingTask(
            TASK,
            storageOwner({ user: { id: 99 }, organization: { ulid: 'org-a' } }),
        );
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountBanner();
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
        expect(window.sessionStorage.length).toBe(0);
    });

    it('na própria página de regresso, a tarefa dá-se por retomada', async () => {
        rememberPendingTask(TASK, OWNER);
        window.history.replaceState({}, '', TASK.return_url);
        serverSays({ ...BASE, state: 'none' });

        const wrapper = mountBanner();
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
        expect(pendingTask(OWNER)).toBeNull();
    });
    it('pergunta uma vez por página, mesmo com navigate e success na mesma visita', async () => {
        rememberPendingTask(TASK, OWNER);
        const fetchMock = serverSays({ ...BASE, state: 'none' });

        mountBanner();
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const page = { url: '/assessment-profiles' };
        fire('navigate', page);
        fire('success', page);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);

        // Um POST que volta ao mesmo URL traz uma página nova: pergunta outra vez.
        fire('success', { url: '/assessment-profiles' });
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(3);
    });

    it('deixa de ouvir o router ao desmontar', async () => {
        const wrapper = mountBanner();
        await flushPromises();

        expect(inertia.stops).toHaveLength(2);
        wrapper.unmount();
        inertia.stops.forEach((stop) => expect(stop).toHaveBeenCalledOnce());
    });
});
