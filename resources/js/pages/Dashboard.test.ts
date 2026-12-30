import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { resetDemoEntryForTests } from '@/composables/useDemoEntry';
import type { DashboardData, DoneItem, PendingWork } from '@/lib/dashboard';
import { resetHistoryRestorationForTests, startHistoryRestorationTracking } from '@/lib/historyRestoration';
import Dashboard from './Dashboard.vue';

const pageProps = {
    modules: [] as string[],
    readOnlyModules: [] as string[],
    auth: { user: { id: 7 } as { id: number } | null, organization: { ulid: 'org-a' } as { ulid: string } | null },
};

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots }) =>
                () =>
                    h('a', { href: props.href }, slots.default?.()),
        }),
        router: { post: vi.fn(), delete: vi.fn(), visit: vi.fn(), get: vi.fn() },
        usePage: () => ({ props: pageProps, url: '/dashboard' }),
    };
});

const turma = { ulid: 'c7a', label: '7.º A', subject: 'Português', tone: 'blue' };

const emptyPending: PendingWork = {
    summaries: { available: true, recent: [], recent_count: 0, older_count: 0, older_href: null },
    classifications: [],
    corrections: { items: [], applied_without_correction: 0 },
    record_alerts: null,
    reviews: [],
    per_class: {},
    counts: { summaries_missing: 0, classifications_proposed: 0, classifications_confirmed: 0, corrections: 0, record_alerts: 0, reviews: 0 },
};

function data(overrides: Partial<DashboardData> = {}): DashboardData {
    return {
        context: {
            date: '2026-10-26', weekday: 'segunda-feira', now: '2026-10-26T16:40:00+00:00',
            academic_year: { ulid: 'y', label: '2026/27' }, period: { ulid: 'p', label: '1.º Período' }, week_number: 9,
            viewing_other_year: false, current_academic_year: null, applies_to_today: true,
            has_classes: true, class_count: 1,
            modules: { lessons: true, calendar: true, assessments: true, records: true, interventions: true, self_assessments: true },
        },
        day: {
            available: true, date: '2026-10-26', bounds: { start: '08:00', end: '17:00' },
            items: [{ kind: 'lesson', key: 'l1', starts_at: '2026-10-26T08:30:00+00:00', ends_at: '2026-10-26T10:00:00+00:00', start_time: '08:30', end_time: '10:00', title: '7.º A', subtitle: 'Português', class: turma, lesson: { ulid: 'l1', number: '23', status: 'taught', outcome: 'taught', outcome_label: 'Lecionada', has_summary: true, attendance_recorded: true, absent_count: 2, summary_registered_at: '2026-10-26T10:07:00+00:00' }, session: null, state: 'done', href: '/lessons/l1' }],
            totals: { lessons: 1, summaries_registered: 1, sessions: 0, sessions_done: 0, absences_recorded: 2 },
        },
        week: {
            week: { start: '2026-10-26', end: '2026-10-30', is_current: true }, has_timetable: true, href: '/lessons?view=semana&week=2026-10-26',
            days: [
                { date: '2026-10-26', day: 26, weekday: 'Seg', is_today: true, is_past: false, non_teaching: null, lessons: [{ start_time: '08:30', end_time: '10:00', class: turma, label: '7.º A', state: 'done', lesson_ulid: 'l1', href: '/lessons/l1' }], events: [{ kind: 'calendar', type: 'meeting', type_label: 'Reunião', title: 'Reunião de departamento', start_time: '14:30', class_label: null, href: '/calendar' }] },
                { date: '2026-10-27', day: 27, weekday: 'Ter', is_today: false, is_past: false, non_teaching: null, lessons: [{ start_time: '10:20', end_time: '11:50', class: turma, label: '7.º A', state: 'upcoming', lesson_ulid: null, href: '/lessons' }], events: [] },
            ],
        },
        upcoming: [{ date: '2026-12-17', days_away: 52, kind: 'period_end', title: 'Fim do 1.º Período', subtitle: 'Estrutura do ano letivo', class: null, href: '/academic-years' }],
        pending: emptyPending,
        done: [],
        classes: [{ class: turma, label: '7.º A', subject: 'Português', students: 26, role: 'owner', is_support_class: false, has_profile: true, can_choose_profile: false, next_lesson: { starts_at: '2026-10-27T10:20:00+00:00', date: '2026-10-27', start_time: '10:20', is_today: false }, instruments: { period_label: '1.º Período', total: 5, corrected: 3, in_correction: 1, applied: 0, to_apply: 1, drafts: 0 }, records_in_period: 4, last_record_at: null, self_assessments: null, hrefs: { class: '/classes/c7a', assessments: '/assessments', corrections: '/assessments?status=in_correction', classifications: '/classes/c7a/classifications', records: '/records', reviews: null, summaries: null }, pending: { summaries_missing: 0, classifications_proposed: 0, classifications_confirmed: 0, corrections: 0, alerts: 0, reviews: 0 } }],
        period: { period: { ulid: 'p', label: '1.º Período', starts_on: '2026-09-15', ends_on: '2026-12-17', day: 42, days: 94, progress: 0.44, days_left: 52 }, marks: [] },
        ...overrides,
    };
}

function dashboard(overrides: Partial<DashboardData> = {}, readiness = true) {
    return mount(Dashboard, {
        props: {
            teacherName: 'Ana Teste',
            readiness: { is_ready: readiness, can_work: true, items: [] },
            firstSteps: { dismissed: true, all_done: true, items: [] },
            dashboard: data(overrides),
        },
    });
}

describe('Dashboard — atividade', () => {
    beforeEach(() => {
        pageProps.modules = [];
        pageProps.readOnlyModules = [];
    });

    it('Base/Pro: «Minha atividade» sempre, sem link para a auditoria da organização', () => {
        pageProps.modules = ['reports', 'lessons', 'ai_reports'];
        const wrapper = dashboard();

        expect(wrapper.find('a[href="/activity"]').text()).toBe('Minha atividade');
        expect(wrapper.find('a[href="/activity/organization"]').exists()).toBe(false);
    });

    it('Institucional: as duas leituras', () => {
        pageProps.modules = ['audit_log'];
        const wrapper = dashboard();

        expect(wrapper.find('a[href="/activity"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/activity/organization"]').text()).toBe('Auditoria da organização');
    });

    it('uma organização suspensa que ainda pode consultar mantém a auditoria', () => {
        pageProps.readOnlyModules = ['audit_log'];

        expect(dashboard().find('a[href="/activity/organization"]').exists()).toBe(true);
    });
});

