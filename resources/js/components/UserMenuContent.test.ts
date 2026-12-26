import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { recordConfirmedSummary } from '@/lib/confirmedSummaries';
import { organizationSwitchPrompt } from '@/lib/organizationSwitchGuard';
import { instrumentDraft, pendingTask, rememberPendingTask, saveInstrumentDraft, storageOwner } from '@/lib/profileRequirement';
import { supportSessionDraftKey } from '@/lib/supportSessionDraft';
import type { Auth, Organization, User } from '@/types';
import UserMenuContent from './UserMenuContent.vue';

const mocks = vi.hoisted(() => ({
    auth: null as unknown as Auth,
    post: vi.fn(),
    started: [] as Array<(event: { detail: { visit: { url: URL } } }) => void>,
}));

/** O pedido parte mesmo: é o evento `start` do Inertia, depois de qualquer guarda. */
function visitStarts(path: string): void {
    for (const listener of [...mocks.started]) {
        listener({ detail: { visit: { url: new URL(path, window.location.origin) } } });
    }
}

vi.mock('@inertiajs/vue3', () => ({
    // Inertia resolves an object `href` (a Wayfinder route definition) down to
    // its url. The stub has to as well, or every assertion below reads
    // "[object Object]" and the test proves nothing about where the link goes.
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => {
            const href = attrs.href as string | { url: string } | undefined;

            return h(
                'a',
                { ...attrs, href: typeof href === 'object' && href !== null ? href.url : href },
                slots.default?.(),
            );
        },
    }),
    router: {
        post: mocks.post,
        flushAll: vi.fn(),
        on: (_: string, listener: (typeof mocks.started)[number]) => {
            mocks.started.push(listener);

            return () => mocks.started.splice(mocks.started.indexOf(listener), 1);
        },
    },
    usePage: () => ({ props: mocks }),
}));

// Reka's dropdown primitives need a menu root in context, which this component
// never provides — it IS the content. Flatten them; the assertions are about
// which entries exist and where they point, not about menu mechanics.
vi.mock('@/components/ui/dropdown-menu', () => {
    const passthrough = (tag: string) =>
        // Only the click goes through: the organization entries switch on it.
        defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h(tag, { onClick: attrs.onClick }, slots.default?.()) });

    return {
        DropdownMenuGroup: passthrough('div'),
        DropdownMenuItem: passthrough('div'),
        DropdownMenuLabel: passthrough('div'),
        DropdownMenuSeparator: passthrough('hr'),
    };
});

vi.mock('@/components/UserInfo.vue', () => ({
    default: defineComponent({ props: ['user', 'showEmail'], setup: () => () => h('span') }),
}));

const user: User = {
    id: 1,
    name: 'Nelson Matias',
    email: 'nelson@example.test',
    email_verified_at: '2026-08-01T00:00:00Z',
    created_at: '2026-08-01T00:00:00Z',
    updated_at: '2026-08-01T00:00:00Z',
};

const personalOrganization: Organization = { ulid: 'ORG1', name: 'A minha conta', type: 'personal', is_owner: true };
const institution: Organization = { ulid: 'ORG2', name: 'Escola Secundária X', type: 'institutional', is_owner: true };

const wrappers: VueWrapper[] = [];

function mountMenu(auth: Partial<Auth> = {}) {
    mocks.auth = {
        user,
        is_platform_admin: false,
        is_support_technician: false,
        can_view_usage_insights: false,
        organization: personalOrganization,
        organizations: [personalOrganization],
        ...auth,
    };

    const wrapper = mount(UserMenuContent, { props: { user } });

    wrappers.push(wrapper);

    return wrapper;
}

