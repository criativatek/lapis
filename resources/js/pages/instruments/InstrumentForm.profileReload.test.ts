import { router } from '@inertiajs/vue3';
import type * as Inertia from '@inertiajs/vue3';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import InstrumentForm from './InstrumentForm.vue';

/**
 * A GUARDA DO FORMULÁRIO CONTRA O ROUTER VERDADEIRO: associar o perfil com texto
 * escrito recarrega a página, e essa recarga não é uma saída. Com o router
 * simulado não se via — o que conta é a visita que o `router.reload()` constrói.
 * Só o `put` (que falaria com o servidor) e a página são substituídos.
 */
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof Inertia>()),
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({
        props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } },
    }),
}));

enableAutoUnmount(afterEach);

const RETURN_URL = '/classes/class-b/instruments/create';

const requirement: ProfileRequirement = {
    class: { ulid: 'class-b', label: '7.º B' },
    has_profile: false,
    archived: false,
    state: 'compatible',
    can_associate: true,
    can_manage_profiles: true,
    associate_url: '/classes/class-b/profile',
    profiles_url: '/assessment-profiles',
    create_profile_url: '/assessment-profiles/create',
    return_url: RETURN_URL,
    profiles: [{ version_id: 42, name: 'Matemática 7.º' }],
    sole_profile: { version_id: 42, name: 'Matemática 7.º' },
    drafts: [],
    who_can_associate: null,
    who_can_manage: null,
};

/** As visitas que passaram a guarda; o `return false` impede o pedido de rede. */
let visits: { method: string; async: boolean; allowed: boolean }[] = [];
let stop: () => void = () => {};

beforeAll(async () => {
    window.history.replaceState({}, '', RETURN_URL);
    router.init({
        initialPage: {
            component: 'instruments/Create',
            props: { errors: {} },
            url: RETURN_URL,
            version: null,
            flash: {},
            rememberedState: {},
        } as never,
        resolveComponent: async () => ({}),
        swapComponent: async () => {},
    });
    await flushPromises();
});

beforeEach(() => {
    visits = [];
    window.sessionStorage.clear();
});

afterEach(() => {
    stop();
    vi.restoreAllMocks();
});

async function mountWithText() {
    const wrapper = mount(InstrumentForm, {
        props: {
            schoolClass: { ulid: 'class-b', label: '7.º B' },
            periods: [{ id: 3, label: '1.º período' }],
            types: [{ id: 5, label: 'Teste', default_purpose: 'summative' }],
            domains: [],
            submitUrl: '/classes/class-b/instruments',
            method: 'post' as const,
            profileRequirement: requirement,
        },
    });
    await wrapper.get('#quick-title').setValue('Teste escrito antes de associar');
    // Registado DEPOIS da guarda do formulário: vê o que ela decidiu.
    stop = router.on('before', (event) => {
        visits.push({
            method: event.detail.visit.method,
            async: event.detail.visit.async,
            allowed: !event.defaultPrevented,
        });

        return false;
    });

    return wrapper;
}

describe('InstrumentForm — associar o perfil com texto escrito (guarda real)', () => {
    it('recarrega depois de associar sem perguntar «sair sem guardar?»', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        vi.spyOn(router, 'put').mockImplementation((_url, _data, options) => {
            options?.onSuccess?.({ url: RETURN_URL } as never);
            options?.onFinish?.({} as never);
        });
        const wrapper = await mountWithText();

        await wrapper.get('[data-test="profile-requirement-associate"]').trigger('click');

        expect(confirm).not.toHaveBeenCalled();
        expect(visits).toEqual([{ method: 'get', async: true, allowed: true }]);
    });

    it('sair mesmo da página continua a perguntar', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await mountWithText();

        router.visit('/classes');

        expect(confirm).toHaveBeenCalledTimes(1);
        expect(visits).toEqual([{ method: 'get', async: false, allowed: false }]);
    });
});
