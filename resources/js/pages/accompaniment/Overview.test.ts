import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { SupportSessionItem } from '@/lib/activitySessions';
import Overview from './Overview.vue';
import type { OverviewSession, Props } from './Overview.vue';

const router = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), get: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router,
    usePage: () => ({ props: { auth: { user: { id: 7 } }, impersonating: false } }),
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function session(overrides: Partial<SupportSessionItem & { state: OverviewSession['state'] }> = {}): OverviewSession {
    return {
        key: 'activity-act-1-2026-10-15',
        session_ulid: null,
        activity_ulid: 'act-1',
        title: 'Apoio Tutorial',
        kind: 'student_support',
        kind_label: 'Apoio a alunos',
        occurs_on: '2026-10-15',
        starts_at: '2026-10-15T14:00:00+01:00',
        ends_at: '2026-10-15T14:45:00+01:00',
        start_time: '14:00',
        end_time: '14:45',
        school_class: null,
        status: 'planned',
        presentation: 'planned',
        presentation_label: 'Por realizar',
        summary: null,
        has_summary: false,
        session_number: null,
        numbering_enabled: false,
        registrable: true,
        follows_schedule: true,
        modality: 'group_support',
        modality_label: 'Apoio em grupo',
        location: 'Sala 12',
        scheduled_minutes: 45,
        duration_minutes: 45,
        next_steps: null,
        share_next_steps: false,
        not_held_reason: null,
        not_held_reason_label: null,
        rescheduled_to: null,
        rescheduled_from: null,
        participants: [{ student: 'stu-1', identification: 'Aluno Um', presence: null, presence_label: null, observation: null, share: false, recorded: false }],
        measure_options: [],
        measure_ulids: [],
        state: 'upcoming',
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        hasWork: true,
        todayDate: '2026-10-15',
        management: null,
        accompanied: [{ ulid: 'acc-1', student_ulid: 'stu-1', identification: 'Aluno Um', responsibility_label: 'Apoio direto', ends_on: null, href: '/acompanhamento/alunos/stu-1' }],
        todaySupports: [session()],
        pendingSupports: [session({ key: 'activity-act-1-2026-10-13', occurs_on: '2026-10-13', state: 'pending' })],
        upcomingSupports: [session({ key: 'activity-act-1-2026-10-20', occurs_on: '2026-10-20', state: 'upcoming' })],
        measuresToReview: [],
        deadlines: { ending: [], withoutSupport: [], events: [] },
        reasons: [{ value: 'other', label: 'Outra' }],
        canCreate: true,
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Overview', () => {
    beforeEach(() => {
        router.post.mockClear();
        router.put.mockClear();
    });

    it('never puts a student in the page title', () => {
        const wrapper = mount(Overview, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe('Educação Especial e Inclusão');
    });

    it('offers «Consultar medidas e adaptações» at the top, also without any accompanied student', () => {
        const withWork = mount(Overview, { props: props({ measuresReferenceHref: '/medidas-e-adaptacoes' }) });
        const empty = mount(Overview, { props: props({ hasWork: false, accompanied: [], measuresReferenceHref: '/medidas-e-adaptacoes' }) });

        for (const wrapper of [withWork, empty]) {
            const link = wrapper.find('[data-testid="overview-measures-reference"]');

            expect(link.attributes('href')).toBe('/medidas-e-adaptacoes');
            expect(link.text()).toContain('Consultar medidas e adaptações');
        }

        expect(mount(Overview, { props: props() }).find('[data-testid="overview-measures-reference"]').exists()).toBe(false);
    });

    it('offers the timetable right after «Consultar medidas e adaptações», also without any accompanied student', () => {
        const withWork = mount(Overview, { props: props({ measuresReferenceHref: '/medidas-e-adaptacoes' }) });
        const empty = mount(Overview, { props: props({ hasWork: false, accompanied: [] }) });

        const links = withWork.find('[data-testid="overview-quick-access"]').findAll('a');
        expect(links.map((link) => link.attributes('data-testid'))).toEqual(['overview-measures-reference', 'overview-schedule']);
        expect(links[1].attributes('href')).toBe('/acompanhamento/horarios');
        expect(links[1].text()).toContain('O meu horário');
        expect(empty.find('[data-testid="overview-schedule"]').attributes('href')).toBe('/acompanhamento/horarios');
    });

    it('is the first tab of the area and links each accompanied student to the individual page', () => {
        const wrapper = mount(Overview, { props: props() });

        expect(wrapper.find('nav [aria-current="page"]').text()).toBe('Visão geral');
        expect(wrapper.find('[data-testid="overview-student"]').attributes('href')).toBe('/acompanhamento/alunos/stu-1');
        expect(wrapper.find('[data-testid="overview-accompanied"]').text()).toContain('Apoio direto');
    });

    it('shows the pending sessions before the upcoming ones, each section once', () => {
        const wrapper = mount(Overview, { props: props() });
        const html = wrapper.html();

        expect(html.indexOf('overview-today')).toBeLessThan(html.indexOf('overview-pending'));
        expect(html.indexOf('overview-pending')).toBeLessThan(html.indexOf('overview-upcoming'));
        expect(wrapper.findAll('[data-testid="support-session-card"]')).toHaveLength(2);
    });

    it('confirms a support with everybody present in a single request, reachable from the list', async () => {
        const wrapper = mount(Overview, { props: props({ pendingSupports: [] }) });

        await wrapper.find('[data-testid="support-quick-done"]').trigger('click');

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(router.post).toHaveBeenCalledWith(
            '/acompanhamento/diario/sessoes',
            { activity_ulid: 'act-1', occurs_on: '2026-10-15', action: 'done' },
            expect.anything(),
        );
    });

    it('marks what is running now and what comes later', () => {
        const wrapper = mount(Overview, { props: props({ todaySupports: [session({ state: 'current' }), session({ key: 'b', state: 'upcoming' })], pendingSupports: [] }) });

        expect(wrapper.findAll('[data-testid="overview-state"]').map((caption) => caption.text())).toEqual(['A decorrer agora', 'Mais tarde']);
    });

    it('offers «Rever» only where the viewer teaches the class and says «a rever pela turma» discreetly otherwise', () => {
        const wrapper = mount(Overview, {
            props: props({
                measuresToReview: [
                    { ulid: 'm1', student_ulid: 'stu-1', identification: 'Aluno Um', designation: 'Apoio tutorial', class_label: '5.º A', due_on: '2026-10-10', reason: 'review_due', actionable: true, href: '/classes/c-1/interventions?needs_review=1' },
                    { ulid: 'm2', student_ulid: 'stu-2', identification: 'Aluno Dois', designation: 'Tempo extra', class_label: '6.º B', due_on: '2026-10-01', reason: 'validity_ended', actionable: false, href: null },
                ],
            }),
        });
        const rows = wrapper.findAll('[data-testid="overview-measures"] li');

        expect(rows).toHaveLength(2);
        expect(rows[0].find('a').attributes('href')).toBe('/classes/c-1/interventions?needs_review=1');
        expect(rows[0].text()).toContain('Revisão marcada para 10/10/2026');
        // Sem ação: nem ligação nem botão — só a informação.
        expect(rows[1].find('a').exists()).toBe(false);
        expect(rows[1].text()).toContain('a rever pela turma');
        expect(rows[1].text()).toContain('Vigência terminada a 01/10/2026');
    });

    it('lists deadlines: accompaniments ending, accompaniments without a support, and personal events', () => {
        const wrapper = mount(Overview, {
            props: props({
                deadlines: {
                    ending: [{ ulid: 'acc-1', student_ulid: 'stu-1', identification: 'Aluno Um', ends_on: '2026-11-10', days_left: 26, href: '/acompanhamento/alunos/stu-1' }],
                    withoutSupport: [{ ulid: 'acc-2', student_ulid: 'stu-2', identification: 'Aluno Dois', href: '/acompanhamento/horarios' }],
                    events: [{ date: '2026-10-19', days_away: 4, kind: 'calendar', title: 'Reunião pessoal', subtitle: 'Data relevante', class: null, href: '/calendar?month=2026-10' }],
                },
            }),
        });
        const text = wrapper.find('[data-testid="overview-deadlines"]').text();

        expect(text).toContain('Termina a 10/11/2026 (em 26 dias)');
        expect(text).toContain('Ainda sem apoio marcado no horário');
        expect(text).toContain('Reunião pessoal');
    });

    it('lists the goals «Por rever» per student and the supports to schedule, each with its way in', () => {
        const wrapper = mount(Overview, {
            props: props({
                goalsToReview: [{ student_ulid: 'stu-1', identification: 'Aluno Um', count: 2, href: '/acompanhamento/alunos/stu-1#seccao-continuidade' }],
                deadlines: {
                    ending: [],
                    withoutSupport: [],
                    toSchedule: [{ ulid: 'hand-1', student_ulid: 'stu-2', identification: 'Aluno Dois', modality_label: 'Apoio individual', since: '2026-10-15', href: '/acompanhamento/horarios' }],
                    events: [],
                },
            }),
        });

        const goals = wrapper.get('[data-testid="overview-goals-to-review"]');
        expect(goals.text()).toContain('Objetivos por rever');
        expect(goals.text()).toContain('2 objetivos em curso de acompanhamentos anteriores, por rever');
        expect(goals.find('a').attributes('href')).toBe('/acompanhamento/alunos/stu-1#seccao-continuidade');

        const deadlines = wrapper.get('[data-testid="overview-deadlines"]');
        expect(deadlines.text()).toContain('Apoio individual por agendar, desde 15/10/2026');
        expect(deadlines.text()).toContain('Agendar');
    });

    it('hides the sections that ask for nothing instead of showing zeros', () => {
        const wrapper = mount(Overview, { props: props({ pendingSupports: [] }) });

        for (const hidden of ['overview-pending', 'overview-measures', 'overview-deadlines', 'overview-goals-to-review']) {
            expect(wrapper.find(`[data-testid="${hidden}"]`).exists()).toBe(false);
        }
    });

    it('is an empty state with the way forward when there is nothing to show', () => {
        const wrapper = mount(Overview, { props: props({ hasWork: false, accompanied: [], todaySupports: [], pendingSupports: [], upcomingSupports: [] }) });

        expect(wrapper.text()).toContain('Ainda não acompanha nenhum aluno.');
        expect(wrapper.find('a[href="/acompanhamento/novo"]').exists()).toBe(true);
    });

    it('tells an institutional professional that assignments come from the responsible, with no create action', () => {
        const wrapper = mount(Overview, { props: props({ hasWork: false, accompanied: [], todaySupports: [], pendingSupports: [], upcomingSupports: [], canCreate: false }) });

        expect(wrapper.text()).toContain('atribuídos pelo responsável da organização');
        expect(wrapper.find('a[href="/acompanhamento/novo"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="overview-ended-link"]').exists()).toBe(false);
    });

    it('points whoever no longer accompanies anyone to the ended accompaniments', () => {
        const wrapper = mount(Overview, {
            props: props({ hasWork: false, accompanied: [], todaySupports: [], pendingSupports: [], upcomingSupports: [], canCreate: false, endedHref: '/acompanhamento/alunos?estado=terminados' }),
        });

        expect(wrapper.text()).toContain('Ainda não acompanha nenhum aluno.');
        const link = wrapper.get('[data-testid="overview-ended-link"]');
        expect(link.attributes('href')).toBe('/acompanhamento/alunos?estado=terminados');
        expect(link.text()).toBe('Acompanhamentos terminados');
    });

    it('shows the responsible who accompanies nobody only what they manage', () => {
        const wrapper = mount(Overview, {
            props: props({
                hasWork: false,
                accompanied: [],
                todaySupports: [],
                pendingSupports: [],
                upcomingSupports: [],
                canCreate: false,
                area: { organization: true },
                management: { current: 5, ending_soon: 1, href: '/acompanhamento/organizacao' },
            }),
        });

        expect(wrapper.find('[data-testid="overview-management"]').text()).toContain('5 acompanhamentos em curso');
        expect(wrapper.find('[data-testid="overview-management"]').text()).toContain('1 termina nos próximos 30 dias');
        expect(wrapper.find('[data-testid="overview-only-manages"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="overview-accompanied"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="overview-today"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Ainda não acompanha nenhum aluno.');
    });

    it('keeps every action at least 44 px tall and never scrolls sideways', () => {
        const wrapper = mount(Overview, { props: props() });

        for (const button of wrapper.findAll('[data-testid="support-quick-done"], [data-testid="support-open"]')) {
            expect(button.classes()).toContain('min-h-11');
        }

        expect(wrapper.find('[data-testid="overview-student"]').classes()).toContain('min-h-11');
        expect(wrapper.html()).not.toContain('overflow-x-scroll');
        expect(wrapper.html()).not.toContain('sm:min-h-9');
    });

    it('has no ranking, score or volume metric anywhere', () => {
        const text = mount(Overview, { props: props() }).text().toLowerCase();

        for (const forbidden of ['ranking', 'pontuação', 'registos esta semana', 'mais ativo', 'menos ativo']) {
            expect(text).not.toContain(forbidden);
        }
    });

    it('lists the deadlines of collaboration requests as counts only, among the other deadlines', () => {
        const wrapper = mount(Overview, {
            props: props({
                requestDeadlines: { commitments: 2, overdue_sent: 1, commitments_href: '/acompanhamento/pedidos', sent_href: '/acompanhamento/pedidos?separador=enviados' },
            }),
        });

        const section = wrapper.get('[data-testid="overview-deadlines"]');
        expect(section.text()).toContain('2 compromissos seus com o prazo a chegar ou ultrapassado');
        expect(section.text()).toContain('1 pedido seu, ainda aberto, com o prazo ultrapassado');
        expect(section.findAll('a').map((link) => link.attributes('href'))).toEqual(expect.arrayContaining(['/acompanhamento/pedidos', '/acompanhamento/pedidos?separador=enviados']));
        expect(wrapper.find('[data-testid="overview-request-deadlines"]').exists()).toBe(false);
    });

    it('shows those counts to someone who accompanies nobody, and nothing when there are none', () => {
        const without = mount(Overview, { props: props({ hasWork: false, accompanied: [], todaySupports: [], pendingSupports: [], upcomingSupports: [] }) });
        expect(without.find('[data-testid="overview-request-deadlines"]').exists()).toBe(false);

        const wrapper = mount(Overview, {
            props: props({
                hasWork: false,
                accompanied: [],
                todaySupports: [],
                pendingSupports: [],
                upcomingSupports: [],
                requestDeadlines: { commitments: 0, overdue_sent: 1, commitments_href: '/acompanhamento/pedidos', sent_href: '/acompanhamento/pedidos?separador=enviados' },
            }),
        });

        const section = wrapper.get('[data-testid="overview-request-deadlines"]');
        expect(section.text()).toContain('1 pedido seu, ainda aberto, com o prazo ultrapassado');
        expect(section.text()).not.toContain('compromisso');
    });
});
