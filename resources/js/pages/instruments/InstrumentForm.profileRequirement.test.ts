import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import {
    instrumentDraft,
    saveInstrumentDraft,
    storageOwner,
} from '@/lib/profileRequirement';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import InstrumentForm from './InstrumentForm.vue';

enableAutoUnmount(afterEach);

const OWNER = storageOwner({
    user: { id: 7 },
    organization: { ulid: 'org-a' },
});

type BeforeHandler = (event: {
    detail: { visit: Record<string, unknown> };
}) => boolean | void;

const inertia = vi.hoisted(() => ({
    submit: vi.fn(),
    put: vi.fn(),
    visit: vi.fn(),
    beforeHandlers: [] as unknown[],
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    useForm: (data: Record<string, unknown>) => {
        const initial = JSON.parse(JSON.stringify(data));
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            transform() {
                return form;
            },
            submit: inertia.submit,
            defaults: vi.fn(),
            reset() {
                Object.assign(form, JSON.parse(JSON.stringify(initial)));
            },
        });

        return form;
    },
    router: {
        on: (_event: string, handler: unknown) => {
            inertia.beforeHandlers.push(handler);

            return vi.fn();
        },
        put: inertia.put,
        visit: inertia.visit,
    },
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
        state: 'none',
        can_associate: true,
        can_manage_profiles: true,
        associate_url: '/classes/class-b/profile',
        profiles_url: '/assessment-profiles',
        create_profile_url: '/assessment-profiles/create',
        return_url: '/classes/class-b/instruments/create',
        profiles: [],
        sole_profile: null,
        drafts: [],
        who_can_associate: null,
        who_can_manage: null,
        ...overrides,
    };
}

function mountForm(extra: Record<string, unknown> = {}) {
    return mount(InstrumentForm, {
        props: {
            schoolClass: { ulid: 'class-b', label: '7.º B' },
            periods: [{ id: 3, label: '1.º período' }],
            types: [{ id: 5, label: 'Teste', default_purpose: 'summative' }],
            domains: [],
            submitUrl: '/classes/class-b/instruments',
            method: 'post' as const,
            profileRequirement: requirement(),
            ...extra,
        },
    });
}

function preparar(wrapper: ReturnType<typeof mountForm>) {
    return wrapper
        .findAll('button')
        .find((button) =>
            button.text().includes('Preparar grelha de correção'),
        )!;
}

beforeEach(() => {
    inertia.submit.mockReset();
    inertia.put.mockReset();
    inertia.visit.mockReset();
    inertia.beforeHandlers.length = 0;
    window.sessionStorage.clear();
});