describe('Dashboard — Hoje', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        pageProps.modules = ['lessons', 'assessments', 'records'];
        pageProps.readOnlyModules = [];
    });

    it('com horário (Pro) a régua do dia existe e a régua do período fica na coluna lateral', () => {
        const wrapper = dashboard();

        expect(wrapper.find('[data-testid="day-ruler"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="period-ruler"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="day-ruler"]').text()).toContain('7.º A');
        expect(wrapper.find('[data-testid="day-ruler"]').text()).toContain('1 de 1 sumário registado');
        expect(wrapper.find('[data-testid="day-ruler"] a[href="/lessons?view=semana&week=2026-10-26"]').exists()).toBe(true);
    });

    it('sem horário (Base) o lugar do dia é da régua do período, com os acontecimentos de hoje', () => {
        pageProps.modules = ['assessments', 'records'];
        const base = data();
        base.context.modules.lessons = false;
        base.day = { available: false, date: '2026-10-26', bounds: null, items: [], totals: { lessons: 0, summaries_registered: 0, sessions: 0, sessions_done: 0, absences_recorded: 0 } };
        base.week.has_timetable = false;
        base.week.days[0]!.lessons = [];
        const wrapper = dashboard(base);

        expect(wrapper.find('[data-testid="day-ruler"]').exists()).toBe(false);
        const ruler = wrapper.find('[data-testid="period-ruler"]');
        expect(ruler.text()).toContain('Hoje e o período');
        expect(ruler.text()).toContain('Reunião de departamento');
        expect(wrapper.find('[data-testid="week-agenda"]').text()).toContain('Com o horário do Lapispro Pro');
        expect(wrapper.find('[data-testid="class-cards"]').text()).toContain('registos');
    });

    it('a saudação e os três cartões vêm dos factos, sem frase de estado', () => {
        const wrapper = dashboard();

        expect(wrapper.find('h1').text()).toBe('Boa tarde, Ana.');
        expect(wrapper.find('[data-testid="status-phrase"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="hero-today"]').text()).toBe('Hoje1aula');
        expect(wrapper.find('[data-testid="hero-summaries"]').text()).toContain('1/1');
        expect(wrapper.find('[data-testid="hero-pending"]').text()).toContain('Tudo em dia');
        expect(wrapper.find('[data-testid="closing-line"]').exists()).toBe(true);
    });

    it('Base sem horário: o cartão Hoje conta os acontecimentos e não há cartão de Sumários', () => {
        pageProps.modules = ['assessments', 'records'];
        const base = data();
        base.context.modules.lessons = false;
        base.day = { available: false, date: '2026-10-26', bounds: null, items: [], totals: { lessons: 0, summaries_registered: 0, sessions: 0, sessions_done: 0, absences_recorded: 0 } };
        const wrapper = dashboard(base);

        expect(wrapper.find('[data-testid="hero-today"]').text()).toBe('Hoje1acontecimento');
        expect(wrapper.find('[data-testid="hero-summaries"]').exists()).toBe(false);
    });
});

describe('Dashboard — a fila e o arrumado', () => {
    beforeEach(() => {
        pageProps.modules = ['lessons', 'assessments', 'records'];
        pageProps.readOnlyModules = [];
    });

    it('as pendências abrem-se por baixo dos cartões, planas e na ordem, sem «Agora»/«Mais tarde»/ação primária na lista', async () => {
        const pending: PendingWork = {
            ...emptyPending,
            summaries: { available: true, recent: [{ ulid: 'l9', starts_at: '2026-10-23T10:00:00+00:00', date: '2026-10-23', start_time: '10:00', label: '7.º A', number: '12', class: turma, attendance_recorded: false, href: '/lessons/l9' }], recent_count: 1, older_count: 0, older_href: null },
            classifications: [{ class: turma, proposed: 12, confirmed: 0, href: '/classes/c7a/classifications' }],
        };
        const wrapper = dashboard({ pending });

        expect(wrapper.find('[data-testid="hero-pending"]').text()).toContain('2');
        expect(wrapper.find('[data-testid="pending-panel"]').exists()).toBe(false);
        await wrapper.find('[data-testid="hero-pending"]').trigger('click');

        const links = wrapper.find('[data-testid="pending-panel"]').findAll('a');
        expect(links.map((link) => link.attributes('href'))).toEqual(['/lessons/l9', '/classes/c7a/classifications']);
        expect(wrapper.find('[data-testid="closing-line"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="primary-action"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="pending-panel"]').text()).not.toMatch(/Agora|A seguir|Mais tarde|próximo passo/);
    });

    it('ao regressar do histórico revalida uma vez e a lista continua aberta com o número novo', async () => {
        window.sessionStorage.clear();
        vi.mocked(router.get).mockClear();
        resetHistoryRestorationForTests();
        startHistoryRestorationTracking();
        const recent = (ulid: string) => ({ ulid, starts_at: '2026-10-23T10:00:00+00:00', date: '2026-10-23', start_time: '10:00', label: '7.º A', number: '12', class: turma, attendance_recorded: false, href: `/lessons/${ulid}` });
        const withRecent = (items: ReturnType<typeof recent>[]): PendingWork => ({ ...emptyPending, summaries: { available: true, recent: items, recent_count: items.length, older_count: 0, older_href: null } });

        const first = dashboard({ pending: withRecent([recent('l8'), recent('l9')]) });
        await first.find('[data-testid="hero-pending"]').trigger('click');
        expect(first.find('[data-testid="pending-panel"]').findAll('a')).toHaveLength(2);
        first.unmount();
        vi.mocked(router.get).mockClear();

        // «Atrás»: o Inertia repõe a página e monta o painel outra vez, agora com a tarefa concluída.
        window.dispatchEvent(new PopStateEvent('popstate'));
        const back = dashboard({ pending: withRecent([recent('l9')]) });

        expect(router.get).toHaveBeenCalledTimes(1);
        expect(vi.mocked(router.get).mock.calls[0]![2]).toMatchObject({ only: ['dashboard'], preserveState: true, preserveScroll: true, replace: true });
        expect(back.find('[data-testid="hero-pending"]').attributes('aria-expanded')).toBe('true');
        expect(back.find('[data-testid="pending-panel"]').findAll('a')).toHaveLength(1);
        expect(back.find('[data-testid="hero-pending"]').text()).toContain('1');
        resetHistoryRestorationForTests();
        back.unmount();
    });

    it('sem pendências não há painel nem botão', () => {
        const wrapper = dashboard();

        expect(wrapper.find('[data-testid="pending-panel"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="hero-pending"]').attributes('aria-expanded')).toBeUndefined();
    });

    it('«Arrumado hoje» mostra três linhas e abre o resto do dia', async () => {
        const done: DoneItem[] = ['17:48', '16:31', '12:03', '10:07', '09:58'].map((time, index) => ({
            at: `2026-10-26T${time}:00+00:00`, time, kind: 'lesson', title: `Coisa ${index + 1}`, class: turma, href: '/lessons/x', count: 1,
        }));
        const wrapper = dashboard({ done });
        const section = wrapper.find('[data-testid="done-today"]');

        expect(section.findAll('li')).toHaveLength(3);
        expect(section.text()).toContain('as 3 mais recentes');

        await section.find('[data-testid="done-toggle"]').trigger('click');

        expect(section.findAll('li')).toHaveLength(5);
        expect(section.text()).toContain('Mostrar só as mais recentes');
    });

    it('sem turmas nada se inventa: sem cartões, sem fecho', () => {
        const empty = data({ classes: [], done: [] });
        empty.context.has_classes = false;
        empty.context.class_count = 0;
        empty.day = { available: true, date: '2026-10-26', bounds: null, items: [], totals: { lessons: 0, summaries_registered: 0, sessions: 0, sessions_done: 0, absences_recorded: 0 } };
        const wrapper = dashboard(empty);

        expect(wrapper.find('[data-testid="hero-cards"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="no-classes"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="closing-line"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="class-cards"]').exists()).toBe(false);
    });

    it('sem ano letivo só a lista de preparação aparece, e o resto do painel espera', () => {
        const wrapper = mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: false, items: readinessItems },
                firstSteps: { dismissed: true, all_done: true, items: [] },
                dashboard: data(),
            },
        });

        expect(wrapper.text()).toContain('Prepare o ano letivo');
        expect(wrapper.find('[data-testid="day-ruler"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="hero-cards"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="done-today"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="layout-open"]').exists()).toBe(false);
    });

    it('com a lista incompleta mas com ano letivo, os blocos trabalham e a lista fica por baixo como guia', () => {
        const items = [
            { id: 'academic_year', tier: 'essential' as const, name: 'Ano letivo ativo', description: 'd', completed: true, can_act: false, is_next: false, cta: null },
            { id: 'assessment_profile', tier: 'assess' as const, name: 'Perfil de avaliação para este ano', description: 'd', completed: false, can_act: true, is_next: true, cta: { label: 'Criar ou reutilizar perfil', href: '/assessment-profiles' } },
        ];
        const wrapper = mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: true, items },
                firstSteps: { dismissed: true, all_done: true, items: [] },
                dashboard: data(),
            },
        });

        expect(wrapper.find('[data-testid="day-ruler"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="dashboard-blocks"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="layout-open"]').exists()).toBe(true);

        const checklist = wrapper.get('[data-testid="readiness-checklist"]');
        expect(checklist.text()).toContain('Continue a preparar o ano letivo');
        expect(checklist.findAll('[data-testid="readiness-tier"]').map((tier) => tier.text())).toEqual(['Essencial', 'Para avaliar']);
        // O guia vem depois dos blocos de trabalho, nunca antes.
        const html = wrapper.html();
        expect(html.indexOf('data-testid="dashboard-blocks"')).toBeLessThan(html.indexOf('data-testid="readiness-checklist"'));
    });

    it('a lista de preparação oferece «Preparar este ano letivo» só quando o servidor a indica', () => {
        const items = [
            { id: 'class', tier: 'work' as const, name: 'Turma criada', description: 'd', completed: false, can_act: true, is_next: true, cta: { label: 'Criar turma', href: '/classes/create' } },
        ];
        const mountWith = (prepare_year?: { label: string; href: string }) =>
            mount(Dashboard, {
                props: {
                    teacherName: 'Ana Teste',
                    readiness: { is_ready: false, can_work: true, items, ...(prepare_year ? { prepare_year } : {}) },
                    firstSteps: { dismissed: true, all_done: true, items: [] },
                    dashboard: data(),
                },
            });

        const withLink = mountWith({ label: 'Preparar este ano letivo', href: '/academic-years/y1/prepare' });
        const link = withLink.get('[data-test="prepare-year-link"]');
        expect(link.text()).toBe('Preparar este ano letivo');
        expect(link.attributes('href')).toBe('/academic-years/y1/prepare');

        expect(mountWith().find('[data-test="prepare-year-link"]').exists()).toBe(false);
    });

    it('mostra o ano letivo e, noutro ano que não o em curso, a faixa com o regresso', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = dashboard({
            context: { ...data().context, academic_year: { ulid: 'old', label: '2025/26' }, viewing_other_year: true, current_academic_year: { ulid: 'cur', label: '2026/27' }, applies_to_today: false },
        });

        expect(wrapper.get('[data-testid="hero-year"]').text()).toBe('Ano letivo 2025/26');
        expect(wrapper.get('[data-testid="other-year-notice"]').text()).toContain('Está a ver o ano letivo 2025/26, que não é o ano em curso.');

        const back = wrapper.get('[data-testid="back-to-current-year"]');
        expect(back.text()).toBe('Voltar ao ano em curso (2026/27)');
        await back.trigger('click');
        expect(vi.mocked(router.post)).toHaveBeenCalledWith('/academic-years/cur/select', {}, { preserveScroll: true });
    });

    it('no ano em curso não há faixa, só o rótulo do ano', () => {
        const wrapper = dashboard();

        expect(wrapper.get('[data-testid="hero-year"]').text()).toBe('Ano letivo 2026/27');
        expect(wrapper.find('[data-testid="other-year-notice"]').exists()).toBe(false);
    });
});

