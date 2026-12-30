import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import {
    forgetProfileTasks,
    instrumentDraft,
    pendingTask,
    PROFILE_TASK_TTL_MS,
    rememberPendingTask,
    saveInstrumentDraft,
    storageOwner,
    storedInstrumentDraft,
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
    page: null as unknown as {
        props: {
            auth: {
                user: { id: number };
                organization: { ulid: string };
            };
        };
    },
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
    usePage: () => inertia.page,
}));

function samplePage() {
    return reactive({
        props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } },
    });
}

inertia.page = samplePage();

const DRAFT = {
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
};

function title(wrapper: { get: (selector: string) => { element: Element } }) {
    return (wrapper.get('#quick-title').element as HTMLInputElement).value;
}

type VisitOptions = {
    onStart?: () => void;
    onSuccess?: () => void;
    onCancel?: () => void;
    onFinish?: () => void;
};

function lastVisitOptions(): VisitOptions {
    return inertia.visit.mock.calls.at(-1)![1] as VisitOptions;
}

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

const passthrough = { template: '<div><slot /></div>' };
const stubs = {
    Dialog: { props: ['open'], template: '<div v-if="open"><slot /></div>' },
    DialogContent: passthrough,
    DialogHeader: passthrough,
    DialogTitle: passthrough,
    DialogDescription: passthrough,
    DialogFooter: passthrough,
};

const RETURN_URL = '/classes/class-b/instruments/create';

/** De volta do perfil: a tarefa em espera desta turma e o rascunho dela. */
function returnFromProfile() {
    saveInstrumentDraft('class-b', DRAFT, OWNER, { resume: true });
    rememberPendingTask(
        {
            class_ulid: 'class-b',
            class_label: '7.º B',
            return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
            return_url: RETURN_URL,
            has_draft: true,
        },
        OWNER,
    );
}

/** Simula um F5 nesta página (o tipo da navegação do documento). */
function simulateReload() {
    return vi
        .spyOn(performance, 'getEntriesByType')
        .mockReturnValue([
            { type: 'reload', name: window.location.href },
        ] as unknown as PerformanceEntryList);
}