describe('InstrumentForm sem perfil de avaliação', () => {
    it('mostra a resolução no formulário e nomeia o perfil no motivo de «Preparar grelha»', () => {
        const wrapper = mountForm();

        expect(wrapper.find('[data-test="profile-requirement"]').exists()).toBe(
            true,
        );
        expect(preparar(wrapper).attributes('disabled')).toBeDefined();
        expect(
            wrapper.get('[data-testid="prepare-blockers"]').text(),
        ).toContain(
            '7.º B ainda não tem perfil de avaliação, e os domínios vêm dele.',
        );
        expect(wrapper.text()).not.toContain('A turma não tem perfil ativo');
    });

    it('guarda o que foi escrito ao sair para o perfil, sem perguntar «sair sem guardar?»', async () => {
        const wrapper = mountForm();
        const confirm = vi.spyOn(window, 'confirm');

        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Teste 1');
        expect(inertia.visit).toHaveBeenCalledWith(
            '/assessment-profiles/create',
            expect.any(Object),
        );

        const before = inertia.beforeHandlers.at(-1) as BeforeHandler;
        expect(
            before({ detail: { visit: { method: 'get' } } }),
        ).toBeUndefined();
        expect(confirm).not.toHaveBeenCalled();
        confirm.mockRestore();
    });

    it('se a visita acabar sem sair (403, rede, Voltar), volta a perguntar antes de sair', async () => {
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        inertia.visit.mock.calls[0][1].onFinish();

        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const before = inertia.beforeHandlers.at(-1) as BeforeHandler;
        expect(before({ detail: { visit: { method: 'get' } } })).toBe(false);
        confirm.mockRestore();
    });

    it('se o sessionStorage falhar, não dispensa o aviso de saída e diz que o rascunho não ficou', async () => {
        const wrapper = mountForm();
        const setItem = vi
            .spyOn(window.sessionStorage, 'setItem')
            .mockImplementation(() => {
                throw new Error('QuotaExceededError');
            });

        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        setItem.mockRestore();

        expect(
            wrapper
                .get('[data-test="profile-requirement-draft-not-saved"]')
                .text(),
        ).toContain('Não foi possível guardar');

        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const before = inertia.beforeHandlers.at(-1) as BeforeHandler;
        expect(before({ detail: { visit: { method: 'get' } } })).toBe(false);
        confirm.mockRestore();
    });

    it('ao regressar recupera o rascunho, que continua por guardar, e pode descartá-lo', async () => {
        saveInstrumentDraft(
            'class-b',
            {
                version: 1,
                creation_mode: 'quick',
                form: {
                    groups: [{ label: '' }],
                    title: 'Teste 1',
                    academic_period_id: 3,
                    instrument_type_id: 5,
                    custom_instrument_type_name: '',
                    applied_on: '2026-10-12',
                    purpose: 'summative',
                    counts_toward_classification: true,
                    total_points: 100,
                    allow_bonus: false,
                    items: [
                        {
                            group_index: 0,
                            code: 'Q1',
                            label: '',
                            points_possible: 100,
                            is_bonus: false,
                            domains: [],
                        },
                    ],
                },
            },
            OWNER,
        );

        const wrapper = mountForm({
            profileRequirement: null,
            domains: [{ id: 7, label: 'Conhecimento' }],
        });

        expect(
            (wrapper.get('#quick-title').element as HTMLInputElement).value,
        ).toBe('Teste 1');
        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(true);
        // Consumido ao recuperar: não volta noutra abertura.
        expect(instrumentDraft('class-b', OWNER)).toBeNull();

        // Recuperado não é guardado: sair continua a perguntar.
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const before = inertia.beforeHandlers.at(-1) as BeforeHandler;
        expect(before({ detail: { visit: { method: 'get' } } })).toBe(false);
        confirm.mockRestore();

        await wrapper
            .get('[data-test="restored-draft-notice"] button')
            .trigger('click');

        expect(
            (wrapper.get('#quick-title').element as HTMLInputElement).value,
        ).toBe('');
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
    });

    it('não recupera o rascunho de outra conta no mesmo separador', () => {
        saveInstrumentDraft(
            'class-b',
            {
                version: 1,
                creation_mode: 'quick',
                form: { title: 'Alheio', items: [] },
            },
            storageOwner({ user: { id: 99 }, organization: { ulid: 'org-a' } }),
        );

        const wrapper = mountForm({ profileRequirement: null });

        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
        expect(window.sessionStorage.length).toBe(0);
    });

    it('associado no próprio formulário, mantém o que foi escrito e avisa', async () => {
        const wrapper = mountForm({
            profileRequirement: requirement({
                state: 'compatible',
                profiles: [{ version_id: 42, name: 'Matemática 7.º' }],
                sole_profile: { version_id: 42, name: 'Matemática 7.º' },
            }),
        });

        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-associate"]')
            .trigger('click');
        expect(inertia.put).toHaveBeenCalled();

        // O servidor responde com a mesma página, agora com perfil e domínios.
        await wrapper.setProps({
            profileRequirement: null,
            domains: [{ id: 7, label: 'Conhecimento' }],
        });
        await nextTick();

        expect(
            (wrapper.get('#quick-title').element as HTMLInputElement).value,
        ).toBe('Teste 1');
        expect(wrapper.find('[data-test="profile-requirement"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.get('[data-test="profile-resolved-notice"]').text(),
        ).toContain('7.º B já tem perfil de avaliação.');
        expect(wrapper.find('input[type="checkbox"][value="7"]').exists()).toBe(
            true,
        );
    });

    it('não recupera rascunhos ao editar um elemento que já existe', () => {
        saveInstrumentDraft(
            'class-b',
            {
                version: 1,
                creation_mode: 'quick',
                form: { title: 'Rascunho', items: [] },
            },
            OWNER,
        );

        const wrapper = mountForm({ method: 'put', profileRequirement: null });

        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
    });
});