const readinessItems = [{ id: 'class', tier: 'work' as const, name: 'Turma criada', description: 'd', completed: false, can_act: true, is_next: true, cta: null }];

/**
 * E12: os primeiros passos voltam a pedido, não repetem «Turma criada» enquanto
 * a preparação do ano está à vista, e levam ao artigo «Como começar».
 */
describe('Dashboard — primeiros passos (E12)', () => {
    const steps = [
        { id: 'class', name: 'Turma criada', description: 'd', completed: false, cta: null },
        { id: 'student', name: 'Aluno inscrito', description: 'd', completed: false, cta: null },
    ];

    function mountSteps(firstSteps: { dismissed: boolean; all_done: boolean }, isReady: boolean) {
        return mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: isReady, can_work: true, items: isReady ? [] : readinessItems },
                firstSteps: { ...firstSteps, items: steps },
                dashboard: data(),
            },
        });
    }

    beforeEach(() => {
        vi.mocked(router.delete).mockClear();
    });

    it('para quem só acompanha, os primeiros passos dizem-se opcionais', () => {
        const wrapper = mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: true, items: readinessItems, accompaniment_only: true },
                firstSteps: { dismissed: false, all_done: false, items: steps },
                dashboard: data(),
            },
        });

        expect(wrapper.get('[data-testid="first-steps-optional"]').text()).toContain('Só se for lecionar turmas');
        expect(mountSteps({ dismissed: false, all_done: false }, false).find('[data-testid="first-steps-optional"]').exists()).toBe(false);
    });

    it('offers to bring the card back only when it was dismissed and steps remain', async () => {
        const dismissed = mountSteps({ dismissed: true, all_done: false }, true);

        await dismissed.get('[data-test="restore-first-steps"]').trigger('click');
        expect(vi.mocked(router.delete)).toHaveBeenCalledWith('/dashboard/onboarding-dismissal', { preserveScroll: true });

        expect(mountSteps({ dismissed: false, all_done: false }, true).find('[data-test="restore-first-steps"]').exists()).toBe(false);
        expect(mountSteps({ dismissed: true, all_done: true }, true).find('[data-test="restore-first-steps"]').exists()).toBe(false);
    });

    it('does not repeat «Turma criada» in the first steps while the readiness list is showing', () => {
        const whileReadiness = mountSteps({ dismissed: false, all_done: false }, false);
        const names = whileReadiness.findAll('ul[aria-label="Primeiros passos"] li').map((li) => li.text());

        expect(names).toHaveLength(1);
        expect(names[0]).toContain('Aluno inscrito');
        // A da preparação do ano continua lá.
        expect(whileReadiness.find('ol[aria-label="Preparação do ano letivo"]').text()).toContain('Turma criada');

        const afterReadiness = mountSteps({ dismissed: false, all_done: false }, true);

        expect(afterReadiness.findAll('ul[aria-label="Primeiros passos"] li')).toHaveLength(2);
    });

    it('links the card to the «Como começar» article, once', () => {
        const wrapper = mountSteps({ dismissed: false, all_done: false }, false);
        const links = wrapper.findAll('a[href="/help/getting-started"]');

        expect(links).toHaveLength(1);
        expect(links[0].text()).toBe('Como começar');

        // Cartão dispensado: a ligação passa para a preparação do ano.
        expect(mountSteps({ dismissed: true, all_done: false }, false).findAll('a[href="/help/getting-started"]')).toHaveLength(1);
    });
});

/**
 * «Prepare o ano letivo» dispensável (decisão de 2026-12-09): só com um ano letivo
 * no contexto, ao alcance a pedido, e por ano letivo.
 */