function mountForm(extra: Record<string, unknown> = {}) {
    return mount(InstrumentForm, {
        global: { stubs },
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
    inertia.page = samplePage();
    window.sessionStorage.clear();
    window.history.replaceState({}, '', RETURN_URL);
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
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
        returnFromProfile();

        const wrapper = mountForm({
            profileRequirement: null,
            domains: [{ id: 7, label: 'Conhecimento' }],
        });

        expect(title(wrapper)).toBe('Teste 1');
        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
        // H: não é consumido — fica até ser guardado, descartado ou expirar.
        expect(instrumentDraft('class-b', OWNER)).not.toBeNull();

        // Recuperado não é guardado: sair continua a perguntar.
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const before = inertia.beforeHandlers.at(-1) as BeforeHandler;
        expect(before({ detail: { visit: { method: 'get' } } })).toBe(false);
        confirm.mockRestore();

        await wrapper
            .get('[data-test="restored-draft-notice"] button')
            .trigger('click');

        expect(title(wrapper)).toBe('');
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
    });

    it('recarregar a página com o rascunho recuperado não o perde, nem o que se escreveu depois (H)', async () => {
        returnFromProfile();

        const first = mountForm({ profileRequirement: null });
        await first.get('#quick-title').setValue('Teste 1 revisto');
        await nextTick();
        // De volta à tarefa: cumpriu-se.
        expect(pendingTask(OWNER)).toBeNull();

        // Um recarregamento não desmonta o componente: monta-se outro de raiz,
        // num documento que o browser diz ter sido recarregado.
        simulateReload();
        const reloaded = mountForm({ profileRequirement: null });

        expect(title(reloaded)).toBe('Teste 1 revisto');
        expect(
            reloaded.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(true);
        first.unmount();
    });

    it('guardar o elemento apaga o rascunho', async () => {
        returnFromProfile();
        inertia.submit.mockImplementation((_method, _url, options) => {
            options.onSuccess?.({ props: {} });
            options.onFinish?.();
        });

        const wrapper = mountForm({ profileRequirement: null });
        const save = wrapper
            .findAll('button')
            .find((button) =>
                button.text().includes('Guardar e continuar depois'),
            )!;
        await save.trigger('click');

        expect(inertia.submit).toHaveBeenCalled();
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
    });

    it('falha de ligação ao sair para o perfil: nenhuma tarefa em espera, e ao reabrir só se oferece o texto (I, N1)', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date(2026, 11, 23, 14, 32));
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Rascunho órfão');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        // A visita arranca e falha na rede: nunca chega ao destino.
        lastVisitOptions().onStart?.();
        lastVisitOptions().onFinish?.();
        await nextTick();

        expect(pendingTask(OWNER)).toBeNull();
        // O trabalho fica — no ecrã e no separador —, mas não para recuperar sozinho.
        expect(title(wrapper)).toBe('Rascunho órfão');
        expect(storedInstrumentDraft('class-b', OWNER)?.resume).toBe(false);

        // Mais tarde, o professor sai sem guardar e volta a «Novo elemento».
        wrapper.unmount();
        const reopened = mountForm();

        expect(title(reopened)).toBe('');
        expect(
            reopened.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
        expect(
            reopened.get('[data-test="offered-draft-notice"]').text(),
        ).toContain('Há um texto por guardar de 14:32.');

        await reopened
            .get('[data-test="offered-draft-recover"]')
            .trigger('click');

        expect(title(reopened)).toBe('Rascunho órfão');
        expect(
            reopened.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
        expect(
            reopened.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(true);
        // Recuperado a pedido, passa a estar protegido contra recarregamentos.
        expect(storedInstrumentDraft('class-b', OWNER)?.resume).toBe(true);
    });

    it('o texto oferecido pode ser descartado sem tocar no formulário', async () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        const wrapper = mountForm({ profileRequirement: null });
        await wrapper.get('#quick-title').setValue('Outro');
        await wrapper
            .get('[data-test="offered-draft-discard"]')
            .trigger('click');

        expect(title(wrapper)).toBe('Outro');
        expect(instrumentDraft('class-b', OWNER)).toBeNull();
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
    });

    it('um texto oferecido de ontem diz «de ontem»; com mais de 24 h já não aparece', () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date(2026, 11, 22, 18, 5));
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        vi.setSystemTime(new Date(2026, 11, 23, 8, 0));
        const yesterday = mountForm({ profileRequirement: null });
        expect(
            yesterday.get('[data-test="offered-draft-notice"]').text(),
        ).toContain('Há um texto por guardar de ontem, 18:05.');
        yesterday.unmount();

        vi.setSystemTime(
            new Date(2026, 11, 22, 18, 5).getTime() + PROFILE_TASK_TTL_MS + 1,
        );
        const expired = mountForm({ profileRequirement: null });
        expect(
            expired.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
        expect(window.sessionStorage.length).toBe(0);
    });

    it('visita cancelada a caminho do perfil: sem tarefa, e o rascunho só se oferece', async () => {
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        lastVisitOptions().onStart?.();
        lastVisitOptions().onCancel?.();
        lastVisitOptions().onFinish?.();

        expect(pendingTask(OWNER)).toBeNull();
        expect(storedInstrumentDraft('class-b', OWNER)?.resume).toBe(false);
    });

    it('a saída que chega ao perfil deixa o rascunho pronto a recuperar sozinho no regresso', async () => {
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        lastVisitOptions().onStart?.();
        lastVisitOptions().onSuccess?.();
        // A página muda antes de a visita acabar (ou depois): não muda nada.
        wrapper.unmount();
        lastVisitOptions().onFinish?.();

        expect(pendingTask(OWNER)?.has_draft).toBe(true);
        expect(storedInstrumentDraft('class-b', OWNER)?.resume).toBe(true);

        const back = mountForm({ profileRequirement: null });
        expect(title(back)).toBe('Teste 1');
    });

    it('sair do formulário recuperado sem guardar: ao reabrir, só se oferece', async () => {
        returnFromProfile();

        const wrapper = mountForm({ profileRequirement: null });
        expect(title(wrapper)).toBe('Teste 1');
        wrapper.unmount();

        const reopened = mountForm({ profileRequirement: null });
        expect(title(reopened)).toBe('');
        expect(
            reopened.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(true);
    });

    it('dois formulários da mesma turma: a saída falhada de um não cria tarefa nem preenche o outro', async () => {
        const first = mountForm();
        await first.get('#quick-title').setValue('Do primeiro');
        await first
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        lastVisitOptions().onStart?.();
        lastVisitOptions().onFinish?.();

        const second = mountForm();

        expect(pendingTask(OWNER)).toBeNull();
        expect(title(second)).toBe('');
        expect(
            second.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
        expect(title(first)).toBe('Do primeiro');
    });

    it('o rascunho de uma turma não aparece no formulário de outra', () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER, { resume: true });

        const wrapper = mountForm({
            schoolClass: { ulid: 'class-c', label: '8.º C' },
            submitUrl: '/classes/class-c/instruments',
            profileRequirement: null,
        });

        expect(title(wrapper)).toBe('');
        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
        expect(instrumentDraft('class-b', OWNER)).not.toBeNull();
    });

    it('noutra organização, o rascunho não aparece e é apagado (G)', () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER, { resume: true });
        inertia.page.props.auth.organization.ulid = 'org-b';

        const wrapper = mountForm({ profileRequirement: null });

        expect(title(wrapper)).toBe('');
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
        expect(window.sessionStorage.length).toBe(0);
    });

    it('se a organização mudar com o formulário aberto, o rascunho não passa para a outra (G)', async () => {
        returnFromProfile();
        const wrapper = mountForm({ profileRequirement: null });

        inertia.page.props.auth.organization.ulid = 'org-b';
        await wrapper.get('#quick-title').setValue('Já noutra organização');
        await nextTick();

        const otherOrganization = storageOwner({
            user: { id: 7 },
            organization: { ulid: 'org-b' },
        });
        expect(instrumentDraft('class-b', otherOrganization)).toBeNull();
        expect(window.sessionStorage.length).toBe(0);
    });

    it('depois de terminar a sessão, o formulário não tem nada a recuperar nem a oferecer', () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER, { resume: true });
        forgetProfileTasks();

        const wrapper = mountForm({ profileRequirement: null });

        expect(title(wrapper)).toBe('');
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);
    });

    it('O4: sem mexer nos domínios, o que falta é uma indicação neutra; depois de mexer, é erro', async () => {
        const wrapper = mountForm({
            profileRequirement: null,
            domains: [{ id: 7, label: 'Conhecimento' }],
        });

        expect(
            wrapper.get('[data-test="quick-structure-hint"]').text(),
        ).toContain(
            'Para preparar a grelha de correção, escolha pelo menos um domínio',
        );
        expect(
            wrapper.find('[data-test="quick-structure-error"]').exists(),
        ).toBe(false);

        const checkbox = wrapper.get('input[type="checkbox"][value="7"]');
        await checkbox.setValue(true);
        await checkbox.setValue(false);

        expect(
            wrapper.find('[data-test="quick-structure-hint"]').exists(),
        ).toBe(false);
        expect(
            wrapper.get('[data-test="quick-structure-error"]').classes(),
        ).toContain('text-red-900');
    });

    it('O4: o rascunho recuperado não chega como erro', () => {
        returnFromProfile();

        const wrapper = mountForm({
            profileRequirement: null,
            domains: [{ id: 7, label: 'Conhecimento' }],
        });

        expect(
            wrapper.find('[data-test="quick-structure-error"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="quick-structure-hint"]').exists(),
        ).toBe(true);
    });

    it('M2: sem a tarefa em espera, um rascunho marcado para regressar só se oferece', () => {
        // Chegou ao perfil (resume) mas a tarefa já não existe: cancelada,
        // expirada, ou o professor voltou por outro caminho.
        saveInstrumentDraft('class-b', DRAFT, OWNER, { resume: true });

        const wrapper = mountForm({ profileRequirement: null });

        expect(title(wrapper)).toBe('');
        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(true);
    });

    it('M2: a tarefa de outra página da turma não recupera sozinho o formulário', () => {
        returnFromProfile();
        window.history.replaceState(
            {},
            '',
            '/classes/class-b/instruments/create-outro',
        );

        const wrapper = mountForm({ profileRequirement: null });

        expect(title(wrapper)).toBe('');
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(true);
        expect(pendingTask(OWNER)).not.toBeNull();
    });

    it('M1: recuperar com algo já escrito pede confirmação, e «Manter o que escrevi» não toca em nada', async () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        const wrapper = mountForm({ profileRequirement: null });
        await wrapper.get('#quick-title').setValue('Escrito agora');
        await wrapper
            .get('[data-test="offered-draft-recover"]')
            .trigger('click');

        expect(wrapper.text()).toContain(
            'Recuperar substitui o que escreveu agora. Continuar?',
        );
        expect(title(wrapper)).toBe('Escrito agora');

        await wrapper.get('[data-test="offered-draft-keep"]').trigger('click');

        expect(title(wrapper)).toBe('Escrito agora');
        expect(wrapper.find('[data-test="offered-draft-keep"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(true);
        expect(instrumentDraft('class-b', OWNER)).not.toBeNull();

        await wrapper
            .get('[data-test="offered-draft-recover"]')
            .trigger('click');
        await wrapper
            .get('[data-test="offered-draft-replace"]')
            .trigger('click');

        expect(title(wrapper)).toBe('Teste 1');
    });

    it('M1: com o formulário em branco, recuperar não pergunta', async () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        const wrapper = mountForm({ profileRequirement: null });
        await wrapper
            .get('[data-test="offered-draft-recover"]')
            .trigger('click');

        expect(
            wrapper.find('[data-test="offered-draft-replace"]').exists(),
        ).toBe(false);
        expect(title(wrapper)).toBe('Teste 1');
    });

    it('P1: depois de «Terminar sessão», o formulário a desmontar ou a sincronizar não volta a gravar', async () => {
        returnFromProfile();
        const wrapper = mountForm({ profileRequirement: null });

        forgetProfileTasks();
        await wrapper.get('#quick-title').setValue('Depois de sair');
        await nextTick();
        wrapper.unmount();

        expect(window.sessionStorage.length).toBe(0);
    });

    it('P1: depois de «Terminar sessão», um gesto do professor volta a guardar', async () => {
        forgetProfileTasks();
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Nova sessão');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Nova sessão');
    });

    it('P3: um formulário reaproveitado para outra turma não grava na chave errada', async () => {
        returnFromProfile();
        const wrapper = mountForm({ profileRequirement: null });

        await wrapper.setProps({
            schoolClass: { ulid: 'class-c', label: '8.º C' },
        });
        await wrapper.get('#quick-title').setValue('Já é a 8.º C');
        await nextTick();

        expect(instrumentDraft('class-c', OWNER)).toBeNull();
        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Teste 1');
    });

    it('B4: o erro da estrutura é anunciado (role="alert")', async () => {
        const wrapper = mountForm({
            profileRequirement: null,
            domains: [{ id: 7, label: 'Conhecimento' }],
        });
        const checkbox = wrapper.get('input[type="checkbox"][value="7"]');
        await checkbox.setValue(true);
        await checkbox.setValue(false);

        expect(
            wrapper
                .get('[data-test="quick-structure-error"]')
                .attributes('role'),
        ).toBe('alert');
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

    it('BAIXA: um «reload» de outro URL não recupera sozinho um rascunho marcado para regressar', () => {
        // Sem a tarefa em espera; o documento foi recarregado noutra página e
        // o formulário chegou depois, por uma visita Inertia.
        saveInstrumentDraft('class-b', DRAFT, OWNER, { resume: true });
        vi.spyOn(performance, 'getEntriesByType').mockReturnValue([
            {
                type: 'reload',
                name: `${window.location.origin}/assessment-profiles`,
            },
        ] as unknown as PerformanceEntryList);

        const wrapper = mountForm({ profileRequirement: null });

        expect(title(wrapper)).toBe('');
        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(true);
    });

    it('MÉDIA: com um texto oferecido e outro escrito agora, «Criar o perfil» pergunta antes de o substituir', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date(2026, 11, 23, 14, 32));
        saveInstrumentDraft('class-b', DRAFT, OWNER);
        vi.setSystemTime(new Date(2026, 11, 23, 15, 10));

        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Escrito agora');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        // Ainda não saiu, e o texto oferecido continua como estava.
        expect(inertia.visit).not.toHaveBeenCalled();
        expect(
            wrapper.get('[data-test="offered-draft-leave-message"]').text(),
        ).toBe(
            'Já existe um texto por guardar de 14:32. Guardar o que escreveu agora substitui-o.',
        );
        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Teste 1');

        await wrapper
            .get('[data-test="offered-draft-leave-replace"]')
            .trigger('click');

        expect(inertia.visit).toHaveBeenCalledWith(
            '/assessment-profiles/create',
            expect.any(Object),
        );
        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Escrito agora');
        expect(
            wrapper.find('[data-test="offered-draft-leave-message"]').exists(),
        ).toBe(false);
    });

    it('MÉDIA: «Recuperar o anterior» traz o texto oferecido, não sai, e a saída seguinte já não pergunta', async () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Escrito agora');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        await wrapper
            .get('[data-test="offered-draft-leave-recover"]')
            .trigger('click');

        expect(inertia.visit).not.toHaveBeenCalled();
        expect(title(wrapper)).toBe('Teste 1');
        expect(
            wrapper.find('[data-test="offered-draft-leave-message"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="offered-draft-notice"]').exists(),
        ).toBe(false);

        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(
            wrapper.find('[data-test="offered-draft-leave-message"]').exists(),
        ).toBe(false);
        expect(inertia.visit).toHaveBeenCalledOnce();
        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Teste 1');
    });

    it('MÉDIA: fechar a pergunta (Esc, fora) não sai nem substitui nada', async () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Escrito agora');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');
        (
            wrapper.vm as unknown as {
                $: { setupState: { confirmRecoverOpen: boolean } };
            }
        ).$.setupState.confirmRecoverOpen = false;
        await nextTick();

        expect(inertia.visit).not.toHaveBeenCalled();
        expect(title(wrapper)).toBe('Escrito agora');
        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Teste 1');
    });

    it('MÉDIA: com um texto oferecido e o formulário em branco, sair não pergunta e o texto oferecido segue com a tarefa', async () => {
        saveInstrumentDraft('class-b', DRAFT, OWNER);

        const wrapper = mountForm();
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(
            wrapper.find('[data-test="offered-draft-leave-message"]').exists(),
        ).toBe(false);
        expect(inertia.visit).toHaveBeenCalledOnce();
        // Nada se perdeu: o que estava oferecido é o rascunho da tarefa.
        expect(
            instrumentDraft<{ form: { title: string } }>('class-b', OWNER)?.form
                .title,
        ).toBe('Teste 1');
    });

    it('G: o rascunho leva o nome da turma, para o aviso antes de mudar de organização', async () => {
        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Teste 1');
        await wrapper
            .get('[data-test="profile-requirement-create"]')
            .trigger('click');

        expect(
            instrumentDraft<{ class_label: string }>('class-b', OWNER)
                ?.class_label,
        ).toBe('7.º B');
    });
});

