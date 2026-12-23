import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    instrumentDraft,
    pendingTask,
    rememberPendingTask,
    saveInstrumentDraft,
} from '@/lib/profileRequirement';
import ProfileReturnBanner from './ProfileReturnBanner.vue';

const inertia = vi.hoisted(() => ({
    put: vi.fn(),
    visit: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        put: inertia.put,
        visit: inertia.visit,
        on: () => () => undefined,
    },
}));

const TASK = {
    class_ulid: 'class-b',
    class_label: '7.º B',
    return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
    return_url: '/classes/class-b/instruments/create',
    has_draft: true,
};

function serverSays(body: Record<string, unknown>) {
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue({ ok: true, json: async () => body }),
    );
}

const BASE = {
    class: { ulid: 'class-b', label: '7.º B' },
    has_profile: false,
    associate_url: '/classes/class-b/profile',
    profiles: [],
    sole_profile: null,
    drafts: [],
    can_associate: true,
};

beforeEach(() => {
    inertia.put.mockReset();
    inertia.visit.mockReset();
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

        const wrapper = mount(ProfileReturnBanner);
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('enquanto o perfil não está disponível, lembra o regresso e que o escrito está guardado', async () => {
        rememberPendingTask(TASK);
        serverSays({ ...BASE, state: 'in_preparation' });

        const wrapper = mount(ProfileReturnBanner);
        await flushPromises();

        expect(wrapper.text()).toContain(
            'Depois de tornar o perfil disponível, voltamos a 7.º B. O que escreveu está guardado.',
        );
        await wrapper.get('[data-test="profile-return-back"]').trigger('click');
        expect(inertia.visit).toHaveBeenCalledWith(TASK.return_url);
    });

    it('com o único perfil compatível disponível, associa e regressa', async () => {
        rememberPendingTask(TASK);
        serverSays({
            ...BASE,
            state: 'compatible',
            profiles: [{ version_id: 42, name: 'Matemática 7.º' }],
            sole_profile: { version_id: 42, name: 'Matemática 7.º' },
        });
        inertia.put.mockImplementation((_url, _data, options) => {
            options.onSuccess({ url: '/assessment-profiles' });
            options.onFinish();
        });

        const wrapper = mount(ProfileReturnBanner);
        await flushPromises();

        const button = wrapper.get('[data-test="profile-return-associate"]');
        expect(button.text()).toBe(
            'Voltar a criar o elemento de avaliação de 7.º B — o que escreveu está guardado',
        );

        await button.trigger('click');

        expect(inertia.put).toHaveBeenCalledWith(
            '/classes/class-b/profile',
            { assessment_profile_version_id: 42 },
            expect.any(Object),
        );
        expect(inertia.visit).toHaveBeenCalledWith(TASK.return_url);
    });

    it('sem permissão para associar, só regressa (a resolução lá diz quem pode)', async () => {
        rememberPendingTask(TASK);
        serverSays({
            ...BASE,
            state: 'compatible',
            can_associate: false,
            profiles: [{ version_id: 42, name: 'X' }],
            sole_profile: { version_id: 42, name: 'X' },
        });

        const wrapper = mount(ProfileReturnBanner);
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-associate"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-test="profile-return-back"]').text(),
        ).toContain('Voltar a criar o elemento de avaliação de 7.º B');
    });

    it('cancelar esquece a tarefa e o rascunho', async () => {
        rememberPendingTask(TASK);
        saveInstrumentDraft('class-b', { version: 1 });
        serverSays({ ...BASE, state: 'none' });
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);

        const wrapper = mount(ProfileReturnBanner);
        await flushPromises();
        await wrapper
            .get('[data-test="profile-return-cancel"]')
            .trigger('click');

        expect(pendingTask()).toBeNull();
        expect(instrumentDraft('class-b')).toBeNull();
        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
        confirm.mockRestore();
    });

    it('na própria página de regresso, a tarefa dá-se por retomada', async () => {
        rememberPendingTask(TASK);
        window.history.replaceState({}, '', TASK.return_url);
        serverSays({ ...BASE, state: 'none' });

        const wrapper = mount(ProfileReturnBanner);
        await flushPromises();

        expect(
            wrapper.find('[data-test="profile-return-banner"]').exists(),
        ).toBe(false);
        expect(pendingTask()).toBeNull();
    });
});