describe('Dashboard — preparação do ano dispensável', () => {
    const items = [
        { id: 'academic_year', tier: 'essential' as const, name: 'Ano letivo ativo', description: 'd', completed: true, can_act: false, is_next: false, cta: null },
        { id: 'assessment_profile', tier: 'assess' as const, name: 'Perfil de avaliação para este ano', description: 'd', completed: false, can_act: true, is_next: true, cta: null },
    ];

    function mountWith(options: { canWork?: boolean; yearUlid?: string; accompanimentOnly?: boolean } = {}) {
        const base = data();

        return mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: options.canWork ?? true, items, ...(options.accompanimentOnly ? { accompaniment_only: true } : {}) },
                firstSteps: { dismissed: true, all_done: true, items: [] },
                dashboard: { ...base, context: { ...base.context, academic_year: { ulid: options.yearUlid ?? 'y', label: '2026/27' } } },
            },
        });
    }

    beforeEach(() => {
        window.localStorage.clear();
    });

    it('com ano letivo, a lista dispensa-se e fica a ligação para a repor', async () => {
        const wrapper = mountWith();

        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="restore-readiness"]').exists()).toBe(false);

        await wrapper.get('[data-test="dismiss-readiness"]').trigger('click');

        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(false);
        expect(wrapper.get('[data-test="restore-readiness"]').text()).toBe('Mostrar preparação do ano');
        // Os blocos de trabalho não se mexem.
        expect(wrapper.find('[data-testid="dashboard-blocks"]').exists()).toBe(true);
    });

    it('quem só acompanha (sem turmas) vê a lista recolhida, a um clique, sem pressão', async () => {
        const wrapper = mountWith({ accompanimentOnly: true });

        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(false);
        expect(wrapper.get('[data-test="restore-readiness"]').text()).toBe('Mostrar preparação do ano');

        await wrapper.get('[data-test="restore-readiness"]').trigger('click');
        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(true);

        await wrapper.get('[data-test="dismiss-readiness"]').trigger('click');
        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(false);
        expect(window.localStorage.length).toBe(0);
    });

    it('quem só acompanha vê turma e perfis como opcionais, num grupo recolhido «Só se for lecionar turmas»', async () => {
        const wrapper = mountWith({ accompanimentOnly: true });
        await wrapper.get('[data-test="restore-readiness"]').trigger('click');

        const checklist = wrapper.get('[data-testid="readiness-checklist"]');
        const main = checklist.get('ol[aria-label="Preparação do ano letivo"]');
        // Só o essencial é tarefa.
        expect(main.findAll('li').map((item) => item.attributes('data-tier'))).toEqual(['essential']);
        expect(checklist.text()).toContain('Para acompanhar alunos basta o ano letivo');

        const optional = checklist.get('[data-testid="readiness-optional"]');
        expect(optional.element.tagName).toBe('DETAILS');
        expect(optional.attributes('open')).toBeUndefined();
        expect(optional.get('summary').text()).toContain('Só se for lecionar turmas');
        expect(optional.text()).toContain('Perfil de avaliação para este ano');
    });

    it('sem acompanhamento exclusivo, a lista é a de sempre, sem grupo opcional', () => {
        const wrapper = mountWith();

        expect(wrapper.find('[data-testid="readiness-optional"]').exists()).toBe(false);
        expect(wrapper.get('ol[aria-label="Preparação do ano letivo"]').findAll('li')).toHaveLength(2);
    });

    it('a ligação repõe a lista', async () => {
        const wrapper = mountWith();
        await wrapper.get('[data-test="dismiss-readiness"]').trigger('click');
        await wrapper.get('[data-test="restore-readiness"]').trigger('click');

        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="restore-readiness"]').exists()).toBe(false);
    });

    it('a preferência persiste ao voltar a montar o painel', async () => {
        await mountWith().get('[data-test="dismiss-readiness"]').trigger('click');

        const again = mountWith();

        expect(again.find('[data-testid="readiness-checklist"]').exists()).toBe(false);
        expect(again.find('[data-test="restore-readiness"]').exists()).toBe(true);
    });

    it('é por ano letivo: um ano novo volta a mostrar a lista', async () => {
        await mountWith({ yearUlid: 'y1' }).get('[data-test="dismiss-readiness"]').trigger('click');

        const nextYear = mountWith({ yearUlid: 'y2' });

        expect(nextYear.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
        expect(nextYear.find('[data-test="dismiss-readiness"]').exists()).toBe(true);
        expect(mountWith({ yearUlid: 'y1' }).find('[data-testid="readiness-checklist"]').exists()).toBe(false);
    });

    it('é por pessoa e organização', async () => {
        await mountWith().get('[data-test="dismiss-readiness"]').trigger('click');

        pageProps.auth.user = { id: 8 };
        const other = mountWith();
        pageProps.auth.user = { id: 7 };

        expect(other.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
    });

    it('sem ano letivo a lista não se dispensa: é o único conteúdo', () => {
        const wrapper = mountWith({ canWork: false });

        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="dismiss-readiness"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="restore-readiness"]').exists()).toBe(false);
    });

    it('os botões têm alvo de toque de pelo menos 44 px no telemóvel', async () => {
        const wrapper = mountWith();

        expect(wrapper.get('[data-test="dismiss-readiness"]').classes()).toContain('min-h-11');

        await wrapper.get('[data-test="dismiss-readiness"]').trigger('click');

        expect(wrapper.get('[data-test="restore-readiness"]').classes()).toContain('min-h-11');
    });

    it('uma lista concluída não mostra nada, nem a ligação', () => {
        const base = data();
        const wrapper = mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: true, can_work: true, items: [] },
                firstSteps: { dismissed: true, all_done: true, items: [] },
                dashboard: base,
            },
        });

        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="restore-readiness"]').exists()).toBe(false);
    });
});

/**
 * Primeiro contacto: sem turma, a lista «Prepare o ano letivo» sobe ao topo, os
 * passos «Para avaliar» recolhem, os «Primeiros passos» esperam pela turma e a
 * frase do topo aponta para o passo real da lista.
 */