describe('o rascunho recuperado e a partilha escolhida (?partilha=)', () => {
    it('não aplica a partilha por cima de um rascunho recuperado, nem o grava por cima', async () => {
        returnFromProfile();
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(JSON.stringify({ notes: {} }), {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' },
                    }),
            ),
        );

        const wrapper = mountForm({
            profileRequirement: null,
            preselectedShare: 'share-1',
            sharedInstruments: [
                {
                    ulid: 'colleague-instrument',
                    share_ulid: 'share-1',
                    shared_by_name: 'Colega Fictícia',
                    subject_label: 'Português',
                    title: 'Teste da colega',
                    applied_on: '2026-10-05',
                    total_points: 100,
                    allow_bonus: false,
                    items: [
                        {
                            ulid: 'q9',
                            has_criterion_note: false,
                            code: 'Q1',
                            label: 'Da colega',
                            points_possible: 100,
                            is_bonus: false,
                            domains: [],
                        },
                    ],
                },
            ],
        });
        await flushPromises();
        await nextTick();

        // O rascunho fica, com a faixa a dizê-lo; a partilha não lhe passou por cima.
        expect(title(wrapper)).toBe('Teste 1');
        expect(
            wrapper.find('[data-test="restored-draft-notice"]').exists(),
        ).toBe(true);
        expect(
            storedInstrumentDraft<typeof DRAFT>('class-b', OWNER)?.draft.form
                .title,
        ).toBe('Teste 1');
        vi.unstubAllGlobals();
    });
});