function backofficeLink(wrapper: VueWrapper) {
    return wrapper.find('[data-test="platform-admin-link"]');
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('UserMenuContent — platform backoffice entry point', () => {
    it('offers «Administração da plataforma» to a platform admin, pointing at /admin', () => {
        const wrapper = mountMenu({ is_platform_admin: true });

        const link = backofficeLink(wrapper);

        expect(link.exists()).toBe(true);
        expect(link.text()).toContain('Administração da plataforma');
        // The canonical route (admin.accounts.index), resolved through Wayfinder
        // rather than a literal typed into the template.
        expect(link.attributes('href')).toBe('/admin');
    });

    it('never shows it to an ordinary teacher', () => {
        const wrapper = mountMenu({ is_platform_admin: false });

        expect(backofficeLink(wrapper).exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Administração da plataforma');
        expect(wrapper.findAll('a').some((anchor) => anchor.attributes('href') === '/admin')).toBe(false);
    });

    /**
     * The likeliest way to get this wrong: owning an institutional organization
     * looks like administration, and the sidebar even calls one of its modules
     * «Administração Institucional». Neither fact touches the platform.
     */
    it('never shows it to an institutional administrator who lacks the flag', () => {
        const wrapper = mountMenu({
            is_platform_admin: false,
            organization: institution,
            organizations: [personalOrganization, institution],
        });

        expect(backofficeLink(wrapper).exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Administração da plataforma');
    });

    it('does not borrow the tenant module\'s wording', () => {
        const wrapper = mountMenu({ is_platform_admin: true });

        // «Administração Institucional» is a module of the organization and
        // belongs to the sidebar, not here. The two labels must stay tellable
        // apart at a glance.
        expect(wrapper.text()).not.toContain('Administração Institucional');
    });

    it('keeps the entries the menu already had', () => {
        const wrapper = mountMenu({ is_platform_admin: true });

        expect(wrapper.text()).toContain('Configurações');
        expect(wrapper.find('[data-test="logout-button"]').exists()).toBe(true);
    });
});

describe('UserMenuContent — Central de Ajuda entry', () => {
    function helpLink(wrapper: VueWrapper) {
        return wrapper.find('[data-test="help-link"]');
    }

    it('offers «Central de Ajuda», pointing at /help, to an ordinary teacher on any plan', () => {
        const wrapper = mountMenu({ is_platform_admin: false });

        const link = helpLink(wrapper);

        expect(link.exists()).toBe(true);
        expect(link.text()).toContain('Central de Ajuda');
        // The canonical route (help.index), resolved through Wayfinder rather
        // than a literal typed into the template.
        expect(link.attributes('href')).toBe('/help');
    });

    it('offers it just the same to a platform admin', () => {
        const wrapper = mountMenu({ is_platform_admin: true });

        expect(helpLink(wrapper).exists()).toBe(true);
    });

    it('offers it just the same to an institutional organization owner', () => {
        const wrapper = mountMenu({ organization: institution, organizations: [personalOrganization, institution] });

        expect(helpLink(wrapper).exists()).toBe(true);
    });

    it('sits its own group, between «Configurações» and the platform-admin block', () => {
        const wrapper = mountMenu({ is_platform_admin: true });
        const html = wrapper.html();

        const settingsIndex = html.indexOf('Configurações');
        const helpEntryIndex = html.indexOf('Central de Ajuda');
        const adminIndex = html.indexOf('Administração da plataforma');

        expect(settingsIndex).toBeGreaterThan(-1);
        expect(helpEntryIndex).toBeGreaterThan(settingsIndex);
        expect(adminIndex).toBeGreaterThan(helpEntryIndex);
    });
});

describe('UserMenuContent — saída de sessão', () => {
    it('apaga os rascunhos dos comentários sobre alunos, que estão em claro neste separador', async () => {
        window.sessionStorage.setItem('lapis:comment-draft:/instruments/i/students/e/comment', '{"owner":"1:ORG1","text":"x","savedAt":""}');
        window.sessionStorage.setItem('outra-coisa', 'fica');

        const wrapper = mountMenu();

        await wrapper.find('[data-test="logout-button"]').trigger('click');

        // No clique ainda pode haver uma guarda a perguntar: nada se apaga.
        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).not.toBeNull();

        visitStarts('/logout');

        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).toBeNull();
        expect(window.sessionStorage.getItem('outra-coisa')).toBe('fica');
        window.sessionStorage.clear();
    });
});

describe('UserMenuContent — texto dos sumários confirmados', () => {
    it('apaga o texto dos sumários só quando a saída arranca', async () => {
        recordConfirmedSummary('aula-1', 'Texto do sumário', 2);

        await mountMenu().get('[data-test="logout-button"]').trigger('click');

        expect(window.sessionStorage.getItem('lapis.lessons.confirmedSummaries')).toContain('Texto do sumário');

        visitStarts('/logout');

        expect(window.sessionStorage.getItem('lapis.lessons.confirmedSummaries')).toBeNull();
        window.sessionStorage.clear();
    });
});

describe('UserMenuContent — rascunhos das sessões de apoio', () => {
    it('apaga as observações sobre alunos só quando a saída arranca', async () => {
        const key = supportSessionDraftKey(1, 'sessao-1');
        window.sessionStorage.setItem(key, '{"summary":"Observação","participants":{}}');
        window.sessionStorage.setItem('outra-coisa', 'fica');

        await mountMenu().get('[data-test="logout-button"]').trigger('click');

        expect(window.sessionStorage.getItem(key)).not.toBeNull();

        visitStarts('/logout');

        expect(window.sessionStorage.getItem(key)).toBeNull();
        expect(window.sessionStorage.getItem('outra-coisa')).toBe('fica');
        window.sessionStorage.clear();
    });
});

describe('UserMenuContent — troca de organização', () => {
    it('apaga os rascunhos dos comentários antes de trocar de organização', async () => {
        window.sessionStorage.setItem('lapis:comment-draft:/instruments/i/students/e/comment', '{"owner":"1:ORG1","text":"x","savedAt":""}');

        const wrapper = mountMenu({ organizations: [personalOrganization, institution] });
        const target = wrapper.findAll('div').filter((candidate) => candidate.text().includes('Escola Secundária X')).at(-1)!;

        await target.trigger('click');
        visitStarts('/organizations/switch');

        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).toBeNull();
    });
});