describe('Dashboard — primeiro contacto (sem turma)', () => {
    const year = { id: 'academic_year', tier: 'essential' as const, name: 'Ano letivo ativo', description: 'O ano letivo está ativo.', completed: true, can_act: false, is_next: false, cta: null };
    const subjects = { id: 'subjects', tier: 'work' as const, name: 'Disciplinas configuradas', description: 'Adicione as disciplinas que leciona.', completed: false, can_act: true, is_next: true, cta: { label: 'Configurar disciplinas', href: '/subjects' } };
    const klass = { id: 'class', tier: 'work' as const, name: 'Turma criada', description: 'd', completed: false, can_act: false, is_next: false, cta: null };
    const profile = { id: 'assessment_profile', tier: 'assess' as const, name: 'Perfil de avaliação para este ano', description: 'd', completed: false, can_act: false, is_next: false, cta: null };
    const steps = [
        { id: 'class', name: 'Turma criada', description: 'd', completed: false, cta: null },
        { id: 'student', name: 'Aluno inscrito', description: 'd', completed: false, cta: null },
    ];

    function mountFirstContact(readiness: Record<string, unknown> = {}, hasClasses = false) {
        const base = data();
        base.context.has_classes = hasClasses;

        return mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: true, has_class: hasClasses, items: [year, subjects, klass, profile], ...readiness },
                firstSteps: { dismissed: false, all_done: false, items: steps },
                dashboard: base,
            },
        });
    }

    beforeEach(() => {
        window.localStorage.clear();
    });

    it('sem turma a lista fica no topo, antes dos blocos do dia', () => {
        const html = mountFirstContact().html();

        expect(html.indexOf('data-testid="readiness-checklist"')).toBeGreaterThan(-1);
        expect(html.indexOf('data-testid="readiness-checklist"')).toBeLessThan(html.indexOf('data-testid="dashboard-blocks"'));
    });

    it('com turma, a lista volta a ficar por baixo dos blocos, como era', () => {
        const html = mountFirstContact({ has_class: true }, true).html();

        expect(html.indexOf('data-testid="dashboard-blocks"')).toBeLessThan(html.indexOf('data-testid="readiness-checklist"'));
    });

    it('os passos «Para avaliar» ficam recolhidos', () => {
        const wrapper = mountFirstContact();
        const checklist = wrapper.get('[data-testid="readiness-checklist"]');

        expect(checklist.findAll('ol[aria-label="Preparação do ano letivo"] [data-tier="assess"]')).toHaveLength(0);
        const optional = checklist.get('[data-testid="readiness-optional"]');
        expect(optional.element.tagName).toBe('DETAILS');
        expect(optional.attributes('open')).toBeUndefined();
        expect(optional.text()).toContain('Perfil de avaliação para este ano');
    });

    it('os «Primeiros passos» só aparecem quando existe turma', () => {
        expect(mountFirstContact().find('ul[aria-label="Primeiros passos"]').exists()).toBe(false);
        expect(mountFirstContact().find('[data-test="restore-first-steps"]').exists()).toBe(false);
        expect(mountFirstContact({ has_class: true }, true).find('ul[aria-label="Primeiros passos"]').exists()).toBe(true);
    });

    it('o topo leva ao próximo passo da lista, uma só vez, e não a /classes', () => {
        const wrapper = mountFirstContact();

        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe('/subjects');
        expect(wrapper.find('[data-testid="hero-next-step"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="no-classes"] a[href="/classes"]').exists()).toBe(false);
    });

    it('sem passo para esta pessoa, a frase repete o que a lista diz que falta', () => {
        const blocked = { ...subjects, can_act: false, is_next: false, cta: null, description: 'Ainda não existem disciplinas. Peça ao responsável da organização que as adicione.' };
        const wrapper = mountFirstContact({ items: [year, blocked, klass, profile] });

        expect(wrapper.find('[data-testid="hero-next-step"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="no-classes"]').text()).toContain('Peça ao responsável da organização que as adicione.');
    });

    it('a área EE/Inclusão sem nada começado oferece «Novo acompanhamento» na frase do topo', () => {
        const wrapper = mountFirstContact({ new_accompaniment: { label: 'Novo acompanhamento', href: '/acompanhamento/novo' } });

        expect(wrapper.get('[data-testid="hero-new-accompaniment"]').attributes('href')).toBe('/acompanhamento/novo');
        // Continua a haver uma só lista.
        expect(wrapper.findAll('[data-testid="readiness-checklist"]')).toHaveLength(1);
    });

    it('quem só acompanha mantém a lista recolhida por baixo, como antes', () => {
        const html = mountFirstContact({ accompaniment_only: true }).html();

        expect(html).not.toContain('data-testid="readiness-checklist"');
        expect(html).toContain('data-test="restore-readiness"');
    });

    it('sem ano letivo a lista é o único conteúdo, também com os passos «Para avaliar» recolhidos', () => {
        const wrapper = mountFirstContact({ can_work: false, items: [{ ...year, completed: false, can_act: true, is_next: true, cta: { label: 'Criar ano letivo', href: '/academic-years/create' } }, subjects, klass, profile] });

        expect(wrapper.find('[data-testid="dashboard-blocks"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="readiness-checklist"]').find('[data-testid="readiness-optional"]').exists()).toBe(true);
        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe('/academic-years/create');
        expect(wrapper.find('[data-testid="hero-next-step"]').exists()).toBe(false);
    });
});

describe('Dashboard — «A seguir»', () => {
    it('acrescenta-se ao Painel sem retirar os três cartões', () => {
        const wrapper = dashboard({
            pending: {
                ...emptyPending,
                corrections: { items: [{ ulid: 'i1', title: 'Ficha 2', applied_on: null, pending_students: 3, applicable_students: 26, class: turma, href: '/instruments/i1' }], applied_without_correction: 0 },
            },
        });

        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe('/instruments/i1');

        for (const card of ['hero-today', 'hero-summaries', 'hero-pending']) {
            expect(wrapper.find(`[data-testid="${card}"]`).exists()).toBe(true);
        }
    });

    it('sem turma, o passo é o botão principal do bloco e o da lista passa a secundário', () => {
        const wrapper = mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: {
                    is_ready: false,
                    can_work: true,
                    has_class: false,
                    items: [{ id: 'class', tier: 'work', name: 'Turma criada', description: 'Crie a primeira turma deste ano.', completed: false, can_act: true, is_next: true, cta: { label: 'Criar turma', href: '/classes/create' } }],
                },
                firstSteps: { dismissed: false, all_done: false, items: [] },
                dashboard: data({ context: { ...data().context, has_classes: false, class_count: 0 } }),
            },
        });

        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe('/classes/create');
        expect(wrapper.get('[data-testid="readiness-checklist"] a[href="/classes/create"]').classes()).not.toContain('bg-primary');
        expect(wrapper.find('[data-testid="hero-next-step"]').exists()).toBe(false);
    });
});

/**
 * D-7: o Painel pode estar projetado na aula. A medida a rever não diz a quem
 * se aplica enquanto o professor não carregar em «Mostrar nomes», e o gesto
 * não se lembra — voltar ao Painel repõe os nomes ocultos.
 */