describe('o rascunho enquanto se copiam os comentários importados', () => {
    type StoredForm = {
        title: string;
        items: { code: string; criterion_note?: string }[];
    };

    function source() {
        return {
            ulid: 'src-1',
            title: 'Apresentações orais',
            class_label: '7.º A',
            applied_on: '2026-10-01',
            total_points: 20,
            allow_bonus: false,
            items: [
                { ulid: 'src-q1', has_criterion_note: true, group_index: 0, code: 'Q1', label: '', points_possible: 10, is_bonus: false, domains: [] },
                { ulid: 'src-q2', has_criterion_note: false, group_index: 0, code: 'Q2', label: '', points_possible: 10, is_bonus: false, domains: [] },
            ],
        };
    }

    function stored(): StoredForm | undefined {
        return storedInstrumentDraft<{ form: StoredForm }>('class-b', OWNER)?.draft.form;
    }

    /** Recupera o rascunho (fica ligado) e importa, com a resposta das notas segura. */
    async function importWhileHeld() {
        let release: (reply: Response) => void = () => undefined;
        let fail: (error: Error) => void = () => undefined;
        vi.stubGlobal(
            'fetch',
            vi.fn(
                () =>
                    new Promise<Response>((resolve, reject) => {
                        release = resolve;
                        fail = reject;
                    }),
            ),
        );
        returnFromProfile();
        const wrapper = mountForm({ profileRequirement: null, importableInstruments: [source()] });
        expect(title(wrapper)).toBe('Teste 1');

        await wrapper.get('[data-testid="import-select"]').setValue('src-1');
        await wrapper
            .findAll('button')
            .find((button) => button.text().includes('Importar questões'))!
            .trigger('click');
        await nextTick();

        return { wrapper, release: (reply: Response) => release(reply), fail: (error: Error) => fail(error) };
    }

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('um recarregamento a meio da cópia encontra o rascunho anterior intacto, nunca as questões sem os comentários', async () => {
        const { wrapper } = await importWhileHeld();

        // A importação está no ecrã, mas o rascunho gravado continua o de antes.
        const onScreen = (wrapper.vm as unknown as { $: { setupState: { form: StoredForm } } }).$.setupState.form;
        expect(onScreen.title).toBe('Apresentações orais');
        expect(stored()?.title).toBe('Teste 1');
        expect(stored()?.items.map((item) => item.code)).toEqual(['Q1']);

        // Sair (ou recarregar) aborta a leitura; o rascunho continua o de antes.
        wrapper.unmount();
        expect(stored()?.title).toBe('Teste 1');

        simulateReload();
        const reloaded = mountForm({ profileRequirement: null, importableInstruments: [source()] });
        expect(title(reloaded)).toBe('Teste 1');
    });

    it('quando os comentários chegam, o rascunho passa a ter a importação completa', async () => {
        const { release } = await importWhileHeld();

        release(new Response(JSON.stringify({ notes: { 'src-q1': 'Audibilidade 5 + dicção 5' } }), { status: 200 }));
        await flushPromises();

        expect(stored()?.title).toBe('Apresentações orais');
        expect(stored()?.items.map((item) => [item.code, item.criterion_note])).toEqual([
            ['Q1', 'Audibilidade 5 + dicção 5'],
            ['Q2', ''],
        ]);
    });

    it('se a leitura falhar, o rascunho fica com a importação sem comentários e o aviso continua à vista', async () => {
        const { wrapper, fail } = await importWhileHeld();

        fail(new Error('rede'));
        await flushPromises();

        expect(wrapper.get('[data-testid="import-note"]').text()).toContain(
            'Os critérios de correção das questões não foram copiados: não foi possível lê-los. O resto foi importado.',
        );
        expect(stored()?.title).toBe('Apresentações orais');
        expect(stored()?.items.map((item) => [item.code, item.criterion_note])).toEqual([
            ['Q1', ''],
            ['Q2', ''],
        ]);
    });
});
