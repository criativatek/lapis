import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { remainingStorageKeys, seedTeacherStorage } from '@/testing/teacherStorage';
import AdminLayout from './AdminLayout.vue';

const auth = vi.hoisted(() => ({ user: { name: 'Nelson Matias' }, can_view_usage_insights: false }));
const shared = vi.hoisted(() => ({ adminAlerts: undefined as { closureIncidents?: number } | undefined }));

vi.mock('@inertiajs/vue3', () => ({
    // Same reason as UserMenuContent.test.ts: resolve a Wayfinder route
    // definition to its url, exactly as the real Link does.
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
    router: { post: vi.fn() },
    usePage: () => ({ props: { auth, adminAlerts: shared.adminAlerts }, url: '/admin' }),
}));

vi.mock('@/components/ui/sonner', () => ({
    Toaster: defineComponent({ setup: () => () => h('div') }),
}));

const wrappers: VueWrapper[] = [];

function mountLayout() {
    const wrapper = mount(AdminLayout);

    wrappers.push(wrapper);

    return wrapper;
}

function linkTo(wrapper: VueWrapper, label: string) {
    return wrapper.findAll('a').find((anchor) => anchor.text().includes(label));
}

afterEach(() => {
    auth.can_view_usage_insights = false;
    shared.adminAlerts = undefined;
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('AdminLayout — the way back into the application', () => {
    it('offers «Voltar ao Lapispro», pointing at the dashboard', () => {
        const wrapper = mountLayout();

        const link = wrapper.find('[data-test="back-to-app"]');

        expect(link.exists()).toBe(true);
        expect(link.text()).toContain('Voltar ao Lapispro');
        expect(link.attributes('href')).toBe('/dashboard');
    });

    it('no longer calls it «Voltar à app»', () => {
        expect(mountLayout().text()).not.toContain('Voltar à app');
    });
});

describe('AdminLayout — the backoffice keeps its own navigation', () => {
    it('still lists Contas, Nova conta and Email (SMTP)', () => {
        const wrapper = mountLayout();

        expect(linkTo(wrapper, 'Contas')?.attributes('href')).toBe('/admin');
        expect(linkTo(wrapper, 'Nova conta')?.attributes('href')).toBe('/admin/accounts/create');
        expect(linkTo(wrapper, 'Email (SMTP)')?.attributes('href')).toBe('/admin/settings');
    });

    it('marks Contas as the active entry on /admin', () => {
        const wrapper = mountLayout();

        expect(linkTo(wrapper, 'Contas')?.classes()).toContain('bg-accent');
    });
});

describe('AdminLayout — «Utilização» é para quem tem a autorização própria', () => {
    it('does not list it without can_view_usage_insights', () => {
        expect(linkTo(mountLayout(), 'Utilização')).toBeUndefined();
    });

    it('lists it, pointing at /admin/usage, when the flag is on', () => {
        auth.can_view_usage_insights = true;

        expect(linkTo(mountLayout(), 'Utilização')?.attributes('href')).toBe('/admin/usage');
    });
});

describe('AdminLayout — saída de sessão', () => {
    it('apaga os rascunhos dos comentários sobre alunos antes de sair', async () => {
        window.sessionStorage.setItem('lapis:comment-draft:/instruments/i/students/e/comment', '{"owner":"1:ORG1","text":"x","savedAt":""}');

        const logoutButton = mountLayout().findAll('button').find((button) => button.text().includes('Terminar sessão'))!;

        await logoutButton.trigger('click');

        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).toBeNull();
    });
});

describe('AdminLayout — saída de sessão apaga todo o trabalho do separador', () => {
    it('incluindo a última pesquisa nos sumários', async () => {
        window.sessionStorage.clear();
        seedTeacherStorage();

        await mountLayout().findAll('button').find((button) => button.text().includes('Terminar sessão'))!.trigger('click');

        expect(remainingStorageKeys()).toEqual(['outra-coisa']);
        window.sessionStorage.clear();
    });
});

describe('AdminLayout — o alerta dos encerramentos pendentes', () => {
    it('lists «Encerramentos», pointing at /admin/closures, without a counter when nothing needs attention', () => {
        const wrapper = mountLayout();

        expect(linkTo(wrapper, 'Encerramentos')?.attributes('href')).toBe('/admin/closures');
        expect(wrapper.find('[data-test="admin-nav-alert"]').exists()).toBe(false);
    });

    it('shows the counter next to «Encerramentos» when there is something to handle', () => {
        shared.adminAlerts = { closureIncidents: 2 };

        const badge = linkTo(mountLayout(), 'Encerramentos')?.find('[data-test="admin-nav-alert"]');

        expect(badge?.text()).toBe('2');
        expect(badge?.attributes('aria-label')).toBe('2 por tratar');
    });
});