describe('Dashboard — nomes ocultos nas pendências (D-7)', () => {
    const withReview: PendingWork = {
        ...emptyPending,
        reviews: [{ ulid: 'i1', title: 'Leitura orientada', target_label: 'Aluno Fictício', review_on: '2026-10-23', support_measure_level: null, class: turma, href: '/classes/c7a/interventions' }],
    };

    beforeEach(() => {
        window.sessionStorage.clear();
        window.localStorage.clear();
        pageProps.modules = [];
        pageProps.readOnlyModules = [];
    });

    async function openPending(wrapper: ReturnType<typeof dashboard>) {
        await wrapper.find('[data-testid="hero-pending"]').trigger('click');

        return wrapper.get('[data-testid="pending-panel"]');
    }

    it('oculta o nome por omissão e mantém a medida, a turma e a data', async () => {
        const wrapper = dashboard({ pending: withReview });
        const panel = await openPending(wrapper);

        expect(wrapper.text()).not.toContain('Aluno Fictício');
        expect(panel.text()).toContain('Rever uma medida');
        expect(panel.text()).toContain('Leitura orientada');
        expect(panel.text()).toContain('7.º A');
        expect(panel.text()).toContain('revisão prevista para Sex 23');

        const toggle = panel.get('[data-test="names-toggle"]');
        expect(toggle.element.tagName).toBe('BUTTON');
        expect(toggle.text()).toBe('Mostrar nomes');
        expect(toggle.attributes('aria-pressed')).toBe('false');
        wrapper.unmount();
    });

    it('«Mostrar nomes» revela, e um segundo toque volta a ocultar', async () => {
        const wrapper = dashboard({ pending: withReview });
        const panel = await openPending(wrapper);

        await panel.get('[data-test="names-toggle"]').trigger('click');
        expect(panel.text()).toContain('Rever a medida de Aluno Fictício');
        expect(panel.get('[data-test="names-toggle"]').attributes('aria-pressed')).toBe('true');

        await panel.get('[data-test="names-toggle"]').trigger('click');
        expect(wrapper.text()).not.toContain('Aluno Fictício');
        expect(panel.get('[data-test="names-toggle"]').attributes('aria-pressed')).toBe('false');
        wrapper.unmount();
    });

    it('não se lembra: voltar a montar o Painel repõe os nomes ocultos, sem guardar nada no browser', async () => {
        const first = dashboard({ pending: withReview });
        const panel = await openPending(first);
        await panel.get('[data-test="names-toggle"]').trigger('click');
        expect(first.text()).toContain('Aluno Fictício');
        first.unmount();

        // A lista aberta lembra-se (sessionStorage); os nomes não.
        const again = dashboard({ pending: withReview });
        expect(again.find('[data-testid="pending-panel"]').exists()).toBe(true);
        expect(again.text()).not.toContain('Aluno Fictício');
        expect(again.get('[data-test="names-toggle"]').attributes('aria-pressed')).toBe('false');
        expect(JSON.stringify({ ...window.sessionStorage })).not.toContain('Aluno');
        expect(window.localStorage.length).toBe(0);
        again.unmount();
    });

    it('as medidas da turma inteira e de um grupo ficam como eram, e sem nenhuma de um aluno não há botão', async () => {
        const wrapper = dashboard({
            pending: {
                ...emptyPending,
                reviews: [
                    { ulid: 'i2', title: 'Tutoria de turma', target_label: 'Turma inteira', target_type: 'class', review_on: '2026-10-23', support_measure_level: null, class: turma, href: '/classes/c7a/interventions' },
                    { ulid: 'i3', title: 'Grupo de leitura', target_label: '3 alunos', target_type: 'group', review_on: '2026-10-23', support_measure_level: null, class: turma, href: '/classes/c7a/interventions' },
                ],
            },
        });
        const panel = await openPending(wrapper);

        expect(panel.text()).toContain('Rever a medida de Turma inteira');
        expect(panel.text()).toContain('Rever a medida de 3 alunos');
        expect(panel.find('[data-test="names-toggle"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('só a medida de um aluno se oculta, ao lado de uma de grupo', async () => {
        const wrapper = dashboard({
            pending: {
                ...emptyPending,
                reviews: [
                    { ...withReview.reviews[0], target_type: 'student' },
                    { ulid: 'i3', title: 'Grupo de leitura', target_label: '3 alunos', target_type: 'group', review_on: '2026-10-23', support_measure_level: null, class: turma, href: '/classes/c7a/interventions' },
                ],
            },
        });
        const panel = await openPending(wrapper);

        expect(wrapper.text()).not.toContain('Aluno Fictício');
        expect(panel.text()).toContain('Rever a medida de 3 alunos');
        expect(panel.find('[data-test="names-toggle"]').exists()).toBe(true);
        wrapper.unmount();
    });

    it('fechar a lista ou esconder o separador volta a ocultar os nomes', async () => {
        const wrapper = dashboard({ pending: withReview });
        let panel = await openPending(wrapper);
        await panel.get('[data-test="names-toggle"]').trigger('click');
        expect(wrapper.text()).toContain('Aluno Fictício');

        // Fechar e reabrir.
        await wrapper.find('[data-testid="hero-pending"]').trigger('click');
        panel = await openPending(wrapper);
        expect(wrapper.text()).not.toContain('Aluno Fictício');

        // Revelar e esconder o separador.
        await panel.get('[data-test="names-toggle"]').trigger('click');
        expect(wrapper.text()).toContain('Aluno Fictício');
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
        document.dispatchEvent(new Event('visibilitychange'));
        await nextTick();
        expect(wrapper.text()).not.toContain('Aluno Fictício');
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
        wrapper.unmount();
    });

    it('sem medidas a rever não há botão: nada a mostrar', async () => {
        const recent = { ulid: 'l8', starts_at: '2026-10-23T10:00:00+00:00', date: '2026-10-23', start_time: '10:00', label: '7.º A', number: '12', class: turma, attendance_recorded: false, href: '/lessons/l8' };
        const wrapper = dashboard({ pending: { ...emptyPending, summaries: { available: true, recent: [recent], recent_count: 1, older_count: 0, older_href: null } } });
        const panel = await openPending(wrapper);

        expect(panel.find('[data-test="names-toggle"]').exists()).toBe(false);
        wrapper.unmount();
    });
});

/**
 * Os percursos de entrada (demo-E): uma conta NOVA vê os três percursos no
 * topo; uma conta que já trabalha não vê nada imposto, só a ligação discreta
 * no fim do Painel. «Explorar livremente», «Ocultar» e «Mostrar» guardam-se só
 * no browser. Sem o módulo de turmas, ou no superior, nada aparece.
 */
describe('Dashboard — percursos de entrada e turma de demonstração', () => {
    const year = { id: 'academic_year', tier: 'essential' as const, name: 'Ano letivo ativo', description: 'Crie ou ative o ano letivo.', completed: false, can_act: true, is_next: true, cta: { label: 'Criar ano letivo', href: '/academic-years/create' } };
    const subjects = { id: 'subjects', tier: 'work' as const, name: 'Disciplinas configuradas', description: 'd', completed: false, can_act: true, is_next: false, cta: null };
    const klass = { id: 'class', tier: 'work' as const, name: 'Turma criada', description: 'd', completed: false, can_act: false, is_next: false, cta: null };
    const profile = { id: 'assessment_profile', tier: 'assess' as const, name: 'Perfil de avaliação para este ano', description: 'd', completed: false, can_act: false, is_next: false, cta: null };
    const firstClassStep = { id: 'class', name: 'Turma criada', description: 'Antes da primeira turma, crie o ano letivo.', completed: false, cta: { label: 'Criar ano letivo', href: '/academic-years/create' } };

    function mountNew(readiness: Record<string, unknown> = {}, classStep: Record<string, unknown> = {}) {
        const base = data();
        base.context.has_classes = false;

        return mount(Dashboard, {
            attachTo: document.body,
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: false, has_class: false, items: [year, subjects, klass, profile], ...readiness },
                firstSteps: { dismissed: false, all_done: false, items: [{ ...firstClassStep, ...classStep }] },
                dashboard: base,
            },
        });
    }

    function mountExisting() {
        return mount(Dashboard, {
            attachTo: document.body,
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: true, can_work: true, has_class: true, items: [] },
                firstSteps: { dismissed: true, all_done: true, items: [] },
                dashboard: data(),
            },
        });
    }

    beforeEach(() => {
        window.localStorage.clear();
        resetDemoEntryForTests();
        pageProps.modules = ['classes'];
        delete (pageProps as Record<string, unknown>).higherEducation;
        // A chave do servidor ligada (`lapis.demo_class_enabled`); desligada é o defeito.
        (pageProps as Record<string, unknown>).demoClassEnabled = true;
        document.body.innerHTML = '';
    });

    afterEach(() => {
        pageProps.modules = [];
        delete (pageProps as Record<string, unknown>).higherEducation;
        delete (pageProps as Record<string, unknown>).demoClassEnabled;
    });

    it('uma conta nova vê os três percursos, pela ordem decidida, no topo do Painel', () => {
        const wrapper = mountNew();
        const paths = wrapper.get('[data-testid="entry-paths"]');

        expect(paths.get('h2').text()).toBe('Como quer começar?');
        expect(paths.findAll('li').map((item) => item.find('.font-semibold').text())).toEqual([
            'Experimentar com uma turma de exemplo',
            'Começar com as minhas turmas',
            'Explorar livremente',
        ]);
        // No lugar do onboarding: antes da preparação do ano.
        const html = wrapper.html();
        expect(html.indexOf('data-testid="entry-paths"')).toBeLessThan(html.indexOf('data-testid="readiness-checklist"'));
        // Nunca um modal nem um bloqueio.
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
        expect(wrapper.find('[aria-modal="true"]').exists()).toBe(false);
        // Os percursos já têm a demonstração: a ligação discreta não se repete.
        expect(wrapper.find('[data-testid="demo-link"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('«Experimentar» leva à pauta da turma de demonstração (um clique a partir do Painel)', () => {
        const wrapper = mountNew();

        expect(wrapper.get('[data-testid="entry-path-try"]').attributes('href')).toBe('/demonstracao/pauta');
        wrapper.unmount();
    });

    it('«Começar» segue o percurso real: o ano letivo e, com ele, a primeira turma', () => {
        const noYear = mountNew();
        expect(noYear.get('[data-testid="entry-path-start"]').attributes('href')).toBe('/academic-years/create');
        noYear.unmount();

        const withYear = mountNew({}, { description: 'O primeiro passo: crie a sua primeira turma.', cta: { label: 'Criar turma', href: '/classes/create' } });
        expect(withYear.get('[data-testid="entry-path-start"]').attributes('href')).toBe('/classes/create');
        expect(withYear.get('[data-testid="entry-path-start"]').text()).toContain('A seguir: criar turma.');
        withYear.unmount();
    });

    it('«Começar» sem passo ao alcance (é do responsável) não é uma ligação: diz a quem pedir', () => {
        const wrapper = mountNew(
            { items: [{ ...year, can_act: false, is_next: false, cta: null }, subjects, klass, profile] },
            { description: 'Ainda não existe um ano letivo. Peça ao responsável da organização que o crie.', cta: null },
        );
        const start = wrapper.get('[data-testid="entry-path-start"]');

        expect(start.element.tagName).toBe('DIV');
        expect(start.text()).toContain('Peça ao responsável da organização que o crie.');
        wrapper.unmount();
    });

    it('«Explorar livremente» tira o cartão, deixa o Painel como estava e põe o foco na confirmação', async () => {
        const wrapper = mountNew();
        await wrapper.get('[data-testid="entry-path-explore"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
        const confirmation = wrapper.get('[data-testid="entry-paths-explored"]');
        expect(document.activeElement).toBe(confirmation.element);
        expect(confirmation.attributes('role')).toBe('status');
        // A demonstração continua à distância da ligação discreta.
        expect(wrapper.get('[data-testid="demo-link"]').attributes('href')).toBe('/demonstracao/pauta');
        wrapper.unmount();

        // A escolha fica: numa nova visita os percursos não voltam ao topo.
        resetDemoEntryForTests();
        const again = mountNew();
        expect(again.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(again.find('[data-testid="entry-paths-explored"]').exists()).toBe(false);
        again.unmount();
    });

    it('uma conta que já trabalha não vê os percursos: só a ligação discreta no fim do Painel', () => {
        const wrapper = mountExisting();

        expect(wrapper.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
        const link = wrapper.get('[data-testid="demo-link"]');
        expect(link.attributes('href')).toBe('/demonstracao/pauta');
        expect(link.text()).toBe('Turma de demonstração');
        wrapper.unmount();
    });

    it('numa conta que trabalha noutro ano (preparar o ano) ou só acompanha, os percursos não se impõem', () => {
        const preparing = mountNew({ prepare_year: { label: 'Preparar este ano letivo', href: '/academic-years/x/prepare' } });
        expect(preparing.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(preparing.find('[data-testid="demo-link"]').exists()).toBe(true);
        preparing.unmount();

        const accompanying = mountNew({ accompaniment_only: true });
        expect(accompanying.find('[data-testid="entry-paths"]').exists()).toBe(false);
        accompanying.unmount();

        const withProfile = mountNew({ items: [year, subjects, klass, { ...profile, completed: true }] });
        expect(withProfile.find('[data-testid="entry-paths"]').exists()).toBe(false);
        withProfile.unmount();
    });

    it('ocultar e retomar a demonstração: a preferência fica e o foco acompanha', async () => {
        const wrapper = mountExisting();
        await wrapper.get('[data-testid="demo-hide"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="demo-link"]').exists()).toBe(false);
        const show = wrapper.get('[data-testid="demo-show"]');
        expect(show.text()).toBe('Mostrar a turma de demonstração');
        expect(document.activeElement).toBe(show.element);
        wrapper.unmount();

        // Numa nova visita continua oculta.
        resetDemoEntryForTests();
        const again = mountExisting();
        expect(again.find('[data-testid="demo-link"]').exists()).toBe(false);
        await again.get('[data-testid="demo-show"]').trigger('click');
        await flushPromises();
        const link = again.get('[data-testid="demo-link"]');
        expect(document.activeElement).toBe(link.element);
        again.unmount();

        resetDemoEntryForTests();
        const third = mountExisting();
        expect(third.find('[data-testid="demo-link"]').exists()).toBe(true);
        third.unmount();
    });

    it('uma conta nova que oculta a demonstração deixa de ver os percursos', () => {
        window.localStorage.setItem('lapis.dashboard.demo-entry.v1:7:org-a', JSON.stringify({ explored: false, hidden: true }));
        const wrapper = mountNew();

        expect(wrapper.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="demo-show"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="readiness-checklist"]').exists()).toBe(true);
        wrapper.unmount();
    });

    it('com a chave do servidor desligada (o defeito), nada da demonstração aparece, nem numa conta nova', () => {
        delete (pageProps as Record<string, unknown>).demoClassEnabled;
        const off = mountNew();
        expect(off.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(off.find('[data-testid="demo-link"]').exists()).toBe(false);
        expect(off.find('[data-testid="demo-show"]').exists()).toBe(false);
        expect(off.html()).not.toContain('/demonstracao');
        off.unmount();
    });

    it('sem o módulo de turmas, ou no contexto do superior, nada da demonstração aparece', () => {
        pageProps.modules = [];
        const withoutModule = mountNew();
        expect(withoutModule.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(withoutModule.find('[data-testid="demo-link"]').exists()).toBe(false);
        withoutModule.unmount();

        pageProps.modules = ['classes'];
        (pageProps as Record<string, unknown>).higherEducation = { active: true, href: '/superior' };
        const higher = mountNew();
        expect(higher.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(higher.find('[data-testid="demo-link"]').exists()).toBe(false);
        higher.unmount();
    });

    it('teclado: os três percursos são alcançáveis pela ordem visual e com nome acessível', () => {
        const wrapper = mountNew();
        const focusables = wrapper.get('[data-testid="entry-paths"]').findAll('a, button');

        expect(focusables.map((element) => element.attributes('data-testid'))).toEqual(['entry-path-try', 'entry-path-start', 'entry-path-explore']);
        focusables.forEach((element) => {
            expect(element.attributes('tabindex')).toBeUndefined();
            expect(element.text().length).toBeGreaterThan(10);
        });
        expect(wrapper.get('[data-testid="entry-path-explore"]').attributes('type')).toBe('button');
        expect(wrapper.get('[data-testid="entry-paths"]').attributes('aria-labelledby')).toBe('entry-paths-title');
        wrapper.unmount();
    });
});

describe('Dashboard — uma só chamada no primeiro contacto', () => {
    const cta = { label: 'Criar ano letivo', href: '/academic-years/create' };
    const items = [{ id: 'academic_year', tier: 'essential' as const, name: 'Ano letivo', description: 'd', completed: false, can_act: true, is_next: true, cta }];
    const newAccount = () =>
        mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: false, has_class: false, items },
                firstSteps: { dismissed: false, all_done: false, items: [] },
                dashboard: data({ classes: [] }),
            },
        });
    const calls = (wrapper: ReturnType<typeof newAccount>) => wrapper.findAll(`a[href="${cta.href}"]`);

    beforeEach(() => {
        window.localStorage.clear();
        resetDemoEntryForTests();
        pageProps.modules = ['classes'];
        pageProps.readOnlyModules = [];
        Object.assign(pageProps, { demoClassEnabled: true });
    });
    afterEach(() => {
        Object.assign(pageProps, { demoClassEnabled: undefined });
    });

    it('deixa só a do cartão «Como quer começar?», com os passos ainda listados', () => {
        const wrapper = newAccount();

        expect(calls(wrapper)).toHaveLength(1);
        expect(wrapper.get('[data-testid="entry-path-start"]').attributes('href')).toBe(cta.href);
        expect(wrapper.find('[data-testid="next-up"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="readiness-checklist"]').text()).toContain('Ano letivo');
        expect(wrapper.get('[data-testid="readiness-checklist"]').text()).not.toContain('Próximo passo');
    });

    it('ano em rascunho: o cartão leva a outro passo, e «Ativar ano letivo» não desaparece', () => {
        const activate = { label: 'Ativar ano letivo', href: '/academic-years/y1/edit' };
        const wrapper = mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: false, has_class: false, items: [{ ...items[0], cta: activate }] },
                firstSteps: { dismissed: false, all_done: false, items: [{ id: 'class', name: 'Turma', description: 'd', completed: false, cta: { label: 'Criar disciplina', href: '/subjects' } }] },
                dashboard: data({ classes: [] }),
            },
        });

        expect(wrapper.get('[data-testid="entry-path-start"]').attributes('href')).toBe('/subjects');
        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe(activate.href);
        const checklist = wrapper.get('[data-testid="readiness-checklist"]');
        expect(checklist.findAll(`a[href="${activate.href}"]`)).toHaveLength(1);
        expect(checklist.text()).toContain('Próximo passo');
    });

    it('«Explorar livremente» tira o cartão e devolve as ligações de sempre', async () => {
        const wrapper = newAccount();
        await wrapper.get('[data-testid="entry-path-explore"]').trigger('click');

        expect(wrapper.find('[data-testid="entry-paths"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe(cta.href);
        expect(wrapper.get('[data-testid="readiness-checklist"]').findAll(`a[href="${cta.href}"]`)).toHaveLength(1);
    });
});