describe('UserMenuContent — terminar sessão', () => {
    it('apaga a tarefa em espera do perfil e os rascunhos do elemento (F1)', async () => {
        const owner = storageOwner({ user: { id: 1 }, organization: { ulid: 'ORG1' } });
        rememberPendingTask(
            {
                class_ulid: 'class-b',
                class_label: '7.º B',
                return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
                return_url: '/classes/class-b/instruments/create',
                has_draft: true,
            },
            owner,
        );
        saveInstrumentDraft('class-b', { title: 'Teste 1' }, owner);
        window.sessionStorage.setItem('outra-chave', '1');

        await mountMenu().get('[data-test="logout-button"]').trigger('click');
        visitStarts('/logout');

        expect(pendingTask(owner)).toBeNull();
        expect(instrumentDraft('class-b', owner)).toBeNull();
        expect(window.sessionStorage.getItem('outra-chave')).toBe('1');
        window.sessionStorage.clear();
    });
});

describe('UserMenuContent — mudar de organização (G)', () => {
    const owner = storageOwner({ user: { id: 1 }, organization: { ulid: 'ORG1' } });

    function institutionEntry(wrapper: VueWrapper) {
        return wrapper.findAll('div').find((element) => element.text() === 'Escola Secundária X')!;
    }

    afterEach(() => {
        mocks.post.mockClear();
        organizationSwitchPrompt.open = false;
        organizationSwitchPrompt.proceed = null;
        organizationSwitchPrompt.hosts = 0;
        window.sessionStorage.clear();
    });

    it('sem trabalho por guardar, muda logo, como sempre', async () => {
        const wrapper = mountMenu({ organizations: [personalOrganization, institution] });

        await institutionEntry(wrapper).trigger('click');

        expect(mocks.post).toHaveBeenCalledWith('/organizations/switch', { organization: 'ORG2' });
    });

    it('com um rascunho do elemento de avaliação por guardar, pergunta primeiro e só muda com «Mudar na mesma»', async () => {
        organizationSwitchPrompt.hosts = 1;
        saveInstrumentDraft('class-b', { class_label: '7.º B' }, owner);
        const wrapper = mountMenu({ organizations: [personalOrganization, institution] });

        await institutionEntry(wrapper).trigger('click');

        expect(mocks.post).not.toHaveBeenCalled();
        expect(organizationSwitchPrompt.open).toBe(true);
        expect(organizationSwitchPrompt.classLabel).toBe('7.º B');

        organizationSwitchPrompt.proceed?.();
        expect(mocks.post).toHaveBeenCalledWith('/organizations/switch', { organization: 'ORG2' });
        // O rascunho não passa para a outra organização: fica do seu dono.
        expect(instrumentDraft('class-b', storageOwner({ user: { id: 1 }, organization: { ulid: 'ORG2' } }))).toBeNull();
    });

    it('os rascunhos de comentários só se apagam se mudar mesmo: «Ficar» mantém-nos, «Mudar na mesma» apaga-os', async () => {
        const commentKey = 'lapis:comment-draft:/instruments/i/students/e/comment';
        organizationSwitchPrompt.hosts = 1;
        saveInstrumentDraft('class-b', { class_label: '7.º B' }, owner);
        window.sessionStorage.setItem(commentKey, '{"owner":"1:ORG1","text":"x","savedAt":""}');
        const wrapper = mountMenu({ organizations: [personalOrganization, institution] });

        await institutionEntry(wrapper).trigger('click');

        // A pergunta está aberta e o professor ainda não respondeu (ou escolheu ficar).
        expect(organizationSwitchPrompt.open).toBe(true);
        expect(mocks.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(commentKey)).not.toBeNull();

        organizationSwitchPrompt.proceed?.();

        expect(mocks.post).toHaveBeenCalledWith('/organizations/switch', { organization: 'ORG2' });
        visitStarts('/organizations/switch');
        expect(window.sessionStorage.getItem(commentKey)).toBeNull();
    });

    it('a organização atual não pergunta nem muda', async () => {
        organizationSwitchPrompt.hosts = 1;
        saveInstrumentDraft('class-b', { class_label: '7.º B' }, owner);
        const wrapper = mountMenu({ organizations: [personalOrganization, institution] });

        await wrapper.findAll('div').find((element) => element.text() === 'A minha conta')!.trigger('click');

        expect(mocks.post).not.toHaveBeenCalled();
        expect(organizationSwitchPrompt.open).toBe(false);
    });
});