describe('Dashboard — porta do Ensino Superior', () => {
    const subjects = { id: 'subjects', tier: 'work' as const, name: 'Disciplinas configuradas', description: 'Adicione as disciplinas que leciona.', completed: false, can_act: true, is_next: true, cta: { label: 'Configurar disciplinas', href: '/subjects' } };

    function mountWithoutClasses(higherEducationEntry?: { href: string; units: number }) {
        return mount(Dashboard, {
            props: {
                teacherName: 'Ana Teste',
                readiness: { is_ready: false, can_work: true, has_class: false, items: [subjects] },
                firstSteps: { dismissed: false, all_done: false, items: [] },
                dashboard: data({ context: { ...data().context, has_classes: false, class_count: 0 } }),
                ...(higherEducationEntry ? { higherEducationEntry } : {}),
            },
        });
    }

    beforeEach(() => {
        window.localStorage.clear();
        vi.mocked(router.post).mockClear();
        pageProps.modules = ['assessments', 'records'];
        pageProps.readOnlyModules = [];
    });

    it('sem o Ensino Superior o Painel é o de sempre: sem cartão, com o próximo passo da escola', () => {
        const wrapper = mountWithoutClasses();

        expect(wrapper.find('[data-test="higher-education-entry"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="next-up-action"]').attributes('href')).toBe('/subjects');
    });

    it('com o Ensino Superior e sem turmas, o cartão fica no topo e é o único botão principal', () => {
        const wrapper = mountWithoutClasses({ href: '/superior', units: 0 });
        const html = wrapper.html();
        const card = wrapper.get('[data-test="higher-education-entry"]');

        expect(card.text()).toContain('As suas unidades curriculares ficam no Ensino Superior');
        expect(card.get('[data-test="higher-education-entry-open"]').attributes('href')).toBe('/superior');
        // A preparação do ano da escola continua lá, por baixo do cartão, recolhida e sem botão principal.
        expect(html.indexOf('data-test="higher-education-entry"')).toBeLessThan(html.indexOf('data-testid="readiness-checklist"'));
        const checklist = wrapper.get('[data-testid="readiness-checklist"]');
        expect(checklist.findAll('ol[aria-label="Preparação do ano letivo"] li')).toHaveLength(0);
        const group = checklist.get('[data-testid="readiness-optional"]');
        expect(group.element.tagName).toBe('DETAILS');
        expect(group.attributes('open')).toBeUndefined();
        expect(group.get('summary').text()).toBe('Só se também lecionar no básico ou secundário');
        // Título, texto e «Como começar» da escola vivem dentro do grupo, e não por cima dele.
        expect(checklist.element.children).toHaveLength(1);
        expect(group.get('h2').text()).toBe('Ano letivo da escola');
        expect(group.find('[data-test="getting-started-link"]').exists()).toBe(true);
        expect(checklist.text()).not.toContain('Próximo passo');
        expect(checklist.get('a[href="/subjects"]').classes()).not.toContain('bg-primary');
        expect(wrapper.find('[data-testid="next-up-action"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="hero-next-step"]').exists()).toBe(false);
        // Os atalhos da escola («Nova grelha», «Novo registo») saem enquanto o cartão está à vista.
        expect(wrapper.find('[aria-label="Ações rápidas"]').exists()).toBe(false);
    });

    it('sem o cartão, os atalhos e o selo «Próximo passo» ficam como sempre', () => {
        const wrapper = mountWithoutClasses();

        expect(wrapper.get('[aria-label="Ações rápidas"]').text()).toContain('Nova grelha');
        expect(wrapper.get('[data-testid="readiness-checklist"]').text()).toContain('Próximo passo');
    });

    it('«Também leciono no básico ou secundário» dispensa o cartão no servidor', async () => {
        const wrapper = mountWithoutClasses({ href: '/superior', units: 2 });

        expect(wrapper.get('[data-test="higher-education-entry-description"]').text()).toContain('As suas 2 unidades curriculares');
        await wrapper.get('[data-test="higher-education-entry-also-school"]').trigger('click');
        expect(router.post).toHaveBeenCalledWith('/dashboard/higher-education-entry-dismissal', {}, expect.objectContaining({ preserveScroll: true }));
    });
});
